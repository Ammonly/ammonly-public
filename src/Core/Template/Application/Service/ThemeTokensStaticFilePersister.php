<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;

/**
 * Shared fail-closed static CSS persister and old-version pruner for `/assets/theme-tokens` (`#161`).
 *
 * Persists a file strictly when an existing template has a non-empty server-computed `expectedHash`
 * and the requested `versionSlug` matches `{canonicalPrefix}-{templateId}-{expectedHash}` byte-for-byte.
 */
final readonly class ThemeTokensStaticFilePersister
{
    public static function computeCanonicalSlug(
        string $tierPrefixLetter,
        int $templateId,
        string $expectedHash
    ): ?string {
        if (
            $templateId <= 0
            || $expectedHash === ''
            || $expectedHash === '__missing__'
            || preg_match('/^[a-z][a-z0-9_]{0,14}$/', $tierPrefixLetter) !== 1
            || preg_match('/^[a-f0-9]{6,64}$/', $expectedHash) !== 1
        ) {
            return null;
        }

        return "{$tierPrefixLetter}-{$templateId}-{$expectedHash}";
    }

    public static function isMismatchedVersionSlug(
        ?string $versionSlug,
        string $tierPrefixLetter,
        int $templateId,
        string $expectedHash
    ): bool {
        if ($versionSlug === null || $versionSlug === '') {
            return false;
        }
        $canonical = self::computeCanonicalSlug($tierPrefixLetter, $templateId, $expectedHash);

        return $canonical === null || !hash_equals($canonical, $versionSlug);
    }

    /** @param array<string, mixed> $query */
    public static function hasMatchingPinnedVersion(
        array $query,
        ?string $versionSlug,
        string $tierPrefixLetter,
        int $templateId,
        string $expectedHash
    ): bool {
        $canonical = self::computeCanonicalSlug($tierPrefixLetter, $templateId, $expectedHash);
        if ($canonical === null) {
            return false;
        }
        if ($versionSlug !== null && $versionSlug !== '') {
            return hash_equals($canonical, $versionSlug);
        }
        $ver = is_string($query['v'] ?? null) ? trim($query['v']) : '';

        return $ver !== '' && $ver !== '1' && hash_equals($expectedHash, $ver);
    }

    public static function persistAndPrune(
        ?string $publicCacheDir,
        ?string $versionSlug,
        string $tierPrefixLetter,
        int $templateId,
        string $expectedHash,
        string $css
    ): void {
        $canonical = ($publicCacheDir !== null && $versionSlug !== null)
            ? self::computeCanonicalSlug($tierPrefixLetter, $templateId, $expectedHash)
            : null;
        $invalid = $publicCacheDir === null
            || $versionSlug === null
            || $canonical === null
            || !hash_equals($canonical, $versionSlug);
        if ($invalid) {
            return;
        }
        $dir = rtrim($publicCacheDir, '/\\');
        $canonicalFile = $canonical . '.css';
        $target = SafeDirectory::ensureIfWritable($dir, 0755)
            ? SafeStoragePathResolver::resolveWritable($dir, $canonicalFile)
            : null;
        if ($target === null) {
            return;
        }
        SafeDirectory::writeFileAtomically($target, $css, 0644, 0755);
        self::pruneSupersededVersions($dir, $tierPrefixLetter, $templateId, $canonicalFile);
    }

    private static function pruneSupersededVersions(
        string $dir,
        string $tierPrefixLetter,
        int $templateId,
        string $keepFilename
    ): void {
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        $pattern = '/^' . preg_quote("{$tierPrefixLetter}-{$templateId}-", '/') . '[a-f0-9]{6,64}\.css$/';
        foreach ($entries as $entry) {
            if ($entry === $keepFilename || preg_match($pattern, $entry) !== 1) {
                continue;
            }
            $stalePath = SafeStoragePathResolver::resolveWritable($dir, $entry);
            if ($stalePath !== null && is_file($stalePath)) {
                @unlink($stalePath);
            }
        }
    }
}
