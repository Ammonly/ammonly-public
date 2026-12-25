<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Field Metadata Hydrator.
 *
 * Hydrates immutable FieldMetadata value objects from raw database rows.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final readonly class FieldMetadataHydrator
{
    /**
     * Creates a FieldMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row from p_core_field_records.
     * @return FieldMetadata Hydrated FieldMetadata value object.
     */
    public function hydrateFromRow(array $row): FieldMetadata
    {
        $fieldKey = SqlIdentifierValidator::assertIdentifier((string) $row['field_key']);
        $columnExpression = SqlIdentifierValidator::assertValidColumnExpression((string) $row['column_expression']);
        $relationTable = self::validateNullableIdentifier(self::nullableString($row['relation_table'] ?? null));
        $relationKey = self::validateNullableIdentifier(self::nullableString($row['relation_key'] ?? null));
        $relationLabel = self::validateRelationLabel(self::nullableString($row['relation_label'] ?? null));

        return new FieldMetadata(
            id:               (int)    $row['id'],
            moduleId:         (int)    $row['module_id'],
            fieldKey:         $fieldKey,
            columnExpression: $columnExpression,
            label:            (string) $row['label'],
            uitypeName:       (string) ($row['uitype_name'] ?? 'string_input'),
            isSortable:       (bool)   ($row['is_sortable'] ?? false),
            isFilterable:     (bool)   ($row['is_filterable'] ?? false),
            isMandatory:      (bool)   ($row['is_mandatory'] ?? false),
            isUnique:         (bool)   ($row['is_unique'] ?? false),
            isSystem:         (bool)   ($row['is_system'] ?? false),
            isReadonly:       (bool)   ($row['is_readonly'] ?? false),
            sortOrder:        (int)    ($row['sort_order'] ?? 0),
            isSummary:        (bool)   ($row['is_summary'] ?? false),
            isQuickCreate:    (bool)   ($row['is_quick_create'] ?? false),
            isGlobalSearch:   (bool)   ($row['is_global_search'] ?? false),
            sectionId:        isset($row['section_id']) ? (int) $row['section_id'] : null,
            picklistId:       isset($row['picklist_id']) ? (int) $row['picklist_id'] : null,
            relationModule:   self::nullableString($row['relation_module'] ?? null),
            relationTable:    $relationTable,
            relationKey:      $relationKey,
            relationLabel:    $relationLabel,
            relationDisplay:  self::nullableString($row['relation_display'] ?? null),
            validationRules:  self::decodeJsonArray($row['validation_rules'] ?? null),
            filterOptions:    self::decodeJsonArray($row['filter_options'] ?? null),
            defaultValue:     self::nullableString($row['default_value'] ?? null),
            placeholder:      self::nullableString($row['placeholder'] ?? null),
            hiddenViews:      self::resolveHiddenViews($row),
            description:      self::nullableString($row['description'] ?? null),
            isEncrypted:      (bool) ($row['is_encrypted'] ?? false)
                || in_array((string) ($row['uitype_name'] ?? ''), ['encrypted_string', '1030'], true),
            isTitle:          (bool) ($row['is_title'] ?? false),
            isSubtitle:       (bool) ($row['is_subtitle'] ?? false),
            iconClass:        self::nullableString($row['icon_class'] ?? null),
            uitypeIconClass:  self::nullableString($row['uitype_icon_class'] ?? null),
            isSearchableType: (bool) ($row['is_searchable_type'] ?? false),
            supportsPlaceholder: isset($row['supports_placeholder']) ? (bool) $row['supports_placeholder'] : true,
            isEditableWhenLocked: (bool) ($row['is_editable_when_locked'] ?? false),
            inputPattern:     self::trimmedOrNull($row['input_pattern'] ?? null),
            uiWidget:         self::trimmedOrNull($row['ui_widget'] ?? null),
            duplicateMatcher: self::trimmedOrNull($row['duplicate_matcher'] ?? null),
            duplicateMode:    self::normalizeDuplicateMode($row['duplicate_mode'] ?? null),
        );
    }

    private static function trimmedOrNull(mixed $val): ?string
    {
        if (!is_scalar($val)) {
            return null;
        }
        $trimmed = trim((string) $val);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function normalizeDuplicateMode(mixed $val): string
    {
        $mode = is_scalar($val) ? strtolower(trim((string) $val)) : 'none';

        return in_array($mode, ['none', 'warn', 'require_reason', 'block'], true) ? $mode : 'none';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function resolveHiddenViews(array $row): ?string
    {
        if (isset($row['special_access']) && is_numeric($row['special_access']) && (int) $row['special_access'] === 0) {
            return '["list","detail","create","edit"]';
        }

        return self::nullableString($row['hidden_views'] ?? null);
    }

    private static function validateNullableIdentifier(?string $identifier): ?string
    {
        return ($identifier !== null && $identifier !== '')
            ? SqlIdentifierValidator::assertIdentifier($identifier)
            : null;
    }

    private static function validateRelationLabel(?string $relationLabel): ?string
    {
        if ($relationLabel === null || trim($relationLabel) === '') {
            return null;
        }

        $cols = array_values(array_filter(array_map('trim', explode(',', $relationLabel))));
        foreach ($cols as $col) {
            SqlIdentifierValidator::assertIdentifier($col);
        }

        return $relationLabel;
    }

    /**
     * Decodes JSON string into array.
     *
     * @param mixed $raw Raw JSON payload.
     * @return array<string, mixed> Decoded array.
     */
    public static function decodeJsonArray(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Converts nullable value to string or null.
     */
    public static function nullableString(mixed $val): ?string
    {
        return $val !== null ? (string) $val : null;
    }

    /**
     * Serializes FieldMetadata to associative array for JSON payloads.
     *
     * @param FieldMetadata $meta Field metadata value object.
     * @return array<string, mixed> Serialized key-value array.
     */
    public function serializeToArray(FieldMetadata $meta): array
    {
        return [
            'id'                  => $meta->id,
            'module_id'           => $meta->moduleId,
            'field_key'           => $meta->fieldKey,
            'column_expression'   => $meta->columnExpression,
            'label'               => $meta->label,
            'uitype_name'         => $meta->uitypeName,
            'is_sortable'         => $meta->isSortable,
            'is_filterable'       => $meta->isFilterable,
            'is_mandatory'        => $meta->isMandatory,
            'is_unique'           => $meta->isUnique,
            'is_system'           => $meta->isSystem,
            'is_readonly'         => $meta->isReadonly,
            'is_summary'          => $meta->isSummary,
            'is_quick_create'     => $meta->isQuickCreate,
            'is_global_search'    => $meta->isGlobalSearch,
            'sort_order'          => $meta->sortOrder,
            'section_id'          => $meta->sectionId,
            'picklist_id'         => $meta->picklistId,
            'relation_module'     => $meta->relationModule,
            'relation_table'      => $meta->relationTable,
            'relation_key'        => $meta->relationKey,
            'relation_label'      => $meta->relationLabel,
            'relation_display'    => $meta->relationDisplay,
            'validation_rules'    => $meta->validationRules,
            'filter_options'      => $meta->filterOptions,
            'default_value'       => $meta->defaultValue,
            'placeholder'         => $meta->placeholder,
            'hidden_views'        => $meta->hiddenViews,
            'description'         => $meta->description,
            'has_description'     => $meta->hasDescription(),
            'is_hidden_in_create' => $meta->isHiddenInView('create'),
            'is_hidden_in_edit'   => $meta->isHiddenInView('edit'),
            'is_hidden_in_detail' => $meta->isHiddenInView('detail'),
            'is_hidden_in_list'   => $meta->isHiddenInView('list'),
            'is_link'             => $meta->isLink(),
            'is_title'            => $meta->isTitle,
            'is_subtitle'         => $meta->isSubtitle,
            'icon_class'          => $meta->getIconClass(),
            'is_searchable_type'  => $meta->isSearchableType,
            'supports_placeholder' => $meta->supportsPlaceholder,
            'is_editable_when_locked' => $meta->isEditableWhenLocked,
            'input_pattern'       => $meta->inputPattern,
            'ui_widget'           => $meta->uiWidget,
            'duplicate_matcher'   => $meta->duplicateMatcher,
            'duplicate_mode'      => $meta->duplicateMode,
            'form_display_mode'   => $meta->getFormDisplayMode(),
            'is_hero_display'     => $meta->isHeroDisplay(),
        ];
    }
}
