<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain entity representing an IT hardware vendor, manufacturer, or brand in Storefront.
 *
 * @package App\Modules\Shop\Catalog\Domain\Model
 */
final class ShopSupplier
{
    /**
     * @param int     $id
     * @param string  $name
     * @param string  $slug
     * @param ?string $logoUrl
     * @param ?string $website
     * @param ?string $description
     * @param bool    $isPublic
     * @param int     $sortOrder
     * @param ?int    $crmSupplierId
     * @param int     $productsCount
     * @param int     $servicesCount
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public ?string $logoUrl = null,
        public ?string $website = null,
        public ?string $description = null,
        public bool $isPublic = true,
        public int $sortOrder = 0,
        public ?int $crmSupplierId = null,
        public int $productsCount = 0,
        public int $servicesCount = 0
    ) {
    }

    public function totalItemsCount(): int
    {
        return $this->productsCount + $this->servicesCount;
    }
}
