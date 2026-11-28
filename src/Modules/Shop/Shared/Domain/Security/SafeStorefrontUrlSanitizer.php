<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Shared\Domain\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain URL whitelist sanitizer for Storefront links, CTAs, digital downloads, and emails.
 *
 * Permits ONLY:
 * - `https://...` and `http://...`
 * - Internal root-relative paths starting with a single `/` (rejecting `//` and `/\`)
 * - Fragment anchors `#...`
 * - `mailto:` and `tel:` links
 */
final readonly class SafeStorefrontUrlSanitizer
{
    public static function sanitize(string $url, string $fallback = '#'): string
    {
        $trimmed = trim($url);
        $decoded = rawurldecode($trimmed);
        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1
        ) {
            return $fallback;
        }

        if (str_starts_with($trimmed, '/')) {
            $isUnsafeRootRelative = str_starts_with($trimmed, '//')
                || str_contains($trimmed, '\\')
                || str_contains($decoded, '\\')
                || str_starts_with($decoded, '//');

            return $isUnsafeRootRelative ? $fallback : $trimmed;
        }

        $isValidHttp = preg_match('#^https?://[a-z0-9][^\s<>"\']*$#i', $trimmed) === 1
            && is_string(parse_url($trimmed, PHP_URL_HOST))
            && parse_url($trimmed, PHP_URL_HOST) !== '';

        $isAllowedSchemeOrAnchor = str_starts_with($trimmed, '#')
            || $isValidHttp
            || preg_match('/^(mailto|tel):[^\s<>"]+$/i', $trimmed) === 1;

        return $isAllowedSchemeOrAnchor ? $trimmed : $fallback;
    }
}
