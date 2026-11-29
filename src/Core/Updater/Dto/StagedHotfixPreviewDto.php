<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable preview DTO returned after Step 1 inspection of a manual hotfix package (ZIP or HTTPS URL).
 *
 * @package App\Core\Updater\Dto
 */
final readonly class StagedHotfixPreviewDto
{
    /**
     * @param list<string> $filesToUpdate
     * @param list<string> $filesToDelete
     * @param list<string> $validationErrors
     */
    public function __construct(
        public string $stagingToken,
        public string $activeTier,
        public ?string $manifestTargetTier,
        public string $patchId,
        public string $title,
        public string $sourceType,
        public ?string $sourceReference,
        public string $packageFilename,
        public int $packageSizeBytes,
        public string $packageSha256,
        public string $currentSystemVersion,
        public bool $requiresSchemaSync,
        public ?string $signingKeyId,
        public array $filesToUpdate,
        public array $filesToDelete,
        public bool $writableInPlace,
        public string $dockerCliHint,
        public bool $readyToInstall,
        public array $validationErrors,
        public int $expiresAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'staging_token'          => $this->stagingToken,
            'active_tier'            => $this->activeTier,
            'manifest_target_tier'   => $this->manifestTargetTier,
            'patch_id'               => $this->patchId,
            'title'                  => $this->title,
            'source_type'            => $this->sourceType,
            'source_reference'       => $this->sourceReference,
            'package_filename'       => $this->packageFilename,
            'package_size_bytes'     => $this->packageSizeBytes,
            'package_sha256'         => $this->packageSha256,
            'current_system_version' => $this->currentSystemVersion,
            'version_unchanged'      => true,
            'requires_schema_sync'   => $this->requiresSchemaSync,
            'signing_key_id'         => $this->signingKeyId,
            'files_to_update'        => $this->filesToUpdate,
            'files_to_update_count'  => count($this->filesToUpdate),
            'files_to_delete'        => $this->filesToDelete,
            'files_to_delete_count'  => count($this->filesToDelete),
            'writable_in_place'      => $this->writableInPlace,
            'docker_cli_hint'        => $this->dockerCliHint,
            'ready_to_install'       => $this->readyToInstall,
            'validation_errors'      => $this->validationErrors,
            'expires_at'             => $this->expiresAt,
        ];
    }
}
