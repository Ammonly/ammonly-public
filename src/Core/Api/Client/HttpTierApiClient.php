<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Cryptography\ActorTokenSigner;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use Closure;
use DomainException;
use InvalidArgumentException;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Distributed network HTTP implementation of TierApiClientInterface.
 *
 * Dispatches cryptographically signed mTLS HTTP/2 requests between distributed tier instances.
 *
 * @package App\Core\Api\Client
 */
final readonly class HttpTierApiClient implements TierApiClientInterface
{
    private const string JSON_MIME = 'application/json';
    private const string API_V1_PREFIX = '/api/v1/';
    private const int DEFAULT_TIMEOUT_SECONDS = 30;

    /** @var Closure|null Callable signature: fn(string $url, array $headers, string $method, ?string $body): array */
    private ?Closure $transportRunner;

    /**
     * @param string                  $baseUrl         Base URL of the target API gateway or host.
     * @param TierCryptographicSigner $signer          Cryptographic request signer.
     * @param AppTier                 $activeTier      Issuing tier identity.
     * @param CurrentUser|null        $currentUser     Optional logged-in user context.
     * @param ActorTokenSigner|null   $actorSigner     Optional actor token signer.
     * @param string|null             $sslCertPath     Optional path to mTLS client certificate (.crt).
     * @param string|null             $sslKeyPath      Optional path to mTLS client private key (.key).
     * @param string|null             $caCertPath      Optional path to custom CA certificate (.crt).
     * @param int                     $timeoutSeconds  HTTP request timeout in seconds.
     * @param callable|null           $transportRunner Custom transport runner for testing.
     */
    public function __construct(
        private string $baseUrl,
        private TierCryptographicSigner $signer,
        private AppTier $activeTier,
        private ?CurrentUser $currentUser = null,
        private ?ActorTokenSigner $actorSigner = null,
        private ?string $sslCertPath = null,
        private ?string $sslKeyPath = null,
        private ?string $caCertPath = null,
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?callable $transportRunner = null,
        private ?string $bearerToken = null,
        private ?SessionInterface $session = null,
    ) {
        $this->validateBaseUrl($baseUrl);
        $this->transportRunner = $transportRunner !== null ? Closure::fromCallable($transportRunner) : null;
    }

    public function get(
        AppTier $targetTier,
        string $endpoint,
        array $queryParams = [],
        ?ApiPlane $plane = null,
    ): TierApiResponse {
        return $this->execute('GET', $targetTier, $endpoint, [], $queryParams, $plane);
    }

    public function post(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        return $this->execute('POST', $targetTier, $endpoint, $payload, [], $plane, $idempotencyKey);
    }

    public function put(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        return $this->execute('PUT', $targetTier, $endpoint, $payload, [], $plane, $idempotencyKey);
    }

    public function delete(
        AppTier $targetTier,
        string $endpoint,
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        return $this->execute('DELETE', $targetTier, $endpoint, [], [], $plane, $idempotencyKey);
    }

    /**
     * Assembles headers, cryptographic signatures and executes HTTP dispatch.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $queryParams
     */
    private function execute(
        string $method,
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        array $queryParams = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        $this->assertOneWayTopology($targetTier, $plane);
        $normalizedPath = $this->normalizePath($endpoint, $plane);
        $fullUrl = rtrim($this->baseUrl, '/') . $normalizedPath;
        $queryString = '';

        if ($queryParams !== []) {
            $queryString = http_build_query($queryParams);
            $fullUrl .= '?' . $queryString;
        }

        $rawBody = '';
        if ($payload !== []) {
            $rawBody = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        }

        $actorToken = $this->createSignedActorToken($targetTier);
        $now = time();
        $nonce = $this->signer->generateNonce();
        $signaturePayload = TierSignaturePayload::fromRaw(
            $method,
            $normalizedPath,
            $now,
            $nonce,
            $rawBody,
            $queryString,
            $actorToken
        );
        $signature = $this->signer->signForTarget($this->activeTier, $targetTier, $signaturePayload);

        $headers = [
            'Accept: ' . self::JSON_MIME,
            'X-Tier-Id: ' . $this->activeTier->value,
            'X-App-Tier: ' . $targetTier->value,
            'X-Signature: ' . $signature,
            'X-Timestamp: ' . $now,
            'X-Nonce: ' . $nonce,
        ];

        if ($rawBody !== '') {
            $headers[] = 'Content-Type: ' . self::JSON_MIME;
        }
        if ($this->bearerToken !== null && trim($this->bearerToken) !== '') {
            $headers[] = 'Authorization: Bearer ' . trim($this->bearerToken);
        }
        if ($actorToken !== '') {
            $headers[] = 'X-Actor-Token: ' . $actorToken;
        }
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $headers[] = 'Idempotency-Key: ' . trim($idempotencyKey);
        }

        return $this->dispatchNetwork($method, $fullUrl, $headers, $rawBody);
    }

    private function createSignedActorToken(AppTier $targetTier): string
    {
        if (
            $this->currentUser === null
            || $this->currentUser->isGuest()
            || $this->actorSigner === null
            || !$this->actorSigner->canSign()
        ) {
            return '';
        }

        $actorId = (int) ($this->currentUser->getId() ?? 0);
        if ($actorId <= 0) {
            return '';
        }

        $sessionUser = $this->session !== null
            ? \App\Core\Engine\Application\Service\ReleasedSessionValueReader::read($this->session, 'user')
            : null;
        $profileId = is_array($sessionUser) ? max(0, (int) ($sessionUser['profile_id'] ?? 0)) : 0;
        $isSuperuser = is_array($sessionUser) && !empty($sessionUser['is_superuser']);
        $sessionId = (string) ($this->session?->getId() ?? '');

        return $this->actorSigner->createAudienceBoundToken(
            userId: $actorId,
            profileId: $profileId,
            tierId: $this->activeTier->tierId(),
            audience: $targetTier->value,
            issuer: $this->activeTier->value,
            sessionId: $sessionId,
            isSuperuser: $isSuperuser
        );
    }

    /**
     * Executes the actual cURL dispatch or delegates to custom transport runner.
     *
     * @param string        $method  HTTP method.
     * @param string        $url     Full target URL.
     * @param list<string>  $headers Request headers list.
     * @param string        $body    Raw body string.
     * @return TierApiResponse
     */
    private function dispatchNetwork(string $method, string $url, array $headers, string $body): TierApiResponse
    {
        $host = strtolower(trim(SafeUriParser::extractHost($url) ?? '', '[]'));
        if (SsrfGuard::isCloudMetadataTarget($host)) {
            throw new InvalidArgumentException('HttpTierApiClient: SSRF blocked cloud metadata host.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            SsrfGuard::assertUrlSafe($url, allowPrivate: true);
        }

        if ($this->transportRunner !== null) {
            /** @var array{status: int, body: string} $result */
            $result = ($this->transportRunner)($url, $headers, $method, $body !== '' ? $body : null);
            return $this->parseResponse($result['status'], $result['body']);
        }

        if (!function_exists('curl_init')) {
            throw new SystemConfigurationException(
                'HttpTierApiClient requires ext-curl when no custom runner is provided.'
            );
        }

        $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, allowPrivate: true);
        $ch = curl_init();
        curl_setopt_array($ch, $pinnedOptions);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        if ($this->sslCertPath !== null && file_exists($this->sslCertPath)) {
            curl_setopt($ch, CURLOPT_SSLCERT, $this->sslCertPath);
        }
        if ($this->sslKeyPath !== null && file_exists($this->sslKeyPath)) {
            curl_setopt($ch, CURLOPT_SSLKEY, $this->sslKeyPath);
        }
        if ($this->caCertPath !== null && file_exists($this->caCertPath)) {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caCertPath);
        }

        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        /** @var string|false $responseBody */
        $responseBody = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($responseBody === false) {
            return new TierApiResponse(502, [], [], 'Network transport failure: ' . $curlError, '');
        }

        return $this->parseResponse($statusCode, $responseBody);
    }

    private function assertOneWayTopology(AppTier $targetTier, ?ApiPlane $plane): void
    {
        if ($targetTier !== $this->activeTier && !$this->activeTier->isControlPlane()) {
            throw new DomainException(
                'Forbidden inter-tier outbound call: only Panel may initiate cross-tier API requests.'
            );
        }
        if ($plane === ApiPlane::System && !$this->activeTier->isControlPlane()) {
            throw new DomainException('Forbidden plane access: only Panel may invoke System API plane.');
        }
    }

    private function normalizePath(string $endpoint, ?ApiPlane $plane = null): string
    {
        $clean = '/' . ltrim(trim($endpoint), '/');
        if (!str_starts_with($clean, self::API_V1_PREFIX)) {
            $clean = '/api/v1' . $clean;
        }
        if ($plane === null) {
            return $clean;
        }

        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if (
            $tierAlt !== ''
            && preg_match('#^/api/v1/(?:' . $tierAlt . ')(/.*)$#', $clean, $m) === 1
            && !str_starts_with($clean, '/api/v1/shop/')
        ) {
            $clean = '/api/v1' . $m[1];
        }
        $afterV1 = substr($clean, strlen(self::API_V1_PREFIX));
        if (!preg_match('#^(?:system|user|guest)(?:/|$)#', $afterV1)) {
            $clean = self::API_V1_PREFIX . $plane->value . ($afterV1 !== '' ? '/' . $afterV1 : '');
        }

        return $clean;
    }

    private function parseResponse(int $statusCode, string $body): TierApiResponse
    {
        if (json_validate($body)) {
            $parsed = json_decode($body, true);
            if (is_array($parsed)) {
                $data = is_array($parsed['data'] ?? null) ? $parsed['data'] : (array) ($parsed['data'] ?? []);
                $meta = is_array($parsed['meta'] ?? null) ? $parsed['meta'] : [];
                $error = isset($parsed['error']) ? (string) ($parsed['error']['message'] ?? $parsed['error']) : null;

                return new TierApiResponse($statusCode, $data, $meta, $error, $body);
            }
        }

        $errorMsg = null;
        if ($statusCode >= 400) {
            $errorMsg = $body !== '' ? $body : 'HTTP ' . $statusCode;
        }

        return new TierApiResponse($statusCode, [], [], $errorMsg, $body);
    }

    private function validateBaseUrl(string $url): void
    {
        $parsed = SafeUriParser::parse($url);
        $scheme = $parsed->scheme ?? '';
        $host = strtolower(trim($parsed->host ?? '', '[]'));

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('HttpTierApiClient: Invalid URL scheme. Only http/https supported.');
        }

        if (SsrfGuard::isCloudMetadataTarget($host)) {
            throw new InvalidArgumentException('HttpTierApiClient: SSRF blocked cloud metadata host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            SsrfGuard::assertUrlSafe($url, allowPrivate: true);
        }
    }
}
