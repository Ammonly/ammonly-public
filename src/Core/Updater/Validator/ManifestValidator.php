<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\{KeyRingInterface, UpdatePolicyInterface};
use App\Core\Updater\Dto\{KeyRingEntryDto, UpdateManifestDto};
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Security\Policy\ThresholdQuorumPolicy;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;

/** Validates release and manual hotfix manifests against runtime environment and cryptographic keys. */
final class ManifestValidator
{
    private const array ALLOWED_PACKAGE_TYPES = [UpdateManifestDto::TYPE_RELEASE, UpdateManifestDto::TYPE_HOTFIX];
    private const array HOTFIX_SIGNER_ROLES = [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX];

    private readonly SignatureAlgorithmRegistry $registry;

    public function __construct(
        private readonly ?string $publicKey = null,
        private readonly ?KeyRingInterface $keyRing = null,
        private readonly ?UpdatePolicyInterface $policy = null,
        ?SignatureAlgorithmRegistry $registry = null,
        private readonly bool $requireSignature = true,
        private readonly HotfixApplicabilityPolicy $hotfixPolicy = new HotfixApplicabilityPolicy(),
        private readonly bool $allowUnsupportedJump = false,
    ) {
        $this->registry = $registry ?? new SignatureAlgorithmRegistry();
    }

    /**
     * @param list<string>|null $appliedHotfixIds Active `patch_id` values installed on `$currentSystemVersion`.
     * @return list<string>
     */
    public function validate(
        UpdateManifestDto $manifest, ?string $currentSystemVersion = null, int $currentSystemEpoch = 1,
        ?string $activeTier = null, ?bool $allowUnsupportedJump = null, ?array $appliedHotfixIds = null,
    ): array {
        if (!in_array($manifest->packageType, self::ALLOWED_PACKAGE_TYPES, true)) {
            return [sprintf('Unsupported package_type "%s" in update manifest.', $manifest->packageType)];
        }
        $effectiveEpoch = $manifest->isHotfix() ? 0 : $currentSystemEpoch;
        $allowJump = $allowUnsupportedJump ?? $this->allowUnsupportedJump;

        return [
            ...$this->validateEnvironmentAndIdentity(
                $manifest, $currentSystemVersion, $activeTier, $allowJump, $appliedHotfixIds
            ),
            ...$this->evaluateManifestSecurity($manifest, $effectiveEpoch),
        ];
    }

    /** @return list<string> */
    private function evaluateManifestSecurity(UpdateManifestDto $manifest, int $currentSystemEpoch): array
    {
        $effectiveKeyRing = $this->resolveEffectiveKeyRing();
        $hasManifestSignature = ($manifest->signature !== null && trim($manifest->signature) !== '')
            || $manifest->signatures !== [];

        if ($effectiveKeyRing !== null && ($hasManifestSignature || $this->requireSignature)) {
            return $this->verifyCryptographicSecurity($manifest, $effectiveKeyRing, $currentSystemEpoch);
        }
        if ($effectiveKeyRing === null && $this->requireSignature) {
            return ['Update package cryptographic signature verification is required, '
                . 'but no trusted keyring or public key is configured.'];
        }
        $baselinePolicy = $this->policy ?? new ThresholdQuorumPolicy(minSignatures: 0, registry: $this->registry);

        return $baselinePolicy->evaluate($manifest, $currentSystemEpoch, $effectiveKeyRing ?? new JsonFileKeyRing([]));
    }

