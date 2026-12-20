<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;

/**
 * Matches administrator-configured public inbound integration webhooks (`/api/v1/integrations/*`)
 * and public portal API routes (`/api/v1/portal/*`) consistently across `GlobalAuthenticationMiddleware`
 * and `ResolvedApiRouteContextResolver` (`ApiPlane::Guest`).
 *
 * Fail-close by default (`[]` in `config/engine/limits.php`): unconfigured paths remain authenticated.
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class ConfiguredPublicApiRouteMatcher
{
    private const string API_V1_PREFIX = '/api/v1/';
    private const string INTEGRATIONS_PREFIX = '/api/v1/integrations/';
    private const string PORTAL_PREFIX = '/api/v1/portal/';

    public static function matches(string $path): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }
        $normalizedPath = self::stripOptionalTierSlug($cleanPath);
        [$basePrefix, $settingKey] = match (true) {
            str_starts_with($normalizedPath, self::INTEGRATIONS_PREFIX) => [
                self::INTEGRATIONS_PREFIX,
                'security.public_integration_webhook_paths',
            ],
            str_starts_with($normalizedPath, self::PORTAL_PREFIX) => [
                self::PORTAL_PREFIX,
                'security.public_portal_api_paths',
            ],
            default => [null, null],
        };

        return $basePrefix !== null && $settingKey !== null
            && self::matchesConfiguredSubpath(
                $normalizedPath,
                $basePrefix,
                RuntimeSettingResolver::getStringList($settingKey)
            );
    }

    private static function stripOptionalTierSlug(string $cleanPath): string
    {
        if (
            str_starts_with($cleanPath, self::INTEGRATIONS_PREFIX)
            || str_starts_with($cleanPath, self::PORTAL_PREFIX)
        ) {
            return $cleanPath;
        }
        if (preg_match('#^/api/v1/[a-z0-9_-]{1,64}/((?:integrations|portal)/.*)$#i', $cleanPath, $matches) === 1) {
            return self::API_V1_PREFIX . $matches[1];
        }

        return $cleanPath;
    }

    /**
     * @param list<string> $allowedSubpaths
     */
    private static function matchesConfiguredSubpath(
        string $cleanPath,
        string $basePrefix,
        array $allowedSubpaths,
    ): bool {
        $normalizedClean = strtolower(rtrim($cleanPath, '/'));
        foreach ($allowedSubpaths as $item) {
            $sub = trim($item);
            if ($sub === '') {
                continue;
            }
            $candidate = str_starts_with($sub, self::API_V1_PREFIX)
                ? strtolower(rtrim($sub, '/'))
                : strtolower(rtrim($basePrefix . ltrim($sub, '/'), '/'));
            if ($normalizedClean === $candidate && str_starts_with($candidate, rtrim($basePrefix, '/') . '/')) {
                return true;
            }
        }

        return false;
    }
}
