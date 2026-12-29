<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for recording cross-tier record and module identity correlations.
 *
 * @package App\Core\Sync\Domain\DTO
 */
final readonly class SyncIdentityMapPayloadDto
{
    public function __construct(
        public ?int $profileId,
        public string $sourceTier,
        public string $sourceModule,
        public int $sourceRecordId,
        public string $targetTier,
        public string $targetModule,
        public int $targetRecordId,
        public ?string $sourceVersionHash = null,
        public ?string $targetVersionHash = null,
        public ?int $sourceModuleId = null,
        public ?string $sourceTable = null,
        public ?int $targetModuleId = null,
        public ?string $targetTable = null,
        public ?string $parentModule = null,
        public ?int $sourceParentRecordId = null,
        public ?int $targetParentRecordId = null,
        public string $lastSyncDirection = 'workspace_to_cms',
        public ?string $lastSyncedFields = null
    ) {
    }
}
