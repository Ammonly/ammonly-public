<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\WarehouseDocumentStatus;
use InvalidArgumentException;

/**
 * Immutable 4-decimal scaled stock delta for a single `(item_type, item_id)` pair.
 */
final readonly class StockItemDelta
{
    public const int SCALE_FACTOR = 10000;

    public function __construct(
        public CatalogStockItemType $itemType,
        public int $itemId,
        public int $scaledQtyDelta,
        public int $scaledAcceptedDelta,
        public int $scaledReservedDelta,
    ) {
        if ($this->itemId <= 0) {
            throw new InvalidArgumentException('Catalog item ID must be greater than zero.');
        }
    }

    public function isNonZero(): bool
    {
        return $this->scaledQtyDelta !== 0
            || $this->scaledAcceptedDelta !== 0
            || $this->scaledReservedDelta !== 0;
    }

    public function formattedQtyDelta(): string
    {
        return self::formatScaledUnits($this->scaledQtyDelta);
    }

    public static function toScaledUnits(int|float|string $value): int
    {
        $num = is_numeric($value) ? (float) $value : 0.0;

        return (int) round($num * self::SCALE_FACTOR, 0);
    }

    public static function formatScaledUnits(int $scaledUnits): string
    {
        $sign = $scaledUnits < 0 ? '-' : '';
        $abs = abs($scaledUnits);
        $whole = intdiv($abs, self::SCALE_FACTOR);
        $frac = $abs % self::SCALE_FACTOR;

        return sprintf('%s%d.%04d', $sign, $whole, $frac);
    }

    /**
     * Aggregates document lines per `(item_type, item_id)` and sorts deterministically ascending
     * to prevent AB-BA row-lock deadlocks under concurrent multi-line postings.
     *
     * @param list<array<string, mixed>> $lines
     * @return array{deltas: list<self>, errors: array<string, string>}
     */
    public static function buildSortedTransitionDeltas(
        array $lines,
        int $direction,
        string $fromStatus,
        string $toStatus,
    ): array {
        $dTotal = WarehouseDocumentStatus::stockWeight($toStatus)
            - WarehouseDocumentStatus::stockWeight($fromStatus);
        $dAcc = WarehouseDocumentStatus::acceptedWeight($toStatus)
            - WarehouseDocumentStatus::acceptedWeight($fromStatus);
        $dRes = WarehouseDocumentStatus::reservedWeight($toStatus)
            - WarehouseDocumentStatus::reservedWeight($fromStatus);
        if ($dTotal === 0 && $dAcc === 0 && $dRes === 0) {
            return ['deltas' => [], 'errors' => []];
        }

        [$groupedUnits, $typesByKey, $idsByKey, $lineErr] = self::groupValidatedLines($lines);
        if ($lineErr !== null) {
            return ['deltas' => [], 'errors' => ['items' => $lineErr]];
        }

        ksort($groupedUnits, SORT_STRING);
        $sign = $direction >= 0 ? 1 : -1;
        $deltas = [];
        foreach ($groupedUnits as $key => $units) {
            $delta = new self(
                itemType: $typesByKey[$key],
                itemId: $idsByKey[$key],
                scaledQtyDelta: $dTotal * $sign * $units,
                scaledAcceptedDelta: $dAcc * $sign * $units,
                scaledReservedDelta: $dRes * $sign * $units,
            );
            if ($delta->isNonZero()) {
                $deltas[] = $delta;
            }
        }

        return ['deltas' => $deltas, 'errors' => []];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array{
     *     0: array<string, int>,
     *     1: array<string, CatalogStockItemType>,
     *     2: array<string, int>,
     *     3: ?string
     * }
     */
    private static function groupValidatedLines(array $lines): array
    {
        if ($lines === []) {
            return [[], [], [], 'At least one catalog item is required to reserve or accept a document.'];
        }
        $grouped = [];
        $types = [];
        $ids = [];
        $err = null;
        foreach ($lines as $idx => $line) {
            $rowNo = $idx + 1;
            $type = CatalogStockItemType::tryFromNormalized((string) ($line['item_type'] ?? 'product'));
            $itemId = (int) ($line['item_id'] ?? 0);
            $qtyUnits = self::toScaledUnits((string) ($line['quantity'] ?? '0'));
            if ($type === null || $itemId <= 0) {
                $err = "Line #{$rowNo} must reference a catalog product, service, or digital item.";
                break;
            }
            if ($qtyUnits <= 0) {
                $err = "Line #{$rowNo} quantity must be strictly positive (> 0).";
                break;
            }
            $key = $type->value . ':' . sprintf('%010d', $itemId);
            $grouped[$key] = ($grouped[$key] ?? 0) + $qtyUnits;
            $types[$key] = $type;
            $ids[$key] = $itemId;
        }

        return [$grouped, $types, $ids, $err];
    }
}