    /** @param list<string>|null $appliedHotfixIds @return list<string> */
    private function validateEnvironmentAndIdentity(
        UpdateManifestDto $manifest, ?string $currentSystemVersion, ?string $activeTier = null,
        bool $allowUnsupportedJump = false, ?array $appliedHotfixIds = null,
    ): array {
        $errors = $this->validateTargetTierAlignment($manifest->targetTier, $activeTier);
        if (version_compare(PHP_VERSION, $manifest->phpMin, '<')) {
            $errors[] = sprintf(
                'PHP version %s does not meet the minimum required version %s.', PHP_VERSION, $manifest->phpMin
            );
        }
        foreach ($manifest->requiredExtensions as $ext) {
            if (!extension_loaded($ext)) {
                $errors[] = sprintf('Required PHP extension "%s" is not installed or enabled.', $ext);
            }
        }
        foreach ($manifest->filesAddOrUpdate as $fileItem) {
            $targetPath = (string) ($fileItem['target_path'] ?? '');
            $sha256 = isset($fileItem['sha256']) ? trim((string) $fileItem['sha256']) : '';
            if ($sha256 === '' || !preg_match('/^[a-fA-F\d]{64}$/', $sha256)) {
                $errors[] = sprintf('Missing or invalid SHA-256 checksum in manifest for file "%s".', $targetPath);
            }
        }

        return $manifest->isHotfix()
            ? [...$errors, ...$this->validateHotfixIdentity($manifest, $currentSystemVersion)]
            : [...$errors, ...$this->validateReleaseIdentityAndVersion(
                $manifest, $currentSystemVersion, $allowUnsupportedJump, $appliedHotfixIds
            )];
    }

    /** @return list<string> */
    private function validateHotfixIdentity(UpdateManifestDto $manifest, ?string $currentSystemVersion): array
    {
        $errors = [];
        $patchId = trim((string) ($manifest->patchId ?? ''));
        if ($patchId === '' || preg_match('/\A[\w.-]{1,100}\z/', $patchId) !== 1) {
            $errors[] = 'Hotfix manifest must declare a valid patch_id (1-100 alphanumeric, dot, underscore, or dash).';
        }
        if ($manifest->filesAddOrUpdate === [] && $manifest->filesDelete === []) {
            $errors[] = 'Hotfix manifest must specify at least one file in files.add_or_update or files.delete.';
        }

        return [...$errors, ...$this->hotfixPolicy->validate($manifest, $currentSystemVersion)];
    }

    /** @param list<string>|null $appliedHotfixIds @return list<string> */
    private function validateReleaseIdentityAndVersion(
        UpdateManifestDto $manifest, ?string $currentSystemVersion,
        bool $allowUnsupportedJump = false, ?array $appliedHotfixIds = null,
    ): array {
        if (!$manifest->hasExplicitVersion || trim($manifest->version) === '') {
            return ['Target release version cannot be empty and must be explicitly declared in manifest.json.'];
        }

        return [
            ...$this->validateVersionProgression($manifest, $currentSystemVersion, $allowUnsupportedJump),
            ...$this->validateRequiredHotfixes($manifest, $currentSystemVersion, $appliedHotfixIds),
        ];
    }

    /** @param list<string>|null $appliedHotfixIds @return list<string> */
    private function validateRequiredHotfixes(
        UpdateManifestDto $manifest, ?string $currentSystemVersion, ?array $appliedHotfixIds,
    ): array {
        $curr = ltrim(trim((string) $currentSystemVersion), 'vV');
        $target = ltrim(trim($manifest->version), 'vV');
        if ($manifest->requiredHotfixes === [] || $curr === '' || $curr === $target) {
            return [];
        }
        $appliedSet = array_fill_keys(array_map('trim', $appliedHotfixIds ?? []), true);
        $missing = array_values(array_filter(
            $manifest->requiredHotfixes, static fn(string $req): bool => !isset($appliedSet[trim($req)])
        ));

        return $missing === [] ? [] : [sprintf(
            'Upgrade from version %s to %s requires active pre-upgrade hotfix(es) [%s] from release %s first.',
            $curr, $target, implode(', ', $missing), $curr
        )];
    }

    /** @return list<string> */
    private function validateTargetTierAlignment(?string $manifestTier, ?string $activeTier): array
    {
        if ($manifestTier === null || trim($manifestTier) === '') {
            return [];
        }

        $normManifestTier = strtolower(trim($manifestTier));
        $allowedTiers = [...TierRegistry::names(), 'all'];
        if (!in_array($normManifestTier, $allowedTiers, true)) {
            return [sprintf('Unsupported target_tier "%s" in update manifest.', $manifestTier)];
        }

        $normActive = $activeTier !== null ? strtolower(trim($activeTier)) : '';
        $isMismatch = $normManifestTier !== 'all' && $normActive !== '' && $normManifestTier !== $normActive;

        return $isMismatch
            ? [sprintf(
                'Update package target tier "%s" does not match current installation tier "%s".',
                $normManifestTier,
                $normActive
            )]
            : [];
    }

