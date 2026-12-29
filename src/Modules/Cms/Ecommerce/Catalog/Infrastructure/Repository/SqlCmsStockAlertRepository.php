<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository managing Back-in-Stock alert subscriptions (`s_mod_stock_alerts_records`),
 * out-of-stock eligibility verification, and Double Opt-In token confirmation.
 */
final readonly class SqlCmsStockAlertRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function isTargetCurrentlyInStock(int $productId, ?int $variantId): bool
    {
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $stockCol = null;
        if (isset($prodCols['stock_quantity'])) {
            $stockCol = 'stock_quantity';
        } elseif (isset($prodCols['stock_qty'])) {
            $stockCol = 'stock_qty';
        }
        if ($stockCol === null) {
            return false;
        }
        $saleClause = isset($prodCols['is_for_sale']) ? ' AND `is_for_sale` = 1' : '';
        $accessClause = isset($prodCols['special_access']) ? ' AND `special_access` = 1' : '';
        $pSale = isset($prodCols['is_for_sale']) ? ' AND p.`is_for_sale` = 1' : '';
        $pAccess = isset($prodCols['special_access']) ? ' AND p.`special_access` = 1' : '';

        $qty = ($variantId !== null && $variantId > 0)
            ? $this->queryVariantStockQuantity($productsTable, $productId, $variantId, $pSale, $pAccess)
            : null;
        if ($qty === null) {
            $stmt = $this->pdo->prepare(
                "SELECT `{$stockCol}` FROM `{$productsTable}` WHERE `id` = :pid{$saleClause}{$accessClause} LIMIT 1"
            );
            $stmt->execute([':pid' => $productId]);
            $raw = $stmt->fetchColumn();
            $qty = $raw !== false ? (float) $raw : 0.0;
        }

        return $qty > 0.0;
    }

    /** @return array{id: int, is_notified: int, confirmed_at: ?string}|null */
    public function findStockAlertState(int $productId, string $email): ?array
    {
        $alertsTable = $this->alertsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $alertsTable);
        if ($cols === []) {
            return null;
        }
        $confSel = isset($cols['confirmed_at']) ? '`confirmed_at`' : 'NULL AS `confirmed_at`';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `is_notified`, {$confSel} FROM `{$alertsTable}` "
            . 'WHERE `product_id` = :pid AND `email` = :em LIMIT 1'
        );
        $stmt->execute([':pid' => $productId, ':em' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }
        $confirmedAt = isset($row['confirmed_at']) && $row['confirmed_at'] !== ''
            ? (string) $row['confirmed_at']
            : null;

        return [
            'id'           => (int) $row['id'],
            'is_notified'  => (int) ($row['is_notified'] ?? 0),
            'confirmed_at' => $confirmedAt,
        ];
    }

    public function confirmByTokenHash(string $tokenHash, string $confirmedAt): bool
    {
        $alertsTable = $this->alertsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $alertsTable);
        if (!isset($cols['confirm_token_hash'], $cols['confirmed_at'])) {
            return false;
        }
        $resetNotified = isset($cols['notified_at']) ? ', `notified_at` = NULL' : '';
        $accessWhere = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE `{$alertsTable}` SET `confirmed_at` = :now, `confirm_token_hash` = NULL, "
            . "`is_notified` = 0{$resetNotified} WHERE `confirm_token_hash` = :th{$accessWhere}"
        );
        $stmt->execute([':now' => $confirmedAt, ':th' => $tokenHash]);

        return $stmt->rowCount() > 0;
    }

    public function upsertAlert(
        int $productId,
        string $email,
        ?int $variantId,
        string $lang,
        bool $isConfirmed = false,
        ?string $confirmTokenHash = null,
        ?string $confirmedAt = null
    ): bool {
        $alertsTable = $this->alertsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $alertsTable);
        if ($cols === []) {
            return false;
        }
        $existing = $this->findStockAlertState($productId, $email);
        $doi = ['confirmed' => $isConfirmed, 'token_hash' => $confirmTokenHash, 'confirmed_at' => $confirmedAt];
        if ($existing !== null) {
            $this->updateExistingAlert($alertsTable, $cols, $existing, $variantId, $lang, $doi);
            return true;
        }

        $hasDoiCols = isset($cols['confirmed_at'], $cols['confirm_token_hash']);
        $insCols = ['`product_id`', '`variant_id`', '`email`', '`language_code`'];
        $insVals = [':pid', ':vid', ':em', ':lang'];
        $insParams = [':pid' => $productId, ':vid' => $variantId, ':em' => $email, ':lang' => $lang];
        if ($hasDoiCols) {
            $insCols[] = '`confirmed_at`';
            $insCols[] = '`confirm_token_hash`';
            $insVals[] = ':cat';
            $insVals[] = ':th';
            $insParams[':cat'] = $isConfirmed ? ($confirmedAt ?? gmdate('Y-m-d H:i:s')) : null;
            $insParams[':th'] = $isConfirmed ? null : $confirmTokenHash;
        }
        $this->pdo->prepare(
            "INSERT INTO `{$alertsTable}` (" . implode(', ', $insCols) . ') VALUES (' . implode(', ', $insVals) . ')'
        )->execute($insParams);

        return true;
    }

    /**
     * @param array<string, mixed>                                          $cols
     * @param array{id: int, is_notified: int, confirmed_at: ?string}       $existing
     * @param array{confirmed: bool, token_hash: ?string, confirmed_at: ?string} $doi
     */
    private function updateExistingAlert(
        string $alertsTable,
        array $cols,
        array $existing,
        ?int $variantId,
        string $lang,
        array $doi
    ): void {
        if ($existing['is_notified'] === 0 && $existing['confirmed_at'] !== null) {
            $this->pdo->prepare(
                "UPDATE `{$alertsTable}` SET `variant_id` = :vid, `language_code` = :lang WHERE `id` = :id"
            )->execute([':vid' => $variantId, ':lang' => $lang, ':id' => $existing['id']]);
            return;
        }

        $sets = ['`variant_id` = :vid', '`language_code` = :lang'];
        $params = [':vid' => $variantId, ':lang' => $lang, ':id' => $existing['id']];
        if ($doi['confirmed'] || $existing['is_notified'] === 1) {
            $sets[] = '`is_notified` = 0';
            if (isset($cols['notified_at'])) {
                $sets[] = '`notified_at` = NULL';
            }
        }
        if (isset($cols['special_access'])) {
            $sets[] = '`special_access` = 1';
        }
        if (isset($cols['confirmed_at'], $cols['confirm_token_hash'])) {
            $sets[] = '`confirmed_at` = :cat';
            $sets[] = '`confirm_token_hash` = :th';
            $params[':cat'] = $doi['confirmed'] ? ($doi['confirmed_at'] ?? gmdate('Y-m-d H:i:s')) : null;
            $params[':th'] = $doi['confirmed'] ? null : $doi['token_hash'];
        }
        $this->pdo->prepare(
            "UPDATE `{$alertsTable}` SET " . implode(', ', $sets) . ' WHERE `id` = :id'
        )->execute($params);
    }

    private function queryVariantStockQuantity(
        string $productsTable,
        int $productId,
        int $variantId,
        string $saleClause,
        string $accessClause
    ): ?float {
        $varTable = $this->tablePrefix . 'mod_product_variants_records';
        $varCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $varTable);
        if (!isset($varCols['stock_quantity'])) {
            return null;
        }
        $varActive = isset($varCols['special_access']) ? ' AND v.`special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            "SELECT v.`stock_quantity` FROM `{$varTable}` v "
            . "INNER JOIN `{$productsTable}` p ON p.`id` = v.`product_id` "
            . "WHERE v.`id` = :vid AND p.`id` = :pid{$varActive}{$saleClause}{$accessClause} LIMIT 1"
        );
        $stmt->execute([':vid' => $variantId, ':pid' => $productId]);
        $raw = $stmt->fetchColumn();

        return $raw !== false ? (float) $raw : 0.0;
    }

    private function alertsTable(): string
    {
        return $this->tablePrefix . 'mod_stock_alerts_records';
    }
}
