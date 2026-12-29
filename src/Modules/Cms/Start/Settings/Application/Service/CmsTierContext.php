<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Capability-driven resolver of the CMS & E-Commerce tier hosting the current request, CRON task, or sync job.
 *
 * Resolution order (zero hardcoded tier slugs, prefixes, or numeric tier IDs):
 * 1. Explicit `AppTier` or registered table prefix supplied by the caller (`t{id}_`).
 * 2. The active tier (profile, trusted host) when it declares the `cms` capability.
 * 3. The first registered tier declaring the `cms` capability (control-plane, workload
 *    or isolated test contexts that invoke CMS modules without a CMS-capable active profile).
 */
final class CmsTierContext
{
    public static function tier(?string $tablePrefix = null, ?AppTier $explicitTier = null): AppTier
    {
        $candidate = trim((string) $tablePrefix);
        $explicit = $explicitTier ?? ($candidate !== '' ? AppTier::tryFromPrefix($candidate) : null);
        if ($explicit !== null) {
            return $explicit;
        }
        $active = (new TierPrefixResolver())->resolveTier();

        return self::isCmsCapable($active) ? $active : (self::firstRegisteredCmsTier() ?? $active);
    }

    public static function prefix(?string $tablePrefix = null): string
    {
        $candidate = trim((string) $tablePrefix);

        return $candidate !== '' ? $candidate : self::tier()->prefix();
    }

    public static function isCmsCapable(?AppTier $tier): bool
    {
        return $tier !== null && $tier->hasCapability('cms');
    }

    private static function firstRegisteredCmsTier(): ?AppTier
    {
        $match = array_find(TierRegistry::all(), static fn($desc): bool => $desc->hasCapability('cms'));

        return $match !== null ? AppTier::tryFrom($match->name) : null;
    }
}
