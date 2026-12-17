<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\Support\FieldDateTimeFormatter;
use App\Core\Engine\Domain\Model\Support\FieldMetadataHydrator;
use App\Core\Engine\Domain\Model\Support\FieldUiConfiguration;
use App\Core\Engine\Domain\Model\Support\FieldVisibilityPolicy;

/**
 * Field Metadata Value Object.
 *
 * Immutable value object representing a single field definition from
 * p_core_field_records. Contains all engine-level information needed
 * to render, validate, and transform a field value across all modules.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class FieldMetadata implements \JsonSerializable
{
    /** Form presentation display modes. */
    public const string DISPLAY_MODE_ICON_LABEL_VALUE = 'icon_label_value';
    public const string DISPLAY_MODE_VALUE_ONLY = 'value_only';
    public const string DISPLAY_MODE_LABEL_VALUE = 'label_value';
    public const string DISPLAY_MODE_STACKED_CARD = 'stacked_card';

    /**
     * FieldMetadata constructor.
     */
    public function __construct(
        public readonly int     $id,
        public readonly int     $moduleId,
        public readonly string  $fieldKey,
        public readonly string  $columnExpression,
        public readonly string  $label,
        public readonly string  $uitypeName,
        public readonly bool    $isSortable,
        public readonly bool    $isFilterable,
        public readonly bool    $isMandatory,
        public readonly bool    $isUnique,
        public readonly bool    $isSystem,
        public readonly bool    $isReadonly,
        public readonly int     $sortOrder,
        public readonly bool    $isSummary = false,
        public readonly bool    $isQuickCreate = false,
        public readonly bool    $isGlobalSearch = false,
        public readonly ?int    $sectionId = null,
        public readonly ?int    $picklistId = null,
        public readonly ?string $relationModule = null,
        public readonly ?string $relationTable = null,
        public readonly ?string $relationKey = null,
        public readonly ?string $relationLabel = null,
        public readonly ?string $relationDisplay = null,
        public readonly array   $validationRules = [],
        public readonly array   $filterOptions = [],
        public readonly ?string $defaultValue = null,
        public readonly ?string $placeholder = null,
        public readonly ?string $hiddenViews = null,
        public readonly ?string $description = null,
        public readonly bool    $isEncrypted = false,
        public readonly bool    $isTitle = false,
        public readonly bool    $isSubtitle = false,
        public readonly ?string $iconClass = null,
        public readonly ?string $uitypeIconClass = null,
        public readonly bool    $isSearchableType = false,
        public readonly bool    $supportsPlaceholder = true,
        public readonly bool    $isEditableWhenLocked = false,
    ) {
    }

    /** Checks whether this field has an HTML description or guidance tooltip. */
    public function hasDescription(): bool
    {
        return $this->description !== null && trim($this->description) !== '';
    }

    /** Checks whether this field is a relational type with a JOIN target. */
    public function hasRelation(): bool
    {
        return !$this->isRelationMmBadges() && $this->relationTable !== null && $this->relationKey !== null;
    }

    /** Checks whether this field is a read-only M:M related entities badge & multi-filter field (`7010`). */
    public function isRelationMmBadges(): bool
    {
        return in_array($this->uitypeName, ['relation_mm_badges', '7010'], true);
    }

    /** Checks whether this field is a numeric or currency type. */
    public function isNumeric(): bool
    {
        return in_array($this->uitypeName, [
            'currency_amount',
            'currency',
            'decimal_number',
            'integer_number',
            'bigint_number',
            'percentage',
        ], true);
    }

    private const array NON_TITLE_NUMBER_OR_CODE_KEYS = [
        'address_postal_code', 'postal_code', 'zip_code', 'address_building_number', 'building_number',
        'address_apartment_number', 'apartment_number', 'phone_number', 'mobile_number', 'fax_number',
        'country_code', 'currency_code', 'language_code', 'tax_code', 'tax_number', 'vat_number',
        'currency_table_no', 'gtu_code', 'cn_code',
    ];

    /** Checks whether this field acts as a primary title/link in grids and breadcrumbs. */
    public function isTitleField(): bool
    {
        if (isset($this->validationRules['is_link'])) {
            return (bool) $this->validationRules['is_link'];
        }
        if ($this->isSystem || in_array($this->fieldKey, self::NON_TITLE_NUMBER_OR_CODE_KEYS, true)) {
            return false;
        }

        return $this->isTitle
            || in_array($this->uitypeName, ['autonumber', '1005'], true)
            || $this->fieldKey === 'number'
            || in_array($this->fieldKey, (new FieldUiConfiguration())->titleFieldKeys(), true)
            || str_ends_with($this->fieldKey, '_name')
            || str_ends_with($this->fieldKey, '_title')
            || str_ends_with($this->fieldKey, '_number')
            || str_ends_with($this->fieldKey, '_no')
            || str_ends_with($this->fieldKey, '_code');
    }

    /** Returns a Bootstrap Icon class corresponding to the field metadata, UiType, or key. */
    public function getIconClass(): string
    {
        return (new FieldUiConfiguration())->resolveIconClass(
            $this->fieldKey, $this->uitypeName, $this->validationRules, $this->iconClass, $this->uitypeIconClass
        );
    }

    /** Resolves the form presentation display mode for this field. */
    public function getFormDisplayMode(): string
    {
        return (new FieldUiConfiguration())->resolveFormDisplayMode($this->validationRules);
    }

    /** Checks whether this field is configured to render as a prominent Hero Title (Value Only). */
    public function isHeroDisplay(): bool
    {
        return $this->getFormDisplayMode() === self::DISPLAY_MODE_VALUE_ONLY;
    }

    /** Checks whether this field is marked as hidden in a specific view mode. */
    public function isHiddenInView(string $view): bool
    {
        return (new FieldVisibilityPolicy())->isHiddenInView($this->hiddenViews, $view);
    }

    /** Checks if field should be visible in list/grid views. */
    public function isVisibleInList(): bool
    {
        return !$this->isHiddenInView('list');
    }

    /** Checks if field should be visible in detail view. */
    public function isVisibleInDetail(): bool
    {
        return (new FieldVisibilityPolicy())->isVisibleInDetail(
            $this->hiddenViews,
            $this->validationRules,
            $this->fieldKey
        );
    }

    /** Checks if field should be visible in create form. */
    public function isVisibleInCreate(): bool
    {
        return (new FieldVisibilityPolicy())->isVisibleInCreate(
            $this->hiddenViews,
            $this->isReadonly,
            $this->isSystem,
            $this->uitypeName,
            $this->fieldKey,
            $this->validationRules
        );
    }

    /** Checks if field should be visible in quick create form. */
    public function isVisibleInQuickCreate(): bool
    {
        return (new FieldVisibilityPolicy())->isVisibleInQuickCreate(
            $this->isVisibleInCreate(),
            $this->validationRules,
            $this->isQuickCreate
        );
    }

    public function isVisibleInSummaryMode(): bool
    {
        return (new FieldVisibilityPolicy())->isVisibleInSummaryMode(
            $this->isSummary,
            $this->isMandatory,
            $this->isReadonly,
            $this->uitypeName,
            $this->fieldKey
        );
    }

    /**
     * Checks if field should be visible in edit form.
     */
    public function isVisibleInEdit(): bool
    {
        return (new FieldVisibilityPolicy())->isVisibleInEdit(
            $this->hiddenViews,
            $this->uitypeName,
            $this->fieldKey,
            $this->validationRules
        );
    }

    /**
     * Determines whether this field is eligible for mass/bulk update actions.
     */
    public function isBulkEditable(): bool
    {
        return (new FieldVisibilityPolicy())->isBulkEditable(
            $this->isReadonly,
            $this->isSystem,
            $this->fieldKey,
            $this->uitypeName
        );
    }

    /**
     * Returns the configured display format for date/time fields.
     */
    public function getDisplayFormat(): string
    {
        return (new FieldUiConfiguration())->resolveDisplayFormat($this->uitypeName, $this->validationRules);
    }

    /** Formats a date/time value according to this field's display format configuration. */
    public function formatDateTime(mixed $value, string $locale = 'pl', bool $wrapTag = false): string
    {
        return FieldDateTimeFormatter::format(
            $value,
            $this->getDisplayFormat(),
            $locale,
            $wrapTag
        );
    }

    /**
     * Serializes FieldMetadata to associative array for JSON payloads.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return (new FieldMetadataHydrator())->serializeToArray($this);
    }

    /** Checks whether this field is marked for global search across modules. */
    public function isGlobalSearchable(): bool
    {
        return !$this->isSystem && $this->isGlobalSearch;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Creates a FieldMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row from p_core_field_records.
     * @return self Hydrated FieldMetadata value object.
     */
    public static function fromRow(array $row): self
    {
        return (new FieldMetadataHydrator())->hydrateFromRow($row);
    }

    /**
     * Checks whether this field is a navigation link or relational entity reference.
     *
     * @return bool True if field links to a URL or external entity.
     */
    public function isLink(): bool
    {
        if (isset($this->validationRules['is_link'])) {
            return (bool) $this->validationRules['is_link'];
        }

        if ($this->isTitleField() || in_array($this->uitypeName, [
            'url_input', 'url', 'website', 'link',
            'relation_1m', 'entity_reference', 'module_reference',
            'relation_polymorphic', '1M_picklist', 'relation_1m_picklist',
        ], true)) {
            return true;
        }

        return !empty($this->relationModule) || $this->hasRelation();
    }

    /** Clones the field metadata with a different relation table name. */
    public function withRelationTable(string $relationTable, ?string $columnExpression = null): self
    {
        $props = get_object_vars($this);
        $props['relationTable'] = $relationTable;
        if ($columnExpression !== null) {
            $props['columnExpression'] = $columnExpression;
        }
        return new self(...$props);
    }

    /** Clones the field metadata with an overridden isReadonly flag. */
    public function withReadonly(bool $isReadonly): self
    {
        $props = get_object_vars($this);
        $props['isReadonly'] = $isReadonly;
        return new self(...$props);
    }

    /** Clones the field metadata with an overridden hiddenViews list. */
    public function withHiddenViews(?string $hiddenViews): self
    {
        $props = get_object_vars($this);
        $props['hiddenViews'] = $hiddenViews;
        return new self(...$props);
    }

    /** Checks whether this field is a virtual multi-module relation omnibox (`7011`). */
    public function isVirtualRelationOmnibox(): bool
    {
        return in_array($this->uitypeName, ['virtual_relation_omnibox', '7011'], true);
    }

    /**
     * Checks whether this field is a virtual composite, M:M badge, or relation omnibox field.
     */
    public function isVirtual(): bool
    {
        return in_array(
            $this->uitypeName,
            [
                'virtual_composite', 'composite_field', '1010',
                'relation_mm_badges', '7010',
                'virtual_relation_omnibox', '7011',
            ],
            true
        );
    }

    /** @return list<string> */
    public function resolvePolymorphicAllowedModules(): array
    {
        return (new FieldUiConfiguration())->parseAllowedModules($this->relationModule);
    }

    /** @return list<array{name: string, icon: string}> */
    public function getAllowedRelationModuleCatalog(): array
    {
        return (new FieldUiConfiguration())->resolveAllowedModuleCatalog($this->relationModule);
    }

    /**
     * @return array<int, string>
     */
    public function getCompositeFields(): array
    {
        $fields = $this->validationRules['composite_fields'] ?? [];

        return is_array($fields) ? array_values(array_filter($fields, 'is_string')) : [];
    }

    public function isEncrypted(): bool
    {
        return $this->isEncrypted || in_array($this->uitypeName, ['encrypted_string', '1030'], true);
    }
}
