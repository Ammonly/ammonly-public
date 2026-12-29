<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;

/**
 * SQL write/read adapter synchronizing parent document totals, currency, exchange rate, and statutory FA(3) flags.
 */
final readonly class SqlLineItemParentHeaderRepository
{
    private const float SPLIT_PAYMENT_THRESHOLD_PLN = 15000.0;

    /** @param array<string, mixed> $parentData */
    public function executeParentUpdate(PDO $pdo, string $tableName, int $recordId, array $parentData): void
    {
        if ($parentData === []) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $setClauses = [];
        $bindings = [':record_id' => $recordId];
        foreach ($parentData as $k => $val) {
            $col = SqlIdentifierValidator::assertIdentifier((string) $k);
            $pName = ':p_' . $col;
            $setClauses[] = "`{$col}` = {$pName}";
            $bindings[$pName] = ($val === '' ? null : $val);
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        if (isset($cols['updated_at'])) {
            $setClauses[] = self::updatedAtClause($pdo);
        }
        $sql = "UPDATE {$quotedTable} SET " . implode(', ', $setClauses) . ' WHERE `id` = :record_id';
        $pdo->prepare($sql)->execute($bindings);
    }

    /** @return array{0: string, 1: float} */
    public function resolveParentCurrencyAndRate(
        PDO $pdo,
        string $tableName,
        int $recordId,
        string $fallbackCurrency
    ): array {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $sel = [];
        foreach (['currency', 'currency_code', 'exchange_rate'] as $c) {
            if (isset($cols[$c])) {
                $sel[] = "`{$c}`";
            }
        }
        if ($sel === []) {
            return [$fallbackCurrency, 1.0];
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $pdo->prepare('SELECT ' . implode(', ', $sel) . " FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [$fallbackCurrency, 1.0];
        }
        $currency = trim((string) ($row['currency'] ?? $row['currency_code'] ?? $fallbackCurrency));
        $rate = isset($row['exchange_rate']) && is_numeric($row['exchange_rate']) && (float) $row['exchange_rate'] > 0
            ? (float) $row['exchange_rate']
            : 1.0;

        return [$currency !== '' ? $currency : $fallbackCurrency, $rate];
    }

    /** @param array<int, array<string, mixed>> $items */
    public function updateParentDocumentTotals(PDO $pdo, string $tableName, int $recordId, array $items): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        if (!isset($cols['subtotal'], $cols['grand_total'])) {
            return;
        }
        $subtotal = BigDecimal::zero();
        $taxTotal = BigDecimal::zero();
        $discountTotal = BigDecimal::zero();
        $grandTotal = BigDecimal::zero();
        foreach ($items as $item) {
            $subtotal = $subtotal->plus(self::parseItemDecimal($item['net_amount'] ?? '0'));
            $taxTotal = $taxTotal->plus(self::parseItemDecimal($item['tax_amount'] ?? '0'));
            $discountTotal = $discountTotal->plus(self::parseItemDecimal($item['discount_amount'] ?? '0'));
            $grandTotal = $grandTotal->plus(self::parseItemDecimal($item['gross_amount'] ?? '0'));
        }
        $grandVal = (float) $grandTotal->toScale(2, RoundingMode::HalfUp)->__toString();
        $setParts = ['`subtotal` = :subtotal', '`grand_total` = :grand_total'];
        $params = [
            ':subtotal' => (float) $subtotal->toScale(2, RoundingMode::HalfUp)->__toString(),
            ':grand_total' => $grandVal,
            ':record_id' => $recordId,
        ];
        if (isset($cols['tax_total'])) {
            $setParts[] = '`tax_total` = :tax_total';
            $params[':tax_total'] = (float) $taxTotal->toScale(2, RoundingMode::HalfUp)->__toString();
        }
        if (isset($cols['discount_total'])) {
            $setParts[] = '`discount_total` = :discount_total';
            $params[':discount_total'] = (float) $discountTotal->toScale(2, RoundingMode::HalfUp)->__toString();
        }
        if (isset($cols['remaining_amount'])) {
            $maxFn = self::isSqlite($pdo) ? 'MAX' : 'GREATEST';
            $paidExpr = isset($cols['paid_amount']) ? 'COALESCE(`paid_amount`, 0)' : '0';
            $advExpr = isset($cols['advance_deducted_gross']) ? ' - COALESCE(`advance_deducted_gross`, 0)' : '';
            $setParts[] = "`remaining_amount` = {$maxFn}(0, :grand_total_rem - {$paidExpr}{$advExpr})";
            $params[':grand_total_rem'] = $grandVal;
        }
        if (isset($cols['updated_at'])) {
            $setParts[] = self::updatedAtClause($pdo);
        }
        $accessClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $sql = "UPDATE {$quotedTable} SET " . implode(', ', $setParts) . " WHERE `id` = :record_id{$accessClause}";
        $pdo->prepare($sql)->execute($params);
    }

    /**
     * Synchronizes read-only header currency, exchange rate, and statutory FA(3) flags derived from saved line items.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed>             $body
     */
    public function syncDerivedDocumentHeader(
        PDO $pdo,
        string $tableName,
        int $recordId,
        array $items,
        array $body
    ): void {
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        if ($cols === []) {
            return;
        }
        $currency = strtoupper(trim((string) ($body['resolved_currency'] ?? $body['currency'] ?? '')));
        $rawRate = $body['resolved_exchange_rate'] ?? $body['exchange_rate'] ?? null;
        $rate = is_numeric($rawRate) && (float) $rawRate > 0 ? (float) $rawRate : 1.0;

        $updates = [];
        if ($currency !== '') {
            if (isset($cols['currency'])) {
                $updates['currency'] = $currency;
            } elseif (isset($cols['currency_code'])) {
                $updates['currency_code'] = $currency;
            }
        }
        if ($rawRate !== null && isset($cols['exchange_rate'])) {
            $updates['exchange_rate'] = $rate;
        }
        $this->appendStatutoryInvoiceDerivations($cols, $items, $currency, $rate, $updates);
        if ($updates !== []) {
            $this->executeParentUpdate($pdo, $tableName, $recordId, $updates);
        }
    }

    /**
     * @param array<string, mixed>             $cols
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed>             $updates
     */
    private function appendStatutoryInvoiceDerivations(
        array $cols,
        array $items,
        string $currency,
        float $rate,
        array &$updates
    ): void {
        $taxSum = BigDecimal::zero();
        $grossSum = BigDecimal::zero();
        $hasZw = false;
        $hasReverseCharge = false;
        $hasAnnex15 = false;
        foreach ($items as $item) {
            $taxSum = $taxSum->plus(self::parseItemDecimal($item['tax_amount'] ?? '0'));
            $grossSum = $grossSum->plus(self::parseItemDecimal($item['gross_amount'] ?? '0'));
            $taxCode = strtolower(trim((string) ($item['tax_code'] ?? '')));
            $hasZw = $hasZw || $taxCode === 'zw';
            $hasReverseCharge = $hasReverseCharge || in_array($taxCode, ['oo', 'np'], true);
            $hasAnnex15 = $hasAnnex15 || !empty($item['is_mpp_annex15']);
        }
        $plnFactor = ($currency === '' || $currency === 'PLN' || $rate <= 0.0) ? 1.0 : $rate;
        $taxFloat = (float) $taxSum->toScale(2, RoundingMode::HalfUp)->__toString();
        $grossFloat = (float) $grossSum->toScale(2, RoundingMode::HalfUp)->__toString();
        if (isset($cols['tax_total_pln'])) {
            $updates['tax_total_pln'] = round($taxFloat * $plnFactor, 2);
        }
        if ($hasZw && isset($cols['is_tax_exempt_p19'])) {
            $updates['is_tax_exempt_p19'] = 1;
        }
        if ($hasReverseCharge && isset($cols['is_reverse_charge_p18'])) {
            $updates['is_reverse_charge_p18'] = 1;
        }
        if ($hasAnnex15 && isset($cols['is_split_payment_p18a'])
            && round($grossFloat * $plnFactor, 2) >= self::SPLIT_PAYMENT_THRESHOLD_PLN
        ) {
            $updates['is_split_payment_p18a'] = 1;
        }
    }

    /**
     * Loads declarative `validation_rules` per inventory column from `{prefix}core_line_item_field_records`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function loadInventoryFieldValidationRules(?PDO $pdo, int $moduleId, string $tableName): array
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower($tableName)) ?? AppTier::workspace()->prefix();
        $invFieldsTable = $prefix . 'core_line_item_field_records';
        if (
            $pdo === null
            || $moduleId <= 0
            || !isset(SqlTableSchemaHelper::getTableColumns($pdo, $invFieldsTable)['validation_rules'])
        ) {
            return [];
        }

        $rules = [];
        try {
            $quoted = SqlIdentifierValidator::quote($invFieldsTable);
            $stmt = $pdo->prepare(
                "SELECT `field_key`, `validation_rules` FROM {$quoted} "
                . 'WHERE `module_id` = :mid AND `special_access` = 1'
            );
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $decoded = is_string($row['validation_rules'] ?? null)
                        ? json_decode($row['validation_rules'], true)
                        : null;
                    if (is_string($row['field_key'] ?? null) && is_array($decoded)) {
                        $rules[$row['field_key']] = $decoded;
                    }
                }
            }
        } catch (\PDOException $e) {
            error_log('[SqlLineItemParentHeaderRepository::loadInventoryFieldValidationRules] ' . $e->getMessage());
        }

        return $rules;
    }

    private static function parseItemDecimal(mixed $raw): BigDecimal
    {
        if (is_float($raw)) {
            if (!is_finite($raw)) {
                return BigDecimal::zero();
            }
            $str = rtrim(rtrim(number_format($raw, 6, '.', ''), '0'), '.');

            return $str !== '' ? BigDecimal::of($str) : BigDecimal::zero();
        }
        $str = trim((string) $raw);

        return ($str !== '' && is_numeric($str)) ? BigDecimal::of($str) : BigDecimal::zero();
    }

    private static function isSqlite(PDO $pdo): bool
    {
        return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private static function updatedAtClause(PDO $pdo): string
    {
        return self::isSqlite($pdo) ? "`updated_at` = datetime('now')" : '`updated_at` = CURRENT_TIMESTAMP(6)';
    }
}
