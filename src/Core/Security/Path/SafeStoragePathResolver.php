<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Path;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise Safe Storage Path Resolver.
 *
 * Enforces strict directory sandboxing to eliminate Directory / Path Traversal (LFI),
 * dot-segment sandbox escapes, sibling-prefix collisions, and leaf symlink attacks
 * during file read, write, and deletion operations.
 *
 * @package App\Core\Security\Path
 */
final readonly class SafeStoragePathResolver
{
    /**
     * Resolves an absolute path for reading an existing regular file within a sandboxed base directory.
     *
     * @param string $baseDir      The allowed root directory (must exist).
     * @param string $relativePath Relative file path to verify and resolve.
     * @return string|null Absolute canonical path if safe and exists, null otherwise.
     */
    public static function resolve(string $baseDir, string $relativePath): ?string
    {
        $realBase = self::resolveCanonicalDirectory($baseDir);
        $segments = $realBase !== null ? self::extractSafeSegments($relativePath) : null;
        if ($realBase === null || $segments === null) {
            return null;
        }

        $candidate = rtrim($realBase, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . implode(DIRECTORY_SEPARATOR, $segments);
        if (is_link($candidate) || is_dir($candidate)) {
            return null;
        }

        $realTarget = realpath($candidate);

        return ($realTarget !== false && is_file($realTarget) && self::isWithinBoundary($realBase, $realTarget))
            ? $realTarget
            : null;
    }

    /**
     * Resolves an absolute path for creating, overwriting, or deleting a file within a sandboxed base directory.
     *
     * @param string $baseDir      The allowed root directory (must exist).
     * @param string $relativePath Relative file path to verify.
     * @return string|null Absolute canonical path if safe, null otherwise.
     */
    public static function resolveWritable(string $baseDir, string $relativePath): ?string
    {
        $realBase = self::resolveCanonicalDirectory($baseDir);
        $segments = $realBase !== null ? self::extractSafeSegments($relativePath) : null;
        if ($realBase === null || $segments === null) {
            return null;
        }

        $fileName = (string) array_pop($segments);
        $targetDir = $segments === []
            ? $realBase
            : (rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments));
        $realTargetDir = self::resolveWritableParent($realBase, $targetDir);
        if ($realTargetDir === null) {
            return null;
        }

        $candidate = rtrim($realTargetDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;

        return self::isValidWritableCandidate($realBase, $candidate) ? $candidate : null;
    }

    /**
     * Verifies that the candidate path resides strictly within the canonical base directory boundary.
     *
     * Enforces a trailing directory separator so sibling prefixes (e.g. `/var/storage-evil`)
     * never match `/var/storage`.
     *
     * @param string $realBase       Canonical base directory.
     * @param string $candidatePath  Canonical or normalized candidate path.
     * @param bool   $allowExactBase Whether an exact match with `$realBase` is permitted (for parent dir checks).
     * @return bool True if inside base boundary, false otherwise.
     */
    public static function isWithinBoundary(
        string $realBase,
        string $candidatePath,
        bool $allowExactBase = false
    ): bool {
        $normalizedBase = rtrim($realBase, DIRECTORY_SEPARATOR);
        if ($allowExactBase && $candidatePath === $normalizedBase) {
            return true;
        }

        $baseWithSep = $normalizedBase . DIRECTORY_SEPARATOR;

        return str_starts_with($candidatePath, $baseWithSep);
    }

    private static function resolveCanonicalDirectory(string $dir): ?string
    {
        if (str_contains($dir, "\0") || trim($dir) === '') {
            return null;
        }

        $real = realpath($dir);

        return ($real !== false && is_dir($real)) ? $real : null;
    }

    /**
     * Normalizes path separators and validates that no empty, `.`, `..`, or colon-bearing segments exist.
     *
     * @return non-empty-list<string>|null
     */
    private static function extractSafeSegments(string $relativePath): ?array
    {
        if (str_contains($relativePath, "\0") || trim($relativePath) === '') {
            return null;
        }

        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
        $trimmed = ltrim($normalized, DIRECTORY_SEPARATOR);
        if ($trimmed === '' || str_ends_with($trimmed, DIRECTORY_SEPARATOR)) {
            return null;
        }

        $segments = explode(DIRECTORY_SEPARATOR, $trimmed);
        $fileName = $segments[count($segments) - 1];
        $hasUnsafeSegment = $fileName === ''
            || $fileName === '.'
            || $fileName === '..'
            || array_any(
                $segments,
                static fn(string $seg): bool =>
                    $seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, ':')
            );

        return $hasUnsafeSegment ? null : $segments;
    }

    private static function resolveWritableParent(string $realBase, string $targetDir): ?string
    {
        $realTargetDir = realpath($targetDir);

        return ($realTargetDir !== false
            && is_dir($realTargetDir)
            && self::isWithinBoundary($realBase, $realTargetDir, true))
            ? $realTargetDir
            : null;
    }

    private static function isValidWritableCandidate(string $realBase, string $candidate): bool
    {
        if (is_link($candidate) || is_dir($candidate) || !self::isWithinBoundary($realBase, $candidate)) {
            return false;
        }

        if (!file_exists($candidate)) {
            return true;
        }

        $realCandidate = realpath($candidate);

        return $realCandidate !== false
            && is_file($realCandidate)
            && self::isWithinBoundary($realBase, $realCandidate);
    }
}
