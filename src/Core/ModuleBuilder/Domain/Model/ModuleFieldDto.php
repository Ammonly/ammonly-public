<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;

/**
 * Module Field Definition DTO.
 *
 * @package App\Core\ModuleBuilder\Domain\Model
 */
final readonly class ModuleFieldDto
{
    /**
     * @param string                $fieldKey         Machine key column name (e.g. 'total_amount').
     * @param string                $label            Display label (e.g. 'Total Amount').
     * @param string                $uitypeName       UiType identifier (e.g. 'currency_amount').
     * @param int|null              $id               Primary key if existing field.
     * @param int|null              $uitypeId         UiType numeric ID.
     * @param string|null           $sectionName      Target section machine name.
     * @param int|null              $sectionId        Target section ID if existing.
     * @param string                $columnExpression SQL column expression (e.g. 'sc.total_amount').
     * @param string                $sqlType          Physical SQL column type (e.g. 'DECIMAL(15,2)').
     * @param bool                  $isMandatory      Whether field is required on write.
     * @param bool                  $isUnique         Whether field requires UNIQUE constraint.
     * @param bool                  $isSortable       Whether field can be sorted in DataGrid.
     * @param bool                  $isFilterable     Whether field can be filtered in DataGrid.
     * @param bool                  $isSummary        Whether field is displayed on Kanban cards.
     * @param bool                  $isQuickCreate    Whether field appears in quick create modal.
     * @param bool                  $isGlobalSearch   Whether field is searchable in global search.
     * @param bool                  $isSystem         Whether field is protected system field.
     * @param bool                  $isReadonly       Whether field is read-only.
     * @param string|null           $defaultValue     Default value.
     * @param string|null           $placeholder      Input placeholder hint.
     * @param string|null           $hiddenViews      Comma-separated views where field is hidden.
     * @param int|null              $picklistId       FK to p_core_picklist_records.
     * @param string|null           $relationModule   Target module machine name if relation.
     * @param string|null           $relationTable    Target SQL table if relation.
     * @param string|null           $relationKey      Target primary key column if relation.
     * @param string|null           $relationLabel    Target label column if relation.
     * @param list<string>          $options          Predefined options for single_select.
     * @param array<string, mixed>  $validationRules  JSON validation rules.
     * @param int                   $sortOrder        Visual order position.
     */
    public function __construct(
        public string $fieldKey,
        public string $label,
        public string $uitypeName,
        public ?int $id = null,
        public ?int $uitypeId = null,
        public ?string $sectionName = null,
        public ?int $sectionId = null,
        public string $columnExpression = '',
        public string $sqlType = 'VARCHAR(255)',
        public bool $isMandatory = false,
        public bool $isUnique = false,
        public bool $isSortable = true,
        public bool $isFilterable = true,
        public bool $isSummary = false,
        public bool $isQuickCreate = false,
        public bool $isGlobalSearch = false,
        public bool $isSystem = false,
        public bool $isReadonly = false,
        public ?string $defaultValue = null,
        public ?string $placeholder = null,
        public ?string $hiddenViews = null,
        public ?int $picklistId = null,
        public ?string $relationModule = null,
        public ?string $relationTable = null,
        public ?string $relationKey = null,
        public ?string $relationLabel = null,
        public array $options = [],
        public array $validationRules = [],
        public int $sortOrder = 10
    ) {
    }

    /**
     * Creates instance from array with smart defaults.
     *
     * @param array<string, mixed> $data
     * @param string               $tableAlias
     * @return self
     */
    public static function fromArray(array $data, string $tableAlias = 't'): self
    {
        $label = trim((string) ($data['label'] ?? ''));
        $key = self::resolveFieldKey($data, $label);
        $expr = self::resolveColumnExpression($data, $key, $tableAlias);

        $rawOpts = (array) ($data['options'] ?? []);
        $cleanOpts = array_values(array_filter(array_map('trim', array_map('strval', $rawOpts))));

        $secName = self::resolveStringParam($data, 'section_name', 'sectionName');
        $secId = self::resolveIntParam($data, 'section_id', 'sectionId');
        $sort = self::resolveSortOrder($data);
        $uitypeId = self::resolveIntParam($data, 'uitype_id', 'uitypeId');
        $picklistId = self::resolveIntParam($data, 'picklist_id', 'picklistId');
        $id = isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : null;

        $rawSql = $data['sql_type'] ?? $data['sqlType'] ?? $data['column_type'] ??
            $data['columnType'] ?? 'VARCHAR(255)';

        $uitypeName = (string) ($data['uitype_name'] ?? $data['uitypeName'] ?? $data['uitype'] ?? 'string_input');
        $isSecret = \App\Core\Engine\Domain\Policy\SecretUiTypePolicy::isSecretUiTypeId($uitypeId)
            || \App\Core\Engine\Domain\Policy\SecretUiTypePolicy::isSecretUiTypeName($uitypeName);

        return new self(
            fieldKey: $key,
            label: $label,
            uitypeName: $uitypeName,
            id: $id,
            uitypeId: $uitypeId,
            sectionName: $secName,
            sectionId: $secId,
            columnExpression: $expr,
            sqlType: (string) $rawSql,
            isMandatory: self::resolveBoolFlag($data, ['is_mandatory', 'isMandatory', 'is_required']),
            isUnique: self::resolveBoolFlag($data, ['is_unique', 'isUnique']),
            isSortable: !$isSecret && self::resolveBoolFlag($data, ['is_sortable', 'isSortable'], true),
            isFilterable: !$isSecret && self::resolveBoolFlag($data, ['is_filterable', 'isFilterable'], true),
            isSummary: self::resolveBoolFlag($data, ['is_summary', 'isSummary']),
            isQuickCreate: self::resolveBoolFlag($data, ['is_quick_create', 'isQuickCreate']),
            isGlobalSearch: !$isSecret
                && self::resolveBoolFlag($data, ['is_global_search', 'isGlobalSearch', 'isSearchable']),
            isSystem: self::resolveBoolFlag($data, ['is_system', 'isSystem']),
            isReadonly: self::resolveBoolFlag($data, ['is_readonly', 'isReadonly']),
            defaultValue: self::resolveStringParam($data, 'default_value', 'defaultValue'),
            placeholder: isset($data['placeholder']) ? (string) $data['placeholder'] : null,
            hiddenViews: self::resolveStringParam($data, 'hidden_views', 'hiddenViews'),
            picklistId: $picklistId,
            relationModule: self::resolveStringParam($data, 'relation_module', 'relationModule'),
            relationTable: self::resolveStringParam($data, 'relation_table', 'relationTable'),
            relationKey: self::resolveStringParam($data, 'relation_key', 'relationKey'),
            relationLabel: self::resolveStringParam($data, 'relation_label', 'relationLabel'),
            options: $cleanOpts,
            validationRules: (array) ($data['validation_rules'] ?? $data['validationRules'] ?? []),
            sortOrder: $sort ?? 10
        );
    }

    private static function resolveFieldKey(array $data, string $label): string
    {
        $rawKey = $data['field_key'] ?? $data['fieldKey'] ?? $data['column_name'] ??
            $data['columnName'] ?? $data['key'] ?? '';
        $key = trim((string) $rawKey);
        if ($key === '' && $label !== '') {
            $key = strtolower((string) preg_replace('/\W/', '_', $label));
            $key = trim((string) preg_replace('/_+/', '_', $key), '_');
        }
        return $key;
    }

    private static function resolveColumnExpression(array $data, string $key, string $tableAlias): string
    {
        $expr = trim((string) ($data['column_expression'] ?? $data['columnExpression'] ?? ''));
        if ($expr === '' && $key !== '') {
            return ($tableAlias !== '' ? $tableAlias . '.' : '') . $key;
        }
        return $expr;
    }

    /**
     * Resolves boolean flag from multiple candidate keys with a fallback default.
     *
     * @param array<string, mixed> $data
     * @param string[]             $keys
     * @param bool                 $default
     * @return bool
     */
    private static function resolveBoolFlag(array $data, array $keys, bool $default = false): bool
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $data)) {
                return (bool) $data[$k];
            }
        }
        return $default;
    }

    private static function resolveStringParam(array $data, string $snakeKey, string $camelKey): ?string
    {
        $val = $data[$snakeKey] ?? $data[$camelKey] ?? null;
        return $val !== null ? (string) $val : null;
    }

    private static function resolveIntParam(array $data, string $snakeKey, string $camelKey): ?int
    {
        $val = $data[$snakeKey] ?? $data[$camelKey] ?? null;
        return is_numeric($val) ? (int) $val : null;
    }

    private static function resolveSortOrder(array $data): ?int
    {
        $val = $data['sort_order'] ?? $data['sortOrder'] ?? $data['displayOrder'] ?? null;
        return is_numeric($val) ? (int) $val : null;
    }

    /**
     * Validates SQL identifiers and same-tier relation table prefix.
     */
    public function validateIdentifiers(?string $requiredTablePrefix = null): void
    {
        if (!SqlIdentifierValidator::isValid($this->fieldKey)) {
            throw new ModuleBuilderException("Invalid field_key identifier: {$this->fieldKey}");
        }
        $this->assertValidColumnExpression();
        $this->assertValidRelationTable($requiredTablePrefix);
        if (
            $this->relationKey !== null
            && $this->relationKey !== ''
            && !SqlIdentifierValidator::isValid($this->relationKey)
        ) {
            throw new ModuleBuilderException("Invalid relation_key identifier: {$this->relationKey}");
        }
        $this->assertValidRelationLabel();
    }

    private function assertValidColumnExpression(): void
    {
        $expr = trim($this->columnExpression);
        if ($expr === '') {
            return;
        }
        $parts = explode('.', $expr);
        $valid = count($parts) <= 2
            && array_all($parts, static fn(string $part): bool => SqlIdentifierValidator::isValid($part));
        if (!$valid) {
            throw new ModuleBuilderException("Invalid column_expression identifier: {$this->columnExpression}");
        }
    }

    private function assertValidRelationTable(?string $requiredTablePrefix): void
    {
        $relTable = $this->relationTable !== null ? trim($this->relationTable) : '';
        if ($relTable === '') {
            return;
        }
        if (!SqlIdentifierValidator::isValid($relTable)) {
            throw new ModuleBuilderException("Invalid relation_table identifier: {$relTable}");
        }
        if (
            $requiredTablePrefix !== null
            && $requiredTablePrefix !== ''
            && !str_starts_with(strtolower($relTable), strtolower($requiredTablePrefix))
        ) {
            throw new ModuleBuilderException(
                "Cross-tier relation_table '{$relTable}' is forbidden outside '{$requiredTablePrefix}'."
            );
        }
    }

    private function assertValidRelationLabel(): void
    {
        $relLabel = $this->relationLabel !== null ? trim($this->relationLabel) : '';
        if ($relLabel === '') {
            return;
        }
        $columns = array_map('trim', explode(',', $relLabel));
        $valid = $columns !== []
            && array_all($columns, static fn(string $col): bool => SqlIdentifierValidator::isValid($col));
        if (!$valid) {
            throw new ModuleBuilderException("Invalid relation_label identifier: {$relLabel}");
        }
    }

    /**
     * Serializes to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'field_key' => $this->fieldKey,
            'fieldKey' => $this->fieldKey,
            'column_name' => $this->fieldKey,
            'columnName' => $this->fieldKey,
            'label' => $this->label,
            'uitype_name' => $this->uitypeName,
            'uitypeName' => $this->uitypeName,
            'uitype_id' => $this->uitypeId,
            'uitypeId' => $this->uitypeId,
            'section_name' => $this->sectionName,
            'sectionName' => $this->sectionName,
            'section_id' => $this->sectionId,
            'sectionId' => $this->sectionId,
            'column_expression' => $this->columnExpression,
            'columnExpression' => $this->columnExpression,
            'sql_type' => $this->sqlType,
            'sqlType' => $this->sqlType,
            'column_type' => $this->sqlType,
            'columnType' => $this->sqlType,
            'is_mandatory' => $this->isMandatory,
            'isMandatory' => $this->isMandatory,
            'is_unique' => $this->isUnique,
            'isUnique' => $this->isUnique,
            'is_sortable' => $this->isSortable,
            'isSortable' => $this->isSortable,
            'is_filterable' => $this->isFilterable,
            'isFilterable' => $this->isFilterable,
            'is_summary' => $this->isSummary,
            'isSummary' => $this->isSummary,
            'is_quick_create' => $this->isQuickCreate,
            'isQuickCreate' => $this->isQuickCreate,
            'is_global_search' => $this->isGlobalSearch,
            'isGlobalSearch' => $this->isGlobalSearch,
            'isSearchable' => $this->isGlobalSearch,
            'is_system' => $this->isSystem,
            'isSystem' => $this->isSystem,
            'is_readonly' => $this->isReadonly,
            'isReadonly' => $this->isReadonly,
            'default_value' => $this->defaultValue,
            'defaultValue' => $this->defaultValue,
            'placeholder' => $this->placeholder,
            'hidden_views' => $this->hiddenViews,
            'hiddenViews' => $this->hiddenViews,
            'picklist_id' => $this->picklistId,
            'picklistId' => $this->picklistId,
            'relation_module' => $this->relationModule,
            'relationModule' => $this->relationModule,
            'relation_table' => $this->relationTable,
            'relationTable' => $this->relationTable,
            'relation_key' => $this->relationKey,
            'relationKey' => $this->relationKey,
            'relation_label' => $this->relationLabel,
            'relationLabel' => $this->relationLabel,
            'options' => $this->options,
            'validation_rules' => $this->validationRules,
            'validationRules' => $this->validationRules,
            'sort_order' => $this->sortOrder,
            'sortOrder' => $this->sortOrder,
        ];
    }
}
