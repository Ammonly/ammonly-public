<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;

/**
 * Menu Repository Contract Interface.
 *
 * Decouples domain logic from specific SQL database persistence implementation for menu items.
 *
 * @package App\Modules\Panel\System\Menu\Domain\Repository
 */
interface MenuRepositoryInterface
{
    /**
     * Fetches all active root menu items as a nested tree hierarchy array.
     *
     * @param string|null $profile Optional application profile ('admin' or 'user').
     * @return array<int, MenuItem> Root menu items with populated children.
     */
    public function getActiveMenuTree(?string $profile = null): array;
}
