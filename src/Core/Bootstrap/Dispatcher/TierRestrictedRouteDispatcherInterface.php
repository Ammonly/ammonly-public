<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Optional contract for domain route dispatchers declaring central tier requirements per path.
 */
interface TierRestrictedRouteDispatcherInterface extends ModuleRouteDispatcherInterface
{
    /**
     * Returns a declarative tier requirement for `$path`, or `null` when unrestricted at tier level.
     */
    public function resolveTierRequirement(string $path): ?TierRouteRequirement;
}
