<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;

/**
 * Admin Menu Tree Partitioner Contract.
 *
 * @package App\Modules\Panel\System\Menu\Application\Service
 */
interface AdminMenuTreePartitionerInterface
{
    /**
     * Partitions filtered menu tree into distinct Platform and Tenant/User sections.
     *
     * @param list<MenuItem> $tree Filtered input menu tree.
     * @return list<MenuItem> Partitioned menu tree with Platform and Tenant/User headers.
     */
    public function partition(array $tree): array;
}
