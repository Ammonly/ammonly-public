<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Presentation\ApiDispatcher;
use App\Core\Diagnostics\RequestTimingCollector;
use App\Core\Security\Cryptography\ActorTokenSigner;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * In-process sub-request implementation of TierApiClientInterface.
 *
 * Executes REST API calls through the full authentic API middleware and gateway pipeline
 * in-process without network I/O latency (< 0.5ms).
 *
 * @package App\Core\Api\Client
 */
final readonly class InternalSubRequestApiClient implements TierApiClientInterface
{
    private const string API_V1_PREFIX = '/api/v1/';
    /**
     * InternalSubRequestApiClient constructor.
     *
     * @param ApiDispatcher            $apiDispatcher PSR-15 API Dispatcher.
     * @param Psr17Factory             $psr17Factory  PSR-17 request/response factory.
     * @param TierCryptographicSigner  $signer        Inter-tier cryptographic signer.
     * @param AppTier                  $activeTier    The issuing architectural tier.
     * @param CurrentUser|null         $currentUser   Optional logged-in user context.
     * @param ActorTokenSigner|null    $actorSigner   Optional actor token signer.
     * @param SessionInterface|null    $session       Optional session for real actor profile hydration.
     */
    public function __construct(
        private ApiDispatcher $apiDispatcher,
        private Psr17Factory $psr17Factory,
        private TierCryptographicSigner $signer,
        private AppTier $activeTier,
        private ?CurrentUser $currentUser = null,
        private ?ActorTokenSigner $actorSigner = null,
        private ?SessionInterface $session = null,
    ) {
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
     * Internal dispatcher assembling request with cryptographic signatures and dispatching in-process.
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
        $path = $this->normalizePath($endpoint, $plane);
        $request = $this->psr17Factory->createServerRequest($method, $path);

        $rawBody = '';
        if ($payload !== []) {
            $rawBody = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
            $request->getBody()->write($rawBody);
            $request = $request->withHeader('Content-Type', 'application/json')->withParsedBody($payload);
        }

        $queryString = '';
        if ($queryParams !== []) {
            $queryString = http_build_query($queryParams);
            $parsedQuery = [];
            parse_str($queryString, $parsedQuery);
            $request = $request
                ->withUri($request->getUri()->withQuery($queryString))
                ->withQueryParams($parsedQuery);
        }

        $actorToken = $this->createSignedActorToken($targetTier);
        $now = time();
        $nonce = $this->signer->generateNonce();
        $signaturePayload = TierSignaturePayload::fromRaw(
            $method,
            $path,
            $now,
            $nonce,
            $rawBody,
            $queryString,
            $actorToken
        );
        $signature = $this->signer->signForTarget($this->activeTier, $targetTier, $signaturePayload);

        $request = $request
            ->withAttribute('internal_subrequest', true)
            ->withAttribute('issuer_tier', $this->activeTier)
            ->withHeader('Accept', 'application/json')
            ->withHeader('X-Tier-Id', $this->activeTier->value)
            ->withHeader('X-App-Tier', $targetTier->value)
            ->withHeader('X-Signature', $signature)
            ->withHeader('X-Timestamp', (string) $now)
            ->withHeader('X-Nonce', $nonce);

        if ($actorToken !== '') {
            $request = $request->withHeader('X-Actor-Token', $actorToken);
        }
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $request = $request->withHeader('Idempotency-Key', trim($idempotencyKey));
        }

        $collector = RequestTimingCollector::current();
        $startedNs = $collector !== null ? hrtime(true) : 0;
        try {
            $response = $this->apiDispatcher->dispatch($path, $request);
        } finally {
            if ($collector !== null) {
                $collector->recordSubRequest((hrtime(true) - $startedNs) / 1_000_000.0);
            }
        }

        return $this->parseResponse($response);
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

    private function parseResponse(ResponseInterface $response): TierApiResponse
    {
        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();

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
}
