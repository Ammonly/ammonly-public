<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\KeyRing;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\InstalledTrustChainVerifier;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Service\AtomicFileWriter;
use Exception;

/**
 * Maintains persistent TUF keyring trust anchors (`storage/updates/trusted_keyring.json`),
 * sequential root-rotation history steps (`storage/updates/tuf_history/rotation_v{N}.json`),
 * and unpacked in-place upgrade file SHA-256 verification.
 *
 * @package App\Core\Updater\Security\KeyRing
 */
final class TufKeyringPersistenceHelper
{
    public const string REL_LIVE_KEYRING = '/config/updater/keyring.json';
    public const string REL_BOOT_KEYRING = '/config/updater/tuf_bootstrap_keyring.json';
    public const string REL_TRUSTED_KEYRING = '/storage/updates/trusted_keyring.json';
    public const string REL_TUF_HISTORY_DIR = '/storage/updates/tuf_history';

    /**
     * Initializes `storage/updates/trusted_keyring.json` from the verified on-disk keyring when absent.
     */
    public static function ensureTrustedKeyringInitialized(string $projectRoot): void
    {
        $root = self::normRoot($projectRoot);
        $trustedPath = $root . self::REL_TRUSTED_KEYRING;
        if (
            !is_link($trustedPath)
            && is_file($trustedPath)
            && is_readable($trustedPath)
            && JsonFileKeyRing::fromFile($trustedPath)->getAllKeys() !== []
        ) {
            return;
        }
        [$resolved, $isTampered] = (new InstalledTrustChainVerifier($root))->resolveTrustedKeyRing();
        if (!$isTampered && $resolved instanceof JsonFileKeyRing && $resolved->getAllKeys() !== []) {
            self::writeKeyRingJson($trustedPath, $resolved);
        }
    }

    /**
     * Atomically commits a verified keyring rotation ONLY after update/hotfix finalization and health probes pass.
     */
    public static function persistCommittedRotation(
        string $projectRoot,
        ?KeyRingInterface $initialRing,
        ?KeyRingInterface $effectiveRing,
    ): void {
        $root = self::normRoot($projectRoot);
        if (!$effectiveRing instanceof JsonFileKeyRing || $effectiveRing->getAllKeys() === []) {
            self::ensureTrustedKeyringInitialized($root);

            return;
        }
        $initialVersion = $initialRing instanceof JsonFileKeyRing ? $initialRing->getKeyringVersion() : 0;
        $isRotated = $effectiveRing !== $initialRing && $effectiveRing->getKeyringVersion() > $initialVersion;
        if (!$isRotated) {
            self::ensureTrustedKeyringInitialized($root);

            return;
        }

        $livePath = $root . self::REL_LIVE_KEYRING;
        $liveDir = dirname($livePath);
        $canWriteLive = !is_link($livePath)
            && ((is_file($livePath) && is_writable($livePath) && is_writable($liveDir))
                || (!file_exists($livePath) && is_dir($liveDir) && !is_link($liveDir) && is_writable($liveDir)));
        if ($canWriteLive) {
            self::writeKeyRingJson($livePath, $effectiveRing);
        }
        self::writeKeyRingJson($root . self::REL_TRUSTED_KEYRING, $effectiveRing);
        self::recordRotationHistoryStep($root, $effectiveRing);
    }

    /**
     * Synchronizes `trusted_keyring.json` and `tuf_history/rotation_v{N}.json` when `persistRotatedRing` targets
     * a standard `<projectRoot>/config/updater/keyring.json` file.
     */
    public static function syncCompanionArtifactsForLiveKeyringPath(
        string $persistPath,
        JsonFileKeyRing $effectiveRing,
    ): void {
        $norm = str_replace('\\', '/', $persistPath);
        if (!str_ends_with($norm, self::REL_LIVE_KEYRING)) {
            return;
        }
        $projectRoot = substr($norm, 0, -strlen(self::REL_LIVE_KEYRING));
        if ($projectRoot === '' || !is_dir($projectRoot)) {
            return;
        }
        self::writeKeyRingJson($projectRoot . self::REL_TRUSTED_KEYRING, $effectiveRing);
        self::recordRotationHistoryStep($projectRoot, $effectiveRing);
    }

