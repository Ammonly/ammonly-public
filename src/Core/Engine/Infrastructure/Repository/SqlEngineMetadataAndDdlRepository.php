<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineMetadataAndDdlRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL implementation of `EngineMetadataAndDdlRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineMetadataAndDdlRepository implements EngineMetadataAndDdlRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
        private string $tablePrefix = '',
    ) {
    }

    /** {@inheritdoc} */
    public function fetchRawCompiledMetadataTables(
        ?int $resolvedTier,
        string $coOwnerFilterSelect,
    ): array {
        return [
            'module_rows'         => $this->fetchModuleRows($resolvedTier),
            'section_rows'        => $this->queryAll(
                'SELECT `id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_active`, '
                . '`is_system`, `is_default` FROM ' . $this->quoteTable('core_section_records')
                . ' WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC'
            ),
            'field_rows'          => $this->fetchFieldRows(),
            'filter_rows'         => $this->queryAll(
                'SELECT `id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, '
                . "`default_order`, `per_page`, `is_default`, `is_system`, `scope`, `owner`, {$coOwnerFilterSelect}, "
                . '`conditions` FROM ' . $this->quoteTable('core_filter_records') . ' WHERE `is_default` = 1'
            ),
            'picklist_value_rows' => $this->queryAll(
                'SELECT `id`, `picklist_id`, `value`, `label`, `color`, `icon_class`, `is_default`, `sort_order` '
                . 'FROM ' . $this->quoteTable('core_picklist_value_records')
                . ' WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `label` ASC, `id` ASC'
            ),
            'uitype_rows'         => $this->queryAll(
                'SELECT `id`, `name`, `label` FROM ' . $this->quoteTable('core_uitype_records')
                . ' ORDER BY `label` ASC'
            ),
            'relation_1m_rows'    => $this->fetchRelation1mRows(),
            'widget_rows'         => $this->queryAll(
                'SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, `min_w`, '
                . '`max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`, `description`, '
                . '`default_params` FROM ' . $this->quoteTable('core_widget_records') . ' WHERE `is_active` = 1 '
                . 'ORDER BY `category` ASC, `label` ASC, `id` ASC'
            ),
        ];
    }

    /** {@inheritdoc} */
    public function findModuleTableNameById(int $moduleId): string
    {
        $table = $this->quoteTable('core_module_records');
        $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$table} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $moduleId]);
        $name = $stmt->fetchColumn();

        return ($name !== false && is_string($name)) ? trim($name) : '';
    }

    /** {@inheritdoc} */
    public function findUiTypeDbTypeById(int $uitypeId): ?string
    {
        $table = $this->quoteTable('core_uitype_records');
        $stmt = $this->pdo->prepare("SELECT `db_type` FROM {$table} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $uitypeId]);
        $type = $stmt->fetchColumn();

        return ($type !== false && is_string($type) && trim($type) !== '') ? trim($type) : null;
    }

    /** {@inheritdoc} */
    public function addNullableTableColumn(
        string $tableName,
        string $columnName,
        string $safeDbType,
        ?string $defaultValue,
    ): bool {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeCol = SqlIdentifierValidator::quote($columnName);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sqlType = $driver === 'sqlite' ? $this->mapSqliteType($safeDbType) : $safeDbType;
        $defaultClause = ($defaultValue !== null && $defaultValue !== '')
            ? ' DEFAULT ' . $this->pdo->quote($defaultValue)
            : '';
        $sql = sprintf('ALTER TABLE %s ADD COLUMN %s %s NULL%s', $safeTable, $safeCol, $sqlType, $defaultClause);

        try {
            $this->pdo->exec($sql);
            SqlTableSchemaHelper::resetCache();

            return true;
        } catch (PDOException $e) {
            error_log('[PhysicalFieldColumnSynchronizer] Column creation failed: ' . $e->getMessage());

            return false;
        }
    }

    /** {@inheritdoc} */
    public function applySchemaDdl(string $ddlSql): void
    {
        $this->pdo->exec($ddlSql);
    }

    private function quoteTable(string $suffix): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . $suffix);
    }

    /** @return list<array<string, mixed>> */
    private function queryAll(string $sql): array
    {
        $stmt = $this->pdo->query($sql);

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return list<array<string, mixed>> */
    private function fetchModuleRows(?int $resolvedTier): array
    {
        $modTable = $this->tablePrefix . 'core_module_records';
        $quotedModTable = SqlIdentifierValidator::quote($modTable);
        $baseCols = 'SELECT `id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`, `version`, '
            . '`is_active`, `has_list`, `has_grid`, `has_calendar`, `has_kanban`, `kanban_field_name`, `has_gantt`, '
            . '`has_line_items`, `has_tree`, `default_view`, `default_create_mode`, `create_presentation_mode`, '
            . '`description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`';
        $selectSql = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, $baseCols);
        $hasTierId = isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable)['tier_id']);
        $modSql = "{$selectSql} FROM {$quotedModTable} WHERE `is_active` = 1 ";
        $params = [];
        if ($resolvedTier !== null && $hasTierId) {
            $modSql .= 'AND (`tier_id` = :tier_id OR `tier_id` = 0) ';
            $params[':tier_id'] = $resolvedTier;
        }
        $stmt = $this->pdo->prepare($modSql . 'ORDER BY `id` ASC');
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$hasTierId) {
            foreach ($rows as &$row) {
                $row['tier_id'] ??= 0;
                $row['system_key'] ??= '';
                $row['is_panel_managed'] ??= 0;
                $row['tier'] ??= 'workspace';
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function fetchFieldRows(): array
    {
        $fieldsTableName = $this->tablePrefix . 'core_field_records';
        $uitypesTableName = $this->tablePrefix . 'core_uitype_records';
        $quotedFields = SqlIdentifierValidator::quote($fieldsTableName);
        $quotedUitypes = SqlIdentifierValidator::quote($uitypesTableName);
        $extraSelect = $this->buildOptionalFieldColumnsSql($fieldsTableName, $uitypesTableName);
        $fieldSql = 'SELECT `f`.`id`, `f`.`module_id`, `f`.`field_key`, `f`.`column_expression`, `f`.`label`, '
            . '`f`.`is_sortable`, `f`.`is_filterable`, `f`.`is_mandatory`, `f`.`is_unique`, `f`.`is_system`, '
            . '`f`.`is_readonly`, `f`.`is_summary`, `f`.`is_quick_create`, `f`.`is_global_search`, `f`.`sort_order`, '
            . '`f`.`section_id`, `f`.`picklist_id`, `f`.`relation_module`, `f`.`relation_table`, `f`.`relation_key`, '
            . '`f`.`relation_label`, `f`.`relation_display`, `f`.`validation_rules`, `f`.`filter_options`, '
            . '`f`.`default_value`, `f`.`placeholder`, `f`.`hidden_views`, '
            . "`f`.`description`, `u`.`name` AS `uitype_name`{$extraSelect} "
            . "FROM {$quotedFields} `f` JOIN {$quotedUitypes} `u` ON `u`.`id` = `f`.`uitype_id` "
            . 'ORDER BY `f`.`sort_order` ASC, `f`.`id` ASC';

        return $this->queryAll($fieldSql);
    }

    private function buildOptionalFieldColumnsSql(string $fieldsTable, string $uitypesTable): string
    {
        $fieldCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fieldsTable);
        $uitypeCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $uitypesTable);
        $parts = [];
        $optionalCols = [
            'special_access', 'is_encrypted', 'is_title', 'is_subtitle', 'icon_class',
            'is_editable_when_locked', 'input_pattern', 'ui_widget', 'duplicate_matcher', 'duplicate_mode',
        ];
        foreach ($optionalCols as $col) {
            if (isset($fieldCols[$col])) {
                $parts[] = '`f`.' . SqlIdentifierValidator::quote($col);
            }
        }
        if (isset($uitypeCols['icon_class'])) {
            $parts[] = '`u`.`icon_class` AS `uitype_icon_class`';
        }
        foreach (['is_searchable_type', 'supports_placeholder'] as $col) {
            if (isset($uitypeCols[$col])) {
                $parts[] = '`u`.' . SqlIdentifierValidator::quote($col);
            }
        }

        return $parts !== [] ? ', ' . implode(', ', $parts) : '';
    }

    /** @return list<array<string, mixed>> */
    private function fetchRelation1mRows(): array
    {
        $relTable = $this->quoteTable('core_relation_1m_records');
        $modTable = $this->quoteTable('core_module_records');

        return $this->queryAll(
            'SELECT `r`.`id`, `r`.`source_module_id`, `r`.`target_module_id`, `r`.`name`, `r`.`label`, '
            . '`r`.`target_field_key`, `relation_type`, `r`.`is_active`, `r`.`sort_order`, `r`.`visible_fields`, '
            . '`r`.`allowed_actions`, `sm`.`name` AS `source_module_name`, `tm`.`name` AS `target_module_name`, '
            . '`tm`.`route_url` AS `target_module_route`, `tm`.`icon_class` AS `target_module_icon` '
            . "FROM {$relTable} `r` JOIN {$modTable} `sm` ON `sm`.`id` = `r`.`source_module_id` "
            . "JOIN {$modTable} `tm` ON `tm`.`id` = `r`.`target_module_id` "
            . 'WHERE `r`.`is_active` = 1 ORDER BY `r`.`sort_order` ASC, `r`.`id` ASC'
        );
    }

    private function mapSqliteType(string $type): string
    {
        $upper = strtoupper($type);

        return match (true) {
            str_contains($upper, 'INT'),
            str_contains($upper, 'BOOL') => 'INTEGER',
            str_contains($upper, 'DECIMAL') => 'NUMERIC',
            str_contains($upper, 'DATE'),
            str_contains($upper, 'TIME') => 'DATETIME',
            default => 'TEXT',
        };
    }
}
