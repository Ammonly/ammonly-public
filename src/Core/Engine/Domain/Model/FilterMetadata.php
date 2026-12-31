<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Filter Metadata Value Object.
 *
 * Immutable value object representing a module view/filter configuration
 * from p_core_filter_records. Defines which fields are visible in a grid
 * and default sorting/pagination parameters.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class FilterMetadata
{
    /**
     * FilterMetadata constructor.
     *
     * @param int                  $id            Filter primary key.
     * @param int                  $moduleId      FK to p_core_module_records.
     * @param string               $name          Machine-readable name.
     * @param string               $label         Human-readable display label.
     * @param array<int, string>   $visibleFields Ordered list of visible field keys.
     * @param string               $defaultSort   Default sort column.
     * @param string               $defaultOrder  Default sort direction ('ASC' or 'DESC').
     * @param int                  $perPage       Rows per page.
     * @param bool                 $isDefault     Whether this is the default filter.
     * @param bool                 $isSystem      Whether this is a non-deletable system filter.
     * @param string               $scope         Access scope ('private' or 'public').
     * @param int|null             $owner         Record owner user ID.
     * @param array<int, int>      $coOwners      Array of co-owner user IDs.
     * @param array<int, mixed>    $conditions    Array of filter criteria rules.
     * @param string               $iconClass     Bootstrap icon class.
     * @param int                  $recordStatus  Special access level (0=None, 1=All Read, 2=All Write, 3=All Delete).
     */
    public function __construct(
        public readonly int    $id,
        public readonly int    $moduleId,
        public readonly string $name,
        public readonly string $label,
        public readonly array  $visibleFields,
        public readonly string $defaultSort = 'id',
        public readonly string $defaultOrder = 'DESC',
        public readonly int    $perPage = 15,
        public readonly bool   $isDefault = false,
        public readonly bool   $isSystem = false,
        public readonly string $scope = 'private',
        public readonly ?int   $owner = null,
        public readonly array  $coOwners = [],
        public readonly array  $conditions = [],
        public readonly string $iconClass = 'bi bi-filter',
        public readonly int    $recordStatus = 0,
        public readonly bool   $isCustomized = false,
        public readonly ?string $letterFilterField = null,
        public readonly array  $userFilters = [],
        public readonly ?int   $userRecordStatus = null,
        public readonly ?CardViewConfig $cardConfig = null,
    ) {
    }

    /**
     * Checks whether a given field key should be visible in this filter.
     *
     * @param string $fieldKey The field key to check.
     * @return bool True if the field is in the visible fields list.
     */
    public function isFieldVisible(string $fieldKey): bool
    {
        return in_array($fieldKey, $this->visibleFields, true);
    }

    /**
     * Orders the given fields list according to the sequence of visibleFields.
     *
     * @param array<int|string, FieldMetadata> $fields Available module fields.
     * @return array<int, FieldMetadata> Ordered visible fields.
     */
    public function getOrderedVisibleFields(array $fields): array
    {
        $fieldMap = [];
        foreach ($fields as $field) {
            if ($field->isVisibleInList()) {
                $fieldMap[$field->fieldKey] = $field;
            }
        }

        $ordered = [];
        foreach ($this->visibleFields as $key) {
            if (isset($fieldMap[$key])) {
                $ordered[] = $fieldMap[$key];
            }
        }

        if (empty($ordered)) {
            return array_values($fieldMap);
        }

        return $ordered;
    }

    /**
     * Returns a new instance with customized visible fields.
     *
     * @param array<int, string> $visibleFields     Customized list of field keys.
     * @param bool               $isCustomized      Flag indicating personal customization.
     * @param string|null        $letterFilterField Optional customized letter filter field key or 'none'.
     * @return self New immutable instance.
     */
    public function withVisibleFields(
        array $visibleFields,
        bool $isCustomized = true,
        ?string $letterFilterField = null
    ): self {
        return new self(
            id:                $this->id,
            moduleId:          $this->moduleId,
            name:              $this->name,
            label:             $this->label,
            visibleFields:     $visibleFields,
            defaultSort:       $this->defaultSort,
            defaultOrder:      $this->defaultOrder,
            perPage:           $this->perPage,
            isDefault:         $this->isDefault,
            isSystem:          $this->isSystem,
            scope:             $this->scope,
            owner:             $this->owner,
            coOwners:          $this->coOwners,
            conditions:        $this->conditions,
            iconClass:         $this->iconClass,
            recordStatus:      $this->recordStatus,
            isCustomized:      $isCustomized,
            letterFilterField: $letterFilterField ?? $this->letterFilterField,
            userFilters:       $this->userFilters,
            userRecordStatus:  $this->userRecordStatus,
            cardConfig:        $this->cardConfig,
        );
    }

    /**
     * Returns a new instance hydrated with per-user persisted state (columns, sort, pagination, filters).
     *
     * @param array<string, mixed> $state Persisted user filter state payload.
     * @return self New immutable instance.
     */
    public function withUserState(array $state, bool $markCustomized = true): self
    {
        $visibleFields = (isset($state['columns']) && is_array($state['columns']) && $state['columns'] !== [])
            ? array_values(array_filter($state['columns'], 'is_string'))
            : $this->visibleFields;
        $letterField = self::resolveTrimmedStateString($state['letter_field'] ?? null) ?? $this->letterFilterField;
        $sortBy = self::resolveTrimmedStateString($state['sort_by'] ?? null) ?? $this->defaultSort;
        $sortOrder = self::resolveSortOrderFromState($state['sort_order'] ?? null, $this->defaultOrder);
        $perPage = (isset($state['per_page']) && is_int($state['per_page']) && $state['per_page'] > 0)
            ? $state['per_page']
            : $this->perPage;
        $userRecordStatus = $this->userRecordStatus;
        if (array_key_exists('record_status', $state)) {
            $userRecordStatus = is_int($state['record_status']) ? $state['record_status'] : null;
        }
        $cardConfig = $this->cardConfig;
        if (array_key_exists('card_config', $state)) {
            $cardConfig = (is_array($state['card_config']) && $state['card_config'] !== [])
                ? CardViewConfig::fromArray($state['card_config'])
                : null;
        }

        return new self(
            id:                $this->id,
            moduleId:          $this->moduleId,
            name:              $this->name,
            label:             $this->label,
            visibleFields:     $visibleFields,
            defaultSort:       $sortBy,
            defaultOrder:      $sortOrder,
            perPage:           $perPage,
            isDefault:         $this->isDefault,
            isSystem:          $this->isSystem,
            scope:             $this->scope,
            owner:             $this->owner,
            coOwners:          $this->coOwners,
            conditions:        $this->conditions,
            iconClass:         $this->iconClass,
            recordStatus:      $this->recordStatus,
            isCustomized:      $markCustomized ? true : $this->isCustomized,
            letterFilterField: $letterField,
            userFilters:       $this->resolveUserFiltersFromState($state),
            userRecordStatus:  $userRecordStatus,
            cardConfig:        $cardConfig,
        );
    }

    private static function resolveTrimmedStateString(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function resolveSortOrderFromState(mixed $raw, string $fallback): string
    {
        $dir = is_string($raw) ? strtoupper(trim($raw)) : '';

        return in_array($dir, ['ASC', 'DESC'], true) ? $dir : $fallback;
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, string>
     */
    private function resolveUserFiltersFromState(array $state): array
    {
        if (!isset($state['filters']) || !is_array($state['filters'])) {
            return $this->userFilters;
        }
        $userFilters = [];
        foreach ($state['filters'] as $k => $v) {
            if (is_string($k) && trim($k) !== '' && (is_string($v) || is_numeric($v))) {
                $trimmedVal = trim((string) $v);
                if ($trimmedVal !== '') {
                    $userFilters[trim($k)] = $trimmedVal;
                }
            }
        }
        return $userFilters;
    }

    use \App\Core\Engine\Domain\Model\Support\FilterAccessPolicyTrait;

    /**
     * Creates a FilterMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row from p_core_filter_records.
     * @return self Hydrated FilterMetadata value object.
     */
    public static function fromRow(array $row): self
    {
        [$visibleFields, $letterFilterField] = self::extractVisibleFieldsAndLetter($row);
        $coOwners = \App\Shared\Utils\JsonArrayHelper::toIntList($row['co_owners'] ?? []);
        $conditions = self::decodeRowConditions($row['conditions'] ?? null);
        $iconClass = (string) ($row['icon_class'] ?? '');

        return new self(
            id:                (int)    $row['id'],
            moduleId:          (int)    $row['module_id'],
            name:              (string) $row['name'],
            label:             (string) $row['label'],
            visibleFields:     $visibleFields,
            defaultSort:       (string) ($row['default_sort']  ?? 'id'),
            defaultOrder:      (string) ($row['default_order'] ?? 'DESC'),
            perPage:           (int)    ($row['per_page']      ?? 15),
            isDefault:         (bool)   ($row['is_default']    ?? false),
            isSystem:          (bool)   ($row['is_system']     ?? false),
            scope:             (string) ($row['scope']         ?? 'private'),
            owner:             isset($row['owner']) ? (int) $row['owner'] : null,
            coOwners:          $coOwners,
            conditions:        $conditions,
            iconClass:         $iconClass !== '' ? $iconClass : 'bi bi-filter',
            recordStatus:      (int) ($row['record_status'] ?? 0),
            letterFilterField: $letterFilterField,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: array<int, string>, 1: ?string}
     */
    private static function extractVisibleFieldsAndLetter(array $row): array
    {
        $letter = self::resolveTrimmedStateString($row['letter_filter_field'] ?? null);
        $rawVisible = $row['visible_fields'] ?? null;
        $decoded = is_string($rawVisible) ? json_decode($rawVisible, true) : null;
        if (!is_array($decoded)) {
            return [[], $letter];
        }
        if (isset($decoded['columns']) && is_array($decoded['columns'])) {
            $letter = self::resolveTrimmedStateString($decoded['letter_field'] ?? null) ?? $letter;
            return [$decoded['columns'], $letter];
        }

        return [$decoded, $letter];
    }

    /** @return array<int, mixed> */
    private static function decodeRowConditions(mixed $rawConditions): array
    {
        if (is_array($rawConditions)) {
            return $rawConditions;
        }
        if (is_string($rawConditions)) {
            $decoded = json_decode($rawConditions, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
