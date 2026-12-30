<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use PDO;
use App\Core\Content\Domain\Contract\{
    CategoryNodeInterface, MenuRouteNodeInterface, PageNodeInterface, TierCmsDataProviderInterface
};
use App\Core\Content\Domain\Model\{CmsArticleNode, CmsCategoryNode, CmsMenuRouteNode, DirectoryCardItemDto};
use App\Core\{
    Database\Security\SqlIdentifierValidator, Engine\Application\Security\PermissionGuard,
    Engine\Domain\Model\PermissionContext, Engine\Infrastructure\Schema\SqlTableSchemaHelper,
    Security\Tier\Policy\TierVisibilityAccessPolicy, Tier\Domain\Model\AppTier,
};

/**
 * Tier-isolated SQL repository (`t1_`, `t2_`, `t3_`) implementing `TierCmsDataProviderInterface`.
 */
final class SqlTierCmsDataRepository implements TierCmsDataProviderInterface
{
    private const array CMS_MENU_TARGETS = [
        'single_article', 'cms_article', 'landing_page', 'category_blog', 'category_list', 'category_tree_hub',
        'category_faq', 'featured_articles', 'tagged_items', 'archived_articles', 'contact_card', 'cms_form',
        'directory_cards', 'smart_search',
    ];
    private const array PAGE_COLS = [
        'id', 'title', 'subtitle', 'slug', 'category_id', 'tags', 'language_code', 'template_id', 'sidebar_position',
        'view_access', 'intro_display_mode', 'intro_tag', 'info_block_position', 'show_toc', 'image_url', 'image_alt',
        'icon_class', 'author_name', 'hits', 'is_featured', 'featured_order', 'featured_up', 'featured_down',
        'publish_up', 'publish_down', 'schema_type', 'meta_robots', 'canonical_url', 'layout_config_json', 'content',
        'display_options_json', 'form_schema_json', 'excerpt', 'meta_title', 'meta_description', 'is_active',
        'sort_order', 'special_access', 'created_at', 'updated_at', 'allowed_profile_ids', 'allowed_access_ids',
    ];
    private const array CAT_COLS = [
        'id', 'category_name', 'slug', 'parent_id', 'lft', 'rgt', 'category_scope', 'default_sort_mode',
        'language_code', 'template_id', 'sidebar_position', 'view_access', 'heading_tag', 'item_heading_tag',
        'description_position', 'lead_items_count', 'columns_count', 'show_subcategories', 'intro', 'description',
        'display_options_json', 'image_url', 'icon_class', 'meta_title', 'meta_description', 'meta_robots',
        'canonical_url', 'sort_order', 'special_access', 'updated_at', 'allowed_profile_ids', 'allowed_access_ids',
    ];
    private const array MENU_COLS = [
        'id', 'parent_id', 'path', 'language_code', 'is_home', 'view_access', 'sort_mode', 'module_name', 'type',
        'target_type', 'target_entity_id', 'template_id', 'sidebar_position', 'page_heading', 'show_page_heading',
        'page_heading_tag', 'meta_title', 'meta_description', 'meta_robots', 'label', 'route_url', 'params_json',
        'sort_order', 'is_active', 'special_access', 'allowed_profile_ids', 'allowed_access_ids',
    ];

    private readonly string $prefix;
    private readonly string $tierFolder;
    private readonly TierVisibilityAccessPolicy $accessPolicy;
    private readonly SqlTierDirectoryCardLoader $cardLoader;

    /** @var list<CategoryNodeInterface>|null */
    private ?array $cachedCategories = null;
    /** @var array<string, list<PageNodeInterface>> */
    private array $cachedPagesByLocale = [];
    /** @var list<array<string, mixed>>|null */
    private ?array $cachedMenuRows = null;

    public function __construct(
        private readonly PDO $pdo,
        AppTier $tier,
        ?TierVisibilityAccessPolicy $accessPolicy = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->prefix = $tier->prefix();
        $this->tierFolder = '/' . $tier->folderName();
        $this->accessPolicy = $accessPolicy ?? new TierVisibilityAccessPolicy();
        $this->cardLoader = new SqlTierDirectoryCardLoader($pdo, $tier, $permissionGuard);
    }

