<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\SyncProfiles\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for synchronization profile module pairs and field mappings studio.
 */
interface SyncProfileStudioRepositoryInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function fetchProfileModules(int $profileId): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchRawTierModuleFields(string $moduleName, string $tier): array;

    /**
     * @return list<array{name: string, label: string, tier: string}>
     */
    public function fetchAvailableTierModules(?string $tier = null): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchModuleFields(int $profileModuleId): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findProfileModuleById(int $moduleId, ?int $profileId = null): ?array;

    public function toggleModuleActive(int $profileId, int $moduleId): void;

    public function updateModuleSettings(
        int $profileId,
        int $moduleId,
        string $direction,
        int $syncSub,
        ?string $filter,
        ?string $ownershipPolicyJson = null
    ): void;

    public function insertModulePair(
        int $profileId,
        string $sourceModule,
        string $targetModule,
        string $direction,
        string $sourceTier,
        string $targetTier
    ): int;

    public function deleteModulePair(int $profileId, int $moduleId): void;

    public function insertFieldMapping(
        int $moduleId,
        string $srcField,
        string $dstField,
        string $transType,
        ?string $transRule = null,
        int $isBidirectional = 1,
        ?int $profileId = null
    ): void;

    public function deleteFieldMapping(int $fieldId, ?int $profileId = null): void;

    public function toggleFieldDirection(int $fieldId, ?int $profileId = null): void;
}
