<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * SQL repository querying restocked `s_mod_stock_alerts_records` subscriptions and stamping `notified_at`.
 */
final readonly class SqlShopStockAlertCronRepository
{
    private const string ALERTS_TABLE = 's_mod_stock_alerts_records';
    private const string PRODUCTS_TABLE = 's_mod_products_records';
    private const string VARIANTS_TABLE = 's_mod_product_variants_records';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function hasRequiredSchema(): bool
    {
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return false;
        }
        $alertCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ALERTS_TABLE);
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);

        return isset($alertCols['product_id'], $alertCols['email'], $alertCols['notified_at'])
            && isset($prodCols['id'], $prodCols['product_name'], $prodCols['slug']);
    }

    /**
     * @return list<array{
     *   id: int,
     *   product_id: int,
     *   variant_id: ?int,
     *   email: string,
     *   language_code: string,
     *   product_name: string,
     *   slug: string
     * }>
     */
    public function fetchRestockedPendingAlerts(int $batchLimit = 100): array
    {
        if (!$this->hasRequiredSchema()) {
            return [];
        }

        $alertCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ALERTS_TABLE);
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);
        $varCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::VARIANTS_TABLE);

        $hasVarStock = isset($alertCols['variant_id'], $varCols['id'], $varCols['stock_quantity']);
        $hasVarActive = $hasVarStock && isset($varCols['is_active']);
        $joinVar = $hasVarStock
            ? 'LEFT JOIN `' . self::VARIANTS_TABLE . '` v ON v.`id` = a.`variant_id` '
            : '';
        $conds = $this->buildRestockConditions($alertCols, $prodCols, $hasVarStock, $hasVarActive);

        $varSel = isset($alertCols['variant_id']) ? 'a.`variant_id`' : 'NULL AS `variant_id`';
        $langSel = isset($alertCols['language_code']) ? 'a.`language_code`' : "'pl' AS `language_code`";
        $stmt = $this->pdo->prepare(
            "SELECT a.`id`, a.`product_id`, {$varSel}, a.`email`, {$langSel}, p.`product_name`, p.`slug` "
            . 'FROM `' . self::ALERTS_TABLE . '` a '
            . 'INNER JOIN `' . self::PRODUCTS_TABLE . '` p ON p.`id` = a.`product_id` '
            . $joinVar
            . 'WHERE ' . implode(' AND ', $conds) . ' '
            . 'ORDER BY a.`id` ASC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, min(500, $batchLimit)), PDO::PARAM_INT);
        $stmt->execute();

        return $this->hydrateAlertRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function markAlertNotified(int $alertId, string $nowStr): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ALERTS_TABLE);
        $sets = ['`notified_at` = :now'];
        if (isset($cols['is_notified'])) {
            $sets[] = '`is_notified` = 1';
        }
        $stmt = $this->pdo->prepare(
            'UPDATE `' . self::ALERTS_TABLE . '` SET ' . implode(', ', $sets) . ' WHERE `id` = :id'
        );
        $stmt->execute([':now' => $nowStr, ':id' => $alertId]);
    }

    /**
     * @param array<string, mixed> $alertCols
     * @param array<string, mixed> $prodCols
     * @return list<string>
     */
    private function buildRestockConditions(
        array $alertCols,
        array $prodCols,
        bool $hasVarStock,
        bool $hasVarActive = false
    ): array {
        $conds = ['a.`notified_at` IS NULL'];
        if (isset($alertCols['is_notified'])) {
            $conds[] = 'a.`is_notified` = 0';
        }
        if (isset($alertCols['special_access'])) {
            $conds[] = 'a.`special_access` = 1';
        }
        if (isset($prodCols['special_access'])) {
            $conds[] = 'p.`special_access` = 1';
        }
        if (isset($prodCols['is_for_sale'])) {
            $conds[] = 'p.`is_for_sale` = 1';
        }
        $stockCol = $this->resolveProductStockColumn($prodCols);
        if ($stockCol !== null) {
            if ($hasVarStock) {
                $varExpr = $hasVarActive
                    ? '(CASE WHEN COALESCE(v.`is_active`, 0) = 1 THEN COALESCE(v.`stock_quantity`, 0) ELSE 0 END)'
                    : 'COALESCE(v.`stock_quantity`, 0)';
                $conds[] = "(CASE WHEN a.`variant_id` IS NOT NULL THEN {$varExpr} ELSE {$stockCol} END) > 0";
            } else {
                $conds[] = "{$stockCol} > 0";
            }
        }

        return $conds;
    }

    /** @param array<string, mixed> $prodCols */
    private function resolveProductStockColumn(array $prodCols): ?string
    {
        if (isset($prodCols['stock_quantity'])) {
            return 'p.`stock_quantity`';
        }

        return isset($prodCols['stock_qty']) ? 'p.`stock_qty`' : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{
     *   id: int,
     *   product_id: int,
     *   variant_id: ?int,
     *   email: string,
     *   language_code: string,
     *   product_name: string,
     *   slug: string
     * }>
     */
    private function hydrateAlertRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $lang = trim((string) ($r['language_code'] ?? 'pl'));
            $out[] = [
                'id'            => (int) $r['id'],
                'product_id'    => (int) $r['product_id'],
                'variant_id'    => $r['variant_id'] !== null ? (int) $r['variant_id'] : null,
                'email'         => trim((string) $r['email']),
                'language_code' => $lang !== '' ? $lang : 'pl',
                'product_name'  => trim((string) $r['product_name']),
                'slug'          => trim((string) $r['slug']),
            ];
        }

        return $out;
    }
}
