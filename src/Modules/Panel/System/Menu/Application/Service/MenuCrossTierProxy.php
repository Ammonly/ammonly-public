<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Proxies Panel Control Plane menu management operations to paired remote workload nodes
 * (`helpdesk`, `crm`, `shop`) over signed S2S HTTP REST when no local workload menu table exists.
 */
final readonly class MenuCrossTierProxy
{
    private ?PDO $pdo;
    private AppTier $localTier;
    private RemoteInstanceApiClientInterface $remoteClient;
    private ?Closure $instanceResolver;
    private ?Closure $sessionLevelProvider;

    /**
     * @param (Closure(string): ?UserInstance)|null $instanceResolver
     * @param (Closure(): ?string)|null             $sessionLevelProvider
     */
    public function __construct(
        ?object $pdo = null,
        ?RemoteInstanceApiClientInterface $remoteClient = null,
        ?Closure $instanceResolver = null,
        ?AppTier $localTier = null,
        ?Closure $sessionLevelProvider = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->localTier = $localTier ?? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
        $this->remoteClient = $remoteClient ?? new RemoteInstanceApiClient();
        $this->instanceResolver = $instanceResolver;
        $this->sessionLevelProvider = $sessionLevelProvider;
    }

    /**
     * Resolves target tier ID from explicit payload, query parameters, or active Panel session level.
     *
     * @param array<string, mixed> $payload
     */
    public function resolveTargetTierId(
        ?ServerRequestInterface $request = null,
        array $payload = [],
        int $fallbackTierId = 1,
    ): int {
        $query = $request?->getQueryParams() ?? [];
        $explicit = $this->extractExplicitTierId($query, $payload) ?? $this->resolvePanelSessionTierId();
        if ($explicit !== null) {
            return $explicit;
        }

        return AppTier::tryFromTierId($fallbackTierId) !== null ? $fallbackTierId : 1;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $payload
     */
    private function extractExplicitTierId(array $query, array $payload): ?int
    {
        foreach ([$payload['target_tier_id'] ?? null, $payload['tier_id'] ?? null, $query['tier_id'] ?? null] as $raw) {
            if (is_numeric($raw) && AppTier::tryFromTierId((int) $raw) !== null) {
                return (int) $raw;
            }
        }
        foreach ([$payload['tier'] ?? null, $payload['level'] ?? null, $query['tier'] ?? null,
            $query['level'] ?? null] as $slug) {
            $tier = is_string($slug) && trim($slug) !== '' ? AppTier::tryFromProfile(trim($slug)) : null;
            if ($tier !== null) {
                return $tier->tierId();
            }
        }

        return null;
    }

    private function resolvePanelSessionTierId(): ?int
    {
        if (!$this->localTier->supportsMultiTierManagement()) {
            return null;
        }
        $sessionSlug = $this->sessionLevelProvider !== null
            ? ($this->sessionLevelProvider)()
            : SystemLevelResolver::resolveSessionLevel();
        $sessionTier = is_string($sessionSlug) && $sessionSlug !== ''
            ? AppTier::tryFromProfile($sessionSlug)
            : null;

        return ($sessionTier !== null && !$sessionTier->isControlPlane()) ? $sessionTier->tierId() : null;
    }

    /**
     * Resolves the paired remote `UserInstance` when Control Plane manages a workload tier without a local table.
     */
    public function resolveRemoteForTier(int $targetTierId): ?UserInstance
    {
        $targetTier = AppTier::tryFromTierId($targetTierId);
        if (!$this->localTier->supportsMultiTierManagement() || $targetTier === null || $targetTier->isControlPlane()) {
            return null;
        }
        if ($this->pdo !== null && SqlTableSchemaHelper::tableExists($this->pdo, $targetTier->menuTable())) {
            return null;
        }

        return $this->instanceResolver !== null
            ? ($this->instanceResolver)($targetTier->value)
            : SystemLevelResolver::resolveCrossTierInstance($targetTier->value);
    }

    /** @return array<string, mixed>|null */
    public function manageTree(int $tierId, PermissionContext $ctx): ?array
    {
        $remote = $this->resolveRemoteForTier($tierId);
        if ($remote === null) {
            return null;
        }
        $res = $this->clientFor($ctx)->get($remote, '/menu/manage-tree', ['tier_id' => $tierId]);

        return $this->unwrapData($res);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function createItem(int $tierId, array $payload, PermissionContext $ctx): ?array
    {
        $remote = $this->resolveRemoteForTier($tierId);
        if ($remote === null) {
            return null;
        }
        $payload['target_tier_id'] = $tierId;
        $res = $this->clientFor($ctx)->post($remote, '/menu/items', $payload);

        return $this->unwrapData($res);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function updateItem(int $id, int $tierId, array $payload, PermissionContext $ctx): ?array
    {
        $remote = $this->resolveRemoteForTier($tierId);
        if ($remote === null) {
            return null;
        }
        $res = $this->clientFor($ctx)->put($remote, "/menu/items/{$id}", $payload);

        return $this->unwrapData($res);
    }

    public function deleteItem(int $id, int $tierId, PermissionContext $ctx): ?bool
    {
        $remote = $this->resolveRemoteForTier($tierId);
        if ($remote === null) {
            return null;
        }
        try {
            $res = $this->clientFor($ctx)->delete($remote, "/menu/items/{$id}?tier_id={$tierId}");
            $data = $this->unwrapData($res);

            return (bool) ($data['deleted'] ?? $res['success'] ?? true);
        } catch (RemoteInstanceApiException $e) {
            if ($e->getCode() === 404 || str_contains($e->getMessage(), 'HTTP 404')) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>|null
     */
    public function reorder(int $tierId, array $items, PermissionContext $ctx): ?array
    {
        $remote = $this->resolveRemoteForTier($tierId);
        if ($remote === null) {
            return null;
        }
        $res = $this->clientFor($ctx)->post($remote, '/menu/reorder', ['items' => $items]);

        return $this->unwrapData($res);
    }

    /** @return array<string, mixed>|null */
    public function moveItem(int $id, int $tierId, string $direction, PermissionContext $ctx): ?array
    {
        $remote = $this->resolveRemoteForTier($tierId);
        if ($remote === null) {
            return null;
        }
        $res = $this->clientFor($ctx)->post($remote, "/menu/items/{$id}/move", [
            'direction'      => $direction,
            'target_tier_id' => $tierId,
        ]);

        return $this->unwrapData($res);
    }

    private function clientFor(PermissionContext $ctx): RemoteInstanceApiClientInterface
    {
        return $this->remoteClient instanceof RemoteInstanceApiClient
            ? $this->remoteClient->withActorContext($ctx)
            : $this->remoteClient;
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function unwrapData(array $response): array
    {
        return isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
    }
}
