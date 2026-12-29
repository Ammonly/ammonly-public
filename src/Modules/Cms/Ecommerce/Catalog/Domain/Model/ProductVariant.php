<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Represents a concrete purchasable variant (SKU) of an e-commerce product.
 *
 * Encapsulates attribute combinations (e.g. Size=M, Color=Navy), price overrides,
 * stock balances, and dedicated variant media.
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Domain\Model
 */
final class ProductVariant
{
    /**
     * @param int                   $id
     * @param int                   $productId
     * @param string                $variantSku
     * @param string                $variantName
     * @param array<string, string> $attributes
     * @param ?float                $priceOverrideGross
     * @param ?float                $priceOverrideNet
     * @param int                   $stockQuantity
     * @param ?float                $weightKg
     * @param ?string               $barcode
     * @param ?string               $thumbnailUrl
     * @param bool                  $isActive
     */
    public function __construct(
        public int $id,
        public int $productId,
        public string $variantSku,
        public string $variantName,
        public array $attributes,
        public ?float $priceOverrideGross = null,
        public ?float $priceOverrideNet = null,
        public int $stockQuantity = 50,
        public ?float $weightKg = null,
        public ?string $barcode = null,
        public ?string $thumbnailUrl = null,
        public bool $isActive = true
    ) {
    }

    /**
     * Checks if this variant satisfies given key-value attribute criteria.
     *
     * @param array<string, string> $criteria Map of attributes to test.
     * @return bool True if all criteria match case-insensitively.
     */
    public function matchesAttributes(array $criteria): bool
    {
        foreach ($criteria as $key => $val) {
            $normalizedKey = strtolower(trim($key));
            $normalizedVal = strtolower(trim((string) $val));

            $found = false;
            foreach ($this->attributes as $attrKey => $attrVal) {
                if (strtolower(trim($attrKey)) === $normalizedKey) {
                    if (strtolower(trim((string) $attrVal)) === $normalizedVal) {
                        $found = true;
                        break;
                    }
                    return false;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks if this variant is available for online purchase (simple boolean availability).
     */
    public function isAvailableForSale(): bool
    {
        return $this->isActive;
    }

    /**
     * Checks if this variant is active AND has a positive warehouse stock balance.
     *
     * Variant-level stock is tracked (catalog `in_stock` filter, back-in-stock alerts), so a zero or negative
     * balance must never be reported as purchasable stock.
     */
    public function isInStock(): bool
    {
        return $this->isActive && $this->stockQuantity > 0;
    }
}
