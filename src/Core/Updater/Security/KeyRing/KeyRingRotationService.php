<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\KeyRing;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;
use App\Core\Updater\Security\PackageEnvelopeVerifier;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Service\AtomicFileWriter;
use ZipArchive;

/**
 * Verifies and applies TUF-inspired `keyring_rotation.json` bundles signed by an offline `root` key.
 * Rejects tampered embedded ZIP envelopes BEFORE `ZipArchive::open()`.
 */
final readonly class KeyRingRotationService
{
    public const string ROTATION_FILENAME = 'keyring_rotation.json';

    private SignatureAlgorithmRegistry $registry;

    public function __construct(
        ?SignatureAlgorithmRegistry $registry = null,
        private ?string $simulatedNow = null,
    ) {
        $this->registry = $registry ?? new SignatureAlgorithmRegistry();
    }

    /** @param array<string, mixed> $rotationData */
    public static function buildSignablePayload(array $rotationData): string
    {
        $clean = $rotationData;
        unset($clean['signatures'], $clean['signature']);
        $sorted = self::sortAssociativeKeysRecursively($clean);

        return (string) json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<int|string, mixed> $value @return array<int|string, mixed> */
    private static function sortAssociativeKeysRecursively(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $k => $item) {
            if (is_array($item)) {
                $value[$k] = self::sortAssociativeKeysRecursively($item);
            }
        }

        return $value;
    }

    /** @param list<string> $allowedRoles */
    public function verifyEnvelopeAndRotateIfPresent(
        string $zipPath,
        ?KeyRingInterface $initialRing,
        ZipSecurityGuard $securityGuard,
        array $allowedRoles = [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX],
        ?string $persistKeyringPath = null,
        bool $requireEnvelope = true,
        bool $detachedEnvelopeVerified = false,
    ): ?KeyRingInterface {
        if ($initialRing === null) {
            $securityGuard->validateArchive($zipPath);

            return null;
        }

        $verifier = new PackageEnvelopeVerifier($this->registry, $this->simulatedNow);
        $preRoles = array_values(array_unique($allowedRoles));
        $status = $verifier->inspectEmbeddedEnvelopeStatus($zipPath, $initialRing, $preRoles);
        if ($status === 'invalid') {
            throw new UpdaterException(
                'Pre-extraction ZIP cryptographic envelope verification failed (tampered or untrusted archive).'
            );
        }
        if ($status === 'absent' && $requireEnvelope && !$detachedEnvelopeVerified) {
            throw new UpdaterException(
                'Pre-extraction ZIP cryptographic envelope signature is missing (embedded EOCD or .sig required).'
            );
        }

        $securityGuard->validateArchive($zipPath);
        $rotatedRing = $this->applyFromZipIfPresent($zipPath, $initialRing, $persistKeyringPath);
        if ($status === 'unknown_key_digest_intact') {
            if ($rotatedRing === $initialRing) {
                throw new UpdaterException(
                    'Pre-extraction ZIP cryptographic envelope signed by unknown key without root keyring rotation.'
                );
            }
            $verifier->assertValidEmbeddedEnvelopeIfPresent($zipPath, $rotatedRing, $preRoles);
        }

        return $rotatedRing;
    }

    public static function persistRotatedRing(
        ?KeyRingInterface $initialRing,
        ?KeyRingInterface $effectiveRing,
        ?string $persistPath,
    ): void {
        if (
            $persistPath === null
            || trim($persistPath) === ''
            || !$effectiveRing instanceof JsonFileKeyRing
            || $effectiveRing === $initialRing
        ) {
            return;
        }
        $formatted = (string) json_encode($effectiveRing->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        AtomicFileWriter::writeAtomically($persistPath, $formatted, 0644);
        TufKeyringPersistenceHelper::syncCompanionArtifactsForLiveKeyringPath($persistPath, $effectiveRing);
    }

    /**
     * Upgrades a pre-TUF `0.0.1` keyring (containing 0 `root` keys) to the `0.0.2` TUF keyring
     * only when `config/updater/tuf_bootstrap_keyring.json` preserves every existing public key.
     */
    public static function bootstrapLegacyPreTufKeyring(string $projectRoot): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $livePath = $root . '/config/updater/keyring.json';
        $bootPath = $root . '/config/updater/tuf_bootstrap_keyring.json';
        $pair = self::loadBootstrapRingPair($livePath, $bootPath);
        if ($pair === null || !self::canSafelyBootstrapLegacyRing($pair['live'], $pair['boot'])) {
            return false;
        }

        AtomicFileWriter::writeAtomically($livePath, $pair['boot_raw'], 0644);

        return true;
    }

    /** @return array{live: JsonFileKeyRing, boot: JsonFileKeyRing, boot_raw: string}|null */
    private static function loadBootstrapRingPair(string $livePath, string $bootPath): ?array
    {
        $readable = is_file($livePath) && is_file($bootPath) && !is_link($livePath) && !is_link($bootPath);
        $liveRaw = $readable ? (string) @file_get_contents($livePath) : '';
        $bootRaw = $readable ? (string) @file_get_contents($bootPath) : '';
        $liveArr = $liveRaw !== '' && json_validate($liveRaw) ? json_decode($liveRaw, true) : null;
        $bootArr = $bootRaw !== '' && json_validate($bootRaw) ? json_decode($bootRaw, true) : null;

        return is_array($liveArr) && is_array($bootArr)
            ? [
                'live'     => JsonFileKeyRing::fromArray($liveArr),
                'boot'     => JsonFileKeyRing::fromArray($bootArr),
                'boot_raw' => $bootRaw,
            ]
            : null;
    }

    private static function canSafelyBootstrapLegacyRing(JsonFileKeyRing $liveRing, JsonFileKeyRing $bootRing): bool
    {
        foreach ($liveRing->getAllKeys() as $existing) {
            if ($existing->role === KeyRingEntryDto::ROLE_ROOT) {
                return false;
            }
            $candidate = $bootRing->findKey($existing->keyId);
            $sameKey = $candidate !== null
                && hash_equals(strtolower($existing->publicKey), strtolower($candidate->publicKey));
            if (!$sameKey) {
                return false;
            }
        }

        return array_any(
            $bootRing->getAllKeys(),
            static fn(KeyRingEntryDto $k): bool => $k->role === KeyRingEntryDto::ROLE_ROOT && $k->isActive()
        );
    }

    /**
     * Inspects `$zipPath` for an optional `keyring_rotation.json` and applies it if signed by an active `root` key.
     */
    public function applyFromZipIfPresent(
        string $zipPath,
        KeyRingInterface $currentRing,
        ?string $persistKeyringPath = null,
    ): KeyRingInterface {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return $currentRing;
        }
        $raw = $zip->getFromName(self::ROTATION_FILENAME);
        if ($raw === false) {
            $raw = $zip->getFromName('ammonly/' . self::ROTATION_FILENAME);
        }
        $zip->close();

        return is_string($raw) && trim($raw) !== ''
            ? $this->verifyAndApplyJson($raw, $currentRing, $persistKeyringPath)
            : $currentRing;
    }

    public function verifyAndApplyJson(
        string $rawJson,
        KeyRingInterface $currentRing,
        ?string $persistKeyringPath = null,
    ): JsonFileKeyRing {
        if (!json_validate($rawJson)) {
            throw new UpdaterException('Invalid JSON in keyring_rotation.json.');
        }
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            throw new UpdaterException('Malformed object in keyring_rotation.json.');
        }

        $currentVersion = $currentRing instanceof JsonFileKeyRing ? $currentRing->getKeyringVersion() : 1;
        $targetVersion = isset($decoded['keyring_version']) && is_numeric($decoded['keyring_version'])
            ? (int) $decoded['keyring_version']
            : 0;
        if ($targetVersion < $currentVersion) {
            throw new UpdaterException(sprintf(
                'Keyring rotation version %d is older than installed keyring version %d (anti-rollback violation).',
                $targetVersion,
                $currentVersion
            ));
        }

        $this->assertValidRootSignature($decoded, $currentRing);
        if ($targetVersion === $currentVersion && $currentRing instanceof JsonFileKeyRing) {
            return $currentRing;
        }

        $nextRing = JsonFileKeyRing::fromArray($decoded);
        $this->assertAntiLockoutInvariants($nextRing);
        $this->assertIncomingRootThresholdIfChanged($decoded, $currentRing, $nextRing);
        self::persistRotatedRing($currentRing, $nextRing, $persistKeyringPath);

        return $nextRing;
    }

    /** @param array<string, mixed> $decoded */
    private function assertIncomingRootThresholdIfChanged(
        array $decoded,
        KeyRingInterface $currentRing,
        JsonFileKeyRing $nextRing,
    ): void {
        $oldThreshold = $currentRing instanceof JsonFileKeyRing ? $currentRing->getRootThreshold() : 1;
        $newThreshold = $nextRing->getRootThreshold();
        $rootKeysChanged = $this->extractActiveRootKeyMap($currentRing) !== $this->extractActiveRootKeyMap($nextRing);
        if (!$rootKeysChanged && $newThreshold <= $oldThreshold) {
            return;
        }

        $rawSigs = is_array($decoded['signatures'] ?? null) ? $decoded['signatures'] : [];
        $payload = self::buildSignablePayload($decoded);
        /** @var array<string, true> $verifiedNewRootFingerprints */
        $verifiedNewRootFingerprints = [];
        foreach ($rawSigs as $sigItem) {
            $verifiedFingerprint = $this->resolveVerifiedRootKeyFingerprint($sigItem, $payload, $nextRing);
            if ($verifiedFingerprint !== null) {
                $verifiedNewRootFingerprints[$verifiedFingerprint] = true;
            }
        }
        $validCount = count($verifiedNewRootFingerprints);
        if ($validCount < $newThreshold) {
            throw new UpdaterException(sprintf(
                'Keyring rotation incoming root quorum not met: %d distinct valid incoming root signature(s), '
                . '%d required (TUF dual-threshold verification).',
                $validCount,
                $newThreshold
            ));
        }
    }

    /** @return array<string, string> */
    private function extractActiveRootKeyMap(KeyRingInterface $ring): array
    {
        $map = [];
        foreach ($ring->getAllKeys() as $entry) {
            if (
                $entry->role === KeyRingEntryDto::ROLE_ROOT
                && $entry->isActive()
                && !$entry->isRevoked()
                && $entry->isTimeValid($this->simulatedNow)
            ) {
                $map[$entry->keyId] = JsonFileKeyRing::keyFingerprint($entry);
            }
        }
        ksort($map);

        return $map;
    }

    /** @param array<string, mixed> $decoded */
    private function assertValidRootSignature(array $decoded, KeyRingInterface $currentRing): void
    {
        $rawSigs = $decoded['signatures'] ?? null;
        if (!is_array($rawSigs) || $rawSigs === []) {
            throw new UpdaterException('Keyring rotation bundle contains no root cryptographic signatures.');
        }

        $requiredThreshold = $currentRing instanceof JsonFileKeyRing ? $currentRing->getRootThreshold() : 1;
        $payload = self::buildSignablePayload($decoded);
        /** @var array<string, true> $verifiedRootFingerprints */
        $verifiedRootFingerprints = [];
        foreach ($rawSigs as $sigItem) {
            $verifiedFingerprint = $this->resolveVerifiedRootKeyFingerprint($sigItem, $payload, $currentRing);
            if ($verifiedFingerprint !== null) {
                $verifiedRootFingerprints[$verifiedFingerprint] = true;
            }
        }
        $validCount = count($verifiedRootFingerprints);
        if ($validCount === 0) {
            throw new UpdaterException('Keyring rotation signature verification failed: active root key required.');
        }
        if ($validCount < $requiredThreshold) {
            throw new UpdaterException(sprintf(
                'Keyring rotation root quorum not met: %d distinct valid root signature(s), %d required.',
                $validCount,
                $requiredThreshold
            ));
        }
    }

    private function resolveVerifiedRootKeyFingerprint(
        mixed $sigItem,
        string $payload,
        KeyRingInterface $currentRing,
    ): ?string {
        if (!is_array($sigItem)) {
            return null;
        }
        $keyId = trim((string) ($sigItem['key_id'] ?? ''));
        $sigB64 = trim((string) ($sigItem['signature'] ?? ''));
        $entry = $keyId !== '' ? $currentRing->findKey($keyId) : null;
        $algo = $entry !== null ? strtolower(trim((string) ($sigItem['algorithm'] ?? $entry->algorithm))) : '';
        if (
            $entry === null
            || $sigB64 === ''
            || $entry->role !== KeyRingEntryDto::ROLE_ROOT
            || !$entry->isActive()
            || $entry->isRevoked()
            || !$entry->isTimeValid($this->simulatedNow)
            || $algo !== strtolower(trim($entry->algorithm))
        ) {
            return null;
        }
        $handler = $this->registry->find($algo);

        return ($handler !== null && $handler->verify($payload, $sigB64, $entry->publicKey))
            ? JsonFileKeyRing::keyFingerprint($entry)
            : null;
    }

    private function assertAntiLockoutInvariants(JsonFileKeyRing $nextRing): void
    {
        /** @var array<string, true> $activeRootFingerprints */
        $activeRootFingerprints = [];
        $hasActiveRelease = false;
        foreach ($nextRing->getAllKeys() as $entry) {
            if (!$entry->isActive() || $entry->isRevoked() || !$entry->isTimeValid($this->simulatedNow)) {
                continue;
            }
            if ($entry->role === KeyRingEntryDto::ROLE_ROOT) {
                $activeRootFingerprints[JsonFileKeyRing::keyFingerprint($entry)] = true;
            } elseif ($entry->role === KeyRingEntryDto::ROLE_RELEASE) {
                $hasActiveRelease = true;
            }
        }

        if (!$hasActiveRelease || count($activeRootFingerprints) < $nextRing->getRootThreshold()) {
            throw new UpdaterException(
                'Refusing self-locking keyring rotation: rotated keyring must retain active root quorum and release '
                . 'keys.'
            );
        }
    }
}
