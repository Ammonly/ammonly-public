<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Merge;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Relinks 1:M, M:M, self-hierarchy, common module foreign keys, and co-owner tables
 * from merged source records onto the master record.
 */
final readonly class RecordMergeRelationRelinker
{
    public function __construct(private PDO $pdo)
    {
    }

    public function relinkAllForSource(
        string $moduleName,
        string $tableName,
        string $tierPrefix,
        int $moduleId,
        int $masterId,
        int $sourceId
    ): int {
        $crmPrefix = AppTier::crm()->prefix();
        $fallbackPrefix = TierRegistry::extractTablePrefix(strtolower((string) ($tableName))) ?? $crmPrefix;
        $activePrefix = TierRegistry::isValidPrefix((string) ($tierPrefix)) ? $tierPrefix : $fallbackPrefix;
        $count = $this->relinkSelfHierarchy($tableName, $masterId, $sourceId);
        if ($moduleId > 0) {
            $count += $this->relinkOneToManyRelations($moduleId, $activePrefix, $masterId, $sourceId);
            $count += $this->relinkManyToManyRelations($moduleId, $moduleName, $activePrefix, $masterId, $sourceId);
        }
        $count += $this->relinkCommonModuleForeignKeys($moduleName, $activePrefix, $masterId, $sourceId);
        $count += $this->relinkCoOwnersTable($tableName, $masterId, $sourceId);

        return $count;
    }

    public function resolveModuleId(string $moduleName, string $tableName): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, AppTier::panel()->coreTable('module_records'), 'name')) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$panelPrefix}core_module_records` "
            . 'WHERE `table_name` = :t OR `name` = :n ORDER BY (`table_name` = :t2) DESC, `id` ASC LIMIT 1'
        );
        $stmt->execute([':t' => $tableName, ':n' => $moduleName, ':t2' => $tableName]);

        return (int) $stmt->fetchColumn();
    }

    private function relinkSelfHierarchy(string $tableName, int $masterId, int $sourceId): int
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

    private function relinkOneToManyRelations(int $moduleId, string $tierPrefix, int $masterId, int $sourceId): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $panelCoreRelation1mRecordsTable = AppTier::panel()->coreTable('relation_1m_records');
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $panelCoreRelation1mRecordsTable, 'source_module_id')) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT r.`target_field_key`, m.`table_name` FROM `{$panelPrefix}core_relation_1m_records` r "
            . "INNER JOIN `{$panelPrefix}core_module_records` m ON m.`id` = r.`target_module_id` "
            . 'WHERE r.`source_module_id` = :module_id AND r.`is_active` = 1'
        );
        $stmt->execute([':module_id' => $moduleId]);
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rel) {
            $t = (string) ($rel['table_name'] ?? '');
            $fk = (string) ($rel['target_field_key'] ?? '');
            if ($t === '' || $fk === '') {
                continue;
            }
            $scopedTable = TierRegistry::replaceTablePrefix($t, $tierPrefix);
            if (str_starts_with($scopedTable, $tierPrefix)) {
                $count += $this->relinkForeignKeyColumn($scopedTable, $fk, $masterId, $sourceId);
            }
        }

        return $count;
    }

    private function relinkManyToManyRelations(
        int $moduleId,
        string $moduleName,
        string $tierPrefix,
        int $masterId,
        int $sourceId
    ): int {
        $panelPrefix = AppTier::panel()->prefix();
        $panelCoreRelationMmRecordsTable = AppTier::panel()->coreTable('relation_mm_records');
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $panelCoreRelationMmRecordsTable, 'intermediate_table')) {
            return 0;
        }
        $stmt = $this->pdo->query(
            'SELECT `intermediate_table`, `source_module_ids`, `target_module_ids` '
            . "FROM `{$panelPrefix}core_relation_mm_records` WHERE `is_active` = 1"
        );
        $count = 0;
        foreach (($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
            $srcIds = JsonArrayHelper::toIntList($row['source_module_ids'] ?? []);
            $dstIds = JsonArrayHelper::toIntList($row['target_module_ids'] ?? []);
            $isSource = in_array($moduleId, $srcIds, true);
            $isTarget = in_array($moduleId, $dstIds, true);
            if ($isSource || $isTarget) {
                $rawPivot = (string) ($row['intermediate_table'] ?? '');
                $scopedPivot = TierRegistry::replaceTablePrefix($rawPivot, $tierPrefix);
                if (str_starts_with($scopedPivot, $tierPrefix)) {
                    $count += $this->relinkPivotTable($scopedPivot, $moduleName, $isSource, $masterId, $sourceId);
                }
            }
        }

        return $count;
    }

    private function relinkCommonModuleForeignKeys(string $mod, string $prefix, int $masterId, int $sourceId): int
    {
        $fk = match ($mod) {
            'tickets' => 'ticket_id',
            'companies' => 'company_id',
            'contacts' => 'contact_id',
            'contracts' => 'contract_id',
            'projects' => 'project_id',
            'project_tasks' => 'task_id',
            'opportunities' => 'opportunity_id',
            'quotes' => 'quote_id',
            'orders' => 'order_id',
            'products' => 'product_id',
            'services' => 'service_id',
            'digitals' => 'digital_id',
            'sold_items' => 'sold_item_id',
            default => '',
        };
        if ($fk === '') {
            return 0;
        }
        $p = $prefix !== '' ? $prefix : AppTier::crm()->prefix();
        $count = 0;
        $suffixes = [
            'mod_comments_records', 'mod_documents_records', 'mod_work_time_records', 'mod_emails_records',
            'mod_tickets_records', 'mod_sold_items_records', 'mod_quote_items_records', 'mod_order_items_records',
        ];
        foreach ($suffixes as $suffix) {
            $tbl = $p . $suffix;
            $count += $this->relinkForeignKeyColumn($tbl, $fk, $masterId, $sourceId);
            if (
                SqlIdentifierValidator::isValid($tbl)
                && SqlTableSchemaHelper::hasColumn($this->pdo, $tbl, 'target_record_id')
            ) {
                $safeTbl = SqlIdentifierValidator::quote($tbl);
                $sql = "UPDATE {$safeTbl} SET `target_record_id` = :m "
                    . 'WHERE `target_module` = :mod AND `target_record_id` = :s';
                $this->pdo->prepare($sql)->execute([':m' => $masterId, ':mod' => $mod, ':s' => $sourceId]);
            }
        }

        return $count + ($mod === 'tickets'
            ? $this->relinkPivotTable($p . 'rel_tickets_contacts_records', 'tickets', true, $masterId, $sourceId)
            : 0);
    }

    private function relinkForeignKeyColumn(string $table, string $column, int $masterId, int $sourceId): int
    {
        if (
            !SqlIdentifierValidator::isValid($table)
            || !SqlIdentifierValidator::isValid($column)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column)
        ) {
            return 0;
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $safeCol = SqlIdentifierValidator::quote($column);
        $stmt = $this->pdo->prepare("UPDATE {$safeTable} SET {$safeCol} = :m WHERE {$safeCol} = :s");
        $stmt->execute([':m' => $masterId, ':s' => $sourceId]);

        return $stmt->rowCount();
    }

    private function relinkPivotTable(
        string $pivotTable,
        string $moduleName,
        bool $isSource,
        int $masterId,
        int $sourceId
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

    private function relinkCoOwnersTable(string $tableName, int $masterId, int $sourceId): int
    {
        $coTable = $tableName . '_co_owners';
        if (
            !SqlIdentifierValidator::isValid($coTable)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $coTable, 'record_id')
        ) {
            return 0;
        }
        $safeCo = SqlIdentifierValidator::quote($coTable);
        $ignore = $this->resolveUpdateIgnoreKeyword();
        $stmt = $this->pdo->prepare("UPDATE {$ignore} {$safeCo} SET `record_id` = :m WHERE `record_id` = :s");
        $stmt->execute([':m' => $masterId, ':s' => $sourceId]);
        $this->pdo->prepare("DELETE FROM {$safeCo} WHERE `record_id` = :s")->execute([':s' => $sourceId]);

        return $stmt->rowCount();
    }

    private function resolveUpdateIgnoreKeyword(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
    }
}
