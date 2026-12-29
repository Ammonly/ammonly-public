<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;

/**
 * Data Transfer Object representing a release or manual hotfix package manifest.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class UpdateManifestDto
{
    public const string TYPE_RELEASE = 'release';
    public const string TYPE_HOTFIX = 'hotfix';

    /**
     * @param string $version Target release version (empty for versionless hotfix packages).
     * @param string|null $fromVersion Minimum required current version for release upgrades.
     * @param string $name Package identifier name.
     * @param string|null $releaseDate Release ISO date.
     * @param string $phpMin Minimum required PHP version.
     * @param list<string> $requiredExtensions Required PHP extension list.
     * @param list<array{target_path: string, sha256?: string|null, permissions?: string}> $filesAddOrUpdate
     * @param list<string> $filesDelete Explicit relative file paths to delete (zero implicit deletions).
     * @param string|null $signature Legacy single cryptographic signature.
     * @param int $epoch Monotonic version epoch counter for release anti-downgrade validation.
     * @param string|null $signedAt ISO 8601 UTC timestamp when manifest was signed.
     * @param string|null $validUntil ISO 8601 UTC expiry timestamp for cryptographic TTL.
     * @param list<ManifestSignatureDto> $signatures Collection of digital signatures for quorum validation.
     * @param string|null $packageSha256 Optional outer archive SHA-256 bound to channel manifests.
     * @param int|null $packageSize Optional outer archive byte size bound to channel manifests.
     * @param string|null $targetTier Optional target installation tier ('panel', 'workspace', 'cms', or 'all').
     * @param string $packageType Package classification ('release' or 'hotfix').
     * @param string|null $patchId Unique identifier for manual hotfix packages (e.g. 'GH-142').
     * @param string|null $title Optional human-readable summary for manual hotfix packages.
     * @param bool $requiresSchemaSync Whether post-apply declarative SQL sync is needed.
     * @param bool $hasExplicitVersion Whether `version` was explicitly declared in manifest JSON.
     * @param list<string> $requiredHotfixes Mandatory active `patch_id` list on `from_version` prior to upgrading.
     * @param string|null $minUpgradeVersion Hard non-bypassable minimum installed version required for upgrade.
     */
    public function __construct(
        public string $version,
        public ?string $fromVersion = null,
        public string $name = 'ammonly/update-package',
        public ?string $releaseDate = null,
        public string $phpMin = '8.6.0',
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
        public string $packageType = self::TYPE_RELEASE,
        public ?string $patchId = null,
        public ?string $title = null,
        public bool $requiresSchemaSync = true,
        public bool $hasExplicitVersion = true,
        public array $requiredHotfixes = [],
        public ?string $minUpgradeVersion = null,
    ) {
    }

    public function isHotfix(): bool
    {
        return $this->packageType === self::TYPE_HOTFIX;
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
        $rawPackageSha = self::optionalTrimmedString($data, 'package_sha256');
        $packageSize = isset($data['package_size']) && is_numeric($data['package_size'])
            ? (int) $data['package_size']
            : null;
        $rawTier = self::optionalTrimmedString($data, 'target_tier');
        $rawType = self::optionalTrimmedString($data, 'package_type');
        $packageType = $rawType !== null ? strtolower($rawType) : self::TYPE_RELEASE;
        $isHotfix = $packageType === self::TYPE_HOTFIX;
        $explicitVer = self::optionalTrimmedString($data, 'version');
        $hasExplicitVersion = $explicitVer !== null;
        $defaultName = $isHotfix ? 'ammonly/hotfix-package' : 'ammonly/update-package';
        $requiresSchemaSync = array_key_exists('requires_schema_sync', $data)
            ? (bool) $data['requires_schema_sync']
            : !$isHotfix;

        return new self(
            version: $explicitVer ?? ($isHotfix ? '' : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION),
            fromVersion: self::optionalString($data, 'from_version'),
            name: (string) ($data['name'] ?? $defaultName),
            releaseDate: self::optionalString($data, 'release_date'),
            phpMin: (string) ($requirements['php_min'] ?? '8.6.0'),
            requiredExtensions: self::parseRequiredExtensions($requirements),
            filesAddOrUpdate: self::parseFilesAddOrUpdate($files),
            filesDelete: self::parseFilesDelete($files),
            signature: self::optionalString($data, 'signature'),
            epoch: isset($data['epoch']) ? (int) $data['epoch'] : 1,
            signedAt: self::optionalString($data, 'signed_at'),
            validUntil: self::optionalString($data, 'valid_until'),
            signatures: self::parseSignatures($data),
            packageSha256: $rawPackageSha !== null ? strtolower($rawPackageSha) : null,
            packageSize: $packageSize,
            targetTier: $rawTier !== null ? strtolower($rawTier) : null,
            packageType: $packageType,
            patchId: self::optionalTrimmedString($data, 'patch_id'),
            title: self::optionalTrimmedString($data, 'title'),
            requiresSchemaSync: $requiresSchemaSync,
            hasExplicitVersion: $hasExplicitVersion,
            requiredHotfixes: self::parseRequiredHotfixes($data, $requirements),
            minUpgradeVersion: self::optionalTrimmedString($data, 'min_upgrade_version'),
        );
    }

    /** @param array<string, mixed> $data */
    private static function optionalString(array $data, string $key): ?string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : null;
    }

    /** @param array<string, mixed> $data */
    private static function optionalTrimmedString(array $data, string $key): ?string
    {
        $raw = self::optionalString($data, $key);
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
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
        if ($this->requiredHotfixes !== []) {
            $payload['required_hotfixes'] = $this->requiredHotfixes;
        }
        if ($this->minUpgradeVersion !== null && trim($this->minUpgradeVersion) !== '') {
            $payload['min_upgrade_version'] = trim($this->minUpgradeVersion);
        }
        if ($this->isHotfix()) {
            $payload['package_type'] = $this->packageType;
            $payload['patch_id'] = $this->patchId;
            $payload['requires_schema_sync'] = $this->requiresSchemaSync;
            $payload['title'] = $this->title;
        }
        ksort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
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

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $requirements
     * @return list<string>
     */
    private static function parseRequiredHotfixes(array $data, array $requirements): array
    {
        $raw = $data['required_hotfixes'] ?? ($requirements['hotfixes'] ?? null);
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $ids[] = trim($item);
            }
        }

        return array_values(array_unique($ids));
    }
}
