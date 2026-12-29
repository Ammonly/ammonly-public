<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Single list of public, token-protected web pages that people open from e-mails or printed documents.
 *
 * These pages are opened by recipients who usually have no account (calendar RSVP, CSAT survey, document
 * verification), so they must be reachable without a session on every tier, both at the root path and behind the
 * tier slug used by path routing. Each page validates its own token and is rate limited by its route dispatcher.
 */
final readonly class PublicTokenPageRouteMatcher
{
    private const array EXACT = [
        '/calendar/rsvp',
        '/calendar/rsvp/download',
    ];

    private const array PATTERNS = [
        '#^/workspace/csat/[a-z0-9]+$#',
        '#^/verify/[a-z0-9]+$#',
        '#^/dav/setup/[a-z0-9_-]+$#',
        '#^/dav/profile/[a-z0-9_-]+\.mobileconfig$#',
    ];

    /**
     * @param string $cleanPath Lower-cased path from RoutePathNormalizer::normalizeForPolicy().
     * @param string $tierSlug  Tier folder name used as the path-routing prefix (for example `workspace`).
     */
    public static function matches(string $cleanPath, string $tierSlug): bool
    {
        if (self::matchesRootPath($cleanPath)) {
            return true;
        }
        $slugPrefix = '/' . $tierSlug;
        if ($tierSlug === '' || !str_starts_with($cleanPath, $slugPrefix . '/')) {
            return false;
        }

        return self::matchesRootPath(substr($cleanPath, strlen($slugPrefix)));
    }

    private static function matchesRootPath(string $path): bool
    {
        return in_array($path, self::EXACT, true)
            || array_any(self::PATTERNS, static fn(string $rx): bool => preg_match($rx, $path) === 1);
    }
}
