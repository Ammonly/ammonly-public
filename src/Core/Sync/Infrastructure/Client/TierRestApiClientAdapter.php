<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse as CoreTierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Infrastructure\Client\Dto\TierApiResponse;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Adapter bridging `TierRestApiClientInterface` onto the canonical `TierApiClientInterface`
 * (`InternalSubRequestApiClient` locally `< 0.5 ms` or `HttpTierApiClient` remotely via `Ed25519` + `mTLS`)
 * strictly over the privileged `System` API plane (`Always Panel -> Tier System API`).
 *
 * @package App\Core\Sync\Infrastructure\Client
 */
final readonly class TierRestApiClientAdapter implements TierRestApiClientInterface
{
    public function __construct(
        private TierApiClientInterface $tierApiClient,
        private AppTier $targetTier,
        private ApiPlane $plane = ApiPlane::System,
    ) {
    }

    public function get(string $endpoint, array $queryParams = [], ?string $traceId = null): TierApiResponse
    {
        $started = microtime(true);
        $res = $this->tierApiClient->get($this->targetTier, $endpoint, $queryParams, $this->plane);

        return $this->mapResponse($res, $started);
    }

    public function post(string $endpoint, array $payload = [], ?string $traceId = null): TierApiResponse
    {
        $started = microtime(true);
        $idempKey = $traceId !== null && $traceId !== '' ? 'sync-' . $traceId : null;
        $res = $this->tierApiClient->post($this->targetTier, $endpoint, $payload, $this->plane, $idempKey);

        return $this->mapResponse($res, $started);
    }

    public function put(string $endpoint, array $payload = [], ?string $traceId = null): TierApiResponse
    {
        $started = microtime(true);
        $idempKey = $traceId !== null && $traceId !== '' ? 'sync-' . $traceId : null;
        $res = $this->tierApiClient->put($this->targetTier, $endpoint, $payload, $this->plane, $idempKey);

        return $this->mapResponse($res, $started);
    }

    public function delete(string $endpoint, ?string $traceId = null): TierApiResponse
    {
        $started = microtime(true);
        $idempKey = $traceId !== null && $traceId !== '' ? 'sync-' . $traceId : null;
        $res = $this->tierApiClient->delete($this->targetTier, $endpoint, $this->plane, $idempKey);

        return $this->mapResponse($res, $started);
    }

    public function request(
        string $method,
        string $endpoint,
        array $queryParams = [],
        ?array $payload = null,
        ?string $traceId = null,
    ): TierApiResponse {
        return match (strtoupper($method)) {
            'GET'    => $this->get($endpoint, $queryParams, $traceId),
            'POST'   => $this->post($endpoint, $payload ?? [], $traceId),
            'PUT'    => $this->put($endpoint, $payload ?? [], $traceId),
            'DELETE' => $this->delete($endpoint, $traceId),
            default  => new TierApiResponse(405, ['error' => 'Method not allowed'], '', 0, 'Method not allowed'),
        };
    }

    private function mapResponse(CoreTierApiResponse $res, float $started): TierApiResponse
    {
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $decoded = json_decode($res->rawBody, true);
        $data = is_array($decoded) ? $decoded : $res->data;

        return new TierApiResponse(
            statusCode: $res->statusCode,
            data: $data,
            rawBody: $res->rawBody,
            durationMs: $durationMs,
            errorMessage: $res->error
        );
    }
}
