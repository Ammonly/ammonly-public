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
    public const string REL_SETTINGS_TRUSTED_KEYRING = '/config/settings/trusted_keyring.json';
    public const string REL_TUF_HISTORY_DIR = '/storage/updates/tuf_history';

    /**
     * Initializes `storage/updates/trusted_keyring.json` from the verified on-disk keyring when absent.
     * @throws UpdaterException When persistence fails and `$ignoreWriteFailure` is false.
     */
    public static function ensureTrustedKeyringInitialized(string $projectRoot, bool $ignoreWriteFailure = false): void
    {
        $root = self::normRoot($projectRoot);
        $trustedPath = $root . self::REL_TRUSTED_KEYRING;
        try {
            $existing = self::loadValidKeyRing($trustedPath);
            if ($existing !== null) {
                self::syncSettingsCompanionIfWritable($root, $existing, true);
                return;
            }
            [$resolved, $isTampered] = (new InstalledTrustChainVerifier($root))->resolveTrustedKeyRing();
            if (!$isTampered && $resolved instanceof JsonFileKeyRing && $resolved->getAllKeys() !== []) {
                self::writeKeyRingJson($trustedPath, $resolved);
                self::syncSettingsCompanionIfWritable($root, $resolved);
            }
        } catch (UpdaterException $e) {
            if (!$ignoreWriteFailure) {
                throw $e;
            }
            error_log('[TufKeyringPersistenceHelper] Failed initializing trusted keyring: ' . $e->getMessage());
        }
    }

    /** Atomically commits a verified keyring rotation ONLY after update/hotfix finalization and health probes pass. */
    public static function persistCommittedRotation(
        string $projectRoot, ?KeyRingInterface $initialRing, ?KeyRingInterface $effectiveRing,
    ): void {
        $root = self::normRoot($projectRoot);
        $initialVersion = $initialRing instanceof JsonFileKeyRing ? $initialRing->getKeyringVersion() : 0;
        $isRotated = $effectiveRing instanceof JsonFileKeyRing
            && $effectiveRing->getAllKeys() !== []
            && $effectiveRing !== $initialRing
            && $effectiveRing->getKeyringVersion() > $initialVersion;
        if (!$isRotated) {
            self::ensureTrustedKeyringInitialized($root);
            return;
        }
        $livePath = $root . self::REL_LIVE_KEYRING;
        if (self::isOptionalTargetWritable($livePath)) {
            self::writeKeyRingJson($livePath, $effectiveRing);
        }
        self::writeKeyRingJson($root . self::REL_TRUSTED_KEYRING, $effectiveRing);
        self::syncSettingsCompanionIfWritable($root, $effectiveRing);
        self::recordRotationHistoryStep($root, $effectiveRing);
    }

    /** Synchronizes companion trust anchors and history for `config/updater/keyring.json`. */
    public static function syncCompanionArtifactsForLiveKeyringPath(
        string $persistPath, JsonFileKeyRing $effectiveRing,
    ): void {
        $norm = str_replace('\\', '/', $persistPath);
        if (!str_ends_with($norm, self::REL_LIVE_KEYRING)) {
            return;
        }
        $projectRoot = substr($norm, 0, -strlen(self::REL_LIVE_KEYRING));
        if ($projectRoot !== '' && is_dir($projectRoot)) {
            self::writeKeyRingJson($projectRoot . self::REL_TRUSTED_KEYRING, $effectiveRing);
            self::syncSettingsCompanionIfWritable($projectRoot, $effectiveRing);
            self::recordRotationHistoryStep($projectRoot, $effectiveRing);
        }
    }

    public static function recordRotationHistoryStep(string $projectRoot, JsonFileKeyRing $ring): void
    {
        if ($ring->getKeyringVersion() >= 2 && $ring->getSignatures() !== []) {
            $histDir = self::normRoot($projectRoot) . self::REL_TUF_HISTORY_DIR;
            self::writeKeyRingJson(sprintf('%s/rotation_v%d.json', $histDir, $ring->getKeyringVersion()), $ring);
        }
    }

    /** @return array<int, string> */
    public static function loadOrderedHistoryStepRawFiles(
        string $projectRoot, int $afterVersion, int $beforeVersion,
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
        $validFile = !is_link($path) && is_file($path) && is_readable($path)
            && preg_match('/\Arotation_v(\d+)\.json\z/', basename($path), $m) === 1;
        $ver = $validFile ? (int) $m[1] : 0;
        if (!$validFile || $ver <= $afterVersion || $ver >= $beforeVersion) {
            return null;
        }
        $raw = (string) AtomicFileWriter::invokeFilesystem(static fn(): string|false => file_get_contents($path));

        return ($raw !== '' && json_validate($raw)) ? [$ver, $raw] : null;
    }

    /**
     * Resolves pre-upgrade trusted keyring anchor for an unpacked `bin/install` upgrade and verifies forward rotations.
     * @return array{anchor: ?JsonFileKeyRing, effective: ?JsonFileKeyRing}
     * @throws UpdaterException
     */
    public static function resolveUnpackedUpgradeKeyRings(
        string $projectRoot, bool $allowFallbackToAppRoot = false,
    ): array {
        $root = self::normRoot($projectRoot);
        $verifier = new InstalledTrustChainVerifier($root);
        $anchor = self::resolveTrustedAnchorForUnpackedUpgrade($root, $verifier, $allowFallbackToAppRoot);
        if ($anchor === null) {
            return ['anchor' => null, 'effective' => null];
        }
        $bootPath = $root . self::REL_BOOT_KEYRING;
        $boot = self::loadValidKeyRing($bootPath);
        $cursor = ($boot !== null && $boot->getKeyringVersion() > $anchor->getKeyringVersion()
            && $boot->getSignatures() !== [])
            ? $verifier->verifyChainFromAnchor($anchor, (string) file_get_contents($bootPath))
            : $anchor;
        $effective = self::resolveEffectiveUnpackedRing($root, $verifier, $cursor);
        if ($boot !== null && $boot->getKeyringVersion() > $anchor->getKeyringVersion()) {
            self::assertForwardVerifiedBootstrapMatches($boot, $effective);
        }

        return ['anchor' => $anchor, 'effective' => $effective];
    }

    /** @throws UpdaterException */
    private static function resolveEffectiveUnpackedRing(
        string $root, InstalledTrustChainVerifier $verifier, JsonFileKeyRing $cursor,
    ): JsonFileKeyRing {
        $rotFile = $root . '/' . KeyRingRotationService::ROTATION_FILENAME;
        if (is_link($rotFile)) {
            throw new UpdaterException('Refusing symlinked keyring_rotation.json during unpacked upgrade.');
        }
        if (is_file($rotFile) && is_readable($rotFile)) {
            return $verifier->verifyChainFromAnchor($cursor, (string) file_get_contents($rotFile));
        }
        $liveFile = $root . self::REL_LIVE_KEYRING;
        $liveRing = self::loadValidKeyRing($liveFile);

        return ($liveRing !== null && $liveRing->getKeyringVersion() > $cursor->getKeyringVersion())
            ? $verifier->verifyChainFromAnchor($cursor, (string) file_get_contents($liveFile))
            : $cursor;
    }

    /** @throws UpdaterException */
    private static function assertForwardVerifiedBootstrapMatches(
        JsonFileKeyRing $boot,
        JsonFileKeyRing $effective,
    ): void {
        $matches = $effective->getKeyringVersion() > $boot->getKeyringVersion()
            || ($effective->getKeyringVersion() === $boot->getKeyringVersion()
                && $effective->getRootThreshold() >= $boot->getRootThreshold()
                && self::doAnchorRingsMatch($boot, $effective));
        if (!$matches) {
            throw new UpdaterException(
                'Unpacked bootstrap keyring version bump lacks a valid root-signed rotation chain from trust anchor.'
            );
        }
    }

    /** @throws UpdaterException */
    private static function resolveTrustedAnchorForUnpackedUpgrade(
        string $root, InstalledTrustChainVerifier $verifier, bool $allowFallbackToAppRoot,
    ): ?JsonFileKeyRing {
        [$storedRing, $storedPath] = self::loadPreUpgradeStoredAnchor($root, $verifier);
        if ($storedRing !== null) {
            $boot = self::loadValidKeyRing($root . self::REL_BOOT_KEYRING);

            return $boot !== null
                ? self::verifyAnchorRelation($verifier, $boot, $storedRing, $storedPath, true)
                : $storedRing;
        }
        if (!$allowFallbackToAppRoot) {
            throw new UpdaterException(
                'Pre-upgrade TUF trust anchor is missing (trusted_keyring.json required for unpacked upgrade).'
            );
        }
        [$resolved, $isTampered] = $verifier->resolveTrustedKeyRing();
        if ($isTampered) {
            throw new UpdaterException('Installed keyring failed TUF trust-chain verification (tampered anchor).');
        }
        $anchor = ($resolved instanceof JsonFileKeyRing && $resolved->getAllKeys() !== []) ? $resolved : null;
        if ($anchor === null) {
            $fallbackRoot = self::normRoot(dirname(__DIR__, 5));
            $anchor = self::loadValidKeyRing($fallbackRoot . self::REL_BOOT_KEYRING)
                ?? self::loadValidKeyRing($fallbackRoot . self::REL_LIVE_KEYRING);
        }

        return $anchor;
    }

    /** @return array{0: ?JsonFileKeyRing, 1: string} @throws UpdaterException */
    private static function loadPreUpgradeStoredAnchor(string $root, InstalledTrustChainVerifier $verifier): array
    {
        $sPath = $root . self::REL_SETTINGS_TRUSTED_KEYRING;
        $uPath = $root . self::REL_TRUSTED_KEYRING;
        $sRing = (is_link($sPath) || file_exists($sPath)) ? self::requireValidStoredAnchor($sPath) : null;
        $uRing = (is_link($uPath) || file_exists($uPath)) ? self::requireValidStoredAnchor($uPath) : null;
        if ($sRing !== null && $uRing !== null) {
            return [self::verifyAnchorRelation($verifier, $sRing, $uRing, $uPath, false), $uPath];
        }

        return $uRing !== null ? [$uRing, $uPath] : [$sRing, $sPath];
    }

    /** @throws UpdaterException */
    private static function requireValidStoredAnchor(string $path): JsonFileKeyRing
    {
        return self::loadValidKeyRing($path)
            ?? throw new UpdaterException('Stored TUF trust anchor is unreadable, invalid, or a symlink.');
    }

    /** @throws UpdaterException */
    private static function verifyAnchorRelation(
        InstalledTrustChainVerifier $verifier, JsonFileKeyRing $base, JsonFileKeyRing $candidate,
        string $candidatePath, bool $allowOlderCandidate,
    ): JsonFileKeyRing {
        if ($candidate->getKeyringVersion() < $base->getKeyringVersion()) {
            return $allowOlderCandidate
                ? $candidate
                : throw new UpdaterException('Stored TUF updates anchor is older than settings (anti-rollback).');
        }
        if ($candidate->getKeyringVersion() === $base->getKeyringVersion()) {
            if ($candidate->getRootThreshold() < $base->getRootThreshold()
                || !self::doAnchorRingsMatch($base, $candidate)) {
                throw new UpdaterException(
                    'Stored TUF trust anchor does not match installed bootstrap keyring (tampered anchor).'
                );
            }
            return $candidate;
        }

        return $verifier->verifyChainFromAnchor($base, (string) file_get_contents($candidatePath));
    }

    private static function doAnchorRingsMatch(JsonFileKeyRing $boot, JsonFileKeyRing $trusted): bool
    {
        if (count($boot->getAllKeys()) !== count($trusted->getAllKeys())) {
            return false;
        }
        foreach ($boot->getAllKeys() as $id => $entry) {
            $cand = $trusted->findKey($id);
            if ($cand === null || $cand->role !== $entry->role || $cand->status !== $entry->status
                || JsonFileKeyRing::keyFingerprint($entry) !== JsonFileKeyRing::keyFingerprint($cand)) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> */
    public static function verifyUnpackedManifestFiles(
        string $projectRoot, UpdateManifestDto $manifest, ZipSecurityGuard $securityGuard,
    ): array {
        $root = self::normRoot($projectRoot);
        $hasVendorDir = is_dir($root . '/vendor') && !is_link($root . '/vendor');
        $errors = [];
        foreach ($manifest->filesAddOrUpdate as $item) {
            $rawRel = ltrim((string) preg_replace('#/+#', '/', str_replace('\\', '/', $item['target_path'])), '/');
            $rel = str_starts_with(strtolower($rawRel), 'ammonly/') ? substr($rawRel, 8) : $rawRel;
            if (!self::shouldSkipUnpackedEntry($rel, $hasVendorDir)) {
                $error = self::verifySingleUnpackedFile($root, $rel, $item['sha256'], $securityGuard);
                if ($error !== null) {
                    $errors[] = $error;
                }
            }
        }
        return $errors;
    }

    private static function shouldSkipUnpackedEntry(string $rel, bool $hasVendorDir): bool
    {
        return $rel === '' || ZipSecurityGuard::isBootstrapSkeletonEntry($rel)
            || ZipSecurityGuard::isOptionalMutableGitkeepPath($rel) || ZipSecurityGuard::isProtectedRuntimePath($rel)
            || (!$hasVendorDir && str_starts_with($rel, 'vendor/'));
    }

    private static function verifySingleUnpackedFile(
        string $root, string $rel, string $expectedSha256, ZipSecurityGuard $securityGuard,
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

    private static function syncSettingsCompanionIfWritable(
        string $root, JsonFileKeyRing $ring, bool $onlyIfMissing = false,
    ): void {
        $target = $root . self::REL_SETTINGS_TRUSTED_KEYRING;
        if ((!$onlyIfMissing || !file_exists($target)) && self::isOptionalTargetWritable($target)) {
            self::writeKeyRingJson($target, $ring);
        }
    }

    private static function isOptionalTargetWritable(string $targetPath): bool
    {
        $dir = dirname($targetPath);
        return !is_link($targetPath) && !is_link($dir) && is_dir($dir) && is_writable($dir)
            && (!file_exists($targetPath) || (is_file($targetPath) && is_writable($targetPath)));
    }

    /** @throws UpdaterException If keyring JSON encoding or atomic persistence fails. */
    private static function writeKeyRingJson(string $targetPath, JsonFileKeyRing $ring, int $mode = 0640): void
    {
        $formatted = json_encode($ring->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($formatted === false) {
            throw new UpdaterException(sprintf('Failed to encode keyring JSON for target: %s', $targetPath));
        }
        AtomicFileWriter::writeAtomically($targetPath, $formatted . "\n", $mode);
        $parentDir = dirname($targetPath);
        if (basename($parentDir) === 'tuf_history') {
            self::ensureRuntimeGroupReadable(dirname($parentDir));
        }
        self::ensureRuntimeGroupReadable($parentDir);
        self::ensureRuntimeGroupReadable($targetPath);
    }

    private static function ensureRuntimeGroupReadable(string $path): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || is_link($path) || !function_exists('posix_geteuid')
            || posix_geteuid() !== 0 || !function_exists('posix_getgrnam')) {
            return;
        }
        $group = posix_getgrnam('www-data');
        if (is_array($group)) {
            $gid = $group['gid'];
            AtomicFileWriter::invokeFilesystem(static fn(): bool => chgrp($path, $gid));
        }
    }

    private static function normRoot(string $projectRoot): string
    {
        return rtrim(str_replace('\\', '/', $projectRoot), '/');
    }
}
