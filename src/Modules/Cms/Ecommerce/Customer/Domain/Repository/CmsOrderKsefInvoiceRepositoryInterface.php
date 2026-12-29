<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for synchronized KSeF FA(3) invoice metadata on storefront orders.
 */
interface CmsOrderKsefInvoiceRepositoryInterface
{
    /**
     * Fetches the latest active synchronized invoice and KSeF reference metadata for a storefront order.
     *
     * @return array{ksef_number: string, invoice_number: string}
     */
    public function findSyncedInvoiceMetadata(int $orderId): array;

    /**
     * Resolves synchronized KSeF reference number for an order and backfills the order record if still empty.
     */
    public function syncIssuedOrderKsefReference(int $orderId): string;

    /**
     * Checks whether the storefront tier settings table is provisioned in the underlying persistence schema.
     */
    public function hasStorefrontSettingsTable(): bool;
}
