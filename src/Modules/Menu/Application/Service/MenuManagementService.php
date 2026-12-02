<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Model\MenuPresentationParamsDto;
use App\Core\Engine\Application\Service\ContextualOrderingService;
use App\Core\Engine\Application\Service\NestedSetTreeService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Menu\Domain\Repository\MenuManagementRepositoryInterface;
use App\Modules\Menu\Infrastructure\Repository\SqlMenuManagementRepository;
use App\Modules\Menu\Infrastructure\Repository\SqlMenuRepository;
use InvalidArgumentException;
use PDO;

/**
 * Menu Management Application Service across all 4 tiers.
 */
final readonly class MenuManagementService implements MenuManagementServiceInterface
{
    private MenuManagementRepositoryInterface $repository;

    public function __construct(
        PDO|MenuManagementRepositoryInterface $repository,
        private ?NestedSetTreeService $treeService = null,
        private ?ContextualOrderingService $orderingService = null
    ) {
        $this->repository = $repository instanceof MenuManagementRepositoryInterface
            ? $repository : new SqlMenuManagementRepository($repository);
    }

    public function getManageTree(int $targetTierId): array
    {
        return $this->assembleManagementStructure($this->repository->findItemsByTier($targetTierId), $targetTierId);
    }

    public function createItem(array $data, ?PermissionContext $context = null): array
    {
        $label = trim((string) ($data['label'] ?? ''));
        if ($label === '') {
            throw new InvalidArgumentException('Label cannot be empty.');
        }

        $tierId = (int) ($data['target_tier_id'] ?? 1);
        $this->assertTierMutationAllowed($tierId, $context);
        $parentId = isset($data['parent_id']) && (int) $data['parent_id'] > 0 ? (int) $data['parent_id'] : null;
        $this->assertParentMatchesTier($parentId, $tierId);
        $type = (string) ($data['type'] ?? 'view');
        $defaultTarget = in_array($type, ['header', 'group', 'divider'], true) ? $type : 'module_view';
        $sortOrder = isset($data['sort_order'])
            ? (int) $data['sort_order'] : $this->repository->nextSortOrder($tierId, $parentId);

        $fields = $this->resolvePersistenceFields([
            'parent_id' => $parentId, 'target_tier_id' => $tierId, 'type' => $type,
            'target_type' => $defaultTarget, 'template_id' => $type === 'view' ? 1 : null,
            'label' => $label, 'name' => $label, 'sort_order' => $sortOrder, 'special_access' => 1,
        ], $data);
        $actorId = ($context !== null && $context->actorUserId > 0) ? $context->actorUserId : null;
        $fields[':created_by'] = $actorId ?? $this->resolvePositiveIntOrOne($data['created_by'] ?? null);
        $fields[':owner'] = $actorId ?? $this->resolvePositiveIntOrOne($data['owner'] ?? null);

        $newId = $this->repository->insertItem($fields);
        $this->rebuildAndSyncTier($tierId);

        return $this->repository->findItemById($newId) ?? ['id' => $newId, 'label' => $label];
    }

    public function updateItem(int $id, array $data, ?PermissionContext $context = null): array
    {
        $existing = $this->repository->findItemById($id);
        if ($existing === null) {
            throw new InvalidArgumentException("Menu item with ID {$id} not found.");
        }

        $oldTierId = (int) ($existing['target_tier_id'] ?? 1);
        $this->assertTierMutationAllowed($oldTierId, $context);
        $fields = $this->resolvePersistenceFields($existing, $data);
        $newTierId = (int) $fields[':target_tier_id'];
        $this->assertTierMutationAllowed($newTierId, $context);
        $newParentId = isset($fields[':parent_id']) ? (int) $fields[':parent_id'] : null;
        $this->assertParentMatchesTier($newParentId, $newTierId, $id);

        $this->repository->updateItem($id, $fields);
        if ($oldTierId !== $newTierId) {
            $this->rebuildAndSyncTier($oldTierId, $id);
        }
        $this->rebuildAndSyncTier($newTierId);

        return $this->repository->findItemById($id) ?? $existing;
    }

    public function deleteItem(int $id, ?PermissionContext $context = null): bool
    {
        $existing = $this->repository->findItemById($id);
        if ($existing === null) {
            return false;
        }

        $parentId = isset($existing['parent_id']) && (int) $existing['parent_id'] > 0
            ? (int) $existing['parent_id'] : null;
        $tierId = (int) ($existing['target_tier_id'] ?? 1);
        $this->assertTierMutationAllowed($tierId, $context);
        $deleted = $this->repository->deleteItemAndReassignChildren($id, $parentId);
        $this->rebuildAndSyncTier($tierId, $id);

        return $deleted;
    }

    public function reorder(array $items, ?PermissionContext $context = null): bool
    {
        if ($items === []) {
            return true;
        }

        [$itemIds, $explicitTiers] = $this->collectReorderItemIdsAndTiers($items);
        $affectedTiers = array_values(array_unique(array_merge(
            $explicitTiers,
            $this->repository->findTierIdsByItemIds($itemIds)
        )));
        foreach ($affectedTiers as $tierId) {
            $this->assertTierMutationAllowed($tierId, $context);
        }
        $this->validateReorderParentTiers($items, $affectedTiers);

        $this->repository->reorderItems($items);
        foreach ($affectedTiers as $tierId) {
            $this->rebuildAndSyncTier($tierId);
        }
        SqlMenuRepository::resetCache();

        return true;
    }

    public function move(int $id, string $direction, ?PermissionContext $context = null): array
    {
        $curr = $this->repository->findItemById($id);
        if ($curr === null) {
            throw new InvalidArgumentException("Item {$id} not found.");
        }

        $tierId = (int) ($curr['target_tier_id'] ?? 1);
        $this->assertTierMutationAllowed($tierId, $context);
        $currSort = (int) ($curr['sort_order'] ?? 0);
        $parentId = isset($curr['parent_id']) && (int) $curr['parent_id'] > 0 ? (int) $curr['parent_id'] : null;
        $other = $this->repository->findNeighbor($tierId, $parentId, $currSort, $direction);
        if ($other !== null) {
            $sortB = (int) $other['sort_order'];
            $newFirstSort = ($currSort === $sortB) ? ($currSort - 1) : $sortB;
            $newSecondSort = ($currSort === $sortB) ? ($sortB + 1) : $currSort;
            $this->repository->swapSortOrders($id, $newFirstSort, (int) $other['id'], $newSecondSort);
            $this->rebuildAndSyncTier($tierId);
        }

        return $this->repository->findItemById($id) ?? $curr;
    }

    public function rebuildMenuTree(int $targetTierId): int
    {
        $count = $this->treeService !== null
            ? $this->treeService->rebuildTree(
                SqlMenuManagementRepository::TABLE_NAME, ['target_tier_id' => $targetTierId], 'route_url'
            )
            : $this->repository->rebuildTierTree($targetTierId);
        $this->repository->syncTierPhysicalTable($targetTierId);

        return $count;
    }

    /** @return list<int> */
    public function compactMenuOrdering(int $targetTierId, ?int $parentId = null): array
    {
        $ids = $this->orderingService !== null
            ? $this->orderingService->compactGroupOrder(
                SqlMenuManagementRepository::TABLE_NAME,
                ['target_tier_id' => $targetTierId, 'parent_id' => $parentId]
            )
            : $this->repository->compactTierOrdering($targetTierId, $parentId);
        $this->rebuildAndSyncTier($targetTierId);

        return $ids;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array{0: list<int>, 1: list<int>}
     */
    private function collectReorderItemIdsAndTiers(array $items): array
    {
        $itemIds = [];
        $explicitTiers = [];
        foreach ($items as $item) {
            if (isset($item['id'])) {
                $itemIds[] = (int) $item['id'];
            }
            if (isset($item['target_tier_id']) && (int) $item['target_tier_id'] > 0) {
                $explicitTiers[] = (int) $item['target_tier_id'];
            }
        }

        return [$itemIds, $explicitTiers];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param list<int>                        $affectedTiers
     */
    private function validateReorderParentTiers(array $items, array $affectedTiers): void
    {
        (new MenuHierarchyPolicy($this->repository))->validateReorderParentTiers($items, $affectedTiers);
    }

    private function assertParentMatchesTier(?int $parentId, int $targetTierId, ?int $selfId = null): void
    {
        (new MenuHierarchyPolicy($this->repository))->assertParentMatchesTier($parentId, $targetTierId, $selfId);
    }

    private function assertTierMutationAllowed(int $targetTierId, ?PermissionContext $context): void
    {
        (new MenuHierarchyPolicy($this->repository))->assertTierMutationAllowed($targetTierId, $context);
    }

    private function assertSafeRouteUrl(?string $routeUrl): void
    {
        (new MenuHierarchyPolicy($this->repository))->assertSafeRouteUrl($routeUrl);
    }

    private function rebuildAndSyncTier(int $tierId, ?int $deletedId = null): void
    {
        $this->treeService !== null
            ? $this->treeService->rebuildTree(
                SqlMenuManagementRepository::TABLE_NAME, ['target_tier_id' => $tierId], 'route_url'
            )
            : $this->repository->rebuildTierTree($tierId);
        $this->repository->syncTierPhysicalTable($tierId, $deletedId);
    }

    private function resolvePositiveIntOrOne(mixed $val): int
    {
        return ($val !== null && (int) $val > 0) ? (int) $val : 1;
    }

    /** @param array<string, mixed> $d */
    private function resolveInt(array $d, string $k, mixed $fb): ?int
    {
        $raw = array_key_exists($k, $d) ? $d[$k] : $fb;

        return ($raw !== null && (int) $raw > 0) ? (int) $raw : null;
    }

    /** @param array<string, mixed> $d */
    private function resolveStr(array $d, string $k, mixed $fb, ?string $def = null): ?string
    {
        $raw = array_key_exists($k, $d) ? $d[$k] : $fb;
        $trimmed = $raw !== null ? trim((string) $raw) : '';

        return $trimmed !== '' ? $trimmed : $def;
    }

    /**
     * @param array<string, mixed> $ex
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    private function resolvePersistenceFields(array $ex, array $d): array
    {
        $moduleName = $this->resolveStr($d, 'module_name', $ex['module_name'] ?? null);
        $routeUrl = $this->resolveStr($d, 'route_url', $ex['route_url'] ?? null)
            ?? ($moduleName !== null ? $this->repository->resolveModuleRouteUrl($moduleName) : null);
        $this->assertSafeRouteUrl($routeUrl);

        $label = $this->resolveStr($d, 'label', $ex['label'] ?? null, '') ?? '';
        $name = $this->resolveStr($d, 'name', $ex['name'] ?? null, $label);
        $specialAccess = array_key_exists('special_access', $d)
            ? (int) $d['special_access'] : (int) ($ex['special_access'] ?? 1);

        $strDefaults = [
            'menu_location' => 'sidebar_main', 'language_code' => '*', 'association_key' => null,
            'view_access' => 'guest', 'sort_mode' => 'use_default', 'type' => 'view',
            'target_type' => 'module_view', 'sidebar_position' => 'default', 'page_heading' => null,
            'page_heading_tag' => 'h1', 'meta_title' => null, 'meta_description' => null,
            'meta_robots' => 'index, follow', 'icon_class' => 'bi bi-app',
        ];
        $out = [
            ':parent_id' => $this->resolveInt($d, 'parent_id', $ex['parent_id'] ?? null),
            ':target_tier_id' => (int) ($d['target_tier_id'] ?? $ex['target_tier_id'] ?? 1),
            ':is_home' => (int) (bool) ($d['is_home'] ?? $ex['is_home'] ?? 0),
            ':module_name' => $moduleName, ':name' => $name, ':label' => $label,
            ':target_entity_id' => $this->resolveInt($d, 'target_entity_id', $ex['target_entity_id'] ?? null),
            ':template_id' => $this->resolveInt($d, 'template_id', $ex['template_id'] ?? null),
            ':storefront_theme_id' => $this->resolveInt($d, 'storefront_theme_id', $ex['storefront_theme_id'] ?? null),
            ':show_page_heading' => (int) (bool) ($d['show_page_heading'] ?? $ex['show_page_heading'] ?? 0),
            ':show_in_menu' => (int) (bool) ($d['show_in_menu'] ?? $ex['show_in_menu'] ?? 1),
            ':open_in_new_tab' => (int) (bool) ($d['open_in_new_tab'] ?? $ex['open_in_new_tab'] ?? 0),
            ':route_url' => $routeUrl, ':sort_order' => (int) ($d['sort_order'] ?? $ex['sort_order'] ?? 1),
            ':is_active' => (int) (bool) ($d['is_active'] ?? $ex['is_active'] ?? 1),
            ':special_access' => $specialAccess,
            ':params_json' => $this->normalizeParamsJson($d, $ex),
        ];
        foreach ($strDefaults as $col => $def) {
            $out[':' . $col] = $this->resolveStr($d, $col, $ex[$col] ?? null, $def);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, mixed> $ex
     */
    private function normalizeParamsJson(array $d, array $ex): ?string
    {
        if (!array_key_exists('params_json', $d)) {
            $existing = $ex['params_json'] ?? null;

            return is_string($existing) && trim($existing) !== '' ? $existing : null;
        }
        $raw = $d['params_json'];
        if ($raw === null || $raw === '' || $raw === [] || (!is_array($raw) && !is_string($raw))) {
            return null;
        }
        $sanitized = MenuPresentationParamsDto::fromMixed($raw)->toArray();

        return (string) json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function assembleManagementStructure(array $rows, int $tierId): array
    {
        $sections = [];
        $itemsByParent = [];
        $allSectionsList = [];
        $activeCount = 0;
        foreach ($rows as $row) {
            $pid = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
            $type = (string) $row['type'];
            $activeCount += !empty($row['is_active']) ? 1 : 0;
            if ($pid === null || in_array($type, ['header', 'group'], true)) {
                $row['items'] = [];
                $sections[(int) $row['id']] = $row;
                $allSectionsList[] = [
                    'id' => (int) $row['id'], 'label' => (string) $row['label'],
                    'icon' => (string) ($row['icon_class'] ?? 'bi bi-folder2'), 'type' => $type,
                ];
            } else {
                $itemsByParent[$pid][] = $row;
            }
        }
        $orphans = [];
        foreach ($itemsByParent as $parentId => $children) {
            if (isset($sections[$parentId])) {
                $sections[$parentId]['items'] = $children;
            } else {
                array_push($orphans, ...$children);
            }
        }

        return [
            'tier_id' => $tierId, 'sections' => array_values($sections), 'orphans' => $orphans,
            'all_sections' => $allSectionsList, 'templates' => $this->repository->fetchTemplatesCatalog($tierId),
            'modules' => $this->repository->fetchModulesCatalog(),
            'target_types' => $this->repository->fetchPicklistCatalog('menu_target_type'),
            'sort_modes' => $this->repository->fetchPicklistCatalog('menu_sort_mode'),
            'view_access_levels' => $this->repository->fetchPicklistCatalog('view_access'),
            'menu_locations' => $this->repository->fetchPicklistCatalog('menu_location'),
            'languages' => $this->repository->fetchLanguagesCatalog(),
            'stats' => [
                'total_items' => count($rows), 'active_items' => $activeCount,
                'disabled_items' => count($rows) - $activeCount, 'sections_count' => count($sections),
            ],
        ];
    }
}