    /** @return list<CategoryNodeInterface> */
    public function getAllCategories(): array
    {
        if ($this->cachedCategories !== null) {
            return $this->cachedCategories;
        }
        $table = $this->prefix . 'mod_categories_records';
        $select = $this->buildSelectCols($table, self::CAT_COLS);
        if ($select === '') {
            return $this->cachedCategories = [];
        }
        $qTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->query(
            "SELECT {$select} FROM {$qTable} WHERE `special_access` = 1 ORDER BY `sort_order` ASC, `id` ASC"
        );
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return $this->cachedCategories = $this->buildCategoryTree(
            $rows, $this->cardLoader->loadCategoryArticleCounts()
        );
    }

    /** @param list<CategoryNodeInterface> $categories @return list<CategoryNodeInterface> */
    public function buildLocalizedCategoryTree(array $categories, string $locale = '*'): array { return $categories; }

    /** @param list<CategoryNodeInterface> $categories @param array<string, mixed> $visitorContext
     *  @return list<CategoryNodeInterface> */
    public function filterAccessibleCategories(array $categories, array $visitorContext = []): array
    {
        $out = [];
        foreach ($categories as $cat) {
            $row = $cat instanceof CmsCategoryNode ? $cat->toAccessRow() : [];
            if ($this->canAccessRecord($cat->categoryViewAccess(), $visitorContext, $row)) {
                $children = $this->filterAccessibleCategories($cat->childCategories(), $visitorContext);
                $out[] = $cat instanceof CmsCategoryNode
                    ? $cat->withChildren($children, $cat->totalArticlesCount()) : $cat;
            }
        }
        return $out;
    }

    /** @param list<CategoryNodeInterface> $allCategories @param array<string, mixed> $visitorContext */
    public function isCategoryIdAccessible(?int $categoryId, array $allCategories, array $visitorContext = []): bool
    {
        if ($categoryId === null || $categoryId <= 0) {
            return true;
        }
        $result = true;
        foreach ($allCategories as $node) {
            if ($node->categoryId() === $categoryId) {
                $row = $node instanceof CmsCategoryNode ? $node->toAccessRow() : [];
                $result = $this->canAccessRecord($node->categoryViewAccess(), $visitorContext, $row);
                break;
            }
            if (!$this->isCategoryIdAccessible($categoryId, $node->childCategories(), $visitorContext)) {
                $result = false;
                break;
            }
        }

        return $result;
    }

    public function findPageBySlug(string $slug, ?string $locale = null): ?PageNodeInterface
    {
        $clean = strtolower(trim($slug));

        return $clean === '' ? null : array_find(
            $this->getNavigationPages($locale ?? '*'),
            static fn(PageNodeInterface $p): bool => strtolower($p->pageSlug()) === $clean
        );
    }

    public function findPageById(int $pageId): ?PageNodeInterface
    {
        return $pageId <= 0 ? null : array_find(
            $this->getNavigationPages('*'),
            static fn(PageNodeInterface $p): bool => $p->pageId() === $pageId
        );
    }

