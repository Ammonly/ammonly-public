<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsSearchNormalizer;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * PDO repository executing SmartSearch 2.0 queries across articles, categories, products, variants,
 * brands, and services with multi-word tokenization, diacritic folding, synonyms, and zero-result logging.
 */
final readonly class SqlSmartSearchFinderRepository
{
    private const string SQL_DATE_FMT = 'Y-m-d';
    private const string SQL_DT_FMT = 'Y-m-d H:i:s';
    private const string SQL_AND = ' AND ';
    private string $safePrefix;
    private SqlSmartSearchTelemetryHelper $telemetryHelper;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $defaultPrefix = CmsTierContext::prefix();
        $rawPrefix = $tablePrefix ?? $defaultPrefix;
        $cleaned = preg_replace('/\W/', '', $rawPrefix) ?? $defaultPrefix;
        $this->safePrefix = $cleaned !== '' ? $cleaned : $defaultPrefix;
        $this->telemetryHelper = new SqlSmartSearchTelemetryHelper($pdo, $this->safePrefix);
    }

    public function resolveDefaultCurrency(): string
    {
        return DefaultCurrencyResolver::resolve($this->pdo, $this->safePrefix);
    }

    /** @return list<array<string, mixed>> */
    public function findMatchingArticles(string $query, string $languageCode, int $limit): array
    {
        $rawTable = $this->safePrefix . 'mod_pages_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $catCol = ($cols === [] || isset($cols['category_id'])) ? ', `category_id`' : '';

        $params = [];
        $tokenWhere = $this->buildMultiTokenLikePredicate($query, ['`title`', '`excerpt`', '`content`'], $params, 'a');
        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, $rawTable, $table);
        $sql = "SELECT `id`, `title`, `slug`, `excerpt`, `view_access`, `language_code`, `owner`, {$coSelect}"
            . "{$catCol} FROM {$table} WHERE `is_active` = 1 AND `special_access` = 1 AND {$tokenWhere}";

        $nowStr = (new DateTimeImmutable())->format(self::SQL_DT_FMT);
        if ($cols === [] || isset($cols['status'])) {
            $sql .= " AND (`status` IS NULL OR `status` = '' OR `status` = 'active')";
        }
        if ($cols === [] || isset($cols['publish_up'])) {
            $sql .= ' AND (`publish_up` IS NULL OR `publish_up` <= :now_up)';
            $params[':now_up'] = $nowStr;
        }
        if ($cols === [] || isset($cols['publish_down'])) {
            $sql .= ' AND (`publish_down` IS NULL OR `publish_down` >= :now_down)';
            $params[':now_down'] = $nowStr;
        }
        if ($languageCode !== '' && $languageCode !== '*') {
            $sql .= " AND (`language_code` = :lang OR `language_code` = '*' OR `language_code` IS NULL)";
            $params[':lang'] = $languageCode;
        }

        $sql .= ' ORDER BY `is_featured` DESC, `sort_order` ASC LIMIT ' . max(1, $limit);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function findMatchingCategories(string $query, string $languageCode, int $limit): array
    {
        $rawTable = $this->safePrefix . 'mod_categories_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $parentCol = ($cols === [] || isset($cols['parent_id'])) ? ', `parent_id`' : '';

        $params = [];
        $tokenWhere = $this->buildMultiTokenLikePredicate($query, ['`category_name`', '`description`'], $params, 'c');
        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, $rawTable, $table);
        $sql = 'SELECT `id`, `category_name`, `slug`, `description`, `view_access`, `language_code`, '
            . "`owner`, {$coSelect}{$parentCol} FROM {$table} "
            . "WHERE `special_access` = 1 AND {$tokenWhere}";

        if ($languageCode !== '' && $languageCode !== '*') {
            $sql .= " AND (`language_code` = :lang OR `language_code` = '*' OR `language_code` IS NULL)";
            $params[':lang'] = $languageCode;
        }

        $sql .= ' ORDER BY `sort_order` ASC LIMIT ' . max(1, $limit);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function findAllCategoryAccessRows(): array
    {
        $rawTable = $this->safePrefix . 'mod_categories_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $parentSelect = ($cols === [] || isset($cols['parent_id'])) ? '`parent_id`' : 'NULL AS `parent_id`';

        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, $rawTable, $table);
        try {
            $stmt = $this->pdo->query(
                "SELECT `id`, {$parentSelect}, `view_access`, `special_access`, `owner`, {$coSelect} "
                . "FROM {$table}"
            );
            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[SqlSmartSearchFinderRepository] Category lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public function findMatchingProducts(string $query, int $limit, string $languageCode = '*'): array
    {
        $rawTable = $this->safePrefix . 'mod_products_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $extraSelect = $this->buildOptionalCatalogSelect($cols, [
            'category_id', 'sale_start_date', 'sale_end_date', 'sku', 'barcode',
            'thumbnail_url', 'is_for_sale', 'has_variants',
        ]);

        $params = [];
        $saleWhere = $this->buildSaleDateWindowClause($cols, $params);
        $searchCols = $this->resolveProductSearchColumns($cols);
        $tokenWhere = $this->buildProductSmartPredicate($query, $languageCode, $searchCols, $cols, $params);

        $supJoin = $this->buildOptionalSupplierJoin($cols);
        $sql = 'SELECT p.`id`, p.`product_name`, p.`slug`, p.`short_description`, p.`sales_price_gross`, p.`currency`'
            . "{$extraSelect} FROM {$table} p{$supJoin} "
            . 'WHERE p.`is_for_sale` = 1 AND p.`special_access` = 1'
            . $saleWhere . self::SQL_AND . $tokenWhere
            . ' ORDER BY p.`is_featured` DESC, p.`id` DESC LIMIT ' . max(1, $limit * 2);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $merged = $this->telemetryHelper->mergeDiacriticFallbackProducts(
            $rows,
            $query,
            $cols,
            $extraSelect,
            $limit,
            $languageCode
        );

        return array_slice($merged, 0, max(1, $limit));
    }

    /** @return list<array<string, mixed>> */
    public function findMatchingServices(string $query, int $limit): array
    {
        $rawTable = $this->safePrefix . 'mod_services_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $extraSelect = $this->buildOptionalCatalogSelect($cols, [
            'category_id', 'sale_start_date', 'sale_end_date', 'sku', 'thumbnail_url',
        ], '');

        $params = [];
        $saleWhere = $this->buildSaleDateWindowClause($cols, $params, '');
        $tokenWhere = $this->buildMultiTokenLikePredicate(
            $query,
            ['`service_name`', '`short_description`'],
            $params,
            's'
        );

        $sql = 'SELECT `id`, `service_name`, `slug`, `short_description`, `sales_price_gross`, `currency`'
            . "{$extraSelect} FROM {$table} "
            . 'WHERE `is_for_sale` = 1 AND `special_access` = 1'
            . $saleWhere . self::SQL_AND . $tokenWhere
            . ' ORDER BY `id` DESC LIMIT ' . max(1, $limit);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recordZeroResultQuery(string $rawQuery, string $languageCode = 'pl'): void
    {
        $this->telemetryHelper->recordZeroResultQuery($rawQuery, $languageCode);
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $params
     */
    private function buildMultiTokenLikePredicate(
        string $query,
        array $columns,
        array &$params,
        string $prefix
    ): string {
        $tokens = CmsSearchNormalizer::tokenize($query);
        if ($tokens === []) {
            $tokens = [trim($query)];
        }
        $escapeClause = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $andGroups = [];
        foreach ($tokens as $tIdx => $token) {
            $likeVal = '%' . SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
            $orParts = [];
            foreach ($columns as $cIdx => $colExpr) {
                $pName = ":{$prefix}_t{$tIdx}_c{$cIdx}";
                $orParts[] = "{$colExpr} LIKE {$pName}{$escapeClause}";
                $params[$pName] = $likeVal;
            }
            $andGroups[] = '(' . implode(' OR ', $orParts) . ')';
        }

        return implode(self::SQL_AND, $andGroups);
    }

    /**
     * @param list<string>         $searchCols
     * @param array<string, mixed> $prodCols
     * @param array<string, mixed> $params
     */
    private function buildProductSmartPredicate(
        string $query,
        string $languageCode,
        array $searchCols,
        array $prodCols,
        array &$params
    ): string {
        $tokens = CmsSearchNormalizer::tokenize($query);
        $tokenGroups = $this->telemetryHelper->expandTokensWithSynonyms(
            $tokens !== [] ? $tokens : [trim($query)],
            $languageCode
        );
        $escapeClause = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $andGroups = [];
        foreach ($tokenGroups as $gIdx => $variants) {
            $orParts = [];
            foreach ($variants as $vIdx => $term) {
                $likeVal = '%' . SqlParameterSanitizer::escapeLikeWildcards($term) . '%';
                foreach ($searchCols as $cIdx => $colExpr) {
                    $pName = ":p_g{$gIdx}_v{$vIdx}_c{$cIdx}";
                    $orParts[] = "{$colExpr} LIKE {$pName}{$escapeClause}";
                    $params[$pName] = $likeVal;
                }
            }
            if ($orParts !== []) {
                $andGroups[] = '(' . implode(' OR ', $orParts) . ')';
            }
        }
        $base = $andGroups !== [] ? implode(self::SQL_AND, $andGroups) : '1 = 1';
        $normSku = CmsSearchNormalizer::normalizeSkuToken($query);
        $extras = [];
        if (strlen($normSku) >= 3 && ($prodCols === [] || isset($prodCols['sku']))) {
            $extras[] = "REPLACE(REPLACE(UPPER(p.`sku`), '-', ''), ' ', '') LIKE :p_sku_norm";
            $params[':p_sku_norm'] = SqlParameterSanitizer::likeContains($normSku);
        }
        $this->appendVariantAndTranslationExtras($query, $extras, $params);

        return $extras === [] ? $base : '((' . $base . ') OR ' . implode(' OR ', $extras) . ')';
    }

    /**
     * @param list<string>         $extras
     * @param array<string, mixed> $params
     */
    private function appendVariantAndTranslationExtras(string $query, array &$extras, array &$params): void
    {
        $escapeClause = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $likeVal = '%' . SqlParameterSanitizer::escapeLikeWildcards(trim($query)) . '%';
        $varTable = $this->safePrefix . 'mod_product_variants_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $varTable) !== []) {
            $qVar = SqlIdentifierValidator::quote($varTable);
            $params += [':v_like1' => $likeVal, ':v_like2' => $likeVal, ':v_like3' => $likeVal];
            $extras[] = "EXISTS (SELECT 1 FROM {$qVar} v WHERE v.`product_id` = p.`id` AND v.`special_access` = 1 "
                . "AND (v.`variant_sku` LIKE :v_like1{$escapeClause} OR v.`barcode` LIKE :v_like2{$escapeClause} "
                . "OR v.`variant_name` LIKE :v_like3{$escapeClause}))";
        }
        $trTable = $this->safePrefix . 'mod_product_translations_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $trTable) !== []) {
            $qTr = SqlIdentifierValidator::quote($trTable);
            $params += [':pt_like1' => $likeVal, ':pt_like2' => $likeVal];
            $extras[] = "EXISTS (SELECT 1 FROM {$qTr} pt WHERE pt.`product_id` = p.`id` "
                . "AND (pt.`product_name` LIKE :pt_like1{$escapeClause} "
                . "OR pt.`short_description` LIKE :pt_like2{$escapeClause}))";
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @return list<string>
     */
    private function resolveProductSearchColumns(array $cols): array
    {
        $fields = ['p.`product_name`', 'p.`sku`', 'p.`short_description`'];
        if ($cols === [] || isset($cols['barcode'])) {
            $fields[] = 'p.`barcode`';
        }
        if ($this->hasSupplierTable($cols)) {
            $fields[] = 'sup.`name`';
        }

        return $fields;
    }

    /** @param array<string, mixed> $cols */
    private function buildOptionalSupplierJoin(array $cols): string
    {
        return $this->hasSupplierTable($cols)
            ? ' LEFT JOIN ' . SqlIdentifierValidator::quote($this->safePrefix . 'mod_suppliers_records')
                . ' sup ON sup.`id` = p.`supplier_id`'
            : '';
    }

    /** @param array<string, mixed> $cols */
    private function hasSupplierTable(array $cols): bool
    {
        return ($cols === [] || isset($cols['supplier_id']))
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $this->safePrefix . 'mod_suppliers_records') !== [];
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $wanted
     */
    private function buildOptionalCatalogSelect(array $cols, array $wanted, string $alias = 'p.'): string
    {
        $extra = [];
        foreach ($wanted as $col) {
            if ($cols === [] || isset($cols[$col])) {
                $extra[] = "{$alias}`{$col}`";
            }
        }

        return $extra !== [] ? ', ' . implode(', ', $extra) : '';
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function buildSaleDateWindowClause(array $cols, array &$params, string $alias = 'p.'): string
    {
        $today = (new DateTimeImmutable())->format(self::SQL_DATE_FMT);
        $clause = '';
        if ($cols === [] || isset($cols['sale_start_date'])) {
            $clause .= " AND ({$alias}`sale_start_date` IS NULL OR {$alias}`sale_start_date` <= :today_start)";
            $params[':today_start'] = $today;
        }
        if ($cols === [] || isset($cols['sale_end_date'])) {
            $clause .= " AND ({$alias}`sale_end_date` IS NULL OR {$alias}`sale_end_date` >= :today_end)";
            $params[':today_end'] = $today;
        }

        return $clause;
    }
}
