<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\MenuRouteLookupInterface;
use App\Core\Engine\Application\Service\NestedSetTreeService;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontMenuRouterRepository;
use App\Modules\Shop\Presentation\DTO\ResolvedMenuRouteDto;
use App\Modules\Shop\Shared\Domain\Security\SafeStorefrontUrlSanitizer;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Menu-Driven Router & Navigation Tree Service for the Shop / CMS Storefront.
 *
 * @package App\Modules\Shop\Presentation\Service
 */
final readonly class StorefrontMenuRouterService implements MenuRouteLookupInterface
{
    private StorefrontViewAccessPolicy $accessPolicy;
    private NestedSetTreeService $treeService;
    private SqlStorefrontMenuRouterRepository $repository;

    public function __construct(
        PDO|SqlStorefrontMenuRouterRepository $pdoOrRepository,
        ?StorefrontViewAccessPolicy $accessPolicy = null,
        ?NestedSetTreeService $treeService = null,
        private string $menuTable = 's_core_menu_records',
        ?SqlStorefrontMenuRouterRepository $repository = null
    ) {
        $this->repository = $repository ?? (
            $pdoOrRepository instanceof SqlStorefrontMenuRouterRepository
                ? $pdoOrRepository
                : new SqlStorefrontMenuRouterRepository($pdoOrRepository, $menuTable)
        );
        $pdo = $pdoOrRepository instanceof PDO ? $pdoOrRepository : $this->repository->getPdo();
        $this->accessPolicy = $accessPolicy ?? new StorefrontViewAccessPolicy();
        $this->treeService = $treeService ?? new NestedSetTreeService($pdo);
    }

    /**
     * Resolves the designated default home page (`is_home = 1`) for `$languageCode` (or fallback `*`).
     *
     * @param array<string, mixed> $visitorContext
     */
    public function resolveHomeMenuItem(string $languageCode, array $visitorContext = []): ?ResolvedMenuRouteDto
    {
        $row = $this->repository->findHomeMenuRow($languageCode, $this->menuTable);
        return $row !== null ? $this->hydrateAndVerifyAccess($row, $visitorContext, $languageCode) : null;
    }

    /**
     * Resolves a menu item matching `$pathOrUrl` (`route_url` or `path`) for `$languageCode`.
     * Automatically dereferences `menu_alias` target types to their pointed menu item.
     *
     * @param array<string, mixed> $visitorContext
     */
    public function resolveByPathOrUrl(
        string $pathOrUrl,
        string $languageCode,
        array $visitorContext = []
    ): ?ResolvedMenuRouteDto {
        $cleanUrl = '/' . ltrim(trim($pathOrUrl), '/');
        $cleanPath = trim($cleanUrl, '/');
        if (str_starts_with($cleanPath, 'shop/')) {
            $cleanPath = substr($cleanPath, 5);
        } elseif ($cleanPath === 'shop') {
            $cleanPath = '';
        }
        $shopUrl = $cleanPath !== '' ? '/shop/' . $cleanPath : '/shop';

        $row = $this->repository->findByPathOrUrl($cleanUrl, $shopUrl, $cleanPath, $languageCode, $this->menuTable);
        if ($row === null && strtolower(trim($languageCode)) !== '*') {
            $row = $this->repository->findByPathOrUrl($cleanUrl, $shopUrl, $cleanPath, '*', $this->menuTable);
        }

        return $row !== null ? $this->hydrateAndVerifyAccess($row, $visitorContext, $languageCode) : null;
    }

    /**
     * Lists accessible localized menu routes sharing `$associationKey`, keyed by normalized `language_code`.
     *
     * @param array<string, mixed> $visitorContext
     * @return array<string, ResolvedMenuRouteDto>
     */
    public function findAssociatedMenuRoutes(string $associationKey, array $visitorContext = []): array
    {
        $rows = $this->repository->findActiveRowsByAssociationKey($associationKey, $this->menuTable);
        $byLang = [];
        foreach ($rows as $row) {
            $lang = strtolower(trim((string) ($row['language_code'] ?? '*')));
            if ($lang === '' || $lang === '*' || isset($byLang[$lang])) {
                continue;
            }
            $dto = $this->hydrateAndVerifyAccess($row, $visitorContext, $lang);
            if ($dto !== null) {
                $byLang[$lang] = $dto;
            }
        }

        return $byLang;
    }

    /**
     * Builds a nested navigation tree for a given location (`storefront_header`, `storefront_footer`,
     * `storefront_user`) filtered by `$languageCode` (`*` or exact language) and `$visitorContext`.
     *
     * @param array<string, mixed> $visitorContext
     * @return list<array<string, mixed>>
     */
    public function getNavigationTree(
        string $menuLocation,
        string $languageCode = 'pl',
        array $visitorContext = []
    ): array {
        $rows = $this->repository->findActiveRowsByLocation($menuLocation, $languageCode, $this->menuTable);
        $deduped = $this->deduplicateByAssociationKey($rows, $languageCode);
        $visibleRows = $this->accessPolicy->filterAccessibleEntities($deduped, $visitorContext);

        return $this->buildNestedNavigationArray($visibleRows);
    }

    /**
     * Prefers language-specific rows (`language_code = $languageCode`) over wildcard (`*`) rows
     * when both share a non-empty `association_key`, inheriting parent_id when omitted.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function deduplicateByAssociationKey(array $rows, string $languageCode): array
    {
        $normLang = strtolower(trim($languageCode));
        $wildcardByAssoc = [];
        $localizedAssoc = [];
        foreach ($rows as $row) {
            $assoc = trim((string) ($row['association_key'] ?? ''));
            if ($assoc === '') {
                continue;
            }
            $rowLang = strtolower(trim((string) ($row['language_code'] ?? '*')));
            if ($rowLang === '*') {
                $wildcardByAssoc[$assoc] = $row;
            } elseif ($rowLang === $normLang) {
                $localizedAssoc[$assoc] = true;
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $assoc = trim((string) ($row['association_key'] ?? ''));
            $rowLang = strtolower(trim((string) ($row['language_code'] ?? '*')));
            if ($assoc !== '' && $rowLang === '*' && isset($localizedAssoc[$assoc])) {
                continue;
            }
            if (
                $assoc !== ''
                && $rowLang === $normLang
                && empty($row['parent_id'])
                && isset($wildcardByAssoc[$assoc])
            ) {
                $row['parent_id'] = $wildcardByAssoc[$assoc]['parent_id'] ?? null;
            }
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Returns the ordered breadcrumb trail for a menu item ID using Nested Set boundaries.
     *
     * @return list<array<string, mixed>>
     */
    public function getBreadcrumbsForMenuItem(int $menuItemId): array
    {
        $rows = $this->treeService->getBreadcrumbs(
            $this->menuTable,
            $menuItemId,
            [],
            ['id', 'parent_id', 'level', 'lft', 'rgt', 'sort_order', 'path', 'label', 'route_url']
        );

        return array_map(static function (array $crumb): array {
            if (isset($crumb['route_url']) && is_string($crumb['route_url']) && trim($crumb['route_url']) !== '') {
                $crumb['route_url'] = SafeStorefrontUrlSanitizer::sanitize($crumb['route_url'], '#');
            }
            return $crumb;
        }, $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $visitorContext
     */
    private function hydrateAndVerifyAccess(
        array $row,
        array $visitorContext,
        string $languageCode = 'pl'
    ): ?ResolvedMenuRouteDto {
        $access = (string) ($row['view_access'] ?? 'guest');
        if (!$this->accessPolicy->canAccess($access, $visitorContext, $row)) {
            return null;
        }

        $targetRow = $row;
        $targetType = (string) ($row['target_type'] ?? 'module_view');
        $targetEntityId = isset($row['target_entity_id']) ? (int) $row['target_entity_id'] : 0;
        if ($targetType === 'menu_alias' && $targetEntityId > 0 && $targetEntityId !== (int) $row['id']) {
            $aliasedRow = $this->repository->findRowById($targetEntityId, $this->menuTable);
            if ($aliasedRow !== null && $this->accessPolicy->canAccess(
                (string) ($aliasedRow['view_access'] ?? 'guest'),
                $visitorContext,
                $aliasedRow
            )) {
                $targetRow = $aliasedRow;
            }
        }
        $targetRow['storefront_theme_id'] = $this->resolveEffectiveStorefrontThemeId($targetRow, $languageCode);
        $lineageIds = $this->resolveMenuLineageIds($targetRow, $languageCode);

        return ResolvedMenuRouteDto::fromRow($this->sanitizeMenuRowUrl($targetRow))->withLineageIds($lineageIds);
    }

    /**
     * Lists accessible active menu routes whose `target_type` matches any of `$targetTypes`.
     *
     * @param list<string>         $targetTypes
     * @param array<string, mixed> $visitorContext
     * @return list<ResolvedMenuRouteDto>
     */
    public function listRoutesByTargetTypes(
        array $targetTypes,
        string $languageCode = '*',
        array $visitorContext = []
    ): array {
        $allowed = array_map(static fn(string $t): string => strtolower(trim($t)), $targetTypes);
        $rows = $this->repository->findActiveRowsByTargetTypes($allowed, $languageCode, $this->menuTable);
        $deduped = $this->deduplicateByAssociationKey($rows, $languageCode);
        $out = [];
        foreach ($deduped as $row) {
            $dto = $this->hydrateAndVerifyAccess($row, $visitorContext, $languageCode);
            if ($dto !== null) {
                $out[] = $dto;
            }
        }

        return $out;
    }

    /**
     * Walks `parent_id` chain to collect `[menuItemId, parentId, ...]` for hierarchical Menu Assignment.
     *
     * @param array<string, mixed> $row
     * @return list<int>
     */
    private function resolveMenuLineageIds(array $row, string $languageCode): array
    {
        $selfId = (int) ($row['id'] ?? 0);
        if ($selfId <= 0) {
            return [];
        }
        $lineage = [];
        $this->appendRowAndAssociatedIds($row, $lineage);
        $visited = [$selfId => true];
        $parentId = (int) ($row['parent_id'] ?? 0);
        while ($parentId > 0 && !isset($visited[$parentId]) && count($visited) < 12) {
            $visited[$parentId] = true;
            $parent = $this->repository->findCachedActiveRowById($parentId, $languageCode, $this->menuTable);
            if ($parent === null) {
                break;
            }
            $this->appendRowAndAssociatedIds($parent, $lineage);
            $parentId = (int) ($parent['parent_id'] ?? 0);
        }

        return array_values(array_unique($lineage));
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int>            $lineage
     */
    private function appendRowAndAssociatedIds(array $row, array &$lineage): void
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            $lineage[] = $id;
        }
        $assoc = trim((string) ($row['association_key'] ?? ''));
        if ($assoc === '') {
            return;
        }
        foreach ($this->repository->findActiveRowsByAssociationKey($assoc, $this->menuTable) as $sibling) {
            $sibId = (int) ($sibling['id'] ?? 0);
            if ($sibId > 0) {
                $lineage[] = $sibId;
            }
        }
    }

    /**
     * Resolves explicit `storefront_theme_id` or walks parent menu hierarchy (hierarchical section style inheritance).
     *
     * @param array<string, mixed> $row
     */
    private function resolveEffectiveStorefrontThemeId(array $row, string $languageCode): ?int
    {
        $direct = (int) ($row['storefront_theme_id'] ?? 0);
        if ($direct > 0) {
            return $direct;
        }
        $visited = [(int) ($row['id'] ?? 0) => true];
        $parentId = (int) ($row['parent_id'] ?? 0);
        $resolved = null;
        while ($parentId > 0 && !isset($visited[$parentId]) && count($visited) < 12) {
            $visited[$parentId] = true;
            $parent = $this->repository->findCachedActiveRowById($parentId, $languageCode, $this->menuTable);
            if ($parent === null) {
                break;
            }
            $candidate = (int) ($parent['storefront_theme_id'] ?? 0);
            if ($candidate > 0) {
                $resolved = $candidate;
                break;
            }
            $parentId = (int) ($parent['parent_id'] ?? 0);
        }

        return $resolved;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function buildNestedNavigationArray(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $row = $this->sanitizeMenuRowUrl($row);
            $id = (int) $row['id'];
            $row['children'] = [];
            $byId[$id] = $row;
        }

        $roots = [];
        foreach ($byId as $id => &$node) {
            $pid = isset($node['parent_id']) && (int) $node['parent_id'] > 0 ? (int) $node['parent_id'] : null;
            if ($pid !== null && isset($byId[$pid])) {
                $byId[$pid]['children'][] = &$node;
            } else {
                $roots[] = &$node;
            }
        }
        unset($node);

        return $roots;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function sanitizeMenuRowUrl(array $row): array
    {
        if (isset($row['route_url']) && is_string($row['route_url']) && trim($row['route_url']) !== '') {
            $row['route_url'] = SafeStorefrontUrlSanitizer::sanitize($row['route_url'], '#');
        }
        $params = is_array($row['params'] ?? null)
            ? $row['params']
            : JsonArrayHelper::decode($row['params_json'] ?? null);
        $row['params'] = $params;
        $rawVariant = strtolower(trim((string) ($row['button_variant'] ?? ($params['button_variant'] ?? ''))));
        $row['button_variant'] = in_array($rawVariant, ['primary', 'outline', 'secondary'], true) ? $rawVariant : '';

        return $row;
    }
}
