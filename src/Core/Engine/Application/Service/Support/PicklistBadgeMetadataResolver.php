<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\MultiSelectTransformer;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Resolves dictionary-driven visual badge metadata (color, icon, real-time expiration)
 * for picklist fields enriched during DataGrid and single-record presentation.
 */
final readonly class PicklistBadgeMetadataResolver
{
    /**
     * Attaches `{field}_badge` metadata to `$targetRow` when picklist visual styles are configured.
     *
     * Also detects expired time-bounded lockouts in real time (`status = 'active'` with past `locked_until`).
     *
     * @param array<string, mixed> $targetRow Mutated output row.
     * @param array<string, mixed> $sourceRow Raw database row prior to read transformation.
     */
    public static function attachBadge(
        array &$targetRow,
        array $sourceRow,
        string $key,
        mixed $rawValue,
        FieldMetadata $field
    ): void {
        if (in_array($field->uitypeName, ['multi_select', '6015'], true)) {
            self::attachMultiBadges($targetRow, $key, $rawValue, $field);
            return;
        }

        $isPicklist = self::isPicklistField($field);
        $rawKey = is_scalar($rawValue) ? trim((string) $rawValue) : '';
        if ($rawKey === '') {
            self::attachEmptyRawIfPicklist($targetRow, $key, $rawValue, $isPicklist);
            return;
        }

        $effectiveKey = self::resolveEffectiveKey($targetRow, $sourceRow, $key, $rawKey, $field);
        if ($isPicklist) {
            $targetRow[$key . '_raw'] = $effectiveKey;
        }
        self::attachSingleBadgeStyle($targetRow, $key, $effectiveKey, $field);
    }

    /** @param array<string, mixed> $targetRow */
    private static function attachEmptyRawIfPicklist(
        array &$targetRow,
        string $key,
        mixed $rawValue,
        bool $isPicklist
    ): void {
        if ($isPicklist && ($rawValue === null || is_scalar($rawValue))) {
            $targetRow[$key . '_raw'] = $rawValue === null ? null : '';
        }
    }

    /** @param array<string, mixed> $targetRow */
    private static function attachSingleBadgeStyle(
        array &$targetRow,
        string $key,
        string $effectiveKey,
        FieldMetadata $field
    ): void {
        $styles = $field->validationRules['picklist_styles'] ?? null;
        $style = is_array($styles) && is_array($styles[$effectiveKey] ?? null) ? $styles[$effectiveKey] : null;
        if ($style === null) {
            return;
        }

        $color = trim((string) ($style['color'] ?? ''));
        $icon = trim((string) ($style['icon'] ?? ''));
        if ($color !== '' || $icon !== '') {
            $targetRow[$key . '_badge'] = [
                'raw'   => $effectiveKey,
                'color' => $color,
                'icon'  => $icon,
            ];
        }
    }

    public static function isChoiceDictionaryField(FieldMetadata $field): bool
    {
        return in_array($field->uitypeName, ['multi_select', '6015'], true)
            || self::isPicklistField($field);
    }

    private static function isPicklistField(FieldMetadata $field): bool
    {
        return !$field->hasRelation()
            && (
                in_array($field->uitypeName, [
                    'single_select', 'picklist', 'badge_status', 'boolean_toggle',
                    'tree_select', 'tree_categories', 'hierarchical_tree',
                    'special_access', 'record_status',
                ], true)
                || ($field->picklistId ?? 0) > 0
                || $field->filterOptions !== []
            );
    }

    /**
     * Attaches `{field}_badges` array and `{field}_raw` keys for `multi_select` fields.
     *
     * @param array<string, mixed> $targetRow
     */
    private static function attachMultiBadges(
        array &$targetRow,
        string $key,
        mixed $rawValue,
        FieldMetadata $field
    ): void {
        $keys = MultiSelectTransformer::parseKeys($rawValue);
        $targetRow[$key . '_raw'] = $keys;
        if ($keys === []) {
            return;
        }

        $styles = is_array($field->validationRules['picklist_styles'] ?? null)
            ? $field->validationRules['picklist_styles']
            : [];
        $badges = [];
        foreach ($keys as $itemKey) {
            $style = is_array($styles[$itemKey] ?? null) ? $styles[$itemKey] : [];
            $badges[] = [
                'raw'   => $itemKey,
                'label' => (string) ($field->filterOptions[$itemKey] ?? $itemKey),
                'color' => trim((string) ($style['color'] ?? '')),
                'icon'  => trim((string) ($style['icon'] ?? '')),
            ];
        }

        $targetRow[$key . '_badges'] = $badges;
    }

    /**
     * Evaluates whether an active time-bounded lockout has already elapsed at read time.
     *
     * @param array<string, mixed> $targetRow
     * @param array<string, mixed> $sourceRow
     */
    private static function resolveEffectiveKey(
        array &$targetRow,
        array $sourceRow,
        string $key,
        string $rawKey,
        FieldMetadata $field
    ): string {
        if ($key !== 'status' || $rawKey !== 'active' || !array_key_exists('locked_until', $sourceRow)) {
            return $rawKey;
        }

        $lockedUntil = trim((string) ($sourceRow['locked_until'] ?? ''));
        $untilTs = $lockedUntil !== '' ? strtotime($lockedUntil) : false;
        if ($untilTs === false || $untilTs > time()) {
            return $rawKey;
        }

        if (isset($field->filterOptions['expired']) && is_string($field->filterOptions['expired'])) {
            $targetRow[$key] = $field->filterOptions['expired'];
        }

        return 'expired';
    }

    /**
     * Enriches grouped module field arrays with picklist options, defaults, and badge styles.
     *
     * @param array<int, array<int, array<string, mixed>>> $fieldsByModule
     * @param array<int, array<int, array<string, mixed>>> $picklistValues
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function enrichCompiledModuleFields(array $fieldsByModule, array $picklistValues): array
    {
        if ($picklistValues === []) {
            return $fieldsByModule;
        }

        foreach ($fieldsByModule as $moduleId => $rows) {
            $fieldsByModule[$moduleId] = self::enrichCompiledFieldRows($rows, $picklistValues);
        }

        return $fieldsByModule;
    }

    /**
     * Enriches raw field rows for a single module from compiled picklist value records.
     *
     * @param array<int, array<string, mixed>>             $rows
     * @param array<int, array<int, array<string, mixed>>> $picklistValues
     * @return array<int, array<string, mixed>>
     */
    public static function enrichCompiledFieldRows(array $rows, array $picklistValues): array
    {
        if ($picklistValues === []) {
            return $rows;
        }

        foreach ($rows as $idx => $row) {
            $pid = (int) ($row['picklist_id'] ?? 0);
            if ($pid > 0 && !empty($picklistValues[$pid]) && is_array($picklistValues[$pid])) {
                $rows[$idx] = self::enrichSingleFieldRow($row, $picklistValues[$pid]);
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed>             $row
     * @param array<int, array<string, mixed>> $pvRows
     * @return array<string, mixed>
     */
    private static function enrichSingleFieldRow(array $row, array $pvRows): array
    {
        [$options, $defaultVal, $styles] = self::extractPicklistPayload($pvRows);
        $hasOptions = !empty($row['filter_options']) && $row['filter_options'] !== '[]';
        if (!$hasOptions && $options !== []) {
            $row['filter_options'] = (string) json_encode($options, JSON_UNESCAPED_UNICODE);
        }
        if (empty($row['default_value']) && $defaultVal !== null) {
            $row['default_value'] = $defaultVal;
        }
        if ($styles !== []) {
            $row['validation_rules'] = self::mergeStylesIntoRules($row['validation_rules'] ?? null, $styles);
        }

        return $row;
    }

    /**
     * @param array<int, array<string, mixed>> $pvRows
     * @return array{0: array<string, string>, 1: ?string, 2: array<string, array{color: string, icon: string}>}
     */
    private static function extractPicklistPayload(array $pvRows): array
    {
        $options = [];
        $defaultVal = null;
        $styles = [];
        foreach ($pvRows as $pv) {
            $valKey = trim((string) ($pv['value'] ?? ''));
            if ($valKey === '') {
                continue;
            }
            $options[$valKey] = (string) ($pv['label'] ?? $valKey);
            if (!empty($pv['is_default']) && $defaultVal === null) {
                $defaultVal = $valKey;
            }
            $color = trim((string) ($pv['color'] ?? ''));
            $icon = trim((string) ($pv['icon_class'] ?? ''));
            if ($color !== '' || $icon !== '') {
                $styles[$valKey] = ['color' => $color, 'icon' => $icon];
            }
        }

        return [$options, $defaultVal, $styles];
    }

    /**
     * @param array<string, array{color: string, icon: string}> $styles
     */
    private static function mergeStylesIntoRules(mixed $rawRules, array $styles): string
    {
        $rules = is_array($rawRules) ? $rawRules : [];
        if (is_string($rawRules) && trim($rawRules) !== '') {
            $decoded = json_decode($rawRules, true);
            $rules = is_array($decoded) ? $decoded : [];
        }
        if (!isset($rules['picklist_styles'])) {
            $rules['picklist_styles'] = $styles;
        }

        return (string) json_encode($rules, JSON_UNESCAPED_UNICODE);
    }
}
