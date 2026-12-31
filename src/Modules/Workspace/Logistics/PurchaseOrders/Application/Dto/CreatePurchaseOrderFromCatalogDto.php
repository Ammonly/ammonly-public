<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\PurchaseOrders\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request body DTO for `POST /api/v1/logistics/purchase-orders/from-catalog`.
 */
final readonly class CreatePurchaseOrderFromCatalogDto
{
    /**
     * @param array<int|string, mixed> $items
     */
    public function __construct(
        #[Data('catalog_module')]
        #[Required]
        #[In(['products', 'services', 'digitals'])]
        public string $catalogModule = 'products',
        #[Data('warehouse_id')]
        #[Required]
        #[Integer(min: 1, max: 2_147_483_647)]
        public int|string $warehouseId = 0,
        #[Data('grouping_mode')]
        #[In(['group_by_supplier', 'split_by_supplier'], skipOnEmpty: new WhenEmpty())]
        public ?string $groupingMode = 'group_by_supplier',
        #[Data('supplier_id')]
        #[Integer(min: 1, max: 2_147_483_647, skipOnEmpty: new WhenEmpty())]
        public int|string|null $supplierId = null,
        #[Data('expected_delivery_date')]
        #[Regex('/^\d{4}-\d{2}-\d{2}$/', skipOnEmpty: new WhenEmpty())]
        public ?string $expectedDeliveryDate = null,
        #[Data('subject')]
        #[Length(max: 255, skipOnEmpty: new WhenEmpty())]
        public ?string $subject = null,
        #[Data('notes')]
        #[Length(max: 4000, skipOnEmpty: new WhenEmpty())]
        public ?string $notes = null,
        #[Data('items')]
        #[Required]
        #[Count(min: 1, max: 200)]
        public array $items = [],
    ) {
    }

    public function resolvedWarehouseId(): int
    {
        return max(0, (int) $this->warehouseId);
    }

    public function resolvedGroupingMode(): string
    {
        $raw = strtolower(trim((string) ($this->groupingMode ?? 'group_by_supplier')));

        return $raw === 'split_by_supplier' ? 'split_by_supplier' : 'group_by_supplier';
    }

    public function resolvedSupplierId(): ?int
    {
        return is_numeric($this->supplierId) && (int) $this->supplierId > 0
            ? (int) $this->supplierId
            : null;
    }

    /**
     * @return list<array{
     *     id: int,
     *     quantity: float,
     *     unit_price: float|null,
     *     supplier_id: int|null,
     *     group_name: string|null
     * }>
     */
    public function normalizedItems(): array
    {
        $result = [];
        foreach ($this->items as $idx => $entry) {
            $result[] = $this->normalizeSingleItem($idx, $entry);
        }

        return $result;
    }

    /**
     * @return array{id: int, quantity: float, unit_price: float|null, supplier_id: int|null, group_name: string|null}
     */
    private function normalizeSingleItem(int|string $idx, mixed $entry): array
    {
        if (!is_array($entry)) {
            throw new ValidationException(["items.{$idx}" => 'Each catalog reorder entry must be an object.']);
        }
        $id = is_numeric($entry['id'] ?? null) ? (int) $entry['id'] : 0;
        $qty = is_numeric($entry['quantity'] ?? null) ? (float) $entry['quantity'] : 0.0;
        if ($id <= 0 || !is_finite($qty) || $qty <= 0.0 || $qty > 1_000_000_000.0) {
            throw new ValidationException([
                "items.{$idx}.quantity" => 'Item ID and positive order quantity are required.',
            ]);
        }

        return [
            'id'          => $id,
            'quantity'    => round($qty, 4),
            'unit_price'  => $this->parseOptionalUnitPrice($idx, $entry['unit_price'] ?? null),
            'supplier_id' => $this->parseOptionalPositiveInt($entry['supplier_id'] ?? null),
            'group_name'  => $this->parseOptionalGroupName($entry['group_name'] ?? null),
        ];
    }

    private function parseOptionalUnitPrice(int|string $idx, mixed $rawPrice): ?float
    {
        if ($rawPrice === null || $rawPrice === '') {
            return null;
        }
        $parsed = is_numeric($rawPrice) ? (float) $rawPrice : -1.0;
        if (!is_finite($parsed) || $parsed < 0.0 || $parsed > 1_000_000_000.0) {
            throw new ValidationException(["items.{$idx}.unit_price" => 'Unit price must be non-negative.']);
        }

        return $parsed;
    }

    private function parseOptionalPositiveInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function parseOptionalGroupName(mixed $rawGroup): ?string
    {
        if (!is_string($rawGroup)) {
            return null;
        }
        $trimmed = mb_substr(trim($rawGroup), 0, 128);

        return $trimmed !== '' ? $trimmed : null;
    }
}
