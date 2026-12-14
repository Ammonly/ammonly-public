<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Security\Cryptography\ActorTokenRuntimeFactory;
use App\Core\Security\Cryptography\ActorTokenSigner;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\RequestTierResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use Closure;

/**
 * SSRF-pinned cURL HTTP REST API client for remote SaaS instances and signed inter-tier System plane calls.
 */
final readonly class RemoteInstanceApiClient implements RemoteInstanceApiClientInterface
{
    private const int DEFAULT_TIMEOUT_SECONDS = 5;
    private const int DEFAULT_CONNECT_TIMEOUT_SECONDS = 3;

    public function __construct(
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private ?PermissionContext $actorContext = null,
        private ?ActorTokenSigner $actorTokenSigner = null,
        private ?TierCryptographicSigner $tierSigner = null,
        private ?Closure $curlAvailableChecker = null,
        private ?Closure $curlTransport = null,
        private ?Closure $dnsResolver = null,
        private int $connectTimeoutMs = 0,
    ) {
    }

    /**
     * Explicit factory for automated Panel -> Tier System-plane (`S2S`) transport without human actor attribution.
     */
    public static function forSystemPlane(
        int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?TierCryptographicSigner $tierSigner = null,
        ?Closure $curlAvailableChecker = null,
        ?Closure $curlTransport = null,
        ?Closure $dnsResolver = null,
    ): self {
        return new self(
            timeoutSeconds: $timeoutSeconds,
            actorContext: null,
            actorTokenSigner: null,
            tierSigner: $tierSigner,
            curlAvailableChecker: $curlAvailableChecker,
            curlTransport: $curlTransport,
            dnsResolver: $dnsResolver,
        );
    }

    /**
     * Returns an immutable copy bound to an explicit authenticated PermissionContext.
     */
    public function withActorContext(?PermissionContext $actorContext): self
    {
        return new self(
            $this->timeoutSeconds,
            $actorContext,
            $this->actorTokenSigner,
            $this->tierSigner,
            $this->curlAvailableChecker,
            $this->curlTransport,
            $this->dnsResolver,
            $this->connectTimeoutMs,
        );
    }

    public function get(UserInstance $instance, string $endpoint, array $queryParams = []): array
    {
        return $this->executeRequest(
            'GET', $this->buildUrl($instance, $endpoint, $queryParams), $this->resolveToken($instance)
        );
    }

    public function post(UserInstance $instance, string $endpoint, array $payload = []): array
    {
        return $this->executeRequest(
            'POST', $this->buildUrl($instance, $endpoint), $this->resolveToken($instance), $payload
        );
    }

    public function put(UserInstance $instance, string $endpoint, array $payload = []): array
    {
        return $this->executeRequest(
            'PUT', $this->buildUrl($instance, $endpoint), $this->resolveToken($instance), $payload
        );
    }

    public function delete(UserInstance $instance, string $endpoint): array
    {
        return $this->executeRequest(
            'DELETE', $this->buildUrl($instance, $endpoint), $this->resolveToken($instance)
        );
    }

    private function resolveToken(UserInstance $instance): string
    {
        $token = trim($instance->apiBearerToken);
        if ($token === '' && !$instance->useInterTierSignatureAuth) {
            throw RemoteInstanceApiException::forMissingCredentials($instance->name);
        }

        return $token;
    }

    /** @param array<string, mixed> $queryParams */
    private function buildUrl(UserInstance $instance, string $endpoint, array $queryParams = []): string
    {
        $base = rtrim($instance->apiBaseUrl, '/');
        if ($base !== '' && !str_starts_with($base, 'http://') && !str_starts_with($base, 'https://')) {
            $hostBase = AppUrlResolver::resolveBaseUrl();
            if ($hostBase !== '') {
                $base = $hostBase . '/' . ltrim($base, '/');
            }
        }
        $url = $base . '/' . ltrim($endpoint, '/');

        if ($queryParams !== []) {
            $queryString = http_build_query($queryParams);
            $url .= (str_contains($url, '?') ? '&' : '?') . $queryString;
        }

        return $url;
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed> */
    private function executeRequest(
        string $method, string $url, string $bearerToken, ?array $payload = null
    ): array {
        $headers = [
            'Accept: application/json',
            'X-Requested-With: XMLHttpRequest',
            'X-Admin-Context: 1',
        ];
        if ($bearerToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $bearerToken;
        }

        $bodyJson = null;
        if ($payload !== null && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $bodyJson = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Content-Length: ' . strlen($bodyJson);
        }

        $headers = $this->appendCryptographicHeaders($headers, $method, $url, $bodyJson);
        $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, allowPrivate: true, dnsResolver: $this->dnsResolver);

        if (!$this->isCurlAvailable()) {
            throw RemoteInstanceApiException::forConnectionFailure(
                $url,
                'cURL extension is required for SSRF-pinned remote requests.'
            );
        }

        return $this->executeCurl($method, $url, $headers, $bodyJson, $pinnedOptions);
    }

    private function isCurlAvailable(): bool
    {
        if ($this->curlAvailableChecker !== null) {
            return (bool) ($this->curlAvailableChecker)();
        }

        return extension_loaded('curl');
    }

    /**
     * Appends inter-tier cryptographic HMAC-SHA256 headers and optional Ed25519 actor token.
     *
     * @param list<string> $headers
     * @return list<string>
     */
    private function appendCryptographicHeaders(
        array $headers,
        string $method,
        string $url,
        ?string $bodyJson
    ): array {
        try {
            $rawPath = SafeUriParser::extractPath($url, '/');
            $tierResolver = new RequestTierResolver();
            $pathTier = $tierResolver->resolveTierFromPath($rawPath);
            $normalizedPath = $pathTier !== null
                ? $tierResolver->stripTierPrefixFromPath($rawPath, $pathTier)
                : $rawPath;

            $signer = $this->tierSigner ?? new TierCryptographicSigner();
            $timestamp = time();
            $nonce = $signer->generateNonce();
            $queryString = SafeUriParser::extractQuery($url) ?? '';
            $actorToken = $this->resolveActorToken($pathTier);
            $sigPayload = TierSignaturePayload::fromRaw(
                $method,
                $normalizedPath,
                $timestamp,
                $nonce,
                $bodyJson ?? '',
                $queryString,
                $actorToken
            );
            $signature = $pathTier !== null
                ? $signer->signForTarget(AppTier::from('panel'), $pathTier, $sigPayload)
                : $signer->sign(AppTier::from('panel'), $sigPayload);
            $headers[] = 'X-Tier-Id: ' . AppTier::from('panel')->value;
            $headers[] = 'X-Signature: ' . $signature;
            $headers[] = 'X-Timestamp: ' . $timestamp;
            $headers[] = 'X-Nonce: ' . $nonce;
            if ($actorToken !== '') {
                $headers[] = 'X-Actor-Token: ' . $actorToken;
            }
        } catch (\RuntimeException $e) {
            error_log('RemoteInstanceApiClient signing skipped: ' . $e->getMessage());
        }

        return $headers;
    }

    /**
     * Derives Ed25519 actor token strictly from an explicit authenticated PermissionContext.
     */
    private function resolveActorToken(?AppTier $targetTier = null): string
    {
        $ctx = $this->actorContext;
        $tier = ($ctx !== null && $ctx->isAuthenticated()) ? AppTier::tryFromTierId($ctx->actorTierId) : null;
        if ($ctx === null || $tier === null) {
            return '';
        }

        $signer = $this->actorTokenSigner ?? ActorTokenRuntimeFactory::createForTier($tier);
        if (!$signer->canSign()) {
            if ($this->actorTokenSigner !== null || AppSecretKeyResolver::resolveEnvValue('APP_ENV') !== 'test') {
                return '';
            }
            $signer = new ActorTokenSigner();
        }
        $profileId = max(0, (int) ($ctx->actorProfileId ?? 0));
        $sessionId = (string) ($ctx->requestId ?? '');
        $isSuperuser = $tier->isControlPlane() && $ctx->isSuperuser;

        return $targetTier !== null
            ? $signer->createAudienceBoundToken(
                userId: $ctx->actorUserId,
                profileId: $profileId,
                tierId: $tier->tierId(),
                audience: $targetTier->value,
                issuer: $tier->value,
                sessionId: $sessionId,
                isSuperuser: $isSuperuser
            )
            : $signer->createToken(
                userId: $ctx->actorUserId,
                profileId: $profileId,
                tierId: $tier->tierId(),
                sessionId: $sessionId,
                isSuperuser: $isSuperuser
            );
    }

    /**
     * Executes request via cURL preserving SsrfGuard pinned CURLOPT_RESOLVE options.
     *
     * @param list<string>      $headers       HTTP headers.
     * @param array<int, mixed> $pinnedOptions SsrfGuard pinned cURL options.
     * @return array<string, mixed> Decoded JSON response.
     */
    private function executeCurl(
        string $method,
        string $url,
        array $headers,
        ?string $bodyJson,
        array $pinnedOptions = [],
    ): array {
        $curlOptions = $pinnedOptions + [
            CURLOPT_URL             => $url,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_MAXREDIRS       => 0,
            CURLOPT_CUSTOMREQUEST   => $method,
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_TIMEOUT         => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT  => min($this->timeoutSeconds, self::DEFAULT_CONNECT_TIMEOUT_SECONDS),
            CURLOPT_TCP_KEEPALIVE   => 1,
            CURLOPT_TCP_KEEPIDLE    => 120,
            CURLOPT_TCP_KEEPINTVL   => 60,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
        ];
        if ($this->connectTimeoutMs > 0) {
            unset($curlOptions[CURLOPT_CONNECTTIMEOUT]);
            $curlOptions[CURLOPT_CONNECTTIMEOUT_MS] = $this->connectTimeoutMs;
        }

        if ($bodyJson !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $bodyJson;
        }

        $result = $this->dispatchCurlOptions($curlOptions);
        if ($result['body'] === false || $result['status'] === 0) {
            $msg = $result['error'] !== '' ? $result['error'] : 'Network transport error via cURL';
            throw RemoteInstanceApiException::forConnectionFailure($url, $msg);
        }

        return $this->processResponsePayload($result['status'], $result['body'], $url);
    }

    /**
     * @param array<int, mixed> $curlOptions
     * @return array{status: int, body: string|false, error: string}
     */
    private function dispatchCurlOptions(array $curlOptions): array
    {
        if ($this->curlTransport !== null) {
            return $this->invokeCustomTransport($this->curlTransport, $curlOptions);
        }

        $ch = curl_init();
        curl_setopt_array($ch, $curlOptions);
        /** @var string|false $responseBody */
        $responseBody = curl_exec($ch);

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'   => $responseBody,
            'error'  => curl_error($ch),
        ];
    }

    /**
     * @param array<int, mixed> $curlOptions
     * @return array{status: int, body: string|false, error: string}
     */
    private function invokeCustomTransport(Closure $transport, array $curlOptions): array
    {
        $raw = $transport($curlOptions);

        return [
            'status' => is_array($raw) ? (int) ($raw['status'] ?? 0) : 0,
            'body'   => is_array($raw) && (is_string($raw['body'] ?? null) || ($raw['body'] ?? null) === false)
                ? $raw['body']
                : false,
            'error'  => is_array($raw) ? (string) ($raw['error'] ?? '') : '',
        ];
    }

    /**
     * Handles HTTP status code validation and parses JSON payload.
     *
     * @return array<string, mixed> Parsed response array.
     */
    private function processResponsePayload(int $statusCode, string $responseBody, string $url): array
    {
        if ($statusCode === 422) {
            $decoded = json_decode($responseBody, true);
            $errors = is_array($decoded)
                ? ($decoded['invalid_params'] ?? $decoded['errors'] ?? ['validation' => 'Validation error'])
                : ['validation' => 'Validation error'];
            throw new ValidationException(is_array($errors) ? $errors : [(string) $errors]);
        }

        if ($statusCode >= 400) {
            throw RemoteInstanceApiException::forHttpError($url, $statusCode, $responseBody);
        }

        $decoded = json_decode($responseBody, true);
        return is_array($decoded) ? $decoded : ['raw' => $responseBody];
    }
}