    public static function recordRotationHistoryStep(string $projectRoot, JsonFileKeyRing $ring): void
    {
        if ($ring->getKeyringVersion() < 2 || $ring->getSignatures() === []) {
            return;
        }
        $histDir = self::normRoot($projectRoot) . self::REL_TUF_HISTORY_DIR;
        $stepPath = sprintf('%s/rotation_v%d.json', $histDir, $ring->getKeyringVersion());
        self::writeKeyRingJson($stepPath, $ring);
    }

    /**
     * Loads intermediate `rotation_v{N}.json` payloads strictly between `$afterVersion` and `$beforeVersion`.
     *
     * @return array<int, string>
     */
    public static function loadOrderedHistoryStepRawFiles(
        string $projectRoot,
        int $afterVersion,
        int $beforeVersion,
    ): array {
        $histDir = self::normRoot($projectRoot) . self::REL_TUF_HISTORY_DIR;
        if ($beforeVersion <= $afterVersion + 1 || is_link($histDir) || !is_dir($histDir)) {
            return [];
        }
        $steps = [];
        foreach (glob($histDir . '/rotation_v*.json') ?: [] as $path) {
            $entry = self::readHistoryStepIfInRange($path, $afterVersion, $beforeVersion);
            if ($entry !== null) {
                $steps[$entry[0]] = $entry[1];
            }
        }
        ksort($steps);

        return $steps;
    }

    /** @return array{0: int, 1: string}|null */
    private static function readHistoryStepIfInRange(string $path, int $afterVersion, int $beforeVersion): ?array
    {
        if (
            is_link($path)
            || !is_file($path)
            || !is_readable($path)
            || preg_match('/\Arotation_v(\d+)\.json\z/', basename($path), $m) !== 1
        ) {
            return null;
        }
        $ver = (int) $m[1];
        if ($ver <= $afterVersion || $ver >= $beforeVersion) {
            return null;
        }
        $raw = (string) @file_get_contents($path);

        return ($raw !== '' && json_validate($raw)) ? [$ver, $raw] : null;
    }

    /**
     * Resolves the pre-existing trusted keyring anchor for an unpacked in-place `bin/install` upgrade,
     * preferring `storage/updates/trusted_keyring.json` over freshly unpacked `config/updater/keyring.json`.
     *
     * @return array{anchor: ?JsonFileKeyRing, effective: ?JsonFileKeyRing}
     */
    public static function resolveUnpackedUpgradeKeyRings(string $projectRoot): array
    {
        $root = self::normRoot($projectRoot);
        $anchor = self::loadValidKeyRing($root . self::REL_TRUSTED_KEYRING);
        if ($anchor === null) {
            [$resolved] = (new InstalledTrustChainVerifier($root))->resolveTrustedKeyRing();
            $anchor = ($resolved instanceof JsonFileKeyRing && $resolved->getAllKeys() !== []) ? $resolved : null;
        }
        if ($anchor === null) {
            $fallbackRoot = self::normRoot(dirname(__DIR__, 5));
            $anchor = self::loadValidKeyRing($fallbackRoot . self::REL_BOOT_KEYRING)
                ?? self::loadValidKeyRing($fallbackRoot . self::REL_LIVE_KEYRING);
        }
        if ($anchor === null) {
            return ['anchor' => null, 'effective' => null];
        }

        $rotFile = $root . '/' . KeyRingRotationService::ROTATION_FILENAME;
        if (!is_link($rotFile) && is_file($rotFile) && is_readable($rotFile)) {
            $rawRot = (string) file_get_contents($rotFile);
            $effective = (new KeyRingRotationService())->verifyAndApplyJson($rawRot, $anchor);

            return ['anchor' => $anchor, 'effective' => $effective];
        }

        $liveFile = $root . self::REL_LIVE_KEYRING;
        $liveRing = self::loadValidKeyRing($liveFile);
        $effective = $anchor;
        if ($liveRing !== null && $liveRing->getKeyringVersion() > $anchor->getKeyringVersion()) {
            $rawLive = (string) file_get_contents($liveFile);
            $effective = (new InstalledTrustChainVerifier($root))->verifyChainFromAnchor($anchor, $rawLive);
        }

        return ['anchor' => $anchor, 'effective' => $effective];
    }

