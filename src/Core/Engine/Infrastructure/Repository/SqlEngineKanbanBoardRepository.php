<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineKanbanBoardRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineKanbanBoardRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineKanbanBoardRepository implements EngineKanbanBoardRepositoryInterface
{
    private const string FIELD_SUFFIX = 'core_field_records';
    private const string UITYPE_SUFFIX = 'core_uitype_records';
    private const string PICKLIST_VAL_SUFFIX = 'core_picklist_value_records';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function findActiveModuleKanbanRow(string $tablePrefix, string $module): ?array
    {
        $table = $tablePrefix . 'core_module_records';
        if (!SqlIdentifierValidator::isValid($table)) {
            return null;
        }

        try {
            $cols = SqlModuleCatalogReader::isRealDriver($this->pdo)
                ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
                : [];
            $select = '`id`, `name`, `table_name`, `kanban_field_name`, `has_kanban`';
            if (isset($cols['kanban_config_json'])) {
                $select .= ', `kanban_config_json`';
            }
            $safeTable = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "SELECT {$select} FROM {$safeTable} WHERE `name` = :mod AND `is_active` = 1 LIMIT 1"
            );
            $stmt->execute([':mod' => $module]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function fetchModuleSummaryFields(string $tablePrefix, int $moduleId): array
    {
        if ($moduleId <= 0) {
            return [];
        }
        $fTable = $tablePrefix . self::FIELD_SUFFIX;
        $uTable = $tablePrefix . self::UITYPE_SUFFIX;
        if (!SqlIdentifierValidator::isValid($fTable) || !SqlIdentifierValidator::isValid($uTable)) {
            return [];
        }
        $safeF = SqlIdentifierValidator::quote($fTable);
        $safeU = SqlIdentifierValidator::quote($uTable);
        $sql = "SELECT f.`field_key`, f.`label`, COALESCE(u.`name`, 'string_input') AS `uitype_name`, "
            . 'f.`picklist_id`, f.`relation_module`, f.`relation_table`, '
            . 'f.`relation_key`, f.`relation_label` '
            . "FROM {$safeF} f LEFT JOIN {$safeU} u ON u.`id` = f.`uitype_id` "
            . 'WHERE f.`module_id` = :mid AND f.`is_summary` = 1 AND f.`special_access` = 1 '
            . 'ORDER BY f.`sort_order` ASC, f.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':mid' => $moduleId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchFirstFilterVisibleFieldKeys(string $tablePrefix, int $moduleId): array
    {
        $filterTable = $tablePrefix . 'core_filter_records';
        if ($moduleId <= 0 || !SqlIdentifierValidator::isValid($filterTable)) {
            return [];
        }
        $safeFilter = SqlIdentifierValidator::quote($filterTable);
        $stmt = $this->pdo->prepare(
            "SELECT `visible_fields` FROM {$safeFilter} "
            . 'WHERE `module_id` = :mid ORDER BY `is_default` DESC, `id` ASC LIMIT 1'
        );
        $stmt->execute([':mid' => $moduleId]);
        $raw = $stmt->fetchColumn();
        $keys = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
        if (!is_array($keys)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $keys), static fn(string $k): bool => $k !== ''));
    }

    /** {@inheritdoc} */
    public function fetchSummaryFieldsByKeys(string $tablePrefix, int $moduleId, array $fieldKeys): array
    {
        if ($moduleId <= 0 || $fieldKeys === []) {
            return [];
        }
        $fTable = $tablePrefix . self::FIELD_SUFFIX;
        $uTable = $tablePrefix . self::UITYPE_SUFFIX;
        if (!SqlIdentifierValidator::isValid($fTable) || !SqlIdentifierValidator::isValid($uTable)) {
            return [];
        }
        $inClause = implode(',', array_fill(0, count($fieldKeys), '?'));
        $safeF = SqlIdentifierValidator::quote($fTable);
        $safeU = SqlIdentifierValidator::quote($uTable);
        $sql = "SELECT f.`field_key`, f.`label`, COALESCE(u.`name`, 'string_input') AS `uitype_name`, "
            . 'f.`picklist_id`, f.`relation_module`, f.`relation_table`, '
            . 'f.`relation_key`, f.`relation_label` '
            . "FROM {$safeF} f LEFT JOIN {$safeU} u ON u.`id` = f.`uitype_id` "
            . "WHERE f.`module_id` = ? AND f.`field_key` IN ({$inClause}) AND f.`special_access` = 1 "
            . 'ORDER BY f.`sort_order` ASC, f.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$moduleId], array_values($fieldKeys)));

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function findPriorityFieldPicklistId(string $tablePrefix, int $moduleId): int
    {
        $table = $tablePrefix . self::FIELD_SUFFIX;
        if ($moduleId <= 0 || !SqlIdentifierValidator::isValid($table)) {
            return 0;
        }
        try {
            $safeTable = SqlIdentifierValidator::quote($table);
            $sql = "SELECT `picklist_id` FROM {$safeTable} "
                . "WHERE `module_id` = :mid AND `field_key` = 'priority' AND `special_access` = 1 LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mid' => $moduleId]);
            $val = $stmt->fetchColumn();

            return is_numeric($val) ? (int) $val : 0;
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return 0;
        }
    }

    /** {@inheritdoc} */
    public function fetchActivePicklistValuesMap(string $tablePrefix, array $picklistIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter($picklistIds, static fn(int $id): bool => $id > 0)));
        $table = $tablePrefix . self::PICKLIST_VAL_SUFFIX;
        if ($uniqueIds === [] || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }
        $inClause = implode(',', array_fill(0, count($uniqueIds), '?'));
        $map = [];
        try {
            $safeTable = SqlIdentifierValidator::quote($table);
            $sql = "SELECT `picklist_id`, `value`, `label`, COALESCE(`color`, 'secondary') AS `color`, "
                . "COALESCE(`icon_class`, 'bi bi-tag') AS `icon_class` FROM {$safeTable} "
                . "WHERE `picklist_id` IN ({$inClause}) AND `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($uniqueIds);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int) $row['picklist_id']][(string) $row['value']] = [
                    'label'      => (string) $row['label'],
                    'color'      => (string) $row['color'],
                    'icon_class' => (string) $row['icon_class'],
                ];
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $map;
    }

    /** {@inheritdoc} */
    public function fetchScopedRelationLabelMap(
        string $table,
        string $keyCol,
        string $labelCol,
        array $whereClauses,
        array $params,
    ): array {
        $sql = 'SELECT ' . SqlIdentifierValidator::quote($keyCol) . ' AS `rel_id`, '
            . SqlIdentifierValidator::quote($labelCol) . ' AS `rel_label` FROM '
            . SqlIdentifierValidator::quote($table) . ' WHERE ' . implode(' AND ', $whereClauses);
        $labels = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $labels[(string) $row['rel_id']] = (string) $row['rel_label'];
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $labels;
    }

    /** {@inheritdoc} */
    public function findDeclaredFieldGroupingMeta(string $prefix, int $moduleId, string $fieldKey): ?array
    {
        $fldTable = $prefix . self::FIELD_SUFFIX;
        $cols = ($moduleId > 0 && SqlIdentifierValidator::isValid($fldTable))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable)
            : [];
        $select = array_values(array_filter(
            ['picklist_id', 'uitype_id', 'is_encrypted'],
            static fn(string $c): bool => isset($cols[$c])
        ));
        if (!isset($cols['module_id'], $cols['field_key']) || $select === []) {
            return null;
        }
        try {
            $colSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $select));
            $stmt = $this->pdo->prepare(
                "SELECT {$colSql} FROM " . SqlIdentifierValidator::quote($fldTable)
                . ' WHERE `module_id` = :mid AND `field_key` = :fk LIMIT 1'
            );
            $stmt->execute([':mid' => $moduleId, ':fk' => $fieldKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanBoardRepository::findDeclaredFieldGroupingMeta] ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function resolveFieldPicklistId(string $prefix, int $moduleId, string $fieldKey): int
    {
        $fldTable = $prefix . self::FIELD_SUFFIX;
        if (
            $moduleId <= 0
            || !SqlIdentifierValidator::isValid($fldTable)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable) === []
        ) {
            return 0;
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `picklist_id` FROM ' . SqlIdentifierValidator::quote($fldTable)
                . ' WHERE `module_id` = :mid AND `field_key` = :fk LIMIT 1'
            );
            $stmt->execute([':mid' => $moduleId, ':fk' => $fieldKey]);

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanBoardRepository::resolveFieldPicklistId] ' . $e->getMessage());

            return 0;
        }
    }

    /** {@inheritdoc} */
    public function resolveModuleTableInTier(string $prefix, string $moduleName): ?string
    {
        $modTable = $prefix . 'core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable) !== []) {
            try {
                $stmt = $this->pdo->prepare(
                    'SELECT `table_name` FROM ' . SqlIdentifierValidator::quote($modTable)
                    . ' WHERE `name` = :m LIMIT 1'
                );
                $stmt->execute([':m' => $moduleName]);
                $mapped = trim((string) $stmt->fetchColumn());
                if (
                    $mapped !== ''
                    && str_starts_with($mapped, $prefix)
                    && SqlTableSchemaHelper::getTableColumns($this->pdo, $mapped) !== []
                ) {
                    return $mapped;
                }
            } catch (PDOException $e) {
                error_log('[SqlEngineKanbanBoardRepository::resolveModuleTableInTier] ' . $e->getMessage());
            }
        }
        $candidate = $prefix . 'mod_' . $moduleName . '_records';

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $candidate) !== [] ? $candidate : null;
    }

    /** {@inheritdoc} */
    public function fetchActivePicklistColumns(string $tablePrefix, int $picklistId): array
    {
        foreach (array_unique([$tablePrefix, AppTier::panel()->prefix()]) as $pfx) {
            $table = $pfx . self::PICKLIST_VAL_SUFFIX;
            if (!SqlIdentifierValidator::isValid($table)) {
                continue;
            }
            try {
                $safeTable = SqlIdentifierValidator::quote($table);
                $sql = "SELECT `value` AS `value_key`, `label`, COALESCE(`color`, 'secondary') AS `badge_color`, "
                    . "`icon_class` FROM {$safeTable} WHERE `picklist_id` = :pid AND `is_active` = 1 "
                    . 'ORDER BY `sort_order` ASC, `id` ASC';
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':pid' => $picklistId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if ($rows !== []) {
                    /** @var list<array<string, mixed>> $rows */
                    return $rows;
                }
            } catch (PDOException $e) {
                error_log('KanbanBoardQueryService picklist fetch error: ' . $e->getMessage());
            }
        }

        return [];
    }

    /** {@inheritdoc} */
    public function fetchScopedBoardRecordRows(
        string $table,
        string $colSelect,
        string $usersTable,
        string $whereSql,
        array $params,
        int $limit,
    ): array {
        $safeTable = SqlIdentifierValidator::quote($table);
        $safeUsers = SqlIdentifierValidator::quote($usersTable);
        $safeLimit = max(1, $limit);
        $sql = "SELECT {$colSelect}, COALESCE(`u`.`c_cn`, `u`.`username`, 'None') AS `owner_name`, "
            . "COALESCE(`u`.`avatar_url`, '') AS `owner_avatar` FROM {$safeTable} AS `r` "
            . "LEFT JOIN {$safeUsers} AS `u` ON `u`.`id` = `r`.`owner` "
            . "WHERE {$whereSql} ORDER BY `r`.`id` DESC LIMIT {$safeLimit}";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $fallback = "SELECT {$colSelect} FROM {$safeTable} AS `r` "
                . "WHERE {$whereSql} ORDER BY `r`.`id` DESC LIMIT {$safeLimit}";
            $stmt = $this->pdo->prepare($fallback);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}
