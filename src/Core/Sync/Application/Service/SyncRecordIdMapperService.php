<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncTopologyRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlSyncTopologyRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Full Per-Module & Per-Record Cross-Tier Identity Mapper Service.
 *
 * Resolves module metadata dynamically from `{prefix}core_module_records` and persists
 * complete module/table/record correlations across tiers without hardcoded numeric module IDs.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncRecordIdMapperService
{
    private ?SyncTopologyRepositoryInterface $topologyRepo;

    /**
     * @param SyncIdentityMapRepositoryInterface       $identityMap Identity map repository.
     * @param SyncTopologyRepositoryInterface|PDO|null $pdo         Optional topology repository or PDO handle.
     */
    public function __construct(
        private SyncIdentityMapRepositoryInterface $identityMap,
        SyncTopologyRepositoryInterface|PDO|null $pdo = null
    ) {
        if ($pdo instanceof SyncTopologyRepositoryInterface) {
            $this->topologyRepo = $pdo;
        } elseif ($pdo instanceof PDO) {
            $this->topologyRepo = new SqlSyncTopologyRepository($pdo);
        } else {
            $this->topologyRepo = null;
        }
    }

    /**
     * Resolves module ID and physical table name dynamically for a given tier and module machine name.
     *
     * @return array{module_id: int, table_name: string}
     */
    public function resolveModuleMetadata(string $tier, string $moduleName): array
    {
        $prefix = AppTier::tryFromProfile($tier)?->prefix() ?? AppTier::workspace()->prefix();
        $defaultTable = $prefix . 'mod_' . $moduleName . '_records';

        if ($this->topologyRepo === null) {
            return ['module_id' => 0, 'table_name' => $defaultTable];
        }

        $row = $this->topologyRepo->findModuleMetadata($tier, $moduleName);
        if ($row !== null) {
            return [
                'module_id'  => (int) ($row['module_id'] ?? 0),
                'table_name' => ($row['table_name'] !== null && $row['table_name'] !== '')
                    ? $row['table_name']
                    : $defaultTable,
            ];
        }

        return ['module_id' => 0, 'table_name' => $defaultTable];
    }

    /**
     * Resolves target record ID bidirectionally from the identity map.
     */
    public function resolveTargetRecordId(
        string $sourceTier,
        string $sourceModule,
        int $sourceRecordId,
        string $targetTier,
        string $targetModule
    ): ?int {
        return $this->identityMap->resolveTargetId(
            $sourceTier,
            $sourceModule,
            $sourceRecordId,
            $targetTier,
            $targetModule
        );
    }

    /**
     * Builds and records a full module + table + record + parent correlation entry.
     *
     * @param SyncIdentityMapPayloadDto $baseMapping
     * @param array<string, mixed>      $sourcePayload
     * @param array<string, mixed>      $transformedPayload
     */
    public function recordFullMapping(
        SyncIdentityMapPayloadDto $baseMapping,
        array $sourcePayload = [],
        array $transformedPayload = []
    ): void {
        $srcMeta = $this->resolveModuleMetadata($baseMapping->sourceTier, $baseMapping->sourceModule);
        $dstMeta = $this->resolveModuleMetadata($baseMapping->targetTier, $baseMapping->targetModule);

        $parentModule = null;
        $srcParentId = null;
        $dstParentId = null;

        $rawTicketId = (int) ($sourcePayload['ticket_id'] ?? 0);
        if ($baseMapping->sourceModule !== 'tickets' && $rawTicketId > 0) {
            $parentModule = 'tickets';
            $srcParentId = $rawTicketId;
            $dstParentId = isset($transformedPayload['ticket_id']) && (int) $transformedPayload['ticket_id'] > 0
                ? (int) $transformedPayload['ticket_id']
                : $this->resolveTargetRecordId(
                    $baseMapping->sourceTier,
                    'tickets',
                    $srcParentId,
                    $baseMapping->targetTier,
                    'tickets'
                );
        }

        $syncedFieldsJson = json_encode(array_keys($transformedPayload), JSON_UNESCAPED_UNICODE) ?: '[]';
        $dto = new SyncIdentityMapPayloadDto(
            profileId: $baseMapping->profileId,
            sourceTier: $baseMapping->sourceTier,
            sourceModule: $baseMapping->sourceModule,
            sourceRecordId: $baseMapping->sourceRecordId,
            targetTier: $baseMapping->targetTier,
            targetModule: $baseMapping->targetModule,
            targetRecordId: $baseMapping->targetRecordId,
            sourceVersionHash: $baseMapping->sourceVersionHash,
            targetVersionHash: $baseMapping->targetVersionHash,
            sourceModuleId: $srcMeta['module_id'] > 0 ? $srcMeta['module_id'] : null,
            sourceTable: $srcMeta['table_name'],
            targetModuleId: $dstMeta['module_id'] > 0 ? $dstMeta['module_id'] : null,
            targetTable: $dstMeta['table_name'],
            parentModule: $parentModule,
            sourceParentRecordId: $srcParentId,
            targetParentRecordId: $dstParentId,
            lastSyncDirection: "{$baseMapping->sourceTier}_to_{$baseMapping->targetTier}",
            lastSyncedFields: $syncedFieldsJson
        );

        $this->identityMap->recordMapping($dto);
        $this->topologyRepo?->enrichExtendedMappingColumns($dto);
    }

    /**
     * Fetches the complete synchronization topology for a master record and all its sub-entities.
     *
     * @return array{master: array<string, mixed>|null, children: list<array<string, mixed>>}
     */
    public function getRecordSyncTopology(
        string $tier,
        string $moduleName,
        int $recordId,
        ?string $targetTier = null,
        ?string $targetModule = null,
    ): array {
        $workloads = TierRegistry::workloadNames();
        $normTier = strtolower(trim($tier));
        $opposite = array_find($workloads, static fn(string $w): bool => $w !== $normTier);
        $resolvedTargetTier = ($targetTier !== null && trim($targetTier) !== '')
            ? strtolower(trim($targetTier))
            : ($opposite ?? ($workloads[0] ?? 'workspace'));
        $resolvedTargetModule = $moduleName;
        if ($targetModule !== null && trim($targetModule) !== '') {
            $resolvedTargetModule = trim($targetModule);
        }
        $master = $this->identityMap->findMapping(
            $tier,
            $moduleName,
            $recordId,
            $resolvedTargetTier,
            $resolvedTargetModule
        );
        $children = $this->topologyRepo !== null && $recordId > 0
            ? $this->topologyRepo->fetchChildMappings($tier, $moduleName, $recordId)
            : [];

        return [
            'master'   => $master,
            'children' => $children,
        ];
    }
}
