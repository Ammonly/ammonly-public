<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable preview summary returned after Step 1 manual ZIP upload and tier-aware pre-flight inspection.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class StagedUpdatePreviewDto
{
    /**
     * @param list<string>         $validationErrors
     * @param array<string, mixed> $environmentReport
     * @param list<string>         $preservedModifiedFiles
     * @param list<string>         $releaseOverlayFilesToClean
     */
    public function __construct(
        public string $stagingToken,
        public string $activeTier,
        public ?string $manifestTargetTier,
        public string $packageFilename,
        public int $packageSizeBytes,
        public string $packageSha256,
        public string $currentVersion,
        public string $targetVersion,
        public ?string $requiredFromVersion,
        public int $targetEpoch,
        public ?string $releaseDate,
        public string $phpMin,
        public ?string $signingKeyId,
        public int $filesToUpdateCount,
        public int $filesToDeleteCount,
        public int $schemaChangesCount,
        public bool $readyToInstall,
        public array $validationErrors,
        public array $environmentReport,
        public int $expiresAt,
        public array $preservedModifiedFiles = [],
        public array $releaseOverlayFilesToClean = [],
        public ?string $minUpgradeVersion = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'staging_token'                  => $this->stagingToken,
            'active_tier'                    => $this->activeTier,
            'manifest_target_tier'           => $this->manifestTargetTier,
            'package_filename'               => $this->packageFilename,
            'package_size_bytes'             => $this->packageSizeBytes,
            'package_sha256'                 => $this->packageSha256,
            'current_version'                => $this->currentVersion,
            'target_version'                 => $this->targetVersion,
            'required_from_version'          => $this->requiredFromVersion,
            'target_epoch'                   => $this->targetEpoch,
            'release_date'                   => $this->releaseDate,
            'php_min'                        => $this->phpMin,
            'signing_key_id'                 => $this->signingKeyId,
            'files_to_update_count'          => $this->filesToUpdateCount,
            'files_to_delete_count'          => $this->filesToDeleteCount,
            'schema_changes_count'           => $this->schemaChangesCount,
            'ready_to_install'               => $this->readyToInstall,
            'validation_errors'              => $this->validationErrors,
            'environment_report'             => $this->environmentReport,
            'expires_at'                     => $this->expiresAt,
            'preserved_modified_files'       => $this->preservedModifiedFiles,
            'release_overlay_files_to_clean' => $this->releaseOverlayFilesToClean,
            'min_upgrade_version'            => $this->minUpgradeVersion,
        ];
    }
}
