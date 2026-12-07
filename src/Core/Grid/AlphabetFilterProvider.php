<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;

/**
 * Provides locale-aware alphabets and resolves the target field for DataGrid first-letter filtering.
 *
 * @package App\Core\Grid
 */
final readonly class AlphabetFilterProvider
{
    public const string TOKEN_DIGITS = '0-9';
    public const string DISABLED_SENTINEL = 'none';

    /** @var array<string, list<string>> Locale-specific alphabet character sets. */
    private const array ALPHABETS = [
        'pl' => [
            'A', "\u{0104}", 'B', 'C', "\u{0106}", 'D', 'E', "\u{0118}", 'F', 'G', 'H', 'I', 'J', 'K', 'L', "\u{0141}",
            'M', 'N', "\u{0143}", 'O', "\u{00D3}", 'P', 'Q', 'R', 'S', "\u{015A}", 'T', 'U', 'V', 'W', 'X', 'Y',
            'Z', "\u{0179}", "\u{017B}",
        ],
        'en' => [
            'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P',
            'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z',
        ],
    ];

    /** @var list<string> Priority field keys for default alphabetical filtering. */
    private const array PRIORITY_LETTER_FIELD_KEYS = [
        'name',
        'last_name',
        'subject',
        'title',
        'username',
        'c_cn',
        'label',
        'heading',
        'contract_name',
        'project_name',
        'product_name',
        'service_name',
        'digital_name',
        'sold_item_name',
        'stage_name',
        'task_name',
        'mailbox_name',
        'field_key',
        'message_key',
        'identifier',
    ];

    /** @var list<string> UI types excluded from alphabetical first-letter filtering. */
    private const array EXCLUDED_UITYPES = [
        'boolean',
        'toggle',
        'boolean_toggle',
        'superuser_toggle',
        'date',
        'date_picker',
        'datetime',
        'datetime_picker',
        'favorite',
        'pin',
        'special_access',
        'star_rating',
        'color',
        'color_picker',
        'icon_picker',
        'avatar_picker',
        'multi_image',
        'select',
        'single_select',
        'multi_select',
        'picklist',
        'phone',
        'phone_input',
        'ip_address',
        'password',
        'password_input',
        'user_reference',
        'badge_status',
        'json_display',
        'timezone',
    ];

    /**
     * Returns the ordered list of uppercase alphabet letters for the given locale.
     *
     * @param string $locale Active interface locale (e.g. 'pl', 'en', 'pl_PL').
     * @return list<string> List of uppercase alphabet letters.
     */
    public function getAlphabetForLocale(string $locale): array
    {
        $normalized = strtolower(trim($locale));
        $langCode = explode('_', str_replace('-', '_', $normalized))[0] ?? 'pl';

        return self::ALPHABETS[$langCode] ?? self::ALPHABETS['en'];
    }

    /**
     * Normalizes and validates a raw letter filter token (single Unicode letter or '0-9').
     *
     * @param string|null $rawToken Raw query parameter token.
     * @return string|null Normalized uppercase letter or '0-9', or null if invalid.
     */
    public function normalizeLetterToken(?string $rawToken): ?string
    {
        $trimmed = trim((string) $rawToken);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed === self::TOKEN_DIGITS || $trimmed === '#') {
            return self::TOKEN_DIGITS;
        }

        return preg_match('/^\p{L}$/u', $trimmed) === 1
            ? mb_strtoupper($trimmed, 'UTF-8')
            : null;
    }

    /**
     * Checks whether a field is eligible for alphabetical first-letter filtering.
     *
     * @param FieldMetadata $field Field metadata to evaluate.
     * @return bool True if the field supports alphabetical prefix filtering.
     */
    public function isFieldEligible(FieldMetadata $field): bool
    {
        if (
            !$field->isFilterable
            || !$field->isVisibleInList()
            || $field->isNumeric()
            || $field->fieldKey === 'id'
            || $field->fieldKey === CoOwnerSnapshotColumn::COLUMN
            || in_array($field->uitypeName, self::EXCLUDED_UITYPES, true)
        ) {
            return false;
        }

        return !$field->hasRelation() || $field->relationLabel !== null;
    }

    /**
     * Resolves the active FieldMetadata for first-letter filtering on the given filter and module fields.
     *
     * @param FilterMetadata            $filter Active filter metadata.
     * @param array<int, FieldMetadata> $fields All module field definitions.
     * @return FieldMetadata|null Target field for the A-Z bar, or null if disabled/unavailable.
     */
    public function resolveActiveLetterField(FilterMetadata $filter, array $fields): ?FieldMetadata
    {
        $configuredKey = $filter->letterFilterField;
        if ($configuredKey === self::DISABLED_SENTINEL) {
            return null;
        }

        $eligibleByKey = $this->buildEligibleFieldMap($fields);
        if ($configuredKey !== null && $configuredKey !== '' && isset($eligibleByKey[$configuredKey])) {
            return $eligibleByKey[$configuredKey];
        }

        $visibleFields = $filter->getOrderedVisibleFields($fields);

        return $this->findExplicitlyFlaggedField($visibleFields)
            ?? $this->findPriorityTitleField($visibleFields, $eligibleByKey);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array<string, FieldMetadata>
     */
    private function buildEligibleFieldMap(array $fields): array
    {
        $map = [];
        foreach ($fields as $field) {
            if ($this->isFieldEligible($field)) {
                $map[$field->fieldKey] = $field;
            }
        }

        return $map;
    }

    /**
     * @param array<int, FieldMetadata> $visibleFields
     */
    private function findExplicitlyFlaggedField(array $visibleFields): ?FieldMetadata
    {
        foreach ($visibleFields as $field) {
            if (!$this->isFieldEligible($field)) {
                continue;
            }
            $optFlag = $field->filterOptions['letter_filter'] ?? ($field->validationRules['letter_filter'] ?? null);
            if ($optFlag === true || $optFlag === 1 || $optFlag === '1') {
                return $field;
            }
        }

        return null;
    }

    /**
     * @param array<int, FieldMetadata>     $visibleFields
     * @param array<string, FieldMetadata>  $eligibleByKey
     */
    private function findPriorityTitleField(array $visibleFields, array $eligibleByKey): ?FieldMetadata
    {
        $visiblePriority = $this->findByPriorityKeys($this->buildEligibleFieldMap($visibleFields));
        if ($visiblePriority !== null) {
            return $visiblePriority;
        }

        foreach ($visibleFields as $field) {
            if ($this->isFieldEligible($field) && $field->isTitleField()) {
                return $field;
            }
        }

        return $this->findByPriorityKeys($eligibleByKey);
    }

    /**
     * @param array<string, FieldMetadata> $fieldMap
     */
    private function findByPriorityKeys(array $fieldMap): ?FieldMetadata
    {
        foreach (self::PRIORITY_LETTER_FIELD_KEYS as $priorityKey) {
            if (isset($fieldMap[$priorityKey])) {
                return $fieldMap[$priorityKey];
            }
        }

        return null;
    }
}
