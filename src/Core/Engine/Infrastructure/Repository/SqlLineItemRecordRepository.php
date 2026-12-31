<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use PDO;
use App\Core\Database\Repository\CompanyScopedRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\LineItemRecordRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;

/**
 * Concrete SQL repository for persisting line items in dynamic line-item tables with batch optimization.
 */
final class SqlLineItemRecordRepository implements LineItemRecordRepositoryInterface, ResettableCacheInterface
{
    use CompanyScopedRepositoryTrait;

    private const int MAX_COLUMN_CACHE_ENTRIES = 256;
    private const int DECIMAL_SCALE_FACTOR = 10000;
    private const string PARAM_RECORD_ID = ':record_id';
    private const string DEFAULT_UNIT = 'pcs';

    private const array STANDARD_INSERT_COLUMNS = [
        'record_id', 'item_id', 'sort_order', 'item_name', 'quantity', 'unit_price', 'discount_percent',
        'discount_amount', 'net_amount', 'tax_percent', 'tax_amount', 'gross_amount', 'comment',
        'created_at', 'updated_at', 'created_by', 'owner',
    ];
    private const array EXTENDED_INSERT_COLUMNS = [
        'record_id', 'item_id', 'group_name', 'item_type', 'item_name', 'currency', 'exchange_rate',
        'currency_rate_date', 'currency_table_no', 'unit', 'quantity_format', 'quantity', 'unit_price',
        'discount_percent', 'discount_amount', 'discount_mode', 'discount_type', 'discount_snapshot_json',
        'price_after_discount', 'purchase_cost', 'margin_percent', 'margin_amount', 'net_amount',
        'tax_percent', 'tax_amount', 'tax_mode', 'tax_rate_id', 'tax_code', 'gross_amount', 'comment',
        'sort_order', 'created_at', 'updated_at', 'created_by', 'owner',
    ];

    /** @var array<string, list<string>> Bounded LRU cache for table column lists. */
    private static array $columnCache = [];

    public function __construct(
        protected readonly PDO $pdo,
        protected readonly ?InstanceContextManagerInterface $instanceManager = null,
        protected readonly ?PDO $userPdo = null
    ) {}

    public static function resetMemoryState(): void { self::clearColumnCache(); }

    public static function clearColumnCache(): void
    {
        self::$columnCache = [];
        SqlTableSchemaHelper::resetCache();
    }

    /** @param array<string, list<string>> $cache */
    public static function seedColumnCache(array $cache): void
    {
        foreach ($cache as $table => $columns) {
            BoundedLruMap::put(self::$columnCache, $table, $columns, self::MAX_COLUMN_CACHE_ENTRIES, self::class);
        }
    }

    /** @return list<string> */
    private function getTableColumns(string $table): array
    {
        $this->quoteSafeIdentifier($table);
        $cached = BoundedLruMap::get(self::$columnCache, $table);
        if (is_array($cached)) {
            return $cached;
        }
        $result = array_keys(SqlTableSchemaHelper::getTableColumns($this->getPdo(), $table));
        BoundedLruMap::put(self::$columnCache, $table, $result, self::MAX_COLUMN_CACHE_ENTRIES, self::class);
        return $result;
    }

