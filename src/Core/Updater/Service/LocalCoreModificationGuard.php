<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use App\Core\Updater\Security\ZipSecurityGuard;
use Exception;
use PDO;
use Yiisoft\Files\FileHelper;

/**
 * Protects customer-modified core files from silent overwrite or deletion during platform updates.
 *
 * Compares live on-disk SHA-256 digests against the installed baseline release manifest (`previousManifest`)
 * while excluding files managed by active official hotfixes (`{prefix}core_system_patches`), and archives
 * incoming `v{B}` reference copies under `storage/updates/incoming-reference/v{version}/` for operator review.
 */
final readonly class LocalCoreModificationGuard
{
    private const string INCOMING_REF_SUBDIR = '/storage/updates/incoming-reference';

    public function __construct(
        private string $projectRoot,
        private ZipSecurityGuard $securityGuard = new ZipSecurityGuard(),
    ) {
    }

    /**
     * Collects normalized relative file paths currently touched by active official hotfixes on the given tier.
     *
     * @return array<string, true>
     */
    public static function resolveActiveHotfixFileMap(?PDO $pdo, ?AppTier $tier): array
    {
        if ($pdo === null || $tier === null) {
            return [];
        }
        try {
            $repo = new SqlSystemPatchRepository($pdo, $tier->prefix());
            $overrides = [];
            foreach ($repo->listPatches(1, 100)['items'] as $patch) {
                if (!in_array($patch->status, ['active', 'health_warning'], true)) {
                    continue;
                }
                foreach ($patch->touchedFiles as $touched) {
                    $norm = self::normalizeRelPath($touched);
                    if ($norm !== '') {
                        $overrides[$norm] = true;
                    }
                }
            }

            return $overrides;
        } catch (Exception $e) {
            error_log('[LocalCoreModificationGuard] Active hotfix lookup skipped: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Collects active `patch_id` identifiers currently installed on the given tier.
     *
     * @return list<string>
     */
    public static function resolveActiveHotfixIds(?PDO $pdo, ?AppTier $tier): array
    {
        if ($pdo === null || $tier === null) {
            return [];
        }
        try {
            $repo = new SqlSystemPatchRepository($pdo, $tier->prefix());
            $ids = [];
            foreach ($repo->listPatches(1, 100)['items'] as $patch) {
                if (in_array($patch->status, ['active', 'health_warning'], true) && trim($patch->patchId) !== '') {
                    $ids[] = trim($patch->patchId);
                }
            }

            return array_values(array_unique($ids));
        } catch (Exception $e) {
            error_log('[LocalCoreModificationGuard] Active hotfix ID lookup skipped: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Builds a map of `normalized_path => lowercase_sha256` from the installed baseline manifest.
     *
     * @return array<string, string>
     */
    public static function buildBaselineChecksumMap(?UpdateManifestDto $previousManifest): array
    {
        if ($previousManifest === null) {
            return [];
        }
        $map = [];
        foreach ($previousManifest->filesAddOrUpdate as $item) {
            $norm = self::normalizeRelPath($item['target_path']);
            $sha = strtolower(trim($item['sha256']));
            if ($norm !== '' && $sha !== '') {
                $map[$norm] = $sha;
            }
        }

        return $map;
    }

    /**
     * Detects all locally modified core files that would be touched or deleted by `$nextManifest`.
     *
     * @param array<string, true> $activeHotfixMap
     * @return list<string>
     */
    public function detectConflicts(
        UpdateManifestDto $nextManifest,
        ?UpdateManifestDto $previousManifest,
        array $activeHotfixMap = [],
    ): array {
        $prevMap = self::buildBaselineChecksumMap($previousManifest);
        if ($prevMap === []) {
            return [];
        }

        $preserved = [];
        foreach ($nextManifest->filesAddOrUpdate as $item) {
            $relPath = self::normalizeRelPath($item['target_path']);
            if (
                $relPath !== ''
                && !ZipSecurityGuard::isProtectedRuntimePath($relPath)
                && $this->shouldPreserveOnWrite($relPath, $item['sha256'], $prevMap, $activeHotfixMap)
            ) {
                $preserved[$relPath] = true;
            }
        }
        foreach ($nextManifest->filesDelete as $delPath) {
            $relDel = self::normalizeRelPath($delPath);
            if (
                $relDel !== ''
                && !ZipSecurityGuard::isProtectedRuntimePath($relDel)
                && $this->shouldPreserveOnDelete($relDel, $prevMap, $activeHotfixMap)
            ) {
                $preserved[$relDel] = true;
            }
        }

        $paths = array_keys($preserved);
        sort($paths);

        return $paths;
    }

    /**
     * Determines whether an existing on-disk file has local customer modifications and must not be overwritten.
     *
     * @param array<string, string> $prevMap
     * @param array<string, true>   $activeHotfixMap
     */
    public function shouldPreserveOnWrite(
        string $relPath,
        string $nextExpectedSha256,
        array $prevMap,
        array $activeHotfixMap = [],
    ): bool {
        $norm = self::normalizeRelPath($relPath);
        if ($prevMap === [] || $norm === '' || isset($activeHotfixMap[$norm])) {
            return false;
        }
        $diskSha = $this->computeSafeDiskSha256($norm);
        if ($diskSha === null || hash_equals(strtolower(trim($nextExpectedSha256)), $diskSha)) {
            return false;
        }

        return !isset($prevMap[$norm]) || !hash_equals($prevMap[$norm], $diskSha);
    }

    /**
     * Determines whether a file scheduled for deletion has local customer modifications and must not be unlinked.
     *
     * @param array<string, string> $prevMap
     * @param array<string, true>   $activeHotfixMap
     */
    public function shouldPreserveOnDelete(
        string $relPath,
        array $prevMap,
        array $activeHotfixMap = [],
    ): bool {
        $norm = self::normalizeRelPath($relPath);
        if ($prevMap === [] || $norm === '' || isset($activeHotfixMap[$norm])) {
            return false;
        }
        $diskSha = $this->computeSafeDiskSha256($norm);
        if ($diskSha === null) {
            return false;
        }

        return !isset($prevMap[$norm]) || !hash_equals($prevMap[$norm], $diskSha);
    }

    /**
     * Saves the incoming release version of a preserved file under `storage/updates/incoming-reference/v{version}/`.
     */
    public function saveIncomingReferenceCopy(string $stagingFile, string $targetVersion, string $relPath): ?string
    {
        $destPath = (!is_link($stagingFile) && is_file($stagingFile))
            ? $this->prepareReferenceDestination($targetVersion, $relPath)
            : null;
        if ($destPath === null) {
            return null;
        }

        $tmpDest = $destPath . '.ref_' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($stagingFile, $tmpDest)) {
            return null;
        }
        @chmod($tmpDest, 0640);
        if (!@rename($tmpDest, $destPath)) {
            @unlink($tmpDest);
            $destPath = null;
        }

        return $destPath;
    }

    private function prepareReferenceDestination(string $targetVersion, string $relPath): ?string
    {
        $cleanRel = self::normalizeRelPath($relPath);
        if (!self::isSafeRelativeSubpath($cleanRel)) {
            return null;
        }
        $safeVer = (string) preg_replace('/[^\w.-]/', '_', trim($targetVersion));
        $refBase = rtrim(str_replace('\\', '/', $this->projectRoot), '/')
            . self::INCOMING_REF_SUBDIR . '/v' . ($safeVer !== '' ? $safeVer : 'next');
        FileHelper::ensureDirectory($refBase, 0750);
        $subDir = dirname($cleanRel);
        if ($subDir !== '.' && $subDir !== '') {
            FileHelper::ensureDirectory($refBase . '/' . $subDir, 0750);
        }
        $destPath = SafeStoragePathResolver::resolveWritable($refBase, $cleanRel);

        return ($destPath !== null && !is_link($destPath)) ? $destPath : null;
    }

    private static function isSafeRelativeSubpath(string $rel): bool
    {
        if ($rel === '' || str_contains($rel, "\0") || str_contains($rel, ':')) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }

        return true;
    }

    private function computeSafeDiskSha256(string $normRelPath): ?string
    {
        try {
            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $normRelPath);
        } catch (Exception $e) {
            error_log('[LocalCoreModificationGuard] Skipped unsafe path check: ' . $e->getMessage());

            return null;
        }
        if (is_link($absPath) || !is_file($absPath) || !is_readable($absPath)) {
            return null;
        }
        $sha = hash_file('sha256', $absPath);

        return is_string($sha) ? strtolower($sha) : null;
    }

    private static function normalizeRelPath(string $rawPath): string
    {
        return ltrim(str_replace('\\', '/', trim($rawPath)), '/');
    }
}
