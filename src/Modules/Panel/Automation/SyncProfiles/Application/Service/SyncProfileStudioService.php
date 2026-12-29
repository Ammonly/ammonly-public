<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\SyncProfiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\SyncProfiles\Domain\Repository\SyncProfileStudioRepositoryInterface;
use App\Modules\Panel\Automation\SyncProfiles\Infrastructure\Repository\SqlSyncProfileStudioRepository;
use PDO;

/**
 * Application service managing synchronization profile module pairs, dynamic `#1` tier/module
 * studio catalogs, `#3` UIType badge resolution, per-direction ownership policies, and dry-run simulation.
 */
final readonly class SyncProfileStudioService
{
    private SyncProfileStudioRepositoryInterface $repository;
    private SyncStudioDryRunAndPolicyHelper $policyHelper;

    public function __construct(
        SyncProfileStudioRepositoryInterface|PDO $pdo,
        private SyncProfileRepositoryInterface $profileRepo,
        ?SyncStudioDryRunAndPolicyHelper $policyHelper = null
    ) {
        $rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $pdo instanceof PDO
            ? new SqlSyncProfileStudioRepository($pdo)
            : $pdo;
        $this->policyHelper = $policyHelper ?? new SyncStudioDryRunAndPolicyHelper($rawPdo);
    }

    /** Loads the synchronization profile aggregate so callers can enforce record-level BOLA checks. */
    public function findProfile(int $profileId): ?SyncProfile
    {
        return $this->profileRepo->findById($profileId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchProfileModules(int $profileId): array
    {
        return $this->repository->fetchProfileModules($profileId);
    }

    /**
     * Dynamically resolves available tiers and module lists for the Sync Profile Studio header
     * from `#1 p_core_module_records`.
     *
     * @return array{
     *     available_tiers: list<array{tier: string, label: string}>,
     *     source_modules: list<array{name: string, label: string, tier: string}>,
     *     target_modules: list<array{name: string, label: string, tier: string}>
     * }
     */
    public function fetchStudioCatalog(string $sourceTier = 'workspace', string $targetTier = 'cms'): array
    {
        $allModules = $this->repository->fetchAvailableTierModules(null);
        $tierSet = [];
        foreach ($allModules as $mod) {
            $t = strtolower((string) ($mod['tier'] ?? ''));
            if ($t !== '') {
                $tierSet[$t] = true;
            }
        }
        $tiers = [];
        foreach (array_keys($tierSet) as $tierCode) {
            $tierEnum = AppTier::tryFromProfile($tierCode);
            $tiers[] = [
                'tier'  => $tierCode,
                'label' => $tierEnum !== null ? $tierEnum->label() : strtoupper($tierCode),
            ];
        }

        return [
            'available_tiers' => $tiers,
            'source_modules'  => $this->repository->fetchAvailableTierModules($sourceTier),
            'target_modules'  => $this->repository->fetchAvailableTierModules($targetTier),
        ];
    }

    /**
     * @return list<array{field_key: string, label: string, uitype_id: int, is_mandatory: bool, type_badge: string}>
     */
    public function fetchTierModuleFields(string $moduleName, string $tier): array
    {
        $rows = $this->repository->fetchRawTierModuleFields($moduleName, $tier);
        $result = [];
        $excluded = ['owner', 'created_by', 'co_owners', 'shared_with', 'special_access', 'is_favorite', 'is_pinned'];
        foreach ($rows as $row) {
            $key = (string) $row['field_key'];
            if (in_array($key, $excluded, true)) {
                continue;
            }
            $uitype = (int) ($row['uitype_id'] ?? \App\Core\Engine\Domain\Model\UiTypeId::StringInput->value);
            $badge = SqlDeclarativeSyncProfileReader::resolveUiTypeBadge(
                $uitype,
                isset($row['uitype_category']) ? (string) $row['uitype_category'] : null,
                isset($row['uitype_name']) ? (string) $row['uitype_name'] : null
            );
            $result[] = [
                'field_key'    => $key,
                'label'        => (string) ($row['label'] ?: $key),
                'uitype_id'    => $uitype,
                'is_mandatory' => !empty($row['is_mandatory']),
                'type_badge'   => $badge,
            ];
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchModuleFields(int $profileModuleId): array
    {
        return $this->repository->fetchModuleFields($profileModuleId);
    }

    public function toggleModule(int $profileId, int $moduleId): void
    {
        $this->repository->toggleModuleActive($profileId, $moduleId);
        $this->profileRepo->invalidateCache($profileId);
    }

    public function updateModule(
        int $profileId,
        int $moduleId,
        string $direction,
        int $syncSub,
        ?string $filter,
        ?string $ownershipPolicyJson = null
    ): void {
        $this->repository->updateModuleSettings(
            $profileId,
            $moduleId,
            $direction,
            $syncSub,
            $filter,
            $ownershipPolicyJson
        );
        $this->profileRepo->invalidateCache($profileId);
    }

    /**
     * Adds a new module synchronization pair to the profile and auto-maps matching fields.
     */
    public function addModulePair(
        int $profileId,
        string $sourceModule,
        string $targetModule,
        string $direction = 'bidirectional',
        string $sourceTier = 'workspace',
        string $targetTier = 'cms'
    ): int {
        if ($sourceModule === '' || $targetModule === '') {
            return 0;
        }

        $newModId = $this->repository->insertModulePair(
            $profileId,
            $sourceModule,
            $targetModule,
            $direction,
            $sourceTier,
            $targetTier
        );
        if ($newModId > 0) {
            $this->autoMapFields($profileId, $newModId);
        }
        $this->profileRepo->invalidateCache($profileId);

        return $newModId;
    }

    public function deleteModulePair(int $profileId, int $moduleId): void
    {
        $this->repository->deleteModulePair($profileId, $moduleId);
        $this->profileRepo->invalidateCache($profileId);
    }

    /**
     * @param array<string, mixed>|null $moduleRow
     * @return array<string, mixed>
     */
    public function resolveOwnershipPolicy(?array $moduleRow): array
    {
        return $this->policyHelper->resolveOwnershipPolicy($moduleRow);
    }

    /**
     * @param array<string, mixed> $body
     */
    public function buildOwnershipPolicyJsonFromForm(
        array $body,
        string $srcTier = 'workspace',
        string $dstTier = 'cms'
    ): ?string {
        return $this->policyHelper->buildOwnershipPolicyJsonFromForm($body, $srcTier, $dstTier);
    }

    /**
     * @param array<string, mixed>|null $moduleRow
     * @return array<string, mixed>|null
     */
    public function simulateDryRun(
        ?array $moduleRow,
        int $sourceRecordId,
        string $directionMode = 'source_to_target',
        ?PermissionContext $actorContext = null,
        ?PermissionGuard $permissionGuard = null,
    ): ?array {
        return $this->policyHelper->simulateDryRun(
            $moduleRow,
            $sourceRecordId,
            $directionMode,
            $actorContext,
            $permissionGuard
        );
    }

    public function autoMapFields(int $profileId, int $moduleId): void
    {
        $mod = $this->repository->findProfileModuleById($moduleId, $profileId);
        if ($mod === null) {
            return;
        }

        $srcTier = (string) ($mod['source_tier'] ?? 'workspace');
        $dstTier = (string) ($mod['target_tier'] ?? 'cms');
        $crmFields = $this->fetchTierModuleFields((string) $mod['source_module'], $srcTier);
        $hdFields = $this->fetchTierModuleFields((string) $mod['target_module'], $dstTier);
        $existing = $this->fetchModuleFields($moduleId);
        $mappedCrm = array_column($existing, 'source_field');
        $hdKeys = array_column($hdFields, 'field_key');

        foreach ($crmFields as $crmF) {
            $key = $crmF['field_key'];
            if (in_array($key, $hdKeys, true) && !in_array($key, $mappedCrm, true)) {
                $type = $crmF['type_badge'] === 'Picklist' ? 'picklist_map' : 'direct';
                $this->repository->insertFieldMapping($moduleId, $key, $key, $type, null, 1, $profileId);
            }
        }
        $this->profileRepo->invalidateCache($profileId);
    }

    public function addFieldMapping(
        int $profileId,
        int $moduleId,
        string $srcField,
        string $dstField,
        string $transType,
        ?string $transRule,
        int $isBi
    ): void {
        if ($srcField !== '' && $dstField !== '') {
            $this->repository->insertFieldMapping(
                $moduleId,
                $srcField,
                $dstField,
                $transType,
                $transRule,
                $isBi,
                $profileId
            );
            $this->profileRepo->invalidateCache($profileId);
        }
    }

    public function deleteFieldMapping(int $profileId, int $fieldId): void
    {
        $this->repository->deleteFieldMapping($fieldId, $profileId);
        $this->profileRepo->invalidateCache($profileId);
    }

    public function toggleFieldDirection(int $profileId, int $fieldId): void
    {
        $this->repository->toggleFieldDirection($fieldId, $profileId);
        $this->profileRepo->invalidateCache($profileId);
    }

    /**
     * @param list<array{field_key: string, uitype_id: int, type_badge?: string}> $crmFields
     * @param list<array{field_key: string}>                                      $helpdeskFields
     */
    public function ensureDefaultMappings(
        int $moduleId,
        array $crmFields,
        array $helpdeskFields,
        ?int $profileId = null
    ): void {
        if ($this->fetchModuleFields($moduleId) !== []) {
            return;
        }

        $hdKeys = array_column($helpdeskFields, 'field_key');
        foreach ($crmFields as $crmF) {
            $key = $crmF['field_key'];
            if (in_array($key, $hdKeys, true)) {
                $badge = $crmF['type_badge']
                    ?? SqlDeclarativeSyncProfileReader::resolveUiTypeBadge((int) $crmF['uitype_id']);
                $type = $badge === 'Picklist' ? 'picklist_map' : 'direct';
                $this->repository->insertFieldMapping($moduleId, $key, $key, $type, null, 1, $profileId);
            }
        }
        $this->profileRepo->invalidateCache($profileId ?? 1);
    }
}
