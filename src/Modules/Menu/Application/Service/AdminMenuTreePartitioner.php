<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Menu\Domain\Model\MenuItem;

/**
 * Normalizes top-level navigation trees loaded from `*_core_menu_records` without hardcoded routes.
 */
final readonly class AdminMenuTreePartitioner implements AdminMenuTreePartitionerInterface
{
    /**
     * Ensures non-empty uncategorized menu trees are wrapped under a single root header
     * while preserving database-driven headers and categories verbatim.
     *
     * @param list<MenuItem> $tree Filtered input menu tree from `*_core_menu_records`.
     * @return list<MenuItem> Normalized menu tree.
     */
    public function partition(array $tree): array
    {
        if ($tree === []) {
            return [];
        }

        foreach ($tree as $item) {
            if ($item->getType() === 'header' || $item->getType() === 'category') {
                return $tree;
            }
        }

        $rootHeader = new MenuItem(null, null, 'header', 'Panel', null, 'bi bi-shield-lock', 10);
        foreach ($tree as $child) {
            $rootHeader->addChild($child);
        }

        return [$rootHeader];
    }
}
