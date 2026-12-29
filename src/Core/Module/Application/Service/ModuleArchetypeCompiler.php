<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Schema\RecordScopeIndex;
use App\Core\Module\Domain\Contract\ArchetypeModuleManifestInterface;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/** Synthesizes SQL schema, sections, fields, and filters for archetype modules. */
final class ModuleArchetypeCompiler
{
    private const string SQL_VALUES = "VALUES\n";
    private const array RESERVED_COLUMNS = [
        'id', 'name', 'status', 'description', 'is_pinned', 'is_shared',
        'special_access', 'created_at', 'updated_at', 'created_by', 'owner', 'co_owners', 'shared_with',
    ];

    private string $tablePrefix;

    public function __construct(?string $tablePrefix = null)
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
    }

    /** Compiles complete DDL CREATE TABLE statement for an archetype module. */
    public function compileSchemaDdl(ArchetypeModuleManifestInterface $manifest): string
    {
        $rewrittenTable = TierRegistry::replaceTablePrefix((string) $manifest->getTableName(), $this->tablePrefix);
        $quotedTable = SqlIdentifierValidator::quote($rewrittenTable);
        $cleanModName = preg_replace('/\W/', '', $manifest->getName()) ?: 'mod';

        $columnLines = [
            "  `id` int(10) unsigned NOT NULL AUTO_INCREMENT",
            "  `name` varchar(255) NOT NULL COMMENT 'Record display name'",
        ];
        foreach ($manifest->getDeclaredFields() as $fieldName => $fieldConfig) {
            if (!in_array(strtolower((string) $fieldName), self::RESERVED_COLUMNS, true)) {
                $columnLines[] = $this->buildColumnDdl((string) $fieldName, $fieldConfig);
            }
        }
        $sharedDefault = SharedRecordPolicy::resolveDefaultForTier($this->tablePrefix);
        $auditColumns = [
            "  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Status'",
            "  `description` text DEFAULT NULL COMMENT 'Description'",
            "  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned flag'",
            "  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT {$sharedDefault} COMMENT 'Cross-tier sharing flag'",
            "  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived'",
            "  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) COMMENT 'Created timestamp'",
            "  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6)",
            "  `created_by` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Creator user ID'",
            "  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Owner user ID'",
            '  `shared_with` json DEFAULT NULL',
        ];

        $indices = [
            '  PRIMARY KEY (`id`)', "  KEY `idx_{$cleanModName}_name` (`name`)",
            "  KEY `idx_{$cleanModName}_status` (`status`)", "  KEY `idx_{$cleanModName}_pinned` (`is_pinned`, `id`)",
            "  KEY `idx_{$cleanModName}_owner` (`owner`)", "  KEY `idx_{$cleanModName}_created_at` (`created_at`)",
            "  KEY `idx_{$cleanModName}_shared` (`is_shared`)", '  ' . RecordScopeIndex::keyDefinition($rewrittenTable),
        ];

        return "CREATE TABLE IF NOT EXISTS {$quotedTable} (\n"
            . implode(",\n", [...$columnLines, ...$auditColumns, ...$indices])
            . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n";
    }

    /** Compiles baseline section records for form layout and detail view tabs. */
    public function compileSectionsSql(ArchetypeModuleManifestInterface $manifest, int $moduleId): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_section_records');
        $header = "INSERT INTO {$table}\n"
            . '(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, '
            . "`is_active`, `is_system`, `created_by`, `owner`)\n" . self::SQL_VALUES;
        $footer = "\nON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `is_active` = 1;\n";

        $declared = $manifest->getDeclaredSections();
        if (!empty($declared)) {
            $rows = [];
            foreach ($declared as $idx => $sec) {
                $secId = $moduleId * 100 + ($idx + 1);
                $key = SqlIdentifierValidator::assertIdentifier(
                    (string) ($sec['key'] ?? $sec['name'] ?? 'sec_' . ($idx + 1)),
                    'section_key'
                );
                $qKey = $this->quoteSqlLiteral($key);
                $qLabel = $this->quoteSqlLiteral((string) ($sec['label'] ?? ucfirst($key)));
                $qIcon = $this->quoteSqlLiteral((string) ($sec['icon_class'] ?? $sec['icon'] ?? 'bi bi-info-circle'));
                $sort = (int) ($sec['sort_order'] ?? (($idx + 1) * 10));
                $isDef = (!empty($sec['is_default']) || $idx === 0) ? 1 : 0;
                $rows[] = "({$secId}, {$moduleId}, {$qKey}, {$qLabel}, {$qIcon}, {$sort}, {$isDef}, 1, 1, 1, 1)";
            }
            return $header . implode(",\n", $rows) . $footer;
        }

        $bId = $moduleId * 100 + 1;
        $dId = $moduleId * 100 + 2;
        $sId = $moduleId * 100 + 3;
        return $header . "({$bId}, {$moduleId}, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),\n"
            . "({$dId}, {$moduleId}, 'description', 'Description', 'bi bi-card-text', 20, 0, 1, 1, 1, 1),\n"
            . "({$sId}, {$moduleId}, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)" . $footer;
    }

    /** Compiles default data grid filter records (All, Active, Favorites). */
    public function compileFiltersSql(ArchetypeModuleManifestInterface $manifest, int $moduleId): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_filter_records');
        $header = "INSERT INTO {$table}\n"
            . "(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,\n"
            . " `default_order`, `per_page`, `is_default`, `is_system`, `scope`,\n"
            . " `conditions`, `created_by`, `owner`)\n" . self::SQL_VALUES;
        $declared = $manifest->getDeclaredFilters();
        if (!empty($declared)) {
            $rows = [];
            foreach ($declared as $idx => $flt) {
                $rows[] = $this->compileDeclaredFilterRow($moduleId, $idx, (array) $flt);
            }
            return $header . implode(",\n", $rows)
                . "\nON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);\n";
        }

        $declaredFields = $manifest->getDeclaredFields();
        $fields = array_map(
            static fn(string|int $f): string => SqlIdentifierValidator::assertIdentifier((string) $f, 'field_name'),
            array_keys($declaredFields)
        );
        $hasExplicitId = isset($declaredFields['id']);
        $baseFields = $hasExplicitId
            ? array_values(array_unique([...$fields, 'special_access']))
            : array_values(array_unique(['name', ...$fields, 'status', 'special_access']));
        $qVis = $this->quoteSqlLiteral((string) json_encode($baseFields));
        $qSort = $this->quoteSqlLiteral(SqlIdentifierValidator::assertIdentifier(
            in_array('name', $baseFields, true) ? 'name' : ($baseFields[0] ?? 'id'),
            'default_sort'
        ));
        $qActive = $this->quoteSqlLiteral(
            (string) json_encode([['field' => 'status', 'operator' => 'equals', 'value' => 'active']])
        );
        $qFav = $this->quoteSqlLiteral(
            (string) json_encode([['field' => 'is_pinned', 'operator' => 'equals', 'value' => '1']])
        );
        $valuesSql = $hasExplicitId
            ? "({$moduleId}, 'all', 'All', 'bi bi-list-check', {$qVis}, {$qSort}, 'ASC', 15, "
                . "1, 1, 'public', NULL, 1, 1)\nON DUPLICATE KEY UPDATE `label` = `label`;\n"
            : "({$moduleId}, 'all', 'All', 'bi bi-list-check', {$qVis}, 'name', 'ASC', 15, 1, 1, "
                . "'public', NULL, 1, 1),\n"
                . "({$moduleId}, 'active', 'Active', 'bi bi-check-circle', {$qVis}, 'name', 'ASC', 15, 0, "
                . "1, 'public', {$qActive}, 1, 1),\n"
                . "({$moduleId}, 'favorites', 'Favorites', 'bi bi-star-fill text-warning', {$qVis}, "
                . "'name', 'ASC', 15, 0, 1, 'public', {$qFav}, 1, 1)\n"
                . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);\n";

        return $header . $valuesSql;
    }

    /** @param array<string, mixed> $flt */
    private function compileDeclaredFilterRow(int $moduleId, int|string $idx, array $flt): string
    {
        $name = SqlIdentifierValidator::assertIdentifier(
            (string) ($flt['name'] ?? 'filter_' . (is_int($idx) ? ($idx + 1) : 1)), 'filter_name'
        );
        $sort = SqlIdentifierValidator::assertIdentifier((string) ($flt['default_sort'] ?? 'name'), 'default_sort');
        $order = strtoupper((string) ($flt['default_order'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        $isDef = (!empty($flt['is_default']) || $idx === 0) ? 1 : 0;
        $conds = !empty($flt['conditions']) ? $this->quoteSqlLiteral((string) json_encode($flt['conditions'])) : 'NULL';
        $qVis = $this->quoteSqlLiteral((string) json_encode((array) ($flt['visible_fields'] ?? ['name', 'status'])));

        return sprintf(
            "(%d, %s, %s, %s, %s, %s, '%s', %d, %d, 1, %s, %s, 1, 1)",
            $moduleId, $this->quoteSqlLiteral($name),
            $this->quoteSqlLiteral((string) ($flt['label'] ?? ucfirst($name))),
            $this->quoteSqlLiteral((string) ($flt['icon_class'] ?? 'bi bi-list-check')),
            $qVis, $this->quoteSqlLiteral($sort), $order, (int) ($flt['per_page'] ?? 15), $isDef,
            $this->quoteSqlLiteral((string) ($flt['scope'] ?? 'public')), $conds
        );
    }

    /** Compiles field dictionary records (core_field_records) for declared custom and standard fields. */
    public function compileFieldsSql(ArchetypeModuleManifestInterface $manifest, int $moduleId): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $alias = SqlIdentifierValidator::assertIdentifier(
            (string) ($manifest->getTableAlias() ?: substr($manifest->getName(), 0, 3)), 'table_alias'
        );
        $declaredSections = $manifest->getDeclaredSections();
        $hasCustom = !empty($declaredSections);
        $secBasic = $moduleId * 100 + 1;
        $secDesc = ($hasCustom && count($declaredSections) === 1) ? $secBasic : ($moduleId * 100 + 2);
        $secSys = ($hasCustom && count($declaredSections) <= 2) ? $secBasic : ($moduleId * 100 + 3);
        $createdAtSort = ($secSys === $secBasic) ? 940 : 10;
        $ownerSort = ($secSys === $secBasic) ? 920 : 20;

        $declaredFields = $manifest->getDeclaredFields();
        $rows = [];
        $sort = 10;
        foreach ($declaredFields as $name => $conf) {
            $rows[] = $this->compileSingleFieldRow($moduleId, $alias, (string) $name, (array) $conf, $sort, $secBasic);
            $sort += 10;
        }
        if (!isset($declaredFields['id'])) {
            $layout = ['basic' => $secBasic, 'desc' => $secDesc, 'desc_sort' => ($secDesc === $secBasic) ? 60 : 10];
            $this->appendBaselineArchetypeFields($declaredFields, $moduleId, $alias, $sort, $layout, $rows);
        }
        if (!isset($declaredFields['created_at'])) {
            $dtId = UiTypeId::DateTimePicker->value;
            $rows[] = "({$moduleId}, 'created_at', '{$alias}.created_at', 'Created At', {$dtId}, 1, 1, 0, 0, 1, 1, "
                . "{$createdAtSort}, {$secSys}, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1)";
        }
        if (!isset($declaredFields['owner'])) {
            $tier = AppTier::requireFromPrefix($this->tablePrefix);
            $qOwnerMod = $this->quoteSqlLiteral($tier->usersModuleName());
            $qOwnerTbl = $this->quoteSqlLiteral($tier->usersTable());
            $userRefId = UiTypeId::UserReference->value;
            $rows[] = "({$moduleId}, 'owner', '{$alias}.owner', 'Owner', {$userRefId}, 1, 1, 1, 0, 1, 0, {$ownerSort}, "
                . "{$secSys}, NULL, {$qOwnerMod}, {$qOwnerTbl}, 'id', 'username', "
                . 'NULL, NULL, NULL, NULL, NULL, 1, 1, 1)';
        }

        return "INSERT INTO {$table}\n"
            . '(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, '
            . '`is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, `sort_order`, '
            . '`section_id`, `picklist_id`, `relation_module`, `relation_table`, `relation_key`, '
            . '`relation_label`, `relation_display`, `validation_rules`, `filter_options`, `default_value`, '
            . "`placeholder`, `special_access`, `created_by`, `owner`)\n"
            . self::SQL_VALUES . implode(",\n", $rows)
            . "\nON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), "
            . '`is_readonly` = VALUES(`is_readonly`), `default_value` = VALUES(`default_value`), '
            . "`placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);\n";
    }

    /**
     * @param array<string, mixed> $declaredFields @param array{basic: int, desc: int, desc_sort: int} $sectionLayout
     * @param list<string> $rows
     */
    private function appendBaselineArchetypeFields(
        array $declaredFields, int $moduleId, string $alias, int &$sort, array $sectionLayout, array &$rows
    ): void {
        if (!isset($declaredFields['name'])) {
            $strId = UiTypeId::StringInput->value;
            $rows[] = "({$moduleId}, 'name', '{$alias}.name', 'Name', {$strId}, 1, 1, 1, 0, 0, 0, 10, "
                . "{$sectionLayout['basic']}, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, "
                . "'Enter name...', 1, 1, 1)";
        }
        if (!isset($declaredFields['status'])) {
            $selId = UiTypeId::SingleSelect->value;
            $rows[] = "({$moduleId}, 'status', '{$alias}.status', 'Status', {$selId}, 1, 1, 1, 0, 0, 0, {$sort}, "
                . "{$sectionLayout['basic']}, 51, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL, 1, 1, 1)";
            $sort += 10;
        }
        if (!isset($declaredFields['description'])) {
            $txtId = UiTypeId::TextArea->value;
            $rows[] = "({$moduleId}, 'description', '{$alias}.description', 'Description', {$txtId}, 0, 0, 0, 0, 0, 0, "
                . "{$sectionLayout['desc_sort']}, {$sectionLayout['desc']}, NULL, NULL, NULL, NULL, NULL, NULL, NULL, "
                . "NULL, NULL, 'Enter description...', 1, 1, 1)";
        }
    }

    /** @param array<string, mixed> $conf */
    private function compileSingleFieldRow(
        int $moduleId, string $alias, string $name, array $conf, int $sort, int $secBasic
    ): string {
        $clean = SqlIdentifierValidator::assertIdentifier($name, 'field_name');
        $qLabel = $this->quoteSqlLiteral(is_string($conf['label'] ?? null) ? $conf['label'] : ucfirst($clean));
        $qColExpr = $this->quoteSqlLiteral(
            is_string($conf['column_expression'] ?? null) ? $conf['column_expression'] : "{$alias}.{$clean}"
        );
        $typeStr = is_string($conf['type'] ?? null) ? $conf['type'] : 'string';
        $uitype = $this->resolveFieldUiType($conf, $typeStr);
        $flags = $this->resolveFieldFlags($conf);
        $fieldSort = is_int($conf['sort_order'] ?? null) ? $conf['sort_order'] : $sort;
        $secId = is_int($conf['section_id'] ?? null) ? $conf['section_id'] : $secBasic;
        $rel = (array) ($conf['relation'] ?? []);
        $relVals = array_map(
            fn(string $k): string => ($v = $conf['relation_' . $k] ?? ($rel[$k] ?? null)) !== null
                ? $this->quoteSqlLiteral((string) $v) : 'NULL',
            ['module', 'table', 'key', 'label', 'display']
        );
        [$picklistId, $valRules, $filterOpts, $defVal, $placeholder, $specAccess] = $this->resolveFieldMetaSql($conf);

        return "({$moduleId}, '{$clean}', {$qColExpr}, {$qLabel}, {$uitype}, {$flags['sortable']}, "
            . "{$flags['filterable']}, {$flags['mandatory']}, {$flags['unique']}, {$flags['system']}, "
            . "{$flags['readonly']}, {$fieldSort}, {$secId}, {$picklistId}, {$relVals[0]}, {$relVals[1]}, "
            . "{$relVals[2]}, {$relVals[3]}, {$relVals[4]}, {$valRules}, {$filterOpts}, {$defVal}, {$placeholder}, "
            . "{$specAccess}, 1, 1)";
    }

    /** @param array<string, mixed> $conf @return array<string, int> */
    private function resolveFieldFlags(array $conf): array
    {
        return [
            'sortable' => (!isset($conf['is_sortable']) || !empty($conf['is_sortable'])) ? 1 : 0,
            'filterable' => (!isset($conf['is_filterable']) || !empty($conf['is_filterable'])) ? 1 : 0,
            'mandatory' => (!empty($conf['is_mandatory']) || !empty($conf['mandatory'])) ? 1 : 0,
            'unique' => !empty($conf['is_unique']) ? 1 : 0,
            'system' => !empty($conf['is_system']) ? 1 : 0,
            'readonly' => !empty($conf['is_readonly']) ? 1 : 0,
        ];
    }

    /** @param array<string, mixed> $conf @return array{string, string, string, string, string, int} */
    private function resolveFieldMetaSql(array $conf): array
    {
        $picklist = is_int($conf['picklist_id'] ?? null) ? (string) $conf['picklist_id'] : 'NULL';
        $rules = $this->encodeFieldSqlJson($conf['validation_rules'] ?? null);
        $filter = $this->encodeFieldSqlJson($conf['filter_options'] ?? null);
        $defVal = isset($conf['default_value']) ? $this->quoteSqlLiteral((string) $conf['default_value']) : 'NULL';
        $holder = isset($conf['placeholder']) ? $this->quoteSqlLiteral((string) $conf['placeholder']) : 'NULL';
        $access = is_int($conf['special_access'] ?? null) ? $conf['special_access'] : 1;

        return [$picklist, $rules, $filter, $defVal, $holder, $access];
    }

    /** @param array<string, mixed> $conf */
    private function resolveFieldUiType(array $conf, string $typeStr): int
    {
        if (isset($conf['uitype']) && is_int($conf['uitype'])) {
            return $conf['uitype'];
        }
        return (isset($conf['uitype_id']) && is_int($conf['uitype_id']))
            ? $conf['uitype_id']
            : $this->resolveDefaultUiType($typeStr);
    }

    private function encodeFieldSqlJson(mixed $raw): string
    {
        if ($raw === null) {
            return 'NULL';
        }
        $encoded = is_array($raw) ? (string) json_encode($raw) : (string) $raw;

        return $this->quoteSqlLiteral($encoded);
    }

    private function quoteSqlLiteral(string $value): string
    {
        return "'" . str_replace(['\\', "'", "\0"], ['\\\\', "''", ''], $value) . "'";
    }

    /** Compiles all required SQL artifacts into a single combined script. */
    public function compileFullSql(ArchetypeModuleManifestInterface $manifest, int $moduleId): string
    {
        return $this->compileSchemaDdl($manifest) . "\n" . $this->compileSectionsSql($manifest, $moduleId) . "\n"
            . $this->compileFieldsSql($manifest, $moduleId) . "\n" . $this->compileFiltersSql($manifest, $moduleId);
    }

    /** @param array<string, mixed> $fieldConfig */
    private function buildColumnDdl(string $name, array $fieldConfig): string
    {
        $clean = SqlIdentifierValidator::assertIdentifier($name, 'column_name');
        $type = strtolower(isset($fieldConfig['type']) && is_string($fieldConfig['type'])
            ? $fieldConfig['type'] : 'string');
        $uitype = isset($fieldConfig['uitype']) && is_int($fieldConfig['uitype']) ? $fieldConfig['uitype'] : 0;

        return match (true) {
            $uitype === UiTypeId::TextArea->value || $type === 'text' => "  `{$clean}` text DEFAULT NULL",
            $uitype === UiTypeId::BooleanToggle->value || $type === 'boolean' || $type === 'bool'
                => "  `{$clean}` tinyint(1) NOT NULL DEFAULT 0",
            $uitype === UiTypeId::IntegerNumber->value || $type === 'int' || $type === 'integer'
                => "  `{$clean}` int(10) DEFAULT NULL",
            $uitype === UiTypeId::CurrencyAmount->value || $type === 'currency'
                => "  `{$clean}` decimal(15,2) DEFAULT NULL",
            $uitype === UiTypeId::DecimalNumber->value || $type === 'decimal' || $type === 'float'
                => "  `{$clean}` decimal(12,2) DEFAULT NULL",
            $uitype === UiTypeId::DatePicker->value || $type === 'date' => "  `{$clean}` date DEFAULT NULL",
            $uitype === UiTypeId::DateTimePicker->value || $type === 'datetime'
                => "  `{$clean}` datetime(6) DEFAULT NULL",
            $uitype === UiTypeId::TreeSelect->value || $type === 'json'
                => "  `{$clean}` longtext CHARACTER SET utf8mb4 "
                    . "COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`{$clean}`))",
            default => "  `{$clean}` varchar(255) DEFAULT NULL",
        };
    }

    private function resolveDefaultUiType(string $type): int
    {
        return match (strtolower($type)) {
            'text' => UiTypeId::TextArea->value, 'integer', 'int' => UiTypeId::IntegerNumber->value,
            'decimal', 'float' => UiTypeId::DecimalNumber->value, 'currency' => UiTypeId::CurrencyAmount->value,
            'date' => UiTypeId::DatePicker->value, 'datetime' => UiTypeId::DateTimePicker->value,
            'boolean', 'bool' => UiTypeId::BooleanToggle->value, 'json' => UiTypeId::TreeSelect->value,
            'url' => UiTypeId::UrlInput->value, 'email' => UiTypeId::EmailInput->value,
            'phone' => UiTypeId::PhoneInput->value, default => UiTypeId::StringInput->value,
        };
    }
}
