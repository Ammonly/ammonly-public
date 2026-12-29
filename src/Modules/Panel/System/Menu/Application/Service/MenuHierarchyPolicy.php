<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuManagementRepositoryInterface;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuHierarchyValidator;
use InvalidArgumentException;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuManagementRepository;

/**
 * Enforces menu tier boundaries, safe route URLs, and acyclic parent hierarchies.
 */
final readonly class MenuHierarchyPolicy
{
    public function __construct(private MenuManagementRepositoryInterface $repository)
    {
    }

    public function assertTierMutationAllowed(int $targetTierId, ?PermissionContext $context): void
    {
        if (AppTier::tryFromTierId($targetTierId) === null) {
            throw new InvalidArgumentException('Invalid target_tier_id; must reference a registered tier.');
        }
        $activeTier = $this->resolveActiveTier($context);
        if (!$activeTier->supportsMultiTierManagement() && $targetTierId !== $activeTier->tierId()) {
            throw new InvalidArgumentException('Cross-tier menu mutations are restricted to Control Plane tier.');
        }
    }

    private function resolveActiveTier(?PermissionContext $context): AppTier
    {
        if ($context !== null) {
            return AppTier::tryFromTierId($context->actorTierId) ?? (new TierPrefixResolver())->resolveTier();
        }
        if ($this->repository instanceof SqlMenuManagementRepository) {
            return $this->repository->getActiveTier();
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    public function assertSafeRouteUrl(?string $routeUrl): void
    {
        $unsafe = $routeUrl !== null && $routeUrl !== '' && (
            preg_match('/[\x00-\x1F\x7F]/', $routeUrl) === 1
            || str_starts_with($routeUrl, '//')
            || str_starts_with($routeUrl, '\\\\')
            || preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $routeUrl) === 1
        );
        if ($unsafe) {
            throw new InvalidArgumentException('Unsafe route_url value.');
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param list<int>                        $affectedTiers
     */
    public function validateReorderParentTiers(array $items, array $affectedTiers): void
    {
        $byId = [];
        foreach ($affectedTiers as $tierId) {
            foreach ($this->repository->findItemsByTier($tierId) as $row) {
                $byId[(int) ($row['id'] ?? 0)] = $row;
            }
        }
        $proposedParents = [];
        foreach ($byId as $nid => $row) {
            $proposedParents[$nid] = $this->resolvePositiveInt($row['parent_id'] ?? null);
        }
        foreach ($items as $item) {
            $parentId = $this->resolvePositiveInt($item['parent_id'] ?? null);
            $itemId = $this->resolvePositiveInt($item['id'] ?? null);
            $storedRow = ($itemId !== null && isset($byId[$itemId])) ? $byId[$itemId] : [];
            $childTier = $this->resolvePositiveInt($item['target_tier_id'] ?? ($storedRow['target_tier_id'] ?? null));
            if ($parentId !== null && $childTier !== null) {
                $this->assertParentMatchesTier($parentId, $childTier, $itemId, $byId);
            }
            if ($itemId !== null) {
                $proposedParents[$itemId] = $parentId;
            }
        }
        SqlMenuHierarchyValidator::assertNoCycleInParentMap($proposedParents);
    }

    /** @param array<int, array<string, mixed>> $cachedById */
    public function assertParentMatchesTier(
        ?int $parentId,
        int $targetTierId,
        ?int $selfId = null,
        array $cachedById = []
    ): void {
        if ($parentId === null || $parentId <= 0) {
            return;
        }
        if ($selfId !== null && $parentId === $selfId) {
            throw new InvalidArgumentException('Menu item cannot be its own parent.');
        }
        $parent = $cachedById[$parentId] ?? $this->repository->findItemById($parentId);
        if ($parent === null || (int) ($parent['special_access'] ?? 1) === 3) {
            throw new InvalidArgumentException("Parent menu item #{$parentId} not found.");
        }
        if ((int) ($parent['target_tier_id'] ?? $targetTierId) !== $targetTierId) {
            throw new InvalidArgumentException("Parent menu item #{$parentId} belongs to a different target_tier_id.");
        }
        if ($selfId !== null) {
            $this->assertNoAncestorCycle($parent, $selfId, $cachedById);
        }
    }

    /**
     * @param array<string, mixed>             $parent
     * @param array<int, array<string, mixed>> $cachedById
     */
    private function assertNoAncestorCycle(array $parent, int $selfId, array $cachedById): void
    {
        $visited = [$selfId => true];
        $cursor = $parent;
        while ($cursor !== null) {
            $cid = (int) ($cursor['id'] ?? 0);
            if ($cid <= 0 || isset($visited[$cid])) {
                throw new InvalidArgumentException('Menu hierarchy cycle detected.');
            }
            $visited[$cid] = true;
            $nextPid = $this->resolvePositiveInt($cursor['parent_id'] ?? null);
            $cursor = $nextPid !== null ? ($cachedById[$nextPid] ?? $this->repository->findItemById($nextPid)) : null;
        }
    }

    private function resolvePositiveInt(mixed $raw): ?int
    {
        return ($raw !== null && (int) $raw > 0) ? (int) $raw : null;
    }
}