    /** @return list<string> */
    private function validateVersionProgression(
        UpdateManifestDto $manifest, ?string $currentSystemVersion, bool $allowUnsupportedJump = false,
    ): array {
        $curr = $currentSystemVersion !== null ? trim($currentSystemVersion) : '';
        $normCurr = ltrim($curr, 'vV');
        $normTarget = ltrim(trim($manifest->version), 'vV');
        $minUpgrade = ltrim(trim((string) $manifest->minUpgradeVersion), 'vV');
        $from = $manifest->fromVersion !== null ? trim($manifest->fromVersion) : '';
        $matchesBaseline = $from === '' || $curr === '' || $curr === $from || $curr === trim($manifest->version);

        $error = match (true) {
            $normCurr !== '' && version_compare($normTarget, $normCurr, '<') => sprintf(
                'Target release version %s cannot be lower than installed system version %s.',
                $manifest->version, $curr
            ),
            $minUpgrade !== '' && $normCurr !== '' && version_compare($normCurr, $minUpgrade, '<') => sprintf(
                'In-place upgrade from version %s to %s is not supported (minimum upgrade baseline is %s; '
                . '0.0.x instances cannot be migrated). Perform a clean fresh installation of %s.',
                $curr, $manifest->version, $minUpgrade, $manifest->version
            ),
            !$matchesBaseline && !$allowUnsupportedJump && version_compare($curr, $from, '<') => sprintf(
                'Installed system version %s is lower than required upgrade baseline %s. '
                . 'Upgrade sequentially version-by-version to %s first.', $curr, $from, $from
            ),
            !$matchesBaseline && !$allowUnsupportedJump => sprintf(
                'Installed system version %s does not match required upgrade baseline %s. '
                . 'Sequential version-by-version upgrade is required.', $curr, $from
            ),
            default => null,
        };

        return $error !== null ? [$error] : [];
    }

    /** @return list<string> */
    private function verifyCryptographicSecurity(
        UpdateManifestDto $manifest,
        KeyRingInterface $keyRing,
        int $currentSystemEpoch,
    ): array {
        if ($this->policy !== null || $manifest->signatures !== []) {
            return $this->verifyQuorumSignatures($manifest, $keyRing, $currentSystemEpoch);
        }

        return $this->verifyLegacySingleSignature($manifest, $keyRing, $currentSystemEpoch);
    }

