<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical discriminator of the three stock-tracked catalog item modules in Workspace (`t2_`).
 */
enum CatalogStockItemType: string
{
    case Product = 'product';
    case Service = 'service';
    case Digital = 'digital';

    public static function tryFromNormalized(string $raw): ?self
    {
        $clean = strtolower(trim($raw));

        return match ($clean) {
            'product', 'products' => self::Product,
            'service', 'services' => self::Service,
            'digital', 'digitals' => self::Digital,
            default => null,
        };
    }

    public function moduleName(): string
    {
        return match ($this) {
            self::Product => 'products',
            self::Service => 'services',
            self::Digital => 'digitals',
        };
    }

    public function tableSuffix(): string
    {
        return match ($this) {
            self::Product => 'mod_products_records',
            self::Service => 'mod_services_records',
            self::Digital => 'mod_digitals_records',
        };
    }

    public function nameColumn(): string
    {
        return match ($this) {
            self::Product => 'product_name',
            self::Service => 'service_name',
            self::Digital => 'digital_name',
        };
    }

    public function numberColumn(): string
    {
        return match ($this) {
            self::Product => 'product_no',
            self::Service => 'service_no',
            self::Digital => 'digital_no',
        };
    }

    public function routeBase(): string
    {
        return match ($this) {
            self::Product => '/products',
            self::Service => '/services',
            self::Digital => '/digitals',
        };
    }

    /** @return list<string> */
    public static function catalogModuleNames(): array
    {
        return ['products', 'services', 'digitals'];
    }

    public static function tryFromCatalogModule(string $moduleName): ?self
    {
        return self::tryFromNormalized($moduleName);
    }
}
