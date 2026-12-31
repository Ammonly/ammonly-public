<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use App\Core\Updater\Security\KeyRing\TufKeyringPersistenceHelper;
use Exception;
use PDO;

/**
 * Verifies the on-disk post-install TUF trust chain for `dm-verity` integrity checks:
 * root-signed `keyring.json` rotations against `tuf_bootstrap_keyring.json`, signed baseline
 * `installed_manifest_<tier>.json`, and signed active hotfix manifests (`storage/updates/hotfix_manifests/*.json`).
 *
 * @phpstan-type HotfixOverrideItem array{sha256: ?string, deleted: bool, valid: bool}
 * @package App\Core\Updater\Security
 */
final readonly class InstalledTrustChainVerifier
{
    public function __construct(
        private string $projectRoot,
        private ?KeyRingInterface $overrideRing = null,
        private ?bool $requireSignedBaseline = null,
    ) {
    }

    /** @return array{0: ?KeyRingInterface, 1: bool} */
    public function resolveTrustedKeyRing(): array
    {
        if ($this->overrideRing !== null && self::hasCryptographicKeys($this->overrideRing)) {
            return [$this->overrideRing, false];
        }
        $boot = $this->loadOnDiskKeyRing('tuf_bootstrap_keyring.json');
        $live = $this->loadOnDiskKeyRing('keyring.json');
        $livePath = $this->projectRoot . '/config/updater/keyring.json';
        if ($boot === null || $live === null) {
            return ($boot !== null && (is_link($livePath) || file_exists($livePath)))
                ? [$this->resolveLastVerifiedAnchorFromHistory($boot), true]
                : [$live ?? $boot, false];
        }

        if ($live->getKeyringVersion() > $boot->getKeyringVersion()) {
            $resolved = $this->verifyRotatedOnDiskLiveRing($boot);
        } else {
            $resolved = self::doRingsMatch($boot, $live) ? [$live, false] : [$boot, true];
        }

        return $resolved;
    }

    /** @return array{0: KeyRingInterface, 1: bool} */
    private function verifyRotatedOnDiskLiveRing(JsonFileKeyRing $boot): array
    {
        $rawLive = (string) @file_get_contents($this->projectRoot . '/config/updater/keyring.json');
        try {
            return [$this->verifyChainFromAnchor($boot, $rawLive), false];
        } catch (Exception $e) {
            error_log('[InstalledTrustChainVerifier] Tampered keyring.json detected: ' . $e->getMessage());

            return [$this->resolveLastVerifiedAnchorFromHistory($boot), true];
        }
    }

    public function verifyChainFromAnchor(JsonFileKeyRing $anchor, string $targetRawJson): JsonFileKeyRing
    {
        $decoded = $targetRawJson !== '' && json_validate($targetRawJson) ? json_decode($targetRawJson, true) : null;
        $targetVer = is_array($decoded) && is_numeric($decoded['keyring_version'] ?? null)
            ? (int) $decoded['keyring_version']
            : 0;
        $svc = new KeyRingRotationService();
        $cursor = $anchor;
        foreach (TufKeyringPersistenceHelper::loadOrderedHistoryStepRawFiles(
            $this->projectRoot,
            $anchor->getKeyringVersion(),
            $targetVer
        ) as $stepRaw) {
            $cursor = $svc->verifyAndApplyJson($stepRaw, $cursor);
        }

        return $svc->verifyAndApplyJson($targetRawJson, $cursor);
    }

    private function resolveLastVerifiedAnchorFromHistory(JsonFileKeyRing $boot): JsonFileKeyRing
    {
        $svc = new KeyRingRotationService();
        $cursor = $boot;
        $steps = TufKeyringPersistenceHelper::loadOrderedHistoryStepRawFiles(
            $this->projectRoot,
            $boot->getKeyringVersion(),
            PHP_INT_MAX
        );
        foreach ($steps as $stepRaw) {
            try {
                $cursor = $svc->verifyAndApplyJson($stepRaw, $cursor);
            } catch (Exception) {
                break;
            }
        }
        $trustedFile = $this->projectRoot . TufKeyringPersistenceHelper::REL_TRUSTED_KEYRING;
        if (!is_link($trustedFile) && is_file($trustedFile) && is_readable($trustedFile)) {
            try {
                $rawTrusted = (string) @file_get_contents($trustedFile);
                $decoded = json_validate($rawTrusted) ? json_decode($rawTrusted, true) : null;
                $cand = is_array($decoded) ? JsonFileKeyRing::fromArray($decoded) : null;
                if ($cand !== null && $cand->getKeyringVersion() > $cursor->getKeyringVersion()) {
                    $cursor = $svc->verifyAndApplyJson($rawTrusted, $cursor);
                }
            } catch (Exception $e) {
                error_log('[InstalledTrustChainVerifier] Trusted keyring fallback skipped: ' . $e->getMessage());
            }
        }

        return $cursor;
    }

    public function isVerifiedRotatedTufKeyring(string $absPath): bool
    {
        $raw = (string) @file_get_contents($absPath);
        $decoded = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        $version = is_array($decoded) && is_numeric($decoded['keyring_version'] ?? null)
            ? (int) $decoded['keyring_version']
            : 0;
        $anchor = $this->overrideRing ?? $this->loadOnDiskKeyRing('tuf_bootstrap_keyring.json');
        if ($version < 1 || $anchor === null) {
            return false;
        }
        if ($version === 1) {
            return $this->matchesUntouchedBootstrapKeyring($absPath, $anchor);
        }
        $verified = false;
        try {
            if ($anchor instanceof JsonFileKeyRing) {
                $this->verifyChainFromAnchor($anchor, $raw);
            } else {
                (new KeyRingRotationService())->verifyAndApplyJson($raw, $anchor);
            }
            $verified = true;
        } catch (Exception $e) {
            error_log('[InstalledTrustChainVerifier] Unverified keyring rotation rejected: ' . $e->getMessage());
        }

        return $verified;
    }

    private function matchesUntouchedBootstrapKeyring(string $absPath, KeyRingInterface $anchor): bool
    {
        if (!($anchor instanceof JsonFileKeyRing) || is_link($absPath) || !is_readable($absPath)) {
            return false;
        }
        $live = JsonFileKeyRing::fromFile($absPath);

        return $live->getKeyringVersion() === $anchor->getKeyringVersion()
            && $live->getRootThreshold() >= $anchor->getRootThreshold()
            && self::doRingsMatch($anchor, $live);
    }

    /** @param list<string> $allowedRoles */
    public function isManifestSignatureTrusted(
        UpdateManifestDto $manifest,
        ?KeyRingInterface $keyRing,
        array $allowedRoles,
    ): bool {
        $revoked = $keyRing === null
            || ($manifest->isHotfix()
                ? ($manifest->patchId !== null && $keyRing->isPatchRevoked($manifest->patchId))
                : $keyRing->isReleaseRevoked($manifest->version));
        if ($revoked || $keyRing === null) {
            return false;
        }
        $registry = new SignatureAlgorithmRegistry();
        $payload = $manifest->getSignablePayload();
        $verifiedBySigList = array_any(
            $manifest->signatures,
            fn($sig): bool => $this->doesKeyVerifyPayload(
                $keyRing->findKey($sig->keyId), $sig->signature, $payload, $allowedRoles, $manifest, $registry
            )
        );

        return $verifiedBySigList || ($manifest->signatures === [] && $manifest->signature !== null
            && array_any(
                $keyRing->getAllKeys(),
                fn(KeyRingEntryDto $k): bool => $this->doesKeyVerifyPayload(
                    $k, $manifest->signature, $payload, $allowedRoles, $manifest, $registry
                )
            ));
    }

    /** @return array{0: array<string, HotfixOverrideItem>, 1: int} */
    public function collectActiveHotfixOverrides(?PDO $pdo, AppTier $tier, ?KeyRingInterface $trustedRing): array
    {
        if ($pdo === null) {
            return [[], 0];
        }
        try {
            $repo = new SqlSystemPatchRepository($pdo, $tier->prefix());
            $overrides = [];
            $activeCount = 0;
            foreach ($repo->listPatches(1, 100)['items'] as $patch) {
                if (!in_array($patch->status, ['active', 'health_warning'], true)) {
                    continue;
                }
                $activeCount++;
                $this->mergePatchManifestOverrides($patch->patchId, $patch->touchedFiles, $trustedRing, $overrides);
            }

            return [$overrides, $activeCount];
        } catch (Exception $e) {
            error_log('[InstalledTrustChainVerifier] Hotfix query skipped: ' . $e->getMessage());

            return [[], 0];
        }
    }

    /**
     * @param list<string> $touchedFiles
     * @param array<string, HotfixOverrideItem> $overrides
     */
    private function mergePatchManifestOverrides(
        string $patchId,
        array $touchedFiles,
        ?KeyRingInterface $trustedRing,
        array &$overrides,
    ): void {
        $hfManifest = $this->loadHotfixManifestSafe($patchId);
        $needSig = $trustedRing !== null || $this->requireSignedBaseline === true;
        $sigOk = $hfManifest !== null && (!$needSig || $this->isManifestSignatureTrusted(
            $hfManifest,
            $trustedRing,
            [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX]
        ));
        $mapped = $hfManifest !== null ? $this->mapHotfixManifestItems($hfManifest, $sigOk) : [];
        foreach ($touchedFiles as $touched) {
            $norm = ltrim(str_replace('\\', '/', $touched), '/');
            if ($norm !== '') {
                $overrides[$norm] = $mapped[$norm] ?? ['sha256' => null, 'deleted' => false, 'valid' => false];
            }
        }
        foreach ($mapped as $norm => $item) {
            $overrides[$norm] = $item;
        }
    }

    private function loadHotfixManifestSafe(string $patchId): ?UpdateManifestDto
    {
        $safeId = (string) preg_replace('/[^\w.-]/', '_', trim($patchId));
        $file = $this->projectRoot . '/storage/updates/hotfix_manifests/' . $safeId . '.json';
        $raw = (!is_link($file) && is_file($file) && is_readable($file)) ? (string) @file_get_contents($file) : '';
        $decoded = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? UpdateManifestDto::fromArray($decoded) : null;
    }

    /** @return array<string, HotfixOverrideItem> */
    private function mapHotfixManifestItems(UpdateManifestDto $hfManifest, bool $sigOk): array
    {
        $mapped = [];
        foreach ($hfManifest->filesAddOrUpdate as $item) {
            $norm = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if ($norm !== '') {
                $mapped[$norm] = ['sha256' => strtolower(trim($item['sha256'])), 'deleted' => false, 'valid' => $sigOk];
            }
        }
        foreach ($hfManifest->filesDelete as $del) {
            $norm = ltrim(str_replace('\\', '/', $del), '/');
            if ($norm !== '') {
                $mapped[$norm] = ['sha256' => null, 'deleted' => true, 'valid' => $sigOk];
            }
        }

        return $mapped;
    }

    /** @param list<string> $allowedRoles */
    private function doesKeyVerifyPayload(
        ?KeyRingEntryDto $entry,
        string $sigB64,
        string $payload,
        array $allowedRoles,
        UpdateManifestDto $manifest,
        SignatureAlgorithmRegistry $registry,
    ): bool {
        if ($entry === null || !$entry->isActive() || $entry->isRevoked()
            || !in_array($entry->role, $allowedRoles, true)
            || !$entry->isTimeValid($manifest->signedAt)
            || !$entry->isTimeValid()
        ) {
            return false;
        }
        $handler = $registry->find(strtolower(trim($entry->algorithm)));
        $allPaths = [
            ...array_map(static fn(array $i): string => $i['target_path'], $manifest->filesAddOrUpdate),
            ...$manifest->filesDelete,
        ];

        return $handler !== null && $handler->verify($payload, $sigB64, $entry->publicKey)
            && !array_any($allPaths, static fn(string $p): bool => !$entry->isPathAllowed($p));
    }

    private function loadOnDiskKeyRing(string $filename): ?JsonFileKeyRing
    {
        $path = $this->projectRoot . '/config/updater/' . $filename;
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $ring = JsonFileKeyRing::fromFile($path);

        return self::hasCryptographicKeys($ring) ? $ring : null;
    }

    private static function hasCryptographicKeys(KeyRingInterface $ring): bool
    {
        return array_any($ring->getAllKeys(), static fn(KeyRingEntryDto $k): bool => trim($k->publicKey) !== '');
    }

    private static function doRingsMatch(JsonFileKeyRing $boot, JsonFileKeyRing $live): bool
    {
        if (count($boot->getAllKeys()) !== count($live->getAllKeys())) {
            return false;
        }
        foreach ($boot->getAllKeys() as $id => $entry) {
            $cand = $live->findKey($id);
            if ($cand === null || $cand->role !== $entry->role || $cand->status !== $entry->status
                || !hash_equals(strtolower($entry->publicKey), strtolower($cand->publicKey))
            ) {
                return false;
            }
        }

        return true;
    }
}
