<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Domain\Repository\EngineRecordMergeRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * PDO-backed implementation of {@see EngineRecordMergeRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRecordMergeRepository implements EngineRecordMergeRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function runInTransaction(callable $callback): mixed
    {
        $ownTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $result = $callback();
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function hasTableColumn(string $tableName, string $columnName): bool
    {
        return SqlIdentifierValidator::isValid($tableName)
            && SqlIdentifierValidator::isValid($columnName)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $columnName);
    }

    /** {@inheritdoc} */
    public function fetchRecordForMerge(string $tableName, int $recordId): ?array
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName));
        if ($cols === []) {
            return null;
        }
        $extra = array_values(array_diff($cols, RecordSecurityRowReader::SECURITY_COLUMNS));

        return (new RecordSecurityRowReader())->fetch($this->pdo, $tableName, $recordId, $extra);
    }

    /** {@inheritdoc} */
    public function resolveModuleId(string $moduleName, string $tableName): int
    {
        $panelTier = AppTier::panel();
        $panelPrefix = $panelTier->prefix();
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $panelTier->coreTable('module_records'), 'name')) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$panelPrefix}core_module_records` "
            . 'WHERE `table_name` = :t OR `name` = :n ORDER BY (`table_name` = :t2) DESC, `id` ASC LIMIT 1'
        );
        $stmt->execute([':t' => $tableName, ':n' => $moduleName, ':t2' => $tableName]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function relinkSelfHierarchy(string $tableName, int $masterId, int $sourceId): int
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'parent_id')) {
            return 0;
        }
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $this->pdo->prepare("UPDATE {$safeTable} SET `parent_id` = NULL WHERE `id` = :m AND `parent_id` = :s")
            ->execute([':m' => $masterId, ':s' => $sourceId]);
        $stmt = $this->pdo->prepare(
            "UPDATE {$safeTable} SET `parent_id` = :m WHERE `parent_id` = :s AND `id` != :g"
        );
        $stmt->execute([':m' => $masterId, ':s' => $sourceId, ':g' => $masterId]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function fetchActiveOneToManyRelations(int $moduleId): array
    {
        $panelTier = AppTier::panel();
        $panelPrefix = $panelTier->prefix();
        $rel1mTable = $panelTier->coreTable('relation_1m_records');
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $rel1mTable, 'source_module_id')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT r.`target_field_key`, m.`table_name` FROM `{$panelPrefix}core_relation_1m_records` r "
            . "INNER JOIN `{$panelPrefix}core_module_records` m ON m.`id` = r.`target_module_id` "
            . 'WHERE r.`source_module_id` = :module_id AND r.`is_active` = 1'
        );
        $stmt->execute([':module_id' => $moduleId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rel) {
            $rows[] = [
                'target_field_key' => (string) ($rel['target_field_key'] ?? ''),
                'table_name'       => (string) ($rel['table_name'] ?? ''),
            ];
        }

        return $rows;
    }

    /** {@inheritdoc} */
    public function fetchActiveManyToManyRelations(): array
    {
        $panelTier = AppTier::panel();
        $panelPrefix = $panelTier->prefix();
        $mmTable = $panelTier->coreTable('relation_mm_records');
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $mmTable, 'intermediate_table')) {
            return [];
        }
        $stmt = $this->pdo->query(
            'SELECT `intermediate_table`, `source_module_ids`, `target_module_ids` '
            . "FROM `{$panelPrefix}core_relation_mm_records` WHERE `is_active` = 1"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** {@inheritdoc} */
    public function relinkForeignKeyColumn(string $table, string $column, int $masterId, int $sourceId): int
    {
        if (!$this->hasTableColumn($table, $column)) {
            return 0;
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $safeCol = SqlIdentifierValidator::quote($column);
        $stmt = $this->pdo->prepare("UPDATE {$safeTable} SET {$safeCol} = :m WHERE {$safeCol} = :s");
        $stmt->execute([':m' => $masterId, ':s' => $sourceId]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function relinkPolymorphicTargetRecord(
        string $table,
        string $moduleName,
        int $masterId,
        int $sourceId,
    ): void {
        if (!$this->hasTableColumn($table, 'target_record_id')) {
            return;
        }
        $safeTbl = SqlIdentifierValidator::quote($table);
        $sql = "UPDATE {$safeTbl} SET `target_record_id` = :m "
            . 'WHERE `target_module` = :mod AND `target_record_id` = :s';
        $this->pdo->prepare($sql)->execute([':m' => $masterId, ':mod' => $moduleName, ':s' => $sourceId]);
    }

    /** {@inheritdoc} */
    public function relinkPivotTable(
        string $pivotTable,
        string $moduleName,
        bool $isSource,
        int $masterId,
        int $sourceId,
    ): int {
        $cols = SqlIdentifierValidator::isValid($pivotTable)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $pivotTable))
            : [];
        $fkCol = $this->resolvePivotFkColumn($cols, $moduleName, $isSource);
        if ($fkCol === null) {
            return 0;
        }
        $safePivot = SqlIdentifierValidator::quote($pivotTable);
        $safeFk = SqlIdentifierValidator::quote($fkCol);
        $ignore = $this->resolveUpdateIgnoreKeyword();
        $stmt = $this->pdo->prepare("UPDATE {$ignore} {$safePivot} SET {$safeFk} = :m WHERE {$safeFk} = :s");
        $stmt->execute([':m' => $masterId, ':s' => $sourceId]);
        $this->pdo->prepare("DELETE FROM {$safePivot} WHERE {$safeFk} = :s")->execute([':s' => $sourceId]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function relinkCoOwnersTable(string $tableName, int $masterId, int $sourceId): int
    {
        $coTable = $tableName . '_co_owners';
        if (!$this->hasTableColumn($coTable, 'record_id')) {
            return 0;
        }
        $safeCo = SqlIdentifierValidator::quote($coTable);
        $ignore = $this->resolveUpdateIgnoreKeyword();
        $stmt = $this->pdo->prepare("UPDATE {$ignore} {$safeCo} SET `record_id` = :m WHERE `record_id` = :s");
        $stmt->execute([':m' => $masterId, ':s' => $sourceId]);
        $this->pdo->prepare("DELETE FROM {$safeCo} WHERE `record_id` = :s")->execute([':s' => $sourceId]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function softDeleteMergedSourceRecord(string $tableName, int $sourceId): void
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'special_access')) {
            return;
        }
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $hasParent = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'parent_id');
        $parentClear = $hasParent ? ', `parent_id` = NULL' : '';
        $this->pdo->prepare("UPDATE {$safeTable} SET `special_access` = 3{$parentClear} WHERE `id` = :id")
            ->execute([':id' => $sourceId]);
    }

    /** {@inheritdoc} */
    public function persistMergedMasterColumnsAndCoOwners(
        string $tableName,
        int $masterId,
        array $validatedOverrides,
        ?array $mergedTags,
        array $mergedCoOwners,
    ): void {
        $updates = [];
        $params = [':id' => $masterId];
        foreach ($validatedOverrides as $col => $val) {
            $safeCol = SqlIdentifierValidator::quote($col);
            $updates[] = "{$safeCol} = :ov_{$col}";
            $params[":ov_{$col}"] = $val;
        }
        if ($mergedTags !== null && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'tags')) {
            $updates[] = '`tags` = :tags';
            $params[':tags'] = $mergedTags !== [] ? json_encode($mergedTags) : null;
        }
        if ($updates !== []) {
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $this->pdo->prepare(sprintf('UPDATE %s SET %s WHERE `id` = :id', $safeTable, implode(', ', $updates)))
                ->execute($params);
        }
        (new CoOwnerTableWriter($this->pdo))->replaceForRecordsTable($tableName, $masterId, $mergedCoOwners);
    }

    /** {@inheritdoc} */
    public function recalculateTicketSpentHoursAndAuditComment(
        string $tableName,
        string $prefix,
        int $masterId,
        array $mergedIds,
        array $actorIds,
    ): void {
        $wtTable = $prefix . 'mod_work_time_records';
        $safeTable = SqlIdentifierValidator::quote($tableName);
        if (
            $this->hasTableColumn($tableName, 'spent_hours')
            && $this->hasTableColumn($wtTable, 'hours_spent')
        ) {
            $safeWt = SqlIdentifierValidator::quote($wtTable);
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(SUM(`hours_spent`), 0) FROM {$safeWt} "
                . 'WHERE `ticket_id` = :tid AND `special_access` = 1'
            );
            $stmt->execute([':tid' => $masterId]);
            $this->pdo->prepare("UPDATE {$safeTable} SET `spent_hours` = :s WHERE `id` = :id")
                ->execute([':s' => round((float) $stmt->fetchColumn(), 2), ':id' => $masterId]);
        }
        $cmtTable = $prefix . 'mod_comments_records';
        if ($mergedIds !== [] && $this->hasTableColumn($cmtTable, 'ticket_id')) {
            $safeCmt = SqlIdentifierValidator::quote($cmtTable);
            $this->pdo->prepare(
                "INSERT INTO {$safeCmt} (`ticket_id`, `content`, `created_by`, `owner`, `special_access`) "
                . 'VALUES (:tid, :cnt, :cb, :own, 1)'
            )->execute([
                ':tid' => $masterId,
                ':cnt' => '[System] Merged records: #' . implode(', #', $mergedIds),
                ':cb'  => $actorIds['audit_uid'],
                ':own' => $actorIds['owner_uid'],
            ]);
        }
    }

    /** @param list<string> $cols */
    private function resolvePivotFkColumn(array $cols, string $moduleName, bool $isSource): ?string
    {
        if (count($cols) < 2) {
            return null;
        }
        $singular = str_ends_with($moduleName, 'ies')
            ? substr($moduleName, 0, -3) . 'y'
            : rtrim($moduleName, 's');
        $candidates = [
            $singular . '_id',
            $moduleName . '_id',
            $isSource ? 'source_record_id' : 'target_record_id',
            $isSource ? 'record_id' : 'related_record_id',
        ];
        foreach ($candidates as $cand) {
            if (in_array($cand, $cols, true) && SqlIdentifierValidator::isValid($cand)) {
                return $cand;
            }
        }

        return null;
    }

    private function resolveUpdateIgnoreKeyword(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
    }
}
