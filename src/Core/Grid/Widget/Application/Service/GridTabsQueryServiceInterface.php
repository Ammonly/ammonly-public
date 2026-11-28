<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Domain\Model\GridTabDto;

/**
 * Contract for querying unified Grid and Dashboard tabs.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
interface GridTabsQueryServiceInterface
{
    /**
     * Retrieves all accessible grid tabs for the given active module and context.
     *
     * @param string $activeModuleName Currently active module name (e.g. 'dashboard' or 'contacts').
     * @param PermissionContext $context Security and actor context.
     * @param string $contextView Either 'dashboard' or 'grid' to adjust tab links.
     * @return list<GridTabDto> Ordered list of tabs.
     */
    public function getGridTabs(
        string $activeModuleName,
        PermissionContext $context,
        string $contextView = 'grid'
    ): array;
}
