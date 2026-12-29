<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for adding items to customer shopping cart.
 *
 * Validated strictly via Yii3 Validator and Hydrator pipeline.
 *
 * @package App\Modules\Cms\Ecommerce\Cart\Application\DTO
 */
final class CmsAddToCartRequestDto
{
    public int $itemId = 0;
    public int $productId = 0;
    public int $serviceId = 0;
    public ?int $variantId = null;
    public int $quantity = 1;
    public string $itemType = 'product';
    /** @var array<string, string> */
    public array $cpqOptions = [];

    /**
     * @param array<string, mixed> $cpqOptions
     */
    public function __construct(
        int|string $itemId = 0,
        int|string $productId = 0,
        int|string $serviceId = 0,
        int|string|null $variantId = null,
        int|string $quantity = 1,
        string $itemType = 'product',
        array $cpqOptions = []
    ) {
        $rawItem = is_numeric($itemId) ? (int) $itemId : 0;
        $rawProd = is_numeric($productId) ? (int) $productId : 0;
        $this->itemId = $rawItem > 0 ? $rawItem : $rawProd;
        $this->productId = $rawProd > 0 ? $rawProd : $this->itemId;
        $this->serviceId = is_numeric($serviceId) ? (int) $serviceId : 0;
        $this->variantId = is_numeric($variantId) ? (int) $variantId : null;
        $intQty = is_numeric($quantity) ? (int) $quantity : 1;
        $this->quantity = max(1, min(99, $intQty));
        $resolvedType = in_array($itemType, ['product', 'service'], true) ? $itemType : 'product';
        if ($this->serviceId > 0 && $this->productId === 0 && $itemType === 'product') {
            $resolvedType = 'service';
        }
        $this->itemType = $resolvedType;
        $this->cpqOptions = self::sanitizeCpqOptions($cpqOptions);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    private static function sanitizeCpqOptions(array $raw): array
    {
        $clean = [];
        foreach (array_slice($raw, 0, 16, true) as $k => $v) {
            $key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $k) ?? '';
            $val = is_scalar($v) ? substr(trim((string) $v), 0, 255) : '';
            if ($key !== '' && $val !== '') {
                $clean[$key] = $val;
            }
        }
        return $clean;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'item_id'    => $this->itemId,
            'product_id' => $this->productId,
            'service_id' => $this->serviceId,
            'variant_id' => $this->variantId,
            'item_type'  => $this->itemType,
            default      => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'service_id') {
            $this->serviceId = is_numeric($value) ? (int) $value : 0;
            if ($this->serviceId > 0 && $this->productId === 0) {
                $this->itemType = 'service';
            }
            return;
        }
        match ($name) {
            'item_id'     => $this->itemId = is_numeric($value) ? (int) $value : 0,
            'product_id'  => $this->productId = is_numeric($value) ? (int) $value : 0,
            'variant_id'  => $this->variantId = is_numeric($value) ? (int) $value : null,
            'item_type'   => $this->itemType = in_array($value, ['product', 'service'], true)
                ? (string) $value
                : 'product',
            'cpq_options' => $this->cpqOptions = is_array($value) ? self::sanitizeCpqOptions($value) : [],
            default       => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['item_id', 'product_id', 'service_id', 'variant_id', 'item_type', 'cpq_options'], true);
    }

    public function getItemId(): int
    {
        if ($this->serviceId > 0) {
            return $this->serviceId;
        }
        if ($this->productId > 0) {
            return $this->productId;
        }
        return $this->itemId;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawItem = $data['item_id'] ?? ($data['itemId'] ?? 0);
        $rawProd = $data['product_id'] ?? ($data['productId'] ?? 0);
        $rawServ = $data['service_id'] ?? ($data['serviceId'] ?? 0);
        $rawVar = $data['variant_id'] ?? ($data['variantId'] ?? null);
        $rawQty = $data['quantity'] ?? 1;
        $rawType = (string) ($data['item_type'] ?? ($data['itemType'] ?? 'product'));
        $rawCpq = $data['cpq_options'] ?? ($data['cpqOptions'] ?? []);

        return new self(
            itemId: is_numeric($rawItem) ? (int) $rawItem : 0,
            productId: is_numeric($rawProd) ? (int) $rawProd : 0,
            serviceId: is_numeric($rawServ) ? (int) $rawServ : 0,
            variantId: is_numeric($rawVar) ? (int) $rawVar : null,
            quantity: is_numeric($rawQty) ? (int) $rawQty : 1,
            itemType: $rawType,
            cpqOptions: is_array($rawCpq) ? $rawCpq : []
        );
    }
}
