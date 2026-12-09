<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository\Loader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\SectionMetadata;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * SQL Field and Section Metadata Loader.
 *
 * @package App\Core\Engine\Infrastructure\Repository\Loader
 */
final readonly class SqlFieldMetadataLoader
{
    private string $tablePrefix;

    /**
     * SqlFieldMetadataLoader constructor.
     *
     * @param PDO         $pdo         Database connection.
     * @param string|null $tablePrefix Database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** @return array<int, FieldMetadata> */
    public function findFields(int $moduleId): array
    {
        return $this->queryFields($moduleId, false);
    }

    /** @return array<int, FieldMetadata> */
    public function findGlobalSearchFields(int $moduleId): array
    {
        return $this->queryFields($moduleId, true);
    }

    /** @return array<int, FieldMetadata> */
    private function queryFields(int $moduleId, bool $globalSearchOnly): array
    {
        $fieldsTable = "{$this->tablePrefix}core_field_records";
        $uitypesTable = "{$this->tablePrefix}core_uitype_records";
        $extraSelect = $this->buildOptionalFieldSelectSql($fieldsTable, $uitypesTable);
        $whereExtra = $globalSearchOnly ? ' AND `f`.`is_global_search` = 1 AND `f`.`is_system` = 0' : '';
        $sql = "SELECT `f`.`id`, `f`.`module_id`, `f`.`field_key`, `f`.`column_expression`,
                       `f`.`label`, `f`.`is_sortable`, `f`.`is_filterable`,
                       `f`.`is_mandatory`, `f`.`is_unique`, `f`.`is_system`, `f`.`is_readonly`,
                       `f`.`is_summary`, `f`.`is_quick_create`, `f`.`is_global_search`,
                       `f`.`sort_order`, `f`.`section_id`, `f`.`picklist_id`,
                       `f`.`relation_module`, `f`.`relation_table`,
                       `f`.`relation_key`, `f`.`relation_label`, `f`.`relation_display`,
                       `f`.`validation_rules`, `f`.`filter_options`,
                       `f`.`default_value`, `f`.`placeholder`, `f`.`hidden_views`,
                       `f`.`description`, `f`.`special_access`,
                       `u`.`name` AS `uitype_name`{$extraSelect}
                FROM   `{$fieldsTable}` `f`
                JOIN   `{$uitypesTable}` `u` ON `u`.`id` = `f`.`uitype_id`
                WHERE  `f`.`module_id` = :module_id{$whereExtra}
                ORDER  BY `f`.`sort_order` ASC, `f`.`id` ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_id' => $moduleId]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->enrichPicklistBatch($rows);
        $this->enrichTagsBatch($rows, $moduleId);
        $this->applySharingFieldPolicyVisibility($rows, $moduleId);

        $fields = [];
        foreach ($rows as $row) {
            $fields[] = FieldMetadata::fromRow($row);
        }

        return $fields;
    }

    /**
     * Returns all logical field sections configured for a given module, ordered by sort_order.
     *
     * @param int $moduleId Module primary key.
     * @return array<int, SectionMetadata> Ordered list of section metadata value objects.
     */
    public function findSections(int $moduleId): array
    {
        $sectionsTable = "{$this->tablePrefix}core_section_records";
        $sql = "SELECT `id`, `module_id`, `name`, `label`, `icon_class`,
                       `sort_order`, `is_active`, `is_system`, `is_default`
                FROM   `{$sectionsTable}`
                WHERE  `module_id` = :module_id
                  AND  `is_active` = 1
                ORDER  BY `sort_order` ASC, `id` ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_id' => $moduleId]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $sections = [];

        foreach ($rows as $row) {
            $sections[] = SectionMetadata::fromRow($row);
        }

        return $sections;
    }

    /**
     * Enriches field filter options from picklists in a single batch query.
     *
     * @param array<int, array<string, mixed>> $rows Field rows.
     */
    private function enrichPicklistBatch(array &$rows): void
    {
        $pids = $this->collectPicklistIds($rows);
        if ($pids === []) {
            return;
        }

        [$grouped, $defaultVals, $styles] = $this->fetchPicklistValues(array_keys($pids));
        $this->applyPicklistValues($rows, $pids, $grouped, $defaultVals, $styles);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, list<int>>
     */
    private function collectPicklistIds(array $rows): array
    {
        $pids = [];
        foreach ($rows as $i => $row) {
            $pid = (int) ($row['picklist_id'] ?? 0);
            $opts = $row['filter_options'] ?? null;
            $hasOptions = !empty($opts) && $opts !== '[]';
            if ($pid > 0 && !$hasOptions) {
                $pids[$pid][] = $i;
            }
        }

        return $pids;
    }

    /**
     * @param list<int> $pidKeys
     * @return array{
     *     0: array<int, array<string, string>>,
     *     1: array<int, string>,
     *     2: array<int, array<string, array{color: string, icon: string}>>
     * }
     */
    private function fetchPicklistValues(array $pidKeys): array
    {
        $placeholders = implode(',', array_fill(0, count($pidKeys), '?'));
        $valSql = sprintf(
            'SELECT `picklist_id`, `value`, `label`, `is_default`, `color`, `icon_class` '
            . 'FROM `%score_picklist_value_records` '
            . 'WHERE `picklist_id` IN (%s) AND `is_active` = 1 ORDER BY `sort_order` ASC, `label` ASC',
            $this->tablePrefix,
            $placeholders
        );

        $stmt = $this->pdo->prepare($valSql);
        $stmt->execute($pidKeys);
        /**
         * @var array<int, array{
         *     picklist_id: int|string,
         *     value: string,
         *     label: string,
         *     is_default?: int|string,
         *     color?: string|null,
         *     icon_class?: string|null
         * }> $valRows
         */
        $valRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        $defaultVals = [];
        $styles = [];
        foreach ($valRows as $v) {
            $pId = (int) $v['picklist_id'];
            $valKey = (string) $v['value'];
            $grouped[$pId][$valKey] = $v['label'];
            if (!empty($v['is_default']) && !isset($defaultVals[$pId])) {
                $defaultVals[$pId] = $valKey;
            }
            $color = trim((string) ($v['color'] ?? ''));
            $icon = trim((string) ($v['icon_class'] ?? ''));
            if ($color !== '' || $icon !== '') {
                $styles[$pId][$valKey] = ['color' => $color, 'icon' => $icon];
            }
        }

        return [$grouped, $defaultVals, $styles];
    }

    /**
     * @param array<int, array<string, mixed>>                          $rows
     * @param array<int, list<int>>                                     $pids
     * @param array<int, array<string, string>>                         $grouped
     * @param array<int, string>                                        $defaultVals
     * @param array<int, array<string, array{color: string, icon: string}>> $styles
     */
    private function applyPicklistValues(
        array &$rows,
        array $pids,
        array $grouped,
        array $defaultVals,
        array $styles = []
    ): void {
        foreach ($pids as $pId => $rowIndices) {
            if (!isset($grouped[$pId])) {
                continue;
            }
            $encoded = (string) json_encode($grouped[$pId], JSON_UNESCAPED_UNICODE);
            $styleMap = $styles[$pId] ?? [];
            foreach ($rowIndices as $idx) {
                $rows[$idx]['filter_options'] = $encoded;
                if (empty($rows[$idx]['default_value']) && isset($defaultVals[$pId])) {
                    $rows[$idx]['default_value'] = $defaultVals[$pId];
                }
                if ($styleMap !== []) {
                    $this->mergePicklistStylesIntoValidationRules($rows[$idx], $styleMap);
                }
            }
        }
    }

    /**
     * @param array<string, mixed>                         $row
     * @param array<string, array{color: string, icon: string}> $styleMap
     */
    private function mergePicklistStylesIntoValidationRules(array &$row, array $styleMap): void
    {
        $rawRules = $row['validation_rules'] ?? null;
        $rules = [];
        if (is_array($rawRules)) {
            $rules = $rawRules;
        } elseif (is_string($rawRules) && trim($rawRules) !== '') {
            $decoded = json_decode($rawRules, true);
            if (is_array($decoded)) {
                $rules = $decoded;
            }
        }

        if (!isset($rules['picklist_styles'])) {
            $rules['picklist_styles'] = $styleMap;
            $row['validation_rules'] = (string) json_encode($rules, JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * Enriches `filter_options` for `tags` UIType fields with active tags from `core_tag_value_records`.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function enrichTagsBatch(array &$rows, int $moduleId): void
    {
        $tagIndices = [];
        foreach ($rows as $i => $row) {
            if (($row['uitype_name'] ?? '') === 'tags') {
                $tagIndices[] = $i;
            }
        }
        if ($tagIndices === []) {
            return;
        }

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `value`, `label` FROM `{$this->tablePrefix}core_tag_value_records` "
                . "WHERE `module_id` = :mid AND `special_access` = 1 ORDER BY `sort_order` ASC, `label` ASC"
            );
            $stmt->execute([':mid' => $moduleId]);
            $options = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $lbl = (string) ($v['label'] ?? ($v['value'] ?? ''));
                if ($lbl !== '') {
                    $options[$lbl] = $lbl;
                }
            }
            $encoded = (string) json_encode($options, JSON_UNESCAPED_UNICODE);
            foreach ($tagIndices as $idx) {
                $rows[$idx]['filter_options'] = $encoded;
            }
        } catch (\PDOException $e) {
            error_log('[SqlFieldMetadataLoader] enrichTagsBatch skipped: ' . $e->getMessage());
        }
    }

    private function buildOptionalFieldSelectSql(string $fieldsTable, string $uitypesTable): string
    {
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return '';
        }

        $fieldCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fieldsTable);
        $uitypeCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $uitypesTable);
        $parts = [];
        foreach (['is_title', 'is_subtitle', 'icon_class', 'is_editable_when_locked'] as $col) {
            if (isset($fieldCols[$col])) {
                $parts[] = "`f`.`{$col}`";
            }
        }
        if (isset($uitypeCols['icon_class'])) {
            $parts[] = '`u`.`icon_class` AS `uitype_icon_class`';
        }
        foreach (['is_searchable_type', 'supports_placeholder'] as $col) {
            if (isset($uitypeCols[$col])) {
                $parts[] = "`u`.`{$col}`";
            }
        }

        return $parts !== [] ? ', ' . implode(', ', $parts) : '';
    }

    /**
     * Hides ownership fields (`owner`, `co_owners`, `shared_with`) disabled in `{prefix}core_sharing_field_policies`.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function applySharingFieldPolicyVisibility(array &$rows, int $moduleId): void
    {
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return;
        }
        $policy = $this->fetchModuleSharingPolicyRow($moduleId);
        if ($policy === null) {
            return;
        }
        $disabledKeys = [];
        if ((int) ($policy['enable_owner'] ?? 1) === 0) {
            $disabledKeys['owner'] = true;
        }
        if ((int) ($policy['enable_co_owners'] ?? 1) === 0) {
            $disabledKeys['co_owners'] = true;
        }
        if ((int) ($policy['enable_shared_with'] ?? 1) === 0) {
            $disabledKeys['shared_with'] = true;
        }
        if ($disabledKeys === []) {
            return;
        }
        foreach ($rows as $idx => $row) {
            $key = (string) ($row['field_key'] ?? '');
            if (isset($disabledKeys[$key])) {
                $rows[$idx]['hidden_views'] = 'list,create,edit,detail';
                $rows[$idx]['is_quick_create'] = 0;
                $rows[$idx]['is_filterable'] = 0;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchModuleSharingPolicyRow(int $moduleId): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `enable_owner`, `enable_co_owners`, `enable_shared_with` "
                . "FROM `{$this->tablePrefix}core_sharing_field_policies` WHERE `module_id` = :mid LIMIT 1"
            );
            $stmt->execute([':mid' => $moduleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (\PDOException $e) {
            error_log($e->getMessage());
            return null;
        }
    }
}
