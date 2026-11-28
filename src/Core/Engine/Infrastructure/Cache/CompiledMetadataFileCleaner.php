<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Safely deletes compiled metadata and runtime security cache files without error suppression.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
final class CompiledMetadataFileCleaner
{
    /** @var list<string> Canonical 4-tier cache directory slugs. */
    private const array TIER_SLUGS = ['panel', 'helpdesk', 'crm', 'shop'];

    /**
     * Removes a single cache file using explicit filesystem checks and diagnostic logging on failure.
     */
    public static function removeFile(
        string $filePath,
        bool $invalidateOpcache = true,
        string $logTag = 'MetadataCache'
    ): bool {
        if (!is_file($filePath)) {
            return true;
        }
        if (!is_writable(dirname($filePath)) || !is_writable($filePath) || !unlink($filePath)) {
            error_log(sprintf('[%s] Failed to remove cache file: %s', $logTag, $filePath));

            return false;
        }
        if ($invalidateOpcache && function_exists('opcache_invalidate')) {
            opcache_invalidate($filePath, true);
        }

        return true;
    }

    /**
     * Purges compiled metadata files across all 4 tier subdirectories under the cache root.
     */
    public static function purgeCrossTierCaches(
        string $cacheRoot,
        bool $includeSecurityBins = false,
        string $logTag = 'MetadataCache'
    ): void {
        if (!is_dir($cacheRoot)) {
            return;
        }
        foreach (self::TIER_SLUGS as $tierSlug) {
            $tierDir = $cacheRoot . '/' . $tierSlug;
            if (is_dir($tierDir)) {
                self::purgeTierDirectory($tierDir, $includeSecurityBins, $logTag);
            }
        }
    }

    /**
     * Purges compiled metadata PHP files (and optional security binary caches) inside a tier directory.
     */
    public static function purgeTierDirectory(
        string $tierDir,
        bool $includeSecurityBins = false,
        string $logTag = 'MetadataCache'
    ): void {
        foreach (glob($tierDir . '/{metadata_*,compiled_metadata}.php', GLOB_BRACE) ?: [] as $file) {
            self::removeFile($file, true, $logTag);
        }
        if ($includeSecurityBins) {
            foreach (glob($tierDir . '/security/*.bin') ?: [] as $binFile) {
                self::removeFile($binFile, false, $logTag);
            }
        }
    }
}
