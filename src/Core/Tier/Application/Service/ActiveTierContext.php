<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierCapability;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Http\ActiveHttpRequestContext;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Centralized, zero-hardcode resolver of the active executing `AppTier`, table prefix (`t{id}_`),
 * and tier mount URI (`''` on dedicated host or `'/' . $tier->folderName()`).
 *
 * Replaces tier-specific `ActiveTierContext` so content publishing, e-commerce, B2B, shared grants,
 * and self-service portal subsystems operate natively on ANY tier (`workspace` intranet, `cms`, `t4_..tN_`).
 */
final class ActiveTierContext implements ResettableCacheInterface
{
    private static ?AppTier $scopedTier = null;

    public static function resetMemoryState(): void
    {
        self::$scopedTier = null;
    }

    /**
     * Pins an explicit execution tier for CLI jobs, background workers, or multi-tier test scopes.
     */
    public static function setScopedTier(?AppTier $tier): void
    {
        self::$scopedTier = $tier;
    }

    public static function scopedTier(): ?AppTier
    {
        return self::$scopedTier;
    }

    /**
     * Resolves the executing `AppTier` without hardcoded tier slugs, numeric IDs, or cross-tier hijack:
     * 1. Explicit `$explicitTier` or registered `$tablePrefix` / profile slug.
     * 2. Explicit `self::$scopedTier` pinned for the active CLI/worker execution scope.
     * 3. Active HTTP PSR-7 request tier (`ActiveHttpRequestContext::current()`) when carrying web/feature capability.
     * 4. Active configured runtime tier (`TierPrefixResolver`) when carrying web/feature capability.
     * 5. First registered tier declaring `$requiredCapability` (or any web feature capability) for isolated contexts.
     */
    public static function tier(
        ?string $tablePrefix = null,
        ?AppTier $explicitTier = null,
        ?string $requiredCapability = null,
    ): AppTier {
        $direct = self::resolveExplicitOrScoped($tablePrefix, $explicitTier);
        if ($direct !== null) {
            return $direct;
        }

        $active = self::resolveActiveRuntimeTier();
        if (self::matchesCapability($active, $requiredCapability)) {
            return $active;
        }

        return self::firstCapableTier($requiredCapability) ?? $active;
    }

    /**
     * Resolves the SQL table prefix (`t{id}_`) for `$tablePrefix` or the active executing tier.
     */
    public static function prefix(
        ?string $tablePrefix = null,
        ?AppTier $explicitTier = null,
        ?string $requiredCapability = null,
    ): string {
        $candidate = trim((string) $tablePrefix);

        return $candidate !== '' ? $candidate : self::tier(null, $explicitTier, $requiredCapability)->prefix();
    }

    /**
     * Resolves the sanitized base URI mount prefix (`''` on dedicated tier host or `'/' . $tier->folderName()`).
     */
    public static function baseUri(?AppTier $tier = null, ?ServerRequestInterface $request = null): string
    {
        $req = $request ?? ActiveHttpRequestContext::current();
        if ($req !== null) {
            $attrBase = $req->getAttribute('base_path');
            if (is_string($attrBase) && trim($attrBase) !== '') {
                return '/' . trim($attrBase, '/');
            }
        }
        $resolvedTier = $tier ?? self::tier();
        $host = $req?->getUri()->getHost();

        return rtrim($resolvedTier->baseUri($host !== '' ? $host : null), '/');
    }

    /**
     * Checks whether the active (or explicit) executing tier declares `$capability`.
     */
    public static function hasCapability(
        TierCapability|string $capability,
        ?string $tablePrefix = null,
        ?AppTier $explicitTier = null,
    ): bool {
        $slug = $capability instanceof TierCapability ? $capability->value : $capability;

        return self::tier($tablePrefix, $explicitTier)->hasCapability($slug);
    }

    /**
     * Checks whether `$tier` declares `$capability` (or any composable web/content/commerce/portal capability).
     */
    public static function isFeatureCapable(?AppTier $tier, ?string $capability = null): bool
    {
        return self::matchesCapability($tier, $capability);
    }

    private static function resolveExplicitOrScoped(?string $tablePrefix, ?AppTier $explicitTier): ?AppTier
    {
        if ($explicitTier !== null) {
            return $explicitTier;
        }
        $candidate = trim((string) $tablePrefix);
        if ($candidate !== '') {
            $matched = AppTier::tryFromPrefix($candidate) ?? AppTier::tryFromProfile($candidate);
            if ($matched !== null) {
                return $matched;
            }
        }

        return self::$scopedTier;
    }

    private static function resolveActiveRuntimeTier(): AppTier
    {
        $request = ActiveHttpRequestContext::current();
        if ($request !== null) {
            return AppTier::tryFromRequestUri($request->getUri()->getPath())
                ?? ActiveTierRequestResolver::resolve($request);
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    private static function matchesCapability(?AppTier $tier, ?string $requiredCapability): bool
    {
        if ($tier === null) {
            return false;
        }
        if ($requiredCapability !== null && trim($requiredCapability) !== '') {
            return $tier->hasCapability($requiredCapability);
        }

        return TierCapability::hasAnyWebFeature($tier);
    }

    private static function firstCapableTier(?string $requiredCapability): ?AppTier
    {
        $match = array_find(
            TierRegistry::all(),
            static fn($desc): bool => ($requiredCapability !== null && trim($requiredCapability) !== '')
                ? $desc->hasCapability($requiredCapability)
                : TierCapability::hasAnyWebFeature($desc)
        );

        return $match !== null ? AppTier::tryFrom($match->name) : null;
    }
}