    /** @return list<string> */
    private function verifyQuorumSignatures(
        UpdateManifestDto $manifest,
        KeyRingInterface $keyRing,
        int $currentSystemEpoch,
    ): array {
        $requiredRoles = $manifest->isHotfix() ? [] : [KeyRingEntryDto::ROLE_RELEASE];
        $policy = $this->policy ?? new ThresholdQuorumPolicy(
            minSignatures: 1,
            requiredRoles: $requiredRoles,
            registry: $this->registry
        );
        $errors = $policy->evaluate($manifest, $currentSystemEpoch, $keyRing);
        if ($errors === [] && $this->policy === null && $manifest->isHotfix()) {
            $roleError = $this->assertHotfixSignerRole($manifest, $keyRing);
            if ($roleError !== null) {
                $errors[] = $roleError;
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private function verifyLegacySingleSignature(
        UpdateManifestDto $manifest,
        KeyRingInterface $keyRing,
        int $currentSystemEpoch,
    ): array {
        $baselinePolicy = new ThresholdQuorumPolicy(minSignatures: 0, registry: $this->registry);
        $errors = $baselinePolicy->evaluate($manifest, $currentSystemEpoch, $keyRing);
        $allowedRoles = $manifest->isHotfix() ? self::HOTFIX_SIGNER_ROLES : [KeyRingEntryDto::ROLE_RELEASE];

        if ($manifest->signature === null || trim($manifest->signature) === '') {
            $errors[] = 'Update package signature is missing but signature verification is strictly required.';
        } elseif (base64_decode(trim($manifest->signature), true) === false) {
            $errors[] = 'Update package cryptographic signature is not a valid base64 string.';
        } else {
            $sigError = $this->verifySingleSignatureAgainstKeys(
                $manifest,
                $manifest->signature,
                $keyRing,
                $allowedRoles
            );
            if ($sigError !== null) {
                $errors[] = $sigError;
            }
        }

        return $errors;
    }

    private function assertHotfixSignerRole(UpdateManifestDto $manifest, KeyRingInterface $keyRing): ?string
    {
        $payload = $manifest->getSignablePayload();
        foreach ($manifest->signatures as $sig) {
            $entry = $keyRing->findKey($sig->keyId);
            if ($entry === null || !in_array($entry->role, self::HOTFIX_SIGNER_ROLES, true)) {
                continue;
            }
            $handler = $this->registry->find(strtolower(trim($entry->algorithm)));
            if (
                $handler !== null
                && $handler->verify($payload, $sig->signature, $entry->publicKey)
                && $this->areAllPathsAllowedForKey($manifest, $entry)
            ) {
                return null;
            }
        }

        return 'Hotfix manifest must be signed by an active "release" or "hotfix" key.';
    }

    /** @param list<string> $allowedRoles */
    private function verifySingleSignatureAgainstKeys(
        UpdateManifestDto $manifest,
        string $signatureBase64,
        KeyRingInterface $keyRing,
        array $allowedRoles,
    ): ?string {
        $payload = $manifest->getSignablePayload();

        foreach ($keyRing->getAllKeys() as $keyEntry) {
            if (
                !$keyEntry->isActive()
                || $keyEntry->isRevoked()
                || !in_array($keyEntry->role, $allowedRoles, true)
                || !$keyEntry->isTimeValid()
            ) {
                continue;
            }

            $handler = $this->registry->find($keyEntry->algorithm);
            if (
                $handler !== null
                && $handler->verify($payload, $signatureBase64, $keyEntry->publicKey)
                && $this->areAllPathsAllowedForKey($manifest, $keyEntry)
            ) {
                return null;
            }
        }

        return 'Cryptographic signature verification failed for update package manifest.';
    }

    private function areAllPathsAllowedForKey(UpdateManifestDto $manifest, KeyRingEntryDto $entry): bool
    {
        foreach ($manifest->filesAddOrUpdate as $item) {
            if (!$entry->isPathAllowed($item['target_path'])) {
                return false;
            }
        }
        foreach ($manifest->filesDelete as $delPath) {
            if (!$entry->isPathAllowed($delPath)) {
                return false;
            }
        }

        return true;
    }

    private function resolveEffectiveKeyRing(): ?KeyRingInterface
    {
        if ($this->keyRing !== null) {
            return $this->keyRing;
        }
        $rawKey = $this->resolvePublicKey();
        if ($rawKey === null || trim($rawKey) === '') {
            return null;
        }
        $algorithm = str_contains($rawKey, '-----BEGIN') ? 'rsa-sha256' : 'ed25519';

        return new JsonFileKeyRing(['default-key' => new KeyRingEntryDto(
            keyId: 'default-key', algorithm: $algorithm, publicKey: $rawKey,
            role: KeyRingEntryDto::ROLE_RELEASE, status: KeyRingEntryDto::STATUS_ACTIVE
        )]);
    }

    private function resolvePublicKey(): ?string
    {
        if ($this->publicKey !== null) {
            return $this->publicKey;
        }

        $config = InstallerConfigLoader::load();
        $configuredKey = $config['updater']['public_key'] ?? null;
        if (is_string($configuredKey) && trim($configuredKey) !== '') {
            return trim($configuredKey);
        }

        $envKey = (string) ($_ENV['AMMONLY_UPDATE_PUBLIC_KEY'] ?? getenv('AMMONLY_UPDATE_PUBLIC_KEY') ?: '');

        return $envKey !== '' ? trim($envKey) : null;
    }
}
