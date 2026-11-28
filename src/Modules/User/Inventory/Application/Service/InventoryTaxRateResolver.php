<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Inventory\Infrastructure\Repository\SqlInventoryCatalogRepository;
use PDO;

/**
 * Resolves allowed tax rates assigned to products, services, or digitals for inventory line-item selection.
 */
final readonly class InventoryTaxRateResolver
{
    private SqlInventoryCatalogRepository $catalogRepo;

    public function __construct(
        private ?PDO $pdo = null,
        ?SqlInventoryCatalogRepository $catalogRepo = null,
    ) {
        $this->catalogRepo = $catalogRepo ?? new SqlInventoryCatalogRepository($this->pdo);
    }

    /**
     * Loads active allowed tax rates assigned to an inventory item.
     *
     * @param string $type   Item type ('product', 'service', or 'digital').
     * @param int    $itemId Item record ID.
     * @return list<array{id: int, tax_code: string, tax_name: string, rate_percent: float}>
     */
    public function loadAllowedTaxRates(string $type, int $itemId): array
    {
        if ($itemId <= 0) {
            return [];
        }

        return $this->catalogRepo->fetchAllowedItemTaxRates($type, $itemId);
    }
}
