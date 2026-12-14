<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Cron\Application\Contract\CronExecutionGatewayInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Lightweight CLI sub-request `TierApiClientInterface` adapter for `bin/cron`.
 *
 * Routes `/api/v1/{plane}/cron/*` lifecycle calls in-process to `CronExecutionGatewayInterface`
 * while strictly enforcing single-tier isolation and Panel-only System-plane rules.
 *
 * @package App\Core\Cron\Infrastructure\Client
 */
final readonly class CronLocalSubRequestApiClient implements TierApiClientInterface
{
    public function __construct(
        private CronExecutionGatewayInterface $cronGateway,
        private Psr17Factory $psr17Factory,
        private AppTier $activeTier,
        private ?PermissionContext $actorContext = null,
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
        unset($idempotencyKey);

        return $this->execute('POST', $targetTier, $endpoint, $payload, [], $plane);
    }

    public function put(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        unset($idempotencyKey);

        return $this->execute('PUT', $targetTier, $endpoint, $payload, [], $plane);
    }

    public function delete(
        AppTier $targetTier,
        string $endpoint,
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        unset($idempotencyKey);

        return $this->execute('DELETE', $targetTier, $endpoint, [], [], $plane);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $queryParams
     */
    private function execute(
        string $method,
        AppTier $targetTier,
        string $endpoint,
        array $payload,
        array $queryParams,
        ?ApiPlane $plane,
    ): TierApiResponse {
        $this->assertOneWayTopology($targetTier, $plane);
        $cleanPath = $this->normalizeCronSubPath($endpoint);
        $request = $this->psr17Factory->createServerRequest($method, '/api/v1' . $cleanPath)
            ->withAttribute('internal_subrequest', true)
            ->withAttribute('cron_local_subrequest', true)
            ->withQueryParams($queryParams)
            ->withParsedBody($payload);
        if ($this->actorContext !== null) {
            $request = $request->withAttribute('permission_context', $this->actorContext);
        }

        $response = $this->dispatchCronEndpoint($method, $cleanPath, $request);

        return $this->parseResponse($response);
    }

    private function assertOneWayTopology(AppTier $targetTier, ?ApiPlane $plane): void
    {
        if ($targetTier !== $this->activeTier) {
            throw new DomainException(sprintf(
                'Forbidden cross-tier local cron call: active tier "%s" cannot target "%s" on local gateway.',
                $this->activeTier->value,
                $targetTier->value
            ));
        }
        if ($plane === ApiPlane::System && !$this->activeTier->isControlPlane()) {
            throw new DomainException('Forbidden plane access: only Panel may invoke System API plane.');
        }
    }

    private function normalizeCronSubPath(string $endpoint): string
    {
        $clean = '/' . ltrim(trim($endpoint), '/');
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        $prefixPattern = '#^/api/v1(?:/(?:' . $tierAlt . '))?(?:/(?:system|user|guest))?#';
        $clean = (string) preg_replace($prefixPattern, '', $clean);

        return '/' . ltrim($clean, '/');
    }

    private function dispatchCronEndpoint(
        string $method,
        string $cleanPath,
        ServerRequestInterface $request,
    ): ResponseInterface {
        if ($method === 'GET' && ($cleanPath === '/cron/tasks' || $cleanPath === '/cron')) {
            return $this->cronGateway->tasks($request);
        }
        if ($method === 'POST') {
            return $this->dispatchCronPost($cleanPath, $request);
        }

        return $this->psr17Factory->createResponse(404);
    }

    private function dispatchCronPost(string $cleanPath, ServerRequestInterface $request): ResponseInterface
    {
        $m = [];

        return match (true) {
            preg_match('#^/cron/lock/(\d+)$#', $cleanPath, $m) === 1 =>
                $this->cronGateway->lock((int) $m[1], $request),
            preg_match('#^/cron/unlock/(\d+)$#', $cleanPath, $m) === 1 =>
                $this->cronGateway->unlock($request, (int) $m[1]),
            preg_match('#^/cron/unlock-timeout/(\d+)$#', $cleanPath, $m) === 1 =>
                $this->cronGateway->unlockTimeout($request, (int) $m[1]),
            $cleanPath === '/cron/log' =>
                $this->cronGateway->log($request),
            $cleanPath === '/cron/cleanup-sessions' || $cleanPath === '/cron/tasks/cleanup-sessions' =>
                $this->cronGateway->cleanupSessions($request),
            $cleanPath === '/cron/cleanup-logs' || $cleanPath === '/cron/tasks/cleanup-logs' =>
                $this->cronGateway->cleanupLogs($request),
            default => $this->psr17Factory->createResponse(404),
        };
    }

    private function parseResponse(ResponseInterface $response): TierApiResponse
    {
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $decoded = json_validate($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return new TierApiResponse($status, [], [], $status >= 400 ? 'HTTP ' . $status : null, $raw);
        }
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $err = !$response->getStatusCode() || $status >= 400
            ? (string) ($decoded['message'] ?? $decoded['error'] ?? ('HTTP ' . $status))
            : null;

        return new TierApiResponse($status, $data, [], $err, $raw);
    }
}