    /** {@inheritdoc} */
    public function findItems(string $lineItemsTable, int $recordId): array
    {
        $quotedTable = $this->quoteSafeIdentifier($lineItemsTable);
        $tableCols = $recordId > 0 ? $this->getTableColumns($lineItemsTable) : [];
        if ($tableCols === []) {
            return [];
        }
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), $tableCols));
        $sql = "SELECT {$colList} FROM {$quotedTable} WHERE `record_id` = " . self::PARAM_RECORD_ID
            . ' ORDER BY `sort_order` ASC, `id` ASC';
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(self::PARAM_RECORD_ID, $recordId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function saveItems(string $lineItemsTable, int $recordId, array $items, int $owner = 1): void
    {
        $quotedTable = $this->quoteSafeIdentifier($lineItemsTable);
        $pdo = $this->getPdo();
        $tableCols = array_flip($this->getTableColumns($lineItemsTable));

        $inTransaction = $pdo->inTransaction();
        if (!$inTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $delStmt = $pdo->prepare("DELETE FROM {$quotedTable} WHERE `record_id` = " . self::PARAM_RECORD_ID);
            $delStmt->bindValue(self::PARAM_RECORD_ID, $recordId, PDO::PARAM_INT);
            $delStmt->execute();

            if ($items !== []) {
                $this->insertLineItemsBatch($pdo, $quotedTable, $recordId, $items, $owner, $tableCols);
            }

            $this->syncParentRecordTotals($pdo, $lineItemsTable, $recordId, $items);

            if (!$inTransaction) {
                $pdo->commit();
            }
        } catch (\Exception $e) {
            if (!$inTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Inserts line items in multi-row batches (up to 50 rows per batch query).
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, int> $tableCols
     */
    private function insertLineItemsBatch(
        PDO $pdo, string $quotedTable, int $recordId, array $items, int $owner, array $tableCols
    ): void {
        $hasExtended = isset($tableCols['purchase_cost'], $tableCols['unit']);
        $candidateCols = $hasExtended ? self::EXTENDED_INSERT_COLUMNS : self::STANDARD_INSERT_COLUMNS;
        $columns = array_values(array_filter($candidateCols, static fn(string $c): bool => isset($tableCols[$c])));
        foreach (array_keys($tableCols) as $extraCol) {
            if ($extraCol !== 'id' && !in_array($extraCol, $columns, true)
                && SqlIdentifierValidator::isValid($extraCol)
            ) {
                $columns[] = $extraCol;
            }
        }
        $colList = implode(', ', array_map(SqlIdentifierValidator::quote(...), $columns));
        $tsExpr = $this->resolveTimestampExpr($pdo);

        $sortOrder = 10;
        foreach (array_chunk($items, 50) as $chunk) {
            $rowPlaceholders = [];
            $params = [];
            foreach ($chunk as $idx => $item) {
                $meta = ['idx' => $idx, 'recordId' => $recordId, 'owner' => $owner, 'sortOrder' => $sortOrder];
                $rowPlaceholders[] = $this->buildItemRowPlaceholders($item, $columns, $meta, $tsExpr, $params);
                $sortOrder += 10;
            }

            $sql = "INSERT INTO {$quotedTable} ({$colList}) VALUES " . implode(', ', $rowPlaceholders);
            $stmt = $pdo->prepare($sql);
            foreach ($params as $paramKey => $val) {
                $stmt->bindValue($paramKey, $val, $this->resolveParamType($val));
            }
            $stmt->execute();
        }
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $columns
     * @param array{idx: int, recordId: int, owner: int, sortOrder: int} $meta
     * @param array<string, mixed> $params
     */
    private function buildItemRowPlaceholders(
        array $item, array $columns, array $meta, string $tsExpr, array &$params
    ): string {
        $placeholders = [];
        $prefix = ":r{$meta['idx']}_";
        foreach ($columns as $col) {
            if ($col === 'created_at' || $col === 'updated_at') {
                $placeholders[] = $tsExpr;
                continue;
            }
            $pName = $prefix . $col;
            $placeholders[] = $pName;
            $params[$pName] = $this->resolveItemColumnValue(
                $col, $item, $meta['recordId'], $meta['owner'], $meta['sortOrder']
            );
        }

        return '(' . implode(', ', $placeholders) . ')';
    }

    private function resolveParamType(mixed $val): int
    {
        return match (true) {
            is_int($val) => PDO::PARAM_INT, $val === null => PDO::PARAM_NULL, default => PDO::PARAM_STR,
        };
    }

    /** @param array<int, array<string, mixed>> $items */
    private function syncParentRecordTotals(PDO $pdo, string $lineItemsTable, int $recordId, array $items): void
    {
        $parentTable = (string) preg_replace('/_line_items$/', '_records', $lineItemsTable);
        $parentCols = $parentTable !== $lineItemsTable ? array_flip($this->getTableColumns($parentTable)) : [];
        if (!isset($parentCols['subtotal'], $parentCols['grand_total'])) {
            return;
        }

        [$subtotalUnits, $taxUnits, $discountUnits, $grandUnits] = [0, 0, 0, 0];
        foreach ($items as $item) {
            $subtotalUnits += self::toScaledDecimalUnits($item['net_amount'] ?? 0);
            $taxUnits += self::toScaledDecimalUnits($item['tax_amount'] ?? 0);
            $discountUnits += self::toScaledDecimalUnits($item['discount_amount'] ?? 0);
            $grandUnits += self::toScaledDecimalUnits($item['gross_amount'] ?? 0);
        }

        $grandFormatted = self::formatScaledUnits($grandUnits);
        $setParts = ['`subtotal` = :subtotal', '`grand_total` = :grand_total'];
        $params = [':subtotal' => self::formatScaledUnits($subtotalUnits), ':grand_total' => $grandFormatted];
        if (isset($parentCols['tax_total'])) {
            $setParts[] = '`tax_total` = :tax_total';
            $params[':tax_total'] = self::formatScaledUnits($taxUnits);
        }
        if (isset($parentCols['discount_total'])) {
            $setParts[] = '`discount_total` = :discount_total';
            $params[':discount_total'] = self::formatScaledUnits($discountUnits);
        }
        if (isset($parentCols['remaining_amount'])) {
            $maxFn = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'MAX' : 'GREATEST';
            $paidExpr = isset($parentCols['paid_amount']) ? 'COALESCE(`paid_amount`, 0)' : '0';
            $advExpr = isset($parentCols['advance_deducted_gross']) ? ' - COALESCE(`advance_deducted_gross`, 0)' : '';
            $setParts[] = "`remaining_amount` = {$maxFn}(0, :grand_total_rem - {$paidExpr}{$advExpr})";
            $params[':grand_total_rem'] = $grandFormatted;
        }
        if (isset($parentCols['updated_at'])) {
            $setParts[] = '`updated_at` = ' . $this->resolveTimestampExpr($pdo);
        }

        $sql = "UPDATE {$this->quoteSafeIdentifier($parentTable)} SET " . implode(', ', $setParts)
            . ' WHERE `id` = :record_id';
        $stmt = $pdo->prepare($sql);
        foreach ($params as $pKey => $pVal) {
            $stmt->bindValue($pKey, $pVal, PDO::PARAM_STR);
        }
        $stmt->bindValue(self::PARAM_RECORD_ID, $recordId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Converts numeric/string monetary input into exact 10^-4 integer units without binary float drift. */
    private static function toScaledDecimalUnits(mixed $value): int
    {
        if ($value === null || $value === '' || is_int($value)) {
            return is_int($value) ? $value * self::DECIMAL_SCALE_FACTOR : 0;
        }
        $str = is_float($value) ? sprintf('%.4F', $value) : trim((string) $value);
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $str, $m) !== 1) {
            return is_numeric($str) ? (int) round((float) $str * self::DECIMAL_SCALE_FACTOR) : 0;
        }
        $sign = $m[1] === '-' ? -1 : 1;
        $fracPadded = str_pad(substr($m[3] ?? '', 0, 5), 5, '0');
        $frac4 = (int) substr($fracPadded, 0, 4) + ((int) $fracPadded[4] >= 5 ? 1 : 0);

        return $sign * (((int) $m[2] * self::DECIMAL_SCALE_FACTOR) + $frac4);
    }

    /** Rounds exact 10^-4 integer units half-away-from-zero to a 2-decimal monetary string. */
    private static function formatScaledUnits(int $scaledUnits): string
    {
        $sign = $scaledUnits < 0 ? '-' : '';
        $cents = intdiv(abs($scaledUnits) + 50, 100);

        return sprintf('%s%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }

    /** @param array<string, mixed> $item */
    private function resolveItemColumnValue(
        string $col, array $item, int $recordId, int $owner, int $sortOrder
    ): mixed {
        return match ($col) {
            'record_id'              => $recordId,
            'item_id'                => !empty($item['item_id']) ? (int) $item['item_id'] : null,
            'sort_order'             => (int) ($item['sort_order'] ?? $sortOrder),
            'item_name'              => (string) ($item['item_name'] ?? ''),
            'quantity'               => (float) ($item['quantity'] ?? 1.0),
            'unit_price'             => (float) ($item['unit_price'] ?? 0.0),
            'discount_percent'       => (float) ($item['discount_percent'] ?? 0.0),
            'discount_amount'        => (float) ($item['discount_amount'] ?? 0.0),
            'net_amount'             => (float) ($item['net_amount'] ?? 0.0),
            'tax_percent'            => (float) ($item['tax_percent'] ?? 0.0),
            'tax_amount'             => (float) ($item['tax_amount'] ?? 0.0),
            'gross_amount'           => (float) ($item['gross_amount'] ?? 0.0),
            'comment'                => ($item['comment'] ?? '') !== '' ? (string) $item['comment'] : null,
            'line_uuid'              => self::resolveOrGenerateLineUuid($item['line_uuid'] ?? null),
            'created_by', 'owner'    => $owner,
            'group_name'             => ($item['group_name'] ?? '') !== '' ? (string) $item['group_name'] : null,
            'item_type'              => (string) ($item['item_type'] ?? 'product'),
            'unit'                   => (string) ($item['unit'] ?? self::DEFAULT_UNIT),
            'quantity_format'        => (string) ($item['quantity_format'] ?? 'decimal_2'),
            'price_after_discount'   => (float) ($item['price_after_discount'] ?? 0.0),
            'purchase_cost'          => (float) ($item['purchase_cost'] ?? 0.0),
            'margin_percent'         => (float) ($item['margin_percent'] ?? 0.0),
            'margin_amount'          => (float) ($item['margin_amount'] ?? 0.0),
            'calculation_basis'      => (string) ($item['calculation_basis'] ?? 'net'),
            'is_mpp_annex15'         => !empty($item['is_mpp_annex15']) ? 1 : 0,
            'exchange_rate'          => (float) ($item['exchange_rate'] ?? 1.0),
            'unit_price_gross', 'paid_amount', 'settled_cost_net' => (float) ($item[$col] ?? 0.0),
            'currency'               => (string) ($item['currency'] ?? ''),
            'currency_rate_date'     => self::strOrNull($item['currency_rate_date'] ?? null),
            'currency_table_no'      => self::strOrNull($item['currency_table_no'] ?? null),
            'discount_mode'          => (string) ($item['discount_mode'] ?? 'individual'),
            'discount_type'          => (string) ($item['discount_type'] ?? 'percentage'),
            'discount_snapshot_json' => $this->formatSnapshotJson($item['discount_snapshot_json'] ?? null),
            'tax_mode'               => (string) ($item['tax_mode'] ?? 'individual'),
            'tax_rate_id'            => !empty($item['tax_rate_id']) ? (int) $item['tax_rate_id'] : null,
            'tax_code'               => !empty($item['tax_code']) ? (string) $item['tax_code'] : '',
            default                  => array_key_exists($col, $item)
                ? $this->formatCustomColumnValue($item[$col])
                : null,
        };
    }

    private function formatCustomColumnValue(mixed $val): mixed
    {
        if ($val === null || $val === '') {
            return null;
        }
        return (is_int($val) || is_float($val) || is_string($val))
            ? $val
            : (string) json_encode($val, JSON_UNESCAPED_UNICODE);
    }

    private static function strOrNull(mixed $val): ?string { return !empty($val) ? (string) $val : null; }

    private static function resolveOrGenerateLineUuid(mixed $existing): string
    {
        $trimmed = is_string($existing) ? trim($existing) : '';
        if ($trimmed !== '' && strlen($trimmed) <= 50) {
            return $trimmed;
        }
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function formatSnapshotJson(mixed $val): ?string
    {
        if (empty($val)) {
            return null;
        }
        return is_string($val) ? $val : (string) json_encode($val);
    }

    private function resolveTimestampExpr(PDO $pdo): string
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'CURRENT_TIMESTAMP(6)';
    }

    /** {@inheritdoc} */
    public function getRecordItems(string $t, int $recordId): array { return $this->findItems($t, $recordId); }

    /** {@inheritdoc} */
    public function deleteItem(string $lineItemsTable, int $itemId, ?int $recordId = null): bool
    {
        $quotedTable = $this->quoteSafeIdentifier($lineItemsTable);
        if ($this->getTableColumns($lineItemsTable) === []) {
            return false;
        }
        $hasRec = $recordId !== null && $recordId > 0;
        $sql = $hasRec
            ? "DELETE FROM {$quotedTable} WHERE `id` = :id AND `record_id` = :recordId"
            : "DELETE FROM {$quotedTable} WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $itemId, PDO::PARAM_INT);
        if ($hasRec) {
            $stmt->bindValue(':recordId', $recordId, PDO::PARAM_INT);
        }
        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    private function quoteSafeIdentifier(string $name): string
    {
        if (!SqlIdentifierValidator::isValid($name)) {
            throw new InvalidArgumentException("Invalid table identifier: {$name}");
        }
        return SqlIdentifierValidator::quote($name);
    }
}
