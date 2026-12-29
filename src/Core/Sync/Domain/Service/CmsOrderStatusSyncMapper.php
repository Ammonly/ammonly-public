<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;

/**
 * Pure domain mapper translating order lifecycle statuses and categories between CRM (`orders`)
 * and Shop (`cms_orders`) using declarative `#1061 sync_profiles` `picklist_map` rules.
 */
final readonly class CmsOrderStatusSyncMapper
{
    private DeclarativeSyncCatalogReaderInterface $catalogReader;

    public function __construct(
        ?DeclarativeSyncCatalogReaderInterface $catalogReader = null,
    ) {
        $this->catalogReader = $catalogReader ?? new BootstrapSyncCatalogDefaults();
    }

    /**
     * Maps a CRM order status (plus `special_access` lifecycle state) to a canonical Shop order status.
     */
    public function mapCrmToShopStatus(
        string $crmOrderStatus,
        string $currentShopStatus = 'new',
        int $specialAccess = 1
    ): string {
        $map = $this->catalogReader->readPicklistMap(
            'workspace',
            'cms',
            'orders',
            'order_status',
            'source_to_target',
            'cms_orders'
        );
        $meta = $this->catalogReader->readModuleMetadata('workspace', 'cms', 'orders', 'cms_orders');
        $defaultShop = (string) ($meta['default_cms_status'] ?? ($meta['default_shop_status'] ?? 'new'));
        if ($specialAccess === 3) {
            return (string) (
                $meta['deleted_cms_status'] ?? ($meta['deleted_shop_status'] ?? ($map['cancelled'] ?? 'cancelled'))
            );
        }

        $normalizedCrm = strtolower(trim($crmOrderStatus));
        $normalizedCurrent = $this->normalizeShopStatus($currentShopStatus, $meta, $map, $defaultShop);
        $preserved = $this->resolvePreservedStatuses($normalizedCrm, $meta);
        $shouldPreserveCurrent = ($normalizedCrm === 'created' || !isset($map[$normalizedCrm]))
            && in_array($normalizedCurrent, $preserved, true);

        if ($shouldPreserveCurrent) {
            return $normalizedCurrent;
        }

        return (string) ($map[$normalizedCrm] ?? $defaultShop);
    }

    /**
     * Maps a Shop storefront order status (and payment status) to a canonical CRM Picklist #104 status.
     */
    public function mapShopToCrmStatus(string $shopStatus, string $paymentStatus = 'pending'): string
    {
        $map = $this->catalogReader->readPicklistMap(
            'workspace',
            'cms',
            'orders',
            'order_status',
            'target_to_source',
            'cms_orders'
        );
        $normalizedShop = strtolower(trim($shopStatus));
        $normalizedPayment = strtolower(trim($paymentStatus));

        if (($normalizedShop === '' || $normalizedShop === 'new') && $normalizedPayment === 'paid') {
            return (string) ($map['paid'] ?? 'in_progress');
        }
        if (isset($map[$normalizedShop])) {
            return (string) $map[$normalizedShop];
        }

        return $normalizedPayment === 'paid'
            ? (string) ($map['paid'] ?? 'in_progress')
            : (string) ($map['new'] ?? 'created');
    }

    /**
     * Resolves canonical CRM order category (Picklist #103: `products`, `services`, `mixed`).
     */
    public function resolveOrderCategory(bool $hasProducts, bool $hasServices): string
    {
        if ($hasProducts && $hasServices) {
            return 'mixed';
        }

        return ($hasServices && !$hasProducts) ? 'services' : 'products';
    }

    /**
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    private function resolvePreservedStatuses(string $normalizedCrm, array $meta): array
    {
        $resolved = null;
        $bySource = $meta['preserve_target_when_source'] ?? null;
        if (is_array($bySource)) {
            $fallback = array_is_list($bySource) ? $bySource : null;
            $candidate = $bySource[$normalizedCrm] ?? ($bySource['created'] ?? $fallback);
            $resolved = is_array($candidate) ? $candidate : null;
        }
        $resolved ??= is_array($meta['preserved_shop_statuses_on_created'] ?? null)
            ? $meta['preserved_shop_statuses_on_created']
            : ['confirmed', 'paid'];

        return array_values(array_map('strval', $resolved));
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $map
     */
    private function normalizeShopStatus(
        string $status,
        array $meta,
        array $map,
        string $defaultShop = 'new'
    ): string {
        $clean = strtolower(trim($status));
        $rawValid = $meta['valid_target_statuses'] ?? ($meta['valid_shop_statuses'] ?? null);
        $validStatuses = is_array($rawValid)
            ? array_map('strval', $rawValid)
            : array_values(array_unique($map));

        return in_array($clean, $validStatuses, true) ? $clean : $defaultShop;
    }
}
