<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterTierClientRuntimeRegistry;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Unified Engine API client routing inter-tier (`Panel -> Tier 1..N`) operations through
 * `ClusterAwareTierApiClient` (`InternalSubRequestApiClient` in-process locally, `HttpTierApiClient`
 * over Ed25519 + SPKI remotely), while delegating external third-party SaaS instances to `RemoteInstanceApiClient`.
 *
 * @package App\Core\Engine\Infrastructure\Client
 */
final readonly class ClusterTierEngineApiClientAdapter implements RemoteInstanceApiClientInterface
{
    private RemoteInstanceApiClientInterface $externalFallbackClient;

    public function __construct(
        private ?TierApiClientInterface $tierApiClient = null,
        ?RemoteInstanceApiClientInterface $externalFallbackClient = null,
        ?PermissionContext $actorContext = null,
    ) {
        $this->externalFallbackClient = $externalFallbackClient
            ?? new RemoteInstanceApiClient(actorContext: $actorContext);
    }

    public function withActorContext(?PermissionContext $actorContext): self
    {
        $nextExternal = $this->externalFallbackClient instanceof RemoteInstanceApiClient
            ? $this->externalFallbackClient->withActorContext($actorContext)
            : $this->externalFallbackClient;

        return new self($this->tierApiClient, $nextExternal, $actorContext);
    }

    public function get(UserInstance $instance, string $endpoint, array $queryParams = []): array
    {
        [$client, $targetTier] = $this->resolveClusterClientAndTier($instance);
        if ($client !== null && $targetTier !== null) {
            return $this->unwrapResponse(
                $endpoint,
                $client->get($targetTier, $endpoint, $queryParams, ApiPlane::System)
            );
        }

        return $this->externalFallbackClient->get($instance, $endpoint, $queryParams);
    }

    public function post(UserInstance $instance, string $endpoint, array $payload = []): array
    {
        [$client, $targetTier] = $this->resolveClusterClientAndTier($instance);
        if ($client !== null && $targetTier !== null) {
            return $this->unwrapResponse(
                $endpoint,
                $client->post($targetTier, $endpoint, $payload, ApiPlane::System)
            );
        }

        return $this->externalFallbackClient->post($instance, $endpoint, $payload);
    }

    public function put(UserInstance $instance, string $endpoint, array $payload = []): array
    {
        [$client, $targetTier] = $this->resolveClusterClientAndTier($instance);
        if ($client !== null && $targetTier !== null) {
            return $this->unwrapResponse(
                $endpoint,
                $client->put($targetTier, $endpoint, $payload, ApiPlane::System)
            );
        }

        return $this->externalFallbackClient->put($instance, $endpoint, $payload);
    }

    public function delete(UserInstance $instance, string $endpoint): array
    {
        [$client, $targetTier] = $this->resolveClusterClientAndTier($instance);
        if ($client !== null && $targetTier !== null) {
            return $this->unwrapResponse(
                $endpoint,
                $client->delete($targetTier, $endpoint, ApiPlane::System)
            );
        }

        return $this->externalFallbackClient->delete($instance, $endpoint);
    }

    /**
     * @return array{0: ?TierApiClientInterface, 1: ?AppTier}
     */
    private function resolveClusterClientAndTier(UserInstance $instance): array
    {
        if (!$instance->useInterTierSignatureAuth) {
            return [null, null];
        }
        $client = $this->tierApiClient ?? ClusterTierClientRuntimeRegistry::get();
        if ($client === null) {
            return [null, null];
        }
        $targetTier = AppTier::tryFromTierId($instance->id) ?? AppTier::tryFromProfile($instance->name);

        return [$client, $targetTier];
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrapResponse(string $endpoint, TierApiResponse $response): array
    {
        if ($response->statusCode >= 400) {
            throw RemoteInstanceApiException::forHttpError(
                $endpoint,
                $response->statusCode,
                $response->rawBody !== '' ? $response->rawBody : ($response->error ?? ('HTTP ' . $response->statusCode))
            );
        }

        if ($response->rawBody !== '' && json_validate($response->rawBody)) {
            $decoded = json_decode($response->rawBody, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return ['success' => true, 'data' => $response->data, 'meta' => $response->meta];
    }
}
