<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Security\Policy\ThresholdQuorumPolicy;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;

/**
 * Validates update manifest specifications against current runtime environment, version baselines, and keys.
 *
 * Verifies semver baselines, PHP version, required extensions, and cryptographic package signatures/policies.
 *
 * @package App\Core\Updater\Validator
 */
final class ManifestValidator
{
    private readonly SignatureAlgorithmRegistry $registry;

    /**
     * ManifestValidator constructor.
     *
     * @param string|null $publicKey Optional PEM-encoded RSA/ECDSA public key or Ed25519 hex key.
     * @param KeyRingInterface|null $keyRing Optional trusted keyring.
     * @param UpdatePolicyInterface|null $policy Optional update policy enforcement engine.
     * @param SignatureAlgorithmRegistry|null $registry Optional signature algorithm registry.
     */
    public function __construct(
        private readonly ?string $publicKey = null,
        private readonly ?KeyRingInterface $keyRing = null,
        private readonly ?UpdatePolicyInterface $policy = null,
        ?SignatureAlgorithmRegistry $registry = null,
        private readonly bool $requireSignature = true,
    ) {
        $this->registry = $registry ?? new SignatureAlgorithmRegistry();
    }

    private const array ALLOWED_TARGET_TIERS = ['panel', 'helpdesk', 'crm', 'shop', 'all'];

    /**
     * Validates manifest requirements against current environment and active installation tier.
     *
     * @param UpdateManifestDto $manifest Parsed manifest DTO.
     * @param string|null $currentSystemVersion Currently installed tier version (if known).
     * @param int $currentSystemEpoch Current installed tier version epoch counter.
     * @param string|null $activeTier Active installation tier ('panel', 'helpdesk', 'crm', 'shop') for tier matching.
     * @return list<string> List of validation error messages. Empty list indicates full compliance.
     */
    public function validate(
        UpdateManifestDto $manifest,
        ?string $currentSystemVersion = null,
        int $currentSystemEpoch = 1,
        ?string $activeTier = null,
    ): array {
        return [
            ...$this->validateEnvironmentAndVersion($manifest, $currentSystemVersion, $activeTier),
            ...$this->evaluateManifestSecurity($manifest, $currentSystemEpoch),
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
            return [
                'Update package cryptographic signature verification is required, '
                    . 'but no trusted keyring or public key is configured.',
            ];
        }

        $baselinePolicy = $this->policy ?? new ThresholdQuorumPolicy(minSignatures: 0, registry: $this->registry);

        return $baselinePolicy->evaluate($manifest, $currentSystemEpoch, $effectiveKeyRing ?? new JsonFileKeyRing([]));
    }

    /**
     * @return list<string>
     */
    private function validateEnvironmentAndVersion(
        UpdateManifestDto $manifest,
        ?string $currentSystemVersion,
        ?string $activeTier = null,
    ): array {
        $errors = $this->validateTargetTierAlignment($manifest->targetTier, $activeTier);

        if (trim($manifest->version) === '') {
            $errors[] = 'Target release version cannot be empty.';
        }

        if (version_compare(PHP_VERSION, $manifest->phpMin, '<')) {
            $errors[] = sprintf(
                'PHP version %s does not meet the minimum required version %s.',
                PHP_VERSION,
                $manifest->phpMin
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
            if ($sha256 === '' || !preg_match('/^[a-fA-F0-9]{64}$/', $sha256)) {
                $errors[] = sprintf('Missing or invalid SHA-256 checksum in manifest for file "%s".', $targetPath);
            }
        }

        return [...$errors, ...$this->validateVersionProgression($manifest, $currentSystemVersion)];
    }

    /**
     * @return list<string>
     */
    private function validateTargetTierAlignment(?string $manifestTier, ?string $activeTier): array
    {
        if ($manifestTier === null || trim($manifestTier) === '') {
            return [];
        }

        $normManifestTier = strtolower(trim($manifestTier));
        if (!in_array($normManifestTier, self::ALLOWED_TARGET_TIERS, true)) {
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
        UpdateManifestDto $manifest,
        ?string $currentSystemVersion,
    ): array {
        $errors = [];

        if (
            $currentSystemVersion !== null
            && trim($currentSystemVersion) !== ''
            && trim($manifest->version) !== ''
            && version_compare($manifest->version, $currentSystemVersion, '<=')
        ) {
            $errors[] = sprintf(
                'Target release version %s must be greater than installed system version %s.',
                $manifest->version,
                $currentSystemVersion
            );
        }

        if (
            $manifest->fromVersion !== null
            && $currentSystemVersion !== null
            && version_compare($currentSystemVersion, $manifest->fromVersion, '<')
        ) {
            $errors[] = sprintf(
                'Installed system version %s is lower than required upgrade baseline %s.',
                $currentSystemVersion,
                $manifest->fromVersion
            );
        }

        return $errors;
    }

    /**
     * Evaluates cryptographic signatures and security policy against the effective KeyRing.
     *
     * @return list<string>
     */
    private function verifyCryptographicSecurity(
        UpdateManifestDto $manifest,
        KeyRingInterface $keyRing,
        int $currentSystemEpoch,
    ): array {
        if ($this->policy !== null || $manifest->signatures !== []) {
            $policy = $this->policy ?? new ThresholdQuorumPolicy(
                requiredRoles: [KeyRingEntryDto::ROLE_RELEASE],
                registry: $this->registry
            );

            return $policy->evaluate($manifest, $currentSystemEpoch, $keyRing);
        }

        $baselinePolicy = new ThresholdQuorumPolicy(minSignatures: 0, registry: $this->registry);
        $errors = $baselinePolicy->evaluate($manifest, $currentSystemEpoch, $keyRing);

        if ($manifest->signature === null || trim($manifest->signature) === '') {
            $errors[] = 'Update package signature is missing but signature verification is strictly required.';
        } elseif (base64_decode(trim($manifest->signature), true) === false) {
            $errors[] = 'Update package cryptographic signature is not a valid base64 string.';
        } else {
            $sigError = $this->verifySingleSignatureAgainstKeys($manifest, $manifest->signature, $keyRing);
            if ($sigError !== null) {
                $errors[] = $sigError;
            }
        }

        return $errors;
    }

    /**
     * Verifies single signature against all active, time-valid release keys in the keyring.
     */
    private function verifySingleSignatureAgainstKeys(
        UpdateManifestDto $manifest,
        string $signatureBase64,
        KeyRingInterface $keyRing,
    ): ?string {
        $payload = $manifest->getSignablePayload();

        foreach ($keyRing->getAllKeys() as $keyEntry) {
            if (
                !$keyEntry->isActive()
                || $keyEntry->isRevoked()
                || $keyEntry->role !== KeyRingEntryDto::ROLE_RELEASE
                || !$keyEntry->isTimeValid()
            ) {
                continue;
            }

            $handler = $this->registry->find($keyEntry->algorithm);
            if ($handler !== null && $handler->verify($payload, $signatureBase64, $keyEntry->publicKey)) {
                return null;
            }
        }

        return 'Cryptographic signature verification failed for update package manifest.';
    }

    /**
     * Resolves KeyRing from injection, or wraps configured legacy public key into virtual KeyRing.
     */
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

        $entry = new KeyRingEntryDto(
            keyId: 'default-key',
            algorithm: $algorithm,
            publicKey: $rawKey,
            role: KeyRingEntryDto::ROLE_RELEASE,
            status: KeyRingEntryDto::STATUS_ACTIVE
        );

        return new JsonFileKeyRing(['default-key' => $entry]);
    }

    /**
     * Resolves public key from constructor, config, or environment.
     */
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