    /**
     * Verifies on-disk SHA-256 digests for all unpacked manifest entries prior to DB finalization.
     *
     * @return list<string>
     */
    public static function verifyUnpackedManifestFiles(
        string $projectRoot,
        UpdateManifestDto $manifest,
        ZipSecurityGuard $securityGuard,
    ): array {
        $root = self::normRoot($projectRoot);
        $hasVendorDir = is_dir($root . '/vendor') && !is_link($root . '/vendor');
        $errors = [];

        foreach ($manifest->filesAddOrUpdate as $item) {
            $rawRel = ltrim((string) preg_replace('#/+#', '/', str_replace('\\', '/', $item['target_path'])), '/');
            $rel = str_starts_with(strtolower($rawRel), 'ammonly/') ? substr($rawRel, 8) : $rawRel;
            if (self::shouldSkipUnpackedEntry($rel, $hasVendorDir)) {
                continue;
            }
            $error = self::verifySingleUnpackedFile($root, $rel, $item['sha256'], $securityGuard);
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    private static function shouldSkipUnpackedEntry(string $rel, bool $hasVendorDir): bool
    {
        return $rel === ''
            || ZipSecurityGuard::isBootstrapSkeletonEntry($rel)
            || ZipSecurityGuard::isOptionalMutableGitkeepPath($rel)
            || ZipSecurityGuard::isProtectedRuntimePath($rel)
            || (!$hasVendorDir && str_starts_with($rel, 'vendor/'));
    }

    private static function verifySingleUnpackedFile(
        string $root,
        string $rel,
        string $expectedSha256,
        ZipSecurityGuard $securityGuard,
    ): ?string {
        try {
            $absPath = $securityGuard->assertSafePath($root, $rel);
        } catch (UpdaterException $e) {
            return $e->getMessage();
        }
        if (is_link($absPath) || !is_file($absPath) || !is_readable($absPath)) {
            return sprintf('Missing unpacked release file on disk: "%s".', $rel);
        }
        $actual = hash_file('sha256', $absPath);
        $expected = strtolower(trim($expectedSha256));

        return (!is_string($actual) || $expected === '' || !hash_equals($expected, strtolower($actual)))
            ? sprintf('SHA-256 digest mismatch for unpacked release file: "%s".', $rel)
            : null;
    }

    private static function loadValidKeyRing(string $absPath): ?JsonFileKeyRing
    {
        if (is_link($absPath) || !is_file($absPath) || !is_readable($absPath)) {
            return null;
        }
        $ring = JsonFileKeyRing::fromFile($absPath);

        return $ring->getAllKeys() !== [] ? $ring : null;
    }

    private static function writeKeyRingJson(string $targetPath, JsonFileKeyRing $ring): void
    {
        try {
            $formatted = (string) json_encode($ring->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            AtomicFileWriter::writeAtomically($targetPath, $formatted, 0644);
        } catch (Exception $e) {
            error_log('[TufKeyringPersistenceHelper] Failed writing keyring artifact: ' . $e->getMessage());
        }
    }

    private static function normRoot(string $projectRoot): string
    {
        return rtrim(str_replace('\\', '/', $projectRoot), '/');
    }
}
