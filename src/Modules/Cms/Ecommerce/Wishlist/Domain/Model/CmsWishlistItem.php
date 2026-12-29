<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Wishlist\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;

/**
 * Domain model representing a single customer-saved storefront wishlist entry.
 *
 * @package App\Modules\Cms\Ecommerce\Wishlist\Domain\Model
 */
final readonly class CmsWishlistItem
{
    public function __construct(
        public int $id,
        public int $customerId,
        public int $productId,
        public int $variantId,
        public string $createdAt,
        public ?Product $product = null,
    ) {
    }

    /**
     * Serializes wishlist entry and associated catalog product summary for REST API responses.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $payload = [
            'id'         => $this->id,
            'product_id' => $this->productId,
            'variant_id' => $this->variantId,
            'created_at' => $this->createdAt,
        ];

        if ($this->product !== null) {
            $payload['product'] = [
                'id'                => $this->product->id,
                'product_name'      => $this->product->productName,
                'slug'              => $this->product->slug,
                'sku'               => $this->product->sku,
                'sales_price_gross' => $this->product->salesPriceGross,
                'sales_price_net'   => $this->product->salesPriceNet,
                'currency'          => $this->product->currency,
                'unit'              => $this->product->unit,
                'thumbnail_url'     => $this->product->primaryImageUrl(),
                'stock_quantity'    => $this->product->stockQuantity,
                'has_variants'      => $this->product->hasVariants,
                'is_available'      => $this->product->isAvailableForSale(),
            ];
        }

        return $payload;
    }
}
