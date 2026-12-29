<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Tier-aware module route index.
 *
 * Builds a route-to-module lookup map in which modules belonging to the active tier take precedence
 * over modules from other tiers sharing the same route (e.g. "/dashboard" registered per tier).
 *
 * @package App\Modules\Panel\System\Menu\Application\Service
 */
final class TierModuleRouteIndex
{
    /**
     * Indexes active modules by normalized route URL, preferring modules of the active tier.
     *
     * @param array<array-key, ModuleMetadata> $modules Active modules list.
     * @param AppTier                          $tier    Active tier context.
     * @return array<string, ModuleMetadata> Modules keyed by normalized route URL.
     */
    public static function build(array $modules, AppTier $tier): array
    {
        $index = [];
        foreach ($modules as $module) {
            $route = self::normalize($module->routeUrl);
            $current = $index[$route] ?? null;
            if ($current === null || self::shouldReplace($current, $module, $tier)) {
                $index[$route] = $module;
            }
        }

        return $index;
    }

    /**
     * Normalizes a route URL to a leading-slash form without trailing slash.
     *
     * @param string $routeUrl Raw route URL.
     * @return string Normalized route URL.
     */
    public static function normalize(string $routeUrl): string
    {
        return '/' . trim($routeUrl, '/');
    }

    /**
     * Decides whether a candidate module should replace the currently indexed module.
     *
     * @param ModuleMetadata $current   Currently indexed module.
     * @param ModuleMetadata $candidate Candidate module sharing the same route.
     * @param AppTier        $tier      Active tier context.
     * @return bool True when the candidate belongs to the active tier and the current one does not.
     */
    private static function shouldReplace(ModuleMetadata $current, ModuleMetadata $candidate, AppTier $tier): bool
    {
        return $candidate->getTier() === $tier && $current->getTier() !== $tier;
    }
}
