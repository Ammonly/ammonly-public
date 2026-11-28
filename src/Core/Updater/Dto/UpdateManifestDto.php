<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object representing an update package manifest.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class UpdateManifestDto
{
    /**
     * UpdateManifestDto constructor.
     *
     * @param string $version Target release version (e.g. 0.0.2).
     * @param string|null $fromVersion Minimum required current version.
     * @param string $name Package identifier name.
     * @param string|null $releaseDate Release ISO date.
     * @param string $phpMin Minimum required PHP version.
     * @param list<string> $requiredExtensions Required PHP extension list.
     * @param list<array{target_path: string, sha256?: string|null, permissions?: string}> $filesAddOrUpdate
     * @param list<string> $filesDelete List of relative file paths to delete.
     * @param string|null $signature Legacy single cryptographic signature.
     * @param int $epoch Monotonic version epoch counter for anti-downgrade validation.
     * @param string|null $signedAt ISO 8601 UTC timestamp when manifest was signed.
     * @param string|null $validUntil ISO 8601 UTC expiry timestamp for cryptographic TTL.
     * @param list<ManifestSignatureDto> $signatures Collection of digital signatures for quorum validation.
     * @param string|null $packageSha256 Optional outer archive SHA-256 bound to channel manifests.
     * @param int|null $packageSize Optional outer archive byte size bound to channel manifests.
     * @param string|null $targetTier Optional target installation tier ('panel', 'helpdesk', 'crm', 'shop', or 'all').
     */
    public function __construct(
        public string $version,
        public ?string $fromVersion = null,
        public string $name = 'ammonly/update-package',
        public ?string $releaseDate = null,
        public string $phpMin = '8.4.0',
        public array $requiredExtensions = [],
        public array $filesAddOrUpdate = [],
        public array $filesDelete = [],
        public ?string $signature = null,
        public int $epoch = 1,
        public ?string $signedAt = null,
        public ?string $validUntil = null,
        public array $signatures = [],
        public ?string $packageSha256 = null,
        public ?int $packageSize = null,
        public ?string $targetTier = null,
    ) {
    }

    /**
     * Creates DTO from associative array parsed from manifest.json.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $requirements = is_array($data['requirements'] ?? null) ? $data['requirements'] : [];
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        $rawPackageSha = self::optionalString($data, 'package_sha256');
        $packageSha256 = $rawPackageSha !== null && trim($rawPackageSha) !== ''
            ? strtolower(trim($rawPackageSha))
            : null;
        $packageSize = isset($data['package_size']) && is_numeric($data['package_size'])
            ? (int) $data['package_size']
            : null;
        $rawTier = self::optionalString($data, 'target_tier');
        $targetTier = $rawTier !== null && trim($rawTier) !== '' ? strtolower(trim($rawTier)) : null;

        return new self(
            version: (string) ($data['version'] ?? '0.0.1'),
            fromVersion: self::optionalString($data, 'from_version'),
            name: (string) ($data['name'] ?? 'ammonly/update-package'),
            releaseDate: self::optionalString($data, 'release_date'),
            phpMin: (string) ($requirements['php_min'] ?? '8.4.0'),
            requiredExtensions: self::parseRequiredExtensions($requirements),
            filesAddOrUpdate: self::parseFilesAddOrUpdate($files),
            filesDelete: self::parseFilesDelete($files),
            signature: self::optionalString($data, 'signature'),
            epoch: isset($data['epoch']) ? (int) $data['epoch'] : 1,
            signedAt: self::optionalString($data, 'signed_at'),
            validUntil: self::optionalString($data, 'valid_until'),
            signatures: self::parseSignatures($data),
            packageSha256: $packageSha256,
            packageSize: $packageSize,
            targetTier: $targetTier,
        );
    }

    /** @param array<string, mixed> $data */
    private static function optionalString(array $data, string $key): ?string
    {
        return isset($data[$key]) ? (string) $data[$key] : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<ManifestSignatureDto>
     */
    private static function parseSignatures(array $data): array
    {
        if (!isset($data['signatures']) || !is_array($data['signatures'])) {
            return [];
        }

        $signatures = [];
        foreach ($data['signatures'] as $sig) {
            if (is_array($sig)) {
                $signatures[] = ManifestSignatureDto::fromArray($sig);
            }
        }

        return $signatures;
    }

    /**
     * Generates canonical serialized payload for cryptographic signature verification.
     *
     * Sorts keys alphabetically to enforce canonical JSON representation.
     *
     * @return string Deterministic JSON payload.
     */
    public function getSignablePayload(): string
    {
        $payload = [
            'epoch' => $this->epoch,
            'files_add_or_update' => $this->filesAddOrUpdate,
            'files_delete' => $this->filesDelete,
            'from_version' => $this->fromVersion,
            'name' => $this->name,
            'php_min' => $this->phpMin,
            'release_date' => $this->releaseDate,
            'required_extensions' => $this->requiredExtensions,
            'signed_at' => $this->signedAt,
            'valid_until' => $this->validUntil,
            'version' => $this->version,
        ];
        if ($this->packageSha256 !== null) {
            $payload['package_sha256'] = $this->packageSha256;
        }
        if ($this->packageSize !== null) {
            $payload['package_size'] = $this->packageSize;
        }
        if ($this->targetTier !== null) {
            $payload['target_tier'] = $this->targetTier;
        }
        ksort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Generates legacy 6-field payload for backward compatibility with v1 signed manifests.
     *
     * @return string Deterministic legacy JSON payload.
     */
    public function getLegacySignablePayload(): string
    {
        return json_encode([
            'name' => $this->name,
            'version' => $this->version,
            'from_version' => $this->fromVersion,
            'php_min' => $this->phpMin,
            'files_add_or_update' => $this->filesAddOrUpdate,
            'files_delete' => $this->filesDelete,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $files
     * @return list<array{target_path: string, sha256: string|null, permissions: string}>
     */
    private static function parseFilesAddOrUpdate(array $files): array
    {
        $addOrUpdate = [];
        if (!isset($files['add_or_update']) || !is_array($files['add_or_update'])) {
            return $addOrUpdate;
        }

        foreach ($files['add_or_update'] as $item) {
            if (is_array($item) && isset($item['target_path'])) {
                $addOrUpdate[] = [
                    'target_path' => (string) $item['target_path'],
                    'sha256' => isset($item['sha256']) ? (string) $item['sha256'] : null,
                    'permissions' => isset($item['permissions']) ? (string) $item['permissions'] : '0644',
                ];
            }
        }

        return $addOrUpdate;
    }

    /**
     * @param array<string, mixed> $files
     * @return list<string>
     */
    private static function parseFilesDelete(array $files): array
    {
        $delete = [];
        if (!isset($files['delete']) || !is_array($files['delete'])) {
            return $delete;
        }

        foreach ($files['delete'] as $delItem) {
            if (is_string($delItem) && trim($delItem) !== '') {
                $delete[] = trim($delItem);
            }
        }

        return $delete;
    }

    /**
     * @param array<string, mixed> $requirements
     * @return list<string>
     */
    private static function parseRequiredExtensions(array $requirements): array
    {
        $extensions = [];
        if (!isset($requirements['extensions']) || !is_array($requirements['extensions'])) {
            return $extensions;
        }

        foreach ($requirements['extensions'] as $ext) {
            if (is_string($ext) && trim($ext) !== '') {
                $extensions[] = trim($ext);
            }
        }

        return $extensions;
    }
}