    /** @return list<PageNodeInterface> */
    public function getNavigationPages(string $locale = '*'): array
    {
        $cacheKey = $locale !== '' ? strtolower($locale) : '*';
        if (isset($this->cachedPagesByLocale[$cacheKey])) {
            return $this->cachedPagesByLocale[$cacheKey];
        }
        $table = $this->prefix . 'mod_pages_records';
        $select = $this->buildSelectCols($table, self::PAGE_COLS);
        if ($select === '') {
            return $this->cachedPagesByLocale[$cacheKey] = [];
        }
        $qTable = SqlIdentifierValidator::quote($table);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $where = '`is_active` = 1 AND `special_access` = 1 '
            . 'AND (`publish_up` IS NULL OR `publish_up` <= :now_up) '
            . 'AND (`publish_down` IS NULL OR `publish_down` >= :now_down)';
        $params = [':now_up' => $now, ':now_down' => $now];
        if ($locale !== '' && $locale !== '*') {
            $where .= " AND (`language_code` = :lang OR `language_code` = '*' OR `language_code` IS NULL)";
            $params[':lang'] = $locale;
        }
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM {$qTable} WHERE {$where} ORDER BY `sort_order` ASC, `id` DESC"
        );
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->cachedPagesByLocale[$cacheKey] = array_map(
            static fn(array $r): PageNodeInterface => CmsArticleNode::fromRow($r), $rows
        );
    }

    /** @param list<int> $categoryIds @return list<PageNodeInterface> */
    public function getCategoryArticles(
        array $categoryIds, string $languageCode = '*', string $sortMode = 'publish_desc'
    ): array {
        $idSet = array_flip(array_filter(array_map('intval', $categoryIds), static fn(int $v): bool => $v > 0));
        if ($idSet === []) {
            return $this->getNavigationPages($languageCode);
        }
        $matched = array_values(array_filter(
            $this->getNavigationPages($languageCode),
            static fn(PageNodeInterface $p): bool =>
                $p->pageCategoryId() !== null && isset($idSet[$p->pageCategoryId()])
        ));
        usort($matched, static fn(PageNodeInterface $a, PageNodeInterface $b): int => match ($sortMode) {
            'title_asc' => strcmp($a->pageTitle(), $b->pageTitle()),
            'hits_desc' => (($b instanceof CmsArticleNode ? $b->hits : 0)
                <=> ($a instanceof CmsArticleNode ? $a->hits : 0)),
            default     => strcmp(
                (string) ($b->pagePublishUp() ?? $b->pageCreatedAt() ?? ''),
                (string) ($a->pagePublishUp() ?? $a->pageCreatedAt() ?? '')
            ),
        });

        return $matched;
    }

    /** @return list<PageNodeInterface> */
    public function getFeaturedArticles(string $languageCode = '*', int $limit = 9): array
    {
        $feat = array_values(array_filter(
            $this->getNavigationPages($languageCode),
            static fn(PageNodeInterface $p): bool => $p instanceof CmsArticleNode && $p->isFeatured
        ));

        return array_slice($feat, 0, max(1, $limit));
    }

    public function recordPageView(int $pageId): void
    {
        $table = $this->prefix . 'mod_pages_records';
        if ($pageId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return;
        }
        $this->cachedPagesByLocale = [];
        $qTable = SqlIdentifierValidator::quote($table);
        $this->pdo->prepare("UPDATE {$qTable} SET `hits` = `hits` + 1 WHERE `id` = :id")->execute([':id' => $pageId]);
    }

    /**
     * @param list<PageNodeInterface> $pages
     * @param array<string, mixed>    $visitorContext
     * @return list<PageNodeInterface>
     */
    public function filterAccessiblePages(array $pages, array $visitorContext = []): array
    {
        return array_values(array_filter(
            $pages,
            fn(PageNodeInterface $p): bool => $this->canAccessRecord(
                $p->pageViewAccess(), $visitorContext, $p->toAccessRow()
            )
        ));
    }

    /** @param array<string, mixed> $visitorContext @param array<string, mixed> $row */
    public function canAccessRecord(string $viewAccess, array $visitorContext = [], array $row = []): bool
    {
        return $this->accessPolicy->canAccess($viewAccess, $visitorContext, $row);
    }

    /** @param array<string, mixed> $visitorContext */
    public function resolveHomeMenuItem(string $languageCode = '*', array $visitorContext = []): ?MenuRouteNodeInterface
    {
        return array_find(
            $this->loadActiveCmsMenuNodes($languageCode, $visitorContext),
            static fn(CmsMenuRouteNode $n): bool => $n->isHome
        );
    }

    /** @param array<string, mixed> $visitorContext */
    public function resolveByPathOrUrl(
        string $pathOrUrl, string $languageCode = '*', array $visitorContext = []
    ): ?MenuRouteNodeInterface {
        $clean = '/' . ltrim(trim($pathOrUrl), '/');
        $stripped = str_starts_with($clean, $this->tierFolder . '/')
            ? substr($clean, strlen($this->tierFolder)) : $clean;
        $prefixed = $this->tierFolder . '/' . ltrim($stripped, '/');
        foreach ($this->loadActiveCmsMenuNodes($languageCode, $visitorContext) as $node) {
            $rUrl = (string) ($node->routeUrl() ?? '');
            $rPath = '/' . ltrim((string) ($node->routePath() ?? ''), '/');
            if (in_array($rUrl, [$clean, $stripped, $prefixed], true) || $rPath === $stripped) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param list<string>         $targetTypes
     * @param array<string, mixed> $visitorContext
     * @return list<MenuRouteNodeInterface>
     */
    public function listRoutesByTargetTypes(
        array $targetTypes, string $languageCode = '*', array $visitorContext = []
    ): array {
        $allowed = array_flip(array_map('strtolower', $targetTypes));

        return array_values(array_filter(
            $this->loadActiveCmsMenuNodes($languageCode, $visitorContext),
            static fn(CmsMenuRouteNode $n): bool => isset($allowed[strtolower($n->targetType())])
        ));
    }

    /** @param array<string, mixed> $visitorContext */
    public function findMenuRouteById(int $menuItemId, array $visitorContext = []): ?MenuRouteNodeInterface
    {
        return array_find(
            $this->loadActiveCmsMenuNodes('*', $visitorContext),
            static fn(CmsMenuRouteNode $n): bool => $n->menuItemId() === $menuItemId
        );
    }

    /** @param array<string, mixed> $visitorContext @return list<DirectoryCardItemDto> */
    public function loadModuleDirectoryCards(
        string $moduleName, array $visitorContext = [], ?int $actorCompanyId = null
    ): array {
        $perm = ($visitorContext['permission_context'] ?? null) instanceof PermissionContext
            ? $visitorContext['permission_context'] : null;
        return $this->cardLoader->loadCards($moduleName, $actorCompanyId, $perm);
    }

    /** @param array<string, mixed> $visitorContext @return list<CmsMenuRouteNode> */
    private function loadActiveCmsMenuNodes(string $lang, array $visitorContext): array
    {
        $rows = $this->fetchMenuRows();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $out = [];
        foreach ($rows as $row) {
            $eff = ($row['target_type'] ?? '') === 'menu_alias' && isset($byId[(int) ($row['target_entity_id'] ?? 0)])
                ? array_merge($byId[(int) $row['target_entity_id']], ['route_url' => $row['route_url'] ?? null])
                : $row;
            $rowLang = strtolower(trim((string) ($eff['language_code'] ?? '*')));
            $langOk = $lang === '*' || $lang === '' || $rowLang === '*' || $rowLang === strtolower($lang);
            if ($langOk && in_array($eff['target_type'] ?? '', self::CMS_MENU_TARGETS, true)
                && $this->canAccessRecord((string) ($eff['view_access'] ?? 'public'), $visitorContext, $eff)
            ) {
                $out[] = CmsMenuRouteNode::fromRow($eff);
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function fetchMenuRows(): array
    {
        if ($this->cachedMenuRows !== null) {
            return $this->cachedMenuRows;
        }
        $table = $this->prefix . 'core_menu_records';
        $select = $this->buildSelectCols($table, self::MENU_COLS);
        if ($select === '') {
            return $this->cachedMenuRows = [];
        }
        $qTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->query(
            "SELECT {$select} FROM {$qTable} WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `sort_order` ASC"
        );
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return $this->cachedMenuRows = $rows;
    }

    /** @param list<string> $candidates */
    private function buildSelectCols(string $table, array $candidates): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $valid = $cols === [] ? [] : array_values(array_filter($candidates, static fn(string $c) => isset($cols[$c])));

        return $valid === [] ? '' : implode(', ', array_map(SqlIdentifierValidator::quote(...), $valid));
    }

    /** @param list<array<string, mixed>> $rows @param array<int, int> $counts @return list<CategoryNodeInterface> */
    private function buildCategoryTree(array $rows, array $counts, ?int $parentId = null): array
    {
        $branch = [];
        foreach ($rows as $row) {
            if (((int) ($row['parent_id'] ?? 0) ?: null) !== $parentId) {
                continue;
            }
            $cid = (int) $row['id'];
            $children = $this->buildCategoryTree($rows, $counts, $cid);
            $subTotal = array_sum(
                array_map(static fn(CategoryNodeInterface $c): int => $c->totalArticlesCount(), $children)
            );
            $branch[] = CmsCategoryNode::fromRow($row, $children, ($counts[$cid] ?? 0) + $subTotal);
        }

        return $branch;
    }
}
