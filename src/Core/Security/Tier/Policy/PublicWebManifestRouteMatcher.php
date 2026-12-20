<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Seo\Presentation\Web\TierWebManifestResponder;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Matches the public per-tier Web App Manifest paths served by `TierWebManifestResponder`.
 *
 * Accepts the host-root manifest (`/manifest.webmanifest`) and the path-mounted manifest of every registered tier
 * (`/{tier}/manifest.webmanifest`), using the same `TierRegistry` names the router uses to build the manifest route,
 * so a manifest path is public exactly when it is routable. Browsers fetch manifests without credentials, so these
 * paths must bypass the login redirect on every tier, including declarative extension tiers.
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class PublicWebManifestRouteMatcher
{
    /**
     * @param string $cleanPath Path already normalized by `RoutePathNormalizer::normalizeForPolicy()`.
     */
    public static function matches(string $cleanPath): bool
    {
        $suffix = '/' . TierWebManifestResponder::FILE_NAME;
        if ($cleanPath === $suffix) {
            return true;
        }
        $tierSegment = str_ends_with($cleanPath, $suffix) ? substr($cleanPath, 1, -strlen($suffix)) : '';
        if ($tierSegment === '' || str_contains($tierSegment, '/')) {
            return false;
        }

        return array_any(
            TierRegistry::names(),
            static fn(string $tierName): bool => strtolower($tierName) === $tierSegment
        );
    }
}
