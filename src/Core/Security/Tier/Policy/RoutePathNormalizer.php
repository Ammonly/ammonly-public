<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalizes HTTP request paths for authentication policy matching and fails closed
 * on dot-segments (`..`, `.`), encoded traversal sequences (`%2e`, `%2f`, `%5c`),
 * backslashes, or null bytes.
 *
 * @package App\Core\Security\Tier\Policy
 */
final readonly class RoutePathNormalizer
{
    private const string ENCODED_TRAVERSAL_REGEX = '/%(?:00|2e|2f|5c)/i';

    /**
     * Normalizes a request path to lowercase canonical form without trailing slash.
     *
     * Returns `null` whenever the path contains traversal dot-segments, encoded slashes/dots,
     * backslashes, or null bytes so callers fail closed.
     */
    public static function normalizeForPolicy(string $path): ?string
    {
        if (self::hasUnsafeTraversal($path)) {
            return null;
        }

        $collapsed = (string) preg_replace('#/+#', '/', $path);
        $trimmed = trim($collapsed, '/');

        return $trimmed === '' ? '/' : '/' . strtolower($trimmed);
    }

    private static function hasUnsafeTraversal(string $path): bool
    {
        $current = $path;
        for ($pass = 0; $pass < 2; $pass++) {
            if (self::isCandidateUnsafe($current)) {
                return true;
            }
            $decoded = rawurldecode($current);
            if ($decoded === $current) {
                return false;
            }
            $current = $decoded;
        }

        return self::isCandidateUnsafe($current);
    }

    private static function isCandidateUnsafe(string $candidate): bool
    {
        return str_contains($candidate, "\0")
            || str_contains($candidate, '\\')
            || preg_match(self::ENCODED_TRAVERSAL_REGEX, $candidate) === 1
            || self::containsDotSegment($candidate);
    }

    private static function containsDotSegment(string $candidate): bool
    {
        $segments = explode('/', $candidate);

        return array_any(
            $segments,
            static fn(string $segment): bool => $segment === '.' || $segment === '..'
        );
    }
}
