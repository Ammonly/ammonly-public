<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRecordPersistenceRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordSharedEmailRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableResolver;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordPersistenceRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordCoOwnerRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordSharedEmailRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/** Handles atomic INSERT, UPDATE, and DELETE persistence operations for engine CRUD modules. */
final class UniversalPersistenceManager
{
    private readonly RecordSnapshotResolver $snapshotResolver;
    private readonly RecordDiffComparator $diffComparator;
    private readonly RecordCoOwnerRepositoryInterface $coOwnerRepo;
    private readonly RecordSharedEmailRepositoryInterface $sharedEmailRepo;
    private readonly ExclusiveDefaultRecordSynchronizer $exclusiveDefaultSync;
    private readonly EngineRecordPersistenceRepositoryInterface $recordRepo;
    private readonly string $tablePrefix;
    private readonly bool $hasCustomCoOwnerRepo;

    public static function clearColumnCache(): void
    {
        RecordSnapshotResolver::clearColumnCache();
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?PDO $userPdo = null,
        ?string $tablePrefix = null,
        ?RecordSnapshotResolver $snapshotResolver = null,
        ?RecordDiffComparator $diffComparator = null,
        ?RecordCoOwnerRepositoryInterface $coOwnerRepo = null,
        ?RecordSharedEmailRepositoryInterface $sharedEmailRepo = null,
        ?ExclusiveDefaultRecordSynchronizer $exclusiveDefaultSync = null,
        ?EngineRecordPersistenceRepositoryInterface $recordRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->snapshotResolver = $snapshotResolver ?? new RecordSnapshotResolver();
        $this->diffComparator = $diffComparator ?? new RecordDiffComparator();
        $this->hasCustomCoOwnerRepo = $coOwnerRepo !== null;
        $coResolver = TierRegistry::isValidPrefix($this->tablePrefix)
            ? new CoOwnerTableResolver($this->pdo, $this->tablePrefix)
            : new CoOwnerTableResolver($this->pdo);
        $this->coOwnerRepo = $coOwnerRepo ?? new SqlRecordCoOwnerRepository($this->pdo, $coResolver);
        $this->sharedEmailRepo = $sharedEmailRepo
            ?? new SqlRecordSharedEmailRepository($this->pdo, $this->tablePrefix);
        $this->exclusiveDefaultSync = $exclusiveDefaultSync ?? new ExclusiveDefaultRecordSynchronizer();
        $this->recordRepo = $recordRepo ?? new SqlEngineRecordPersistenceRepository($this->pdo, $this->userPdo);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<string, mixed> $data */
    public function insert(ModuleMetadata $module, array $data, PermissionContext $context): int
    {
        $data = $this->diffComparator->normalizeInsertPayload($data, $context);
        $rowData = $data;
        unset($rowData[CoOwnerSnapshotColumn::COLUMN]);

        return $this->executeInTransaction(function () use ($rowData, $data, $module): int {
            $newId = $this->recordRepo->insertRow($module->tableName, $rowData);
            $this->syncPostWriteRelations($module, $newId, $data);

            return $newId;
        });
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<int, FieldMetadata> $fields
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function update(ModuleMetadata $module, int $id, array $data, array $fields = []): array
    {
        $normalized = $this->diffComparator->normalizeUpdatePayload($data);
        $replicateTable = $this->resolveReplicateUserTable($module);

        return $this->executeInTransaction(
            function () use ($module, $id, $normalized, $fields, $replicateTable): array {
                $snapshot = $this->fetchSnapshot($module, $id, $fields, null, [], true);
                $this->assertNotSystemRecord($snapshot, $module, $id, 'modified');
                $guarded = $this->exclusiveDefaultSync->guardUpdatePayload(
                    $this->pdo, $module, $id, $snapshot, $normalized
                );
                $computedDiff = $this->diffComparator->computeDiff($snapshot, $guarded);

                if ($computedDiff === []) {
                    if ($this->exclusiveDefaultSync->requiresNoOpSync($module, $guarded)) {
                        $this->exclusiveDefaultSync->synchronizeAfterPersist(
                            $this->pdo, $module, $id, $guarded, $snapshot
                        );
                    }

                    return [];
                }

                $physicalDiff = $computedDiff;
                unset($physicalDiff[CoOwnerSnapshotColumn::COLUMN]);
                if ($physicalDiff !== []) {
                    $this->recordRepo->updateColumns(
                        $module->tableName,
                        $module->primaryKey,
                        $id,
                        $physicalDiff,
                        $replicateTable
                    );
                } else {
                    $this->touchUpdatedAtIfPresent($module, $id);
                }
                $this->syncPostWriteRelations($module, $id, $guarded, $snapshot);

                return $computedDiff;
            }
        );
    }

    /** @param array<int, FieldMetadata> $fields @return array<string, mixed> */
    public function delete(ModuleMetadata $module, int $id, array $fields = []): array
    {
        return $this->executeInTransaction(function () use ($id, $module, $fields): array {
            $snapshot = $this->fetchSnapshot($module, $id, $fields, null, [], true);
            $this->assertNotSystemRecord($snapshot, $module, $id, 'deleted');
            $this->recordRepo->deleteById($module->tableName, $module->primaryKey, $id);
            $coOwnerRepo = $this->resolveCoOwnerRepo($module);
            foreach ($this->resolveSiblingModuleNames($module) as $modName) {
                $coOwnerRepo->deleteForRecord($modName, $id);
            }
            $this->sharedEmailRepo->deleteForRecord($module->name, $id);
            $this->exclusiveDefaultSync->synchronizeLifecycleChange($this->pdo, $module, $snapshot, null);

            return $snapshot;
        });
    }

    /** @param array<int, FieldMetadata> $fields @return array<string, mixed> */
    public function updateRecordStatus(ModuleMetadata $module, int $id, int $newStatus, array $fields = []): array
    {
        $col = $this->resolveStatusColumn($fields);
        $replicateTable = $this->resolveReplicateUserTable($module);

        return $this->executeInTransaction(
            function () use ($col, $replicateTable, $module, $id, $fields, $newStatus): array {
                $row = $this->fetchSnapshot($module, $id, $fields);
                $this->assertNotSystemRecord($row, $module, $id, 'transitioned to another status');
                $this->recordRepo->updateStatus(
                    $module->tableName,
                    $module->primaryKey,
                    $col,
                    $id,
                    $newStatus,
                    $replicateTable
                );
                $this->exclusiveDefaultSync->synchronizeLifecycleChange($this->pdo, $module, $row, $newStatus);

                return $row;
            }
        );
    }

    /** @param array<int, FieldMetadata> $fields @return array<string, mixed> */
    public function updateSpecialAccess(ModuleMetadata $module, int $id, int $newStatus, array $fields = []): array
    {
        return $this->updateRecordStatus($module, $id, $newStatus, $fields);
    }

    private function touchUpdatedAtIfPresent(ModuleMetadata $module, int $id): void
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $module->tableName, 'updated_at')) {
            return;
        }
        $this->recordRepo->touchUpdatedAt($module->tableName, $module->primaryKey, $id);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $extraParams
     * @return array<string, mixed>
     */
    public function fetchSnapshot(
        ModuleMetadata $module,
        int $id,
        array $fields = [],
        ?string $whereExtra = null,
        array $extraParams = [],
        bool $forUpdate = false,
    ): array {
        return $this->snapshotResolver->fetchSnapshot(
            $this->pdo, $module, $id, $fields, $whereExtra, $extraParams, $forUpdate
        );
    }

