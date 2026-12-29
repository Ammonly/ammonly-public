<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Menu Tree Builder Application Service Interface.
 *
 * Contract for compiling, filtering and serializing navigation menu trees.
 *
 * @package App\Modules\Panel\System\Menu\Application\Service
 */
interface MenuTreeBuilderInterface
{
    /**
     * Builds and filters active menu tree for current host, profile and user permissions.
     *
     * @param string $effectiveProfile Application profile ('admin' or 'user').
     * @return list<array<string, mixed>> Serialized menu tree structure.
     */
    public function buildMenuTree(string $effectiveProfile): array;
}
