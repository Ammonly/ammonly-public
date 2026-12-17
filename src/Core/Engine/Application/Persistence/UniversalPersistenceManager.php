<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Engine\Domain\Exception\{PermissionDeniedException, RecordNotFoundException};
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext};
use App\Core\Engine\Domain\Repository\{RecordCoOwnerRepositoryInterface, RecordSharedEmailRepositoryInterface};
use App\Core\Engine\Infrastructure\Repository\{
    CoOwnerTableResolver, CoOwnerTableWriter, SqlRecordCoOwnerRepository, SqlRecordSharedEmailRepository
};
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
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
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $columns = array_keys($rowData);
        $quotedCols = array_map(static fn(string $col): string => SqlIdentifierValidator::quote($col), $columns);
        $placeholders = array_map(static fn(string $col): string => ':' . $col, $columns);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $safeTable, implode(', ', $quotedCols), implode(', ', $placeholders)
        );

        return $this->executeInTransaction(function () use ($sql, $rowData, $data, $module): int {
            $stmt = $this->pdo->prepare($sql);
            foreach ($rowData as $key => $value) {
                $boundVal = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
                $stmt->bindValue(':' . $key, $boundVal);
            }
            $stmt->execute();
            $newId = (int) $this->pdo->lastInsertId();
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
        $replicatedSql = null;
        $replicatedParams = [];

        /** @var array<string, array{old: mixed, new: mixed}> $diff */
        $diff = $this->executeInTransaction(
            function () use ($module, $id, $normalized, $fields, &$replicatedSql, &$replicatedParams): array {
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
                    [$sql, $params] = $this->buildUpdateStatement($module, $id, $physicalDiff);
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute($params);
                    $replicatedSql = $sql;
                    $replicatedParams = $params;
                } else {
                    $this->touchUpdatedAtIfPresent($module, $id);
                }
                $this->syncPostWriteRelations($module, $id, $guarded, $snapshot);

                return $computedDiff;
            }
        );

        if ($replicatedSql !== null) {
            $this->syncToUserIfNeeded($module, $replicatedSql, $replicatedParams);
        }

        return $diff;
    }

    /** @param array<int, FieldMetadata> $fields @return array<string, mixed> */
    public function delete(ModuleMetadata $module, int $id, array $fields = []): array
    {
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safePk = SqlIdentifierValidator::quote($module->primaryKey);
        $sql = sprintf('DELETE FROM %s WHERE %s = :id', $safeTable, $safePk);

        return $this->executeInTransaction(function () use ($sql, $id, $module, $fields): array {
            $snapshot = $this->fetchSnapshot($module, $id, $fields, null, [], true);
            $this->assertNotSystemRecord($snapshot, $module, $id, 'deleted');
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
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
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeCol = SqlIdentifierValidator::quote($col);
        $safePk = SqlIdentifierValidator::quote($module->primaryKey);
        $sql = sprintf('UPDATE %s SET %s = :status WHERE %s = :id', $safeTable, $safeCol, $safePk);
        $params = [':status' => $newStatus, ':id' => $id];

        /** @var array<string, mixed> $snapshot */
        $snapshot = $this->executeInTransaction(
            function () use ($sql, $params, $module, $id, $fields, $newStatus): array {
                $row = $this->fetchSnapshot($module, $id, $fields);
                $this->assertNotSystemRecord($row, $module, $id, 'transitioned to another status');
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
                $this->exclusiveDefaultSync->synchronizeLifecycleChange($this->pdo, $module, $row, $newStatus);

                return $row;
            }
        );

        $this->syncToUserIfNeeded($module, $sql, $params);

        return $snapshot;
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
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safePk = SqlIdentifierValidator::quote($module->primaryKey);
        $stmt = $this->pdo->prepare("UPDATE {$safeTable} SET `updated_at` = CURRENT_TIMESTAMP WHERE {$safePk} = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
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

    /**
     * @param array<string, array{old: mixed, new: mixed}> $diff
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildUpdateStatement(ModuleMetadata $module, int $id, array $diff): array
    {
        $setClauses = [];
        $params = [':id' => $id];
        foreach ($diff as $column => $change) {
            $safeCol = SqlIdentifierValidator::quote($column);
            $paramName = ':set_' . str_replace('-', '_', $column);
            $setClauses[] = sprintf('%s = %s', $safeCol, $paramName);
            $newVal = $change['new'];
            $params[$paramName] = is_array($newVal) ? json_encode($newVal, JSON_UNESCAPED_UNICODE) : $newVal;
        }
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safePk = SqlIdentifierValidator::quote($module->primaryKey);

        return [sprintf('UPDATE %s SET %s WHERE %s = :id', $safeTable, implode(', ', $setClauses), $safePk), $params];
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

    /** @param array<string, mixed> $params */
    private function syncToUserIfNeeded(ModuleMetadata $module, string $sql, array $params): void
    {
        if ($this->userPdo === null || $this->userPdo === $this->pdo) {
            return;
        }
        $userTableName = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_' . $module->name . '_records');
        $sourceTable = SqlIdentifierValidator::quote($module->tableName);
        $userSql = str_replace($sourceTable, $userTableName, $sql);
        try {
            $stmt = $this->userPdo->prepare($userSql);
            $stmt->execute($params);
        } catch (Exception $e) {
            error_log($e->getMessage());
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
