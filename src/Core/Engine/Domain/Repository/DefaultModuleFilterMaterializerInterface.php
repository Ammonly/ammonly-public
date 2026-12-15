<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Lazily materializes a module's default system filter row (`id > 0`) when a module has no seeded filter rows yet.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface DefaultModuleFilterMaterializerInterface
{
    /**
     * Returns an existing default filter ID (`> 0`) for the module or inserts a default public system filter row.
     */
    public function ensureDefaultModuleFilterId(int $moduleId, int $actorUserId = 1): int;
}