    private function resolveReplicateUserTable(ModuleMetadata $module): ?string
    {
        if ($this->userPdo === null || $this->userPdo === $this->pdo) {
            return null;
        }

        return $this->tablePrefix . 'mod_' . $module->name . '_records';
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function syncPostWriteRelations(
        ModuleMetadata $module,
        int $recordId,
        array $data,
        ?array $snapshot = null
    ): void {
        if (array_key_exists('co_owners', $data)) {
            $coOwners = RecordCapabilityEvaluator::extractCoOwnerNamespaces($data['co_owners']);
            $coOwnerRepo = $this->resolveCoOwnerRepo($module);
            foreach ($this->resolveSiblingModuleNames($module) as $modName) {
                $coOwnerRepo->syncCoOwners($modName, $recordId, $coOwners['users']);
                $coOwnerRepo->syncStructureCoOwners($modName, $recordId, $coOwners['structures']);
            }
        }
        if (array_key_exists('shared_with', $data)) {
            $entries = SharedEmailsTransformer::parseEntries($data['shared_with']);
            $this->sharedEmailRepo->syncSharedEmails($module->name, $recordId, $entries);
        }
        $this->exclusiveDefaultSync->synchronizeAfterPersist($this->pdo, $module, $recordId, $data, $snapshot);
    }

    /** @return list<string> */
    private function resolveSiblingModuleNames(ModuleMetadata $module): array
    {
        return (new CoOwnerTableWriter($this->pdo))
            ->resolveModulesForTable($module->tableName, [$module->name]);
    }

    private function resolveCoOwnerRepo(ModuleMetadata $module): RecordCoOwnerRepositoryInterface
    {
        if ($this->hasCustomCoOwnerRepo) {
            return $this->coOwnerRepo;
        }
        $prefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? (TierRegistry::isValidPrefix($this->tablePrefix) ? $this->tablePrefix : null);

        return new SqlRecordCoOwnerRepository(
            $this->pdo,
            new CoOwnerTableResolver($this->pdo, $prefix, $module->tableName)
        );
    }

    /** @param array<int, FieldMetadata> $fields */
    private function resolveStatusColumn(array $fields): string
    {
        $col = 'special_access';
        foreach ($fields as $f) {
            if ($f->fieldKey === 'special_access') {
                return 'special_access';
            }
            if ($f->fieldKey === 'record_status') {
                $col = 'record_status';
            }
        }

        return $col;
    }

    /** @param array<string, mixed> $snapshot */
    private function assertNotSystemRecord(array $snapshot, ModuleMetadata $module, int $id, string $action): void
    {
        if (isset($snapshot['is_system']) && ((int) $snapshot['is_system']) === 1) {
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" is a protected system record and cannot be %s.',
                $id,
                $module->label !== '' ? $module->label : $module->name,
                $action
            ));
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws PDOException
     */
    private function executeInTransaction(callable $operation): mixed
    {
        $isNested = $this->pdo->inTransaction();
        if (!$isNested) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if (!$isNested) {
                $this->pdo->commit();
            }

            return $result;
        } catch (\Exception|\Error $e) {
            if (!$isNested && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
