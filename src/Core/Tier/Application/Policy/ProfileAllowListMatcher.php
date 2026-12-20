<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Single source of truth for matching module/extension `profiles` / `allowed_profiles` lists.
 */
final readonly class ProfileAllowListMatcher
{
    /**
     * Evaluates whether `$activeProfile` is permitted by `$allowedProfiles`.
     *
     * Treats `'all'` and `'*'` as wildcards, supports `@storefront` and `@non_storefront`
     * capability groups, and resolves canonical tier aliases via `AppTier::tryFromProfile()`.
     * Empty lists follow `$allowWhenEmpty` (false for extensions fail-closed, true for core).
     *
     * @param array<int|string, mixed> $allowedProfiles
     */
    public static function isAllowed(
        array $allowedProfiles,
        string $activeProfile,
        bool $allowWhenEmpty = false,
        bool $allowWildcardOnWorkloads = true,
    ): bool {
        $normalized = self::normalizeEntries($allowedProfiles);
        if ($normalized === []) {
            return $allowWhenEmpty;
        }
        $target = strtolower(trim($activeProfile));
        if (self::matchesWildcard($normalized, $target, $allowWildcardOnWorkloads)) {
            return true;
        }

        return $target !== '' && self::matchesTargetProfile($normalized, $target);
    }

    /** @param list<string> $normalized */
    private static function matchesWildcard(array $normalized, string $target, bool $allowWildcardOnWorkloads): bool
    {
        if (!in_array('all', $normalized, true) && !in_array('*', $normalized, true)) {
            return false;
        }
        if ($allowWildcardOnWorkloads) {
            return true;
        }
        $tier = $target !== '' ? AppTier::tryFromProfile($target) : null;

        return $tier !== null && $tier->isControlPlane();
    }

    /**
     * @param array<int|string, mixed> $allowedProfiles
     * @return list<string>
     */
    private static function normalizeEntries(array $allowedProfiles): array
    {
        $normalized = [];
        foreach ($allowedProfiles as $entry) {
            if (!is_string($entry) && !is_int($entry)) {
                continue;
            }
            $clean = strtolower(trim((string) $entry));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }

    /** @param list<string> $normalized */
    private static function matchesTargetProfile(array $normalized, string $target): bool
    {
        $tier = AppTier::tryFromProfile($target);
        $isStorefront = $tier !== null && TierAccessPolicy::hasCapability($tier, 'storefront');
        $groupMatch = $tier !== null && (
            (in_array('@non_storefront', $normalized, true) && !$isStorefront)
            || (in_array('@storefront', $normalized, true) && $isStorefront)
        );

        return $groupMatch
            || in_array($target, $normalized, true)
            || ($tier !== null && in_array($tier->value, $normalized, true));
    }
}
