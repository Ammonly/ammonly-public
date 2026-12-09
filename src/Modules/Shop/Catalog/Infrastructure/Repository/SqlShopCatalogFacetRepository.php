<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Dynamic attribute facet repository reading `s_mod_product_attributes_records` and active
 * `s_mod_product_variants_records` in a single batch query (zero N+1) for PLP faceted filtering.
 */
final readonly class SqlShopCatalogFacetRepository
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * @param list<int>            $supplierIds
     * @param array<string, mixed> $activeScope
     * @return list<array{code: string, name: string, options: list<array{value: string, count: int}>}>
     */
    public function loadDynamicAttributeFacets(
        ?int $categoryId = null,
        ?int $supplierId = null,
        array $supplierIds = [],
        array $activeScope = []
    ): array {
        $shopPrefix = AppTier::shop()->prefix();
        $shopProductAttributesTable = AppTier::shop()->moduleTable('product_attributes');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $shopProductAttributesTable) === []) {
            return [];
        }

        [$whereSql, $params] = $this->buildFacetScopeClause($categoryId, $supplierId, $supplierIds, $activeScope);
        $sql = 'SELECT a.`attribute_code`, a.`attribute_name`, a.`options_json` '
            . "FROM `{$shopPrefix}mod_product_attributes_records` a "
            . "INNER JOIN `{$shopPrefix}mod_products_records` p ON p.`id` = a.`product_id` "
            . 'WHERE ' . $whereSql . ' ORDER BY a.`sort_order` ASC, a.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $this->accumulateFacetRow($grouped, $row);
        }

        return $this->formatGroupedFacets($grouped);
    }

    /** @return array{min: float, max: float} @param list<int> $supplierIds */
    public function loadPriceRangeBounds(?int $categoryId = null, array $supplierIds = []): array
    {
        return (new SqlShopCatalogListingMetricsRepository($this->pdo))
            ->fetchPriceRangeBounds($categoryId, $supplierIds);
    }

    /**
     * @param array<string, string|list<string>> $selectedAttributes
     * @return list<int>|null
     */
    public function findProductIdsMatchingAttributes(array $selectedAttributes): ?array
    {
        $cleanFilters = $this->sanitizeSelectedAttributes($selectedAttributes);
        if ($cleanFilters === []) {
            return null;
        }
        $attrTable = AppTier::shop()->moduleTable('product_attributes');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $attrTable) === []) {
            return [];
        }
        $variantMatchesByCode = $this->findVariantProductIdsBatch($cleanFilters);
        $matchedSets = [];
        foreach ($cleanFilters as $code => $expectedValues) {
            $matchedSets[] = $this->findProductIdsForAttributeValues(
                $code, $expectedValues, $variantMatchesByCode[$code] ?? []
            );
        }
        $intersection = array_shift($matchedSets) ?? [];
        foreach ($matchedSets as $set) {
            $intersection = array_values(array_intersect($intersection, $set));
            if ($intersection === []) { break; }
        }

        return $intersection;
    }

    /**
     * @param list<int>            $supplierIds
     * @param array<string, mixed> $activeScope
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildFacetScopeClause(
        ?int $categoryId,
        ?int $supplierId,
        array $supplierIds = [],
        array $activeScope = []
    ): array {
        $where = ['p.`is_for_sale` = 1', 'p.`special_access` = 1'];
        $params = [];
        if ($categoryId !== null && $categoryId > 0) {
            $scopeIds = $this->resolveCategorySubtreeIds($categoryId);
            $placeholders = [];
            foreach ($scopeIds as $idx => $cid) {
                $key = ':cid_' . $idx;
                $placeholders[] = $key;
                $params[$key] = $cid;
            }
            $where[] = 'p.`category_id` IN (' . implode(', ', $placeholders) . ')';
        }
        $rawSupIds = $supplierIds;
        if ($rawSupIds === [] && $supplierId !== null) {
            $rawSupIds = [$supplierId];
        }
        $cleanSupIds = array_values(array_unique(array_filter(
            array_map('intval', $rawSupIds), static fn(int $id): bool => $id > 0
        )));
        if ($cleanSupIds !== []) {
            $supPhs = [];
            foreach ($cleanSupIds as $idx => $sid) {
                $key = ':sid_' . $idx;
                $supPhs[] = $key;
                $params[$key] = $sid;
            }
            $where[] = 'p.`supplier_id` IN (' . implode(', ', $supPhs) . ')';
        }
        $this->appendActiveFacetFilters($activeScope, $where, $params);
        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array<string, mixed> $activeScope
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private function appendActiveFacetFilters(array $activeScope, array &$where, array &$params): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $query = trim((string) ($activeScope['query'] ?? ''));
        if ($query !== '') {
            $escaped = SqlParameterSanitizer::escapeLikeWildcards($query);
            $esc = SqlParameterSanitizer::likeEscapeClause($this->pdo);
            $term = '%' . $escaped . '%';
            $where[] = "(p.`product_name` LIKE :fq_name{$esc} OR p.`sku` LIKE :fq_sku{$esc} "
                . "OR p.`short_description` LIKE :fq_desc{$esc})";
            $params += [':fq_name' => $term, ':fq_sku' => $term, ':fq_desc' => $term];
        }
        if (isset($activeScope['min_price']) && is_numeric($activeScope['min_price'])) {
            $where[] = 'p.`sales_price_gross` >= :f_min_p';
            $params[':f_min_p'] = (float) $activeScope['min_price'];
        }
        if (isset($activeScope['max_price']) && is_numeric($activeScope['max_price'])) {
            $where[] = 'p.`sales_price_gross` <= :f_max_p';
            $params[':f_max_p'] = (float) $activeScope['max_price'];
        }
        if (!empty($activeScope['in_stock'])) {
            $where[] = '(p.`stock_quantity` > 0 OR (p.`has_variants` = 1 AND EXISTS ('
                . "SELECT 1 FROM `{$shopPrefix}mod_product_variants_records` pv "
                . 'WHERE pv.`product_id` = p.`id` AND pv.`is_active` = 1 AND pv.`stock_quantity` > 0)))';
        }
    }

    /** @return list<int> */
    private function resolveCategorySubtreeIds(int $categoryId): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('categories'));
        if (!isset($cols['parent_id'])) {
            return [$categoryId];
        }
        $select = isset($cols['lft'], $cols['rgt'])
            ? '`id`, `parent_id`, `lft`, `rgt`'
            : '`id`, `parent_id`, 0 AS `lft`, 0 AS `rgt`';
        $whereActive = isset($cols['special_access']) ? ' WHERE `special_access` = 1' : '';
        $stmt = $this->pdo->query("SELECT {$select} FROM `{$shopPrefix}mod_categories_records`{$whereActive}");
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return $this->collectDescendantCategoryIds($rows, $categoryId);
    }

    /** @param list<array<string, mixed>> $rows @return list<int> */
    private function collectDescendantCategoryIds(array $rows, int $categoryId): array
    {
        $targetRange = [0, 0];
        $childrenByParent = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $pid = (int) ($r['parent_id'] ?? 0);
            if ($pid > 0) {
                $childrenByParent[$pid][] = $id;
            }
            if ($id === $categoryId) {
                $targetRange = [(int) ($r['lft'] ?? 0), (int) ($r['rgt'] ?? 0)];
            }
        }
        $ids = $this->collectNestedSetIds($rows, $categoryId, $targetRange[0], $targetRange[1]);
        $queue = [$categoryId];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($childrenByParent[$cur] ?? [] as $childId) {
                if (!in_array($childId, $ids, true)) {
                    $ids[] = $childId;
                    $queue[] = $childId;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param list<array<string, mixed>> $rows @return list<int> */
    private function collectNestedSetIds(array $rows, int $categoryId, int $lftMin, int $rgtMax): array
    {
        $ids = [$categoryId];
        if ($lftMin <= 0 || $rgtMax <= $lftMin) {
            return $ids;
        }
        foreach ($rows as $r) {
            $lft = (int) ($r['lft'] ?? 0);
            if ($lft >= $lftMin && (int) ($r['rgt'] ?? 0) <= $rgtMax) {
                $ids[] = (int) $r['id'];
            }
        }
        return $ids;
    }

    /**
     * @param array<string, array{code: string, name: string, counts: array<string, int>}> $grouped
     * @param array<string, mixed> $row
     */
    private function accumulateFacetRow(array &$grouped, array $row): void
    {
        $code = preg_replace('/[^a-z0-9_-]/i', '', (string) ($row['attribute_code'] ?? '')) ?? '';
        if ($code === '') {
            return;
        }
        $name = trim((string) ($row['attribute_name'] ?? $code));
        $grouped[$code] ??= ['code' => $code, 'name' => $name, 'counts' => []];
        foreach ($this->extractOptionStrings((string) ($row['options_json'] ?? '[]')) as $val) {
            $grouped[$code]['counts'][$val] = ($grouped[$code]['counts'][$val] ?? 0) + 1;
        }
    }

    /**
     * @param array<string, array{code: string, name: string, counts: array<string, int>}> $grouped
     * @return list<array{code: string, name: string, options: list<array{value: string, count: int}>}>
     */
    private function formatGroupedFacets(array $grouped): array
    {
        $facets = [];
        foreach ($grouped as $entry) {
            $options = [];
            foreach ($entry['counts'] as $val => $cnt) {
                $options[] = ['value' => (string) $val, 'count' => $cnt];
            }
            if ($options !== []) {
                $facets[] = ['code' => $entry['code'], 'name' => $entry['name'], 'options' => $options];
            }
        }

        return $facets;
    }

    /**
     * @param array<string, string|list<string>> $raw
     * @return array<string, list<string>>
     */
    private function sanitizeSelectedAttributes(array $raw): array
    {
        $pfx = AppTier::shop()->prefix();
        $maxFilters = max(1, min(30, (int) RuntimeSettingResolver::getFloat(
            'shop.catalog_max_attr_filters', $this->pdo, $pfx, 10.0
        )));
        $maxValues = max(1, min(30, (int) RuntimeSettingResolver::getFloat(
            'shop.catalog_max_attr_values', $this->pdo, $pfx, 10.0
        )));
        $clean = [];
        foreach ($raw as $code => $val) {
            if (count($clean) >= $maxFilters) { break; }
            $cleanCode = substr(preg_replace('/[^a-z0-9_-]/i', '', (string) $code) ?? '', 0, 64);
            $vals = $cleanCode !== '' ? $this->sanitizeAttributeValues($val, $maxValues) : [];
            if ($vals !== []) { $clean[$cleanCode] = $vals; }
        }

        return $clean;
    }

    /** @return list<string> */
    private function sanitizeAttributeValues(mixed $val, int $maxValues): array
    {
        $vals = [];
        foreach (is_array($val) ? $val : [$val] as $item) {
            if (count($vals) >= $maxValues) { break; }
            $cleanVal = mb_substr(trim((string) $item), 0, 128);
            if ($cleanVal !== '' && !in_array($cleanVal, $vals, true)) { $vals[] = $cleanVal; }
        }

        return $vals;
    }

    /** @param list<string> $expectedValues @param list<int> $variantProdIds @return list<int> */
    private function findProductIdsForAttributeValues(
        string $code, array $expectedValues, array $variantProdIds = []
    ): array {
        $shopPrefix = AppTier::shop()->prefix();
        $ids = [];
        $stmt = $this->pdo->prepare(
            "SELECT `product_id`, `options_json` FROM `{$shopPrefix}mod_product_attributes_records` "
            . 'WHERE `attribute_code` = :code'
        );
        $stmt->execute([':code' => $code]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach ($this->extractOptionStrings((string) ($row['options_json'] ?? '[]')) as $val) {
                if ($this->matchesAnyValue($val, $expectedValues)) { $ids[(int) $row['product_id']] = true; }
            }
        }
        foreach ($variantProdIds as $vidProdId) { $ids[$vidProdId] = true; }

        return array_map('intval', array_keys($ids));
    }

    /** @param array<string, list<string>> $cleanFilters @return array<string, list<int>> */
    private function findVariantProductIdsBatch(array $cleanFilters): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $varTable = AppTier::shop()->moduleTable('product_variants');
        if ($cleanFilters === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $varTable) === []) {
            return [];
        }
        $esc = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $likes = [];
        $params = [];
        $idx = 0;
        foreach (array_keys($cleanFilters) as $code) {
            $ph = ':v_code_' . $idx++;
            $likes[] = "LOWER(`attributes_json`) LIKE {$ph}{$esc}";
            $params[$ph] = '%"' . strtolower(SqlParameterSanitizer::escapeLikeWildcards($code)) . '"%';
        }
        $sql = "SELECT `product_id`, `attributes_json` FROM `{$shopPrefix}mod_product_variants_records` "
            . 'WHERE `is_active` = 1 AND (' . implode(' OR ', $likes) . ') LIMIT 5000';
        $vStmt = $this->pdo->prepare($sql);
        $vStmt->execute($params);
        $matched = [];
        foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $vRow) {
            $map = JsonArrayHelper::decode((string) ($vRow['attributes_json'] ?? '{}'));
            $pid = (int) $vRow['product_id'];
            foreach ($cleanFilters as $code => $expectedValues) {
                if ($this->variantMapMatches($map, $code, $expectedValues)) { $matched[$code][$pid] = $pid; }
            }
        }

        return array_map(static fn(array $pids): array => array_values($pids), $matched);
    }

    /** @param array<int|string, mixed> $map @param list<string> $expectedValues */
    private function variantMapMatches(array $map, string $code, array $expectedValues): bool
    {
        foreach ($map as $k => $v) {
            if (strcasecmp((string) $k, $code) === 0 && $this->matchesAnyValue(trim((string) $v), $expectedValues)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $expectedValues */
    private function matchesAnyValue(string $actual, array $expectedValues): bool
    {
        foreach ($expectedValues as $expected) {
            if (strcasecmp($actual, $expected) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private function extractOptionStrings(string $rawJson): array
    {
        $out = [];
        foreach (JsonArrayHelper::decode($rawJson) as $opt) {
            $val = is_array($opt) ? trim((string) ($opt['value'] ?? $opt['label'] ?? '')) : trim((string) $opt);
            if ($val !== '') {
                $out[] = $val;
            }
        }
        return $out;
    }
}
