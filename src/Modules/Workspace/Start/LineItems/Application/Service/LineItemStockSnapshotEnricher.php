<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Batch-enriches document line items with catalog `stock_quantity` and `min_stock_level` snapshots (zero N+1).
 */
final readonly class LineItemStockSnapshotEnricher
{
    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $preloadedCatalog
     * @param array<string, mixed>       $features
     * @return list<array<string, mixed>>
     */
    public static function enrich(
        array $items,
        array $preloadedCatalog,
        LineItemCatalogProvider $catalogProvider,
        array $features,
        ?PermissionContext $actorContext,
        ?PermissionGuard $guard,
    ): array {
        if ($items === []) {
            return [];
        }
        $source = $preloadedCatalog !== []
            ? $preloadedCatalog
            : $catalogProvider->getCatalogItems(
                (bool) ($features['products'] ?? true),
                (bool) ($features['services'] ?? true),
                (bool) ($features['digitals'] ?? true),
                $actorContext,
                $guard
            );

        $stockByKey = [];
        foreach ($source as $cat) {
            $cid = (int) ($cat['id'] ?? 0);
            if ($cid > 0) {
                $key = strtolower((string) ($cat['type'] ?? 'product')) . ':' . $cid;
                $stockByKey[$key] = [
                    'stock' => (float) ($cat['stock_quantity'] ?? 0.0),
                    'min'   => (float) ($cat['min_stock_level'] ?? 0.0),
                ];
            }
        }
        foreach ($items as &$row) {
            $iid = (int) ($row['item_id'] ?? 0);
            $key = strtolower(trim((string) ($row['item_type'] ?? 'product'))) . ':' . $iid;
            if ($iid > 0 && isset($stockByKey[$key])) {
                $row['stock_quantity'] = $stockByKey[$key]['stock'];
                $row['min_stock_level'] = $stockByKey[$key]['min'];
            }
        }
        unset($row);

        return $items;
    }
}
