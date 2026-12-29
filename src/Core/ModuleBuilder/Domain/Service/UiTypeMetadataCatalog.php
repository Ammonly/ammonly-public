<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * Catalog and smart-defaults generator for all system UiTypes.
 *
 * Provides metadata, UI categories, physical SQL data types, and intelligent
 * suggestions to minimize user friction during field creation.
 *
 * @package App\Core\ModuleBuilder\Domain\Service
 */
final class UiTypeMetadataCatalog implements ResettableCacheInterface
{
    private const string SQL_VARCHAR_255 = 'VARCHAR(255)';

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $catalog = null;

    public static function resetMemoryState(): void
    {
        self::$catalog = null;
    }

    /**
     * Merges database rows from `*_core_uitype_records` (`icon_class`, `is_searchable_type`,
     * `supports_placeholder`, `db_type`, `label`) into the active in-memory UI type catalog.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function hydrateDatabaseRows(array $rows): void
    {
        $catalog = UiTypeCatalogDefinitions::getCatalog();
        $categoryLabels = [
            'text' => 'Textual',
            'textual' => 'Textual',
            'numeric' => 'Numeric & Currency',
            'date' => 'Date & Time',
            'date_time' => 'Date & Time',
            'boolean' => 'Boolean',
            'selection' => 'Selection & Picklists',
            'relational' => 'Relational',
            'file' => 'Files & Media',
            'special' => 'Specialized',
        ];

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $existing = $catalog[$name] ?? [];
            $category = (string) ($existing['category'] ?? $row['category'] ?? 'textual');
            $icon = trim((string) ($row['icon_class'] ?? $existing['icon'] ?? 'bi bi-input-cursor-text'));
            $supportsPh = isset($row['supports_placeholder'])
                ? ((int) $row['supports_placeholder']) === 1
                : (bool) ($existing['supports_placeholder'] ?? true);

            $catalog[$name] = array_merge($existing, [
                'id' => isset($row['id']) ? (int) $row['id'] : ($existing['id'] ?? UiTypeId::StringInput->value),
                'name' => $name,
                'label' => (string) ($row['label'] ?? $existing['label'] ?? $name),
                'category' => $category,
                'category_label' => (string) ($existing['category_label'] ?? ($categoryLabels[$category] ?? $category)),
                'icon' => $icon !== '' ? $icon : 'bi bi-input-cursor-text',
                'sql_type' => (string) ($existing['sql_type'] ?? $row['db_type'] ?? self::SQL_VARCHAR_255),
                'default_placeholder' => $supportsPh ? (string) ($existing['default_placeholder'] ?? '') : '',
                'is_searchable_type' => isset($row['is_searchable_type'])
                    ? ((int) $row['is_searchable_type']) === 1
                    : in_array($category, ['text', 'textual', 'relational'], true),
                'supports_placeholder' => $supportsPh,
            ]);
        }

        self::$catalog = $catalog;
    }

    /**
     * Returns full catalog of registered UiTypes.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAll(): array
    {
        if (self::$catalog === null) {
            self::$catalog = UiTypeCatalogDefinitions::getCatalog();
        }

        return self::$catalog;
    }

    /**
     * Returns catalog grouped by category.
     *
     * @return array<string, array{label: string, items: list<array<string, mixed>>}>
     */
    public static function getGroupedByCategory(): array
    {
        $grouped = [];
        foreach (self::getAll() as $type) {
            $cat = (string) $type['category'];
            $catLabel = (string) $type['category_label'];
            if (!isset($grouped[$cat])) {
                $grouped[$cat] = [
                    'label' => $catLabel,
                    'items' => [],
                ];
            }
            $grouped[$cat]['items'][] = $type;
        }

        return $grouped;
    }

    /**
     * Gets a single UiType definition by name.
     *
     * @param string $name
     * @return array<string, mixed>|null
     */
    public static function get(string $name): ?array
    {
        $catalog = self::getAll();
        return $catalog[$name] ?? null;
    }

    /**
     * Returns list of unique categories.
     *
     * @return list<string>
     */
    public static function getAllCategories(): array
    {
        $categories = [];
        foreach (self::getAll() as $item) {
            $cat = (string) $item['category'];
            if (!in_array($cat, $categories, true)) {
                $categories[] = $cat;
            }
        }
        return $categories;
    }

    /**
     * Returns flat list of all registered UiTypes.
     *
     * @return list<array<string, mixed>>
     */
    public static function getAllUiTypes(): array
    {
        $list = [];
        foreach (self::getAll() as $item) {
            $list[] = array_merge($item, [
                'iconClass' => $item['icon'],
                'defaultColumnType' => $item['sql_type'],
            ]);
        }
        return $list;
    }

    /**
     * Gets a single UiType definition by name (with fallback aliases).
     *
     * @param string $name
     * @return array<string, mixed>|null
     */
    public static function getDefinition(string $name): ?array
    {
        $item = self::get($name);
        if ($item === null) {
            $aliasMap = [
                'text' => 'string_input',
                'textarea' => 'text_area',
                'email' => 'email_input',
                'phone' => 'phone_input',
                'integer' => 'integer_number',
                'decimal' => 'decimal_number',
                'currency' => 'currency_amount',
                'currency_input' => 'currency_amount',
                'date' => 'date_picker',
                'datetime' => 'datetime_picker',
                'boolean' => 'boolean_toggle',
                'select' => 'single_select',
                'picklist' => 'single_select',
                'url' => 'url_input',
            ];
            $target = $aliasMap[$name] ?? null;
            $item = $target !== null ? self::get($target) : null;
        }

        if ($item === null) {
            return null;
        }

        return array_merge($item, [
            'name' => $name,
            'iconClass' => $item['icon'],
            'defaultColumnType' => $item['sql_type'],
        ]);
    }

    public static function isSearchableType(string $uitypeName): bool
    {
        $def = self::getDefinition($uitypeName);
        if ($def !== null && isset($def['is_searchable_type'])) {
            return (bool) $def['is_searchable_type'];
        }
        $category = (string) ($def['category'] ?? '');

        return in_array($category, ['text', 'textual', 'selection'], true)
            || in_array($uitypeName, ['tags', 'virtual_composite', 'virtual_relation_omnibox', 'prefix_number'], true);
    }

    /**
     * Returns list of common Bootstrap icons for modules.
     *
     * @return list<string>
     */
    public static function getAvailableIcons(): array
    {
        return [
            'bi bi-box', 'bi bi-folder', 'bi bi-file-text', 'bi bi-people',
            'bi bi-building', 'bi bi-cart', 'bi bi-calendar-check', 'bi bi-gear',
            'bi bi-tag', 'bi bi-wallet2', 'bi bi-truck', 'bi bi-card-checklist',
        ];
    }

    /**
     * Generates intelligent smart defaults from user label and optional UiType name.
     *
     * @param string      $label      Human readable label (e.g. 'End Date').
     * @param string|null $uitypeName Chosen UiType (e.g. 'date_picker').
     * @param string      $tableAlias SQL query alias (e.g. 'sc').
     * @return array<string, mixed> Auto-generated field configuration.
     */
    public static function suggestFor(string $label, ?string $uitypeName = null, string $tableAlias = 't'): array
    {
        if ($uitypeName === null || $uitypeName === '') {
            $lower = mb_strtolower($label);
            $uitypeName = match (true) {
                str_contains($lower, 'mail') => 'email',
                str_contains($lower, 'price') || str_contains($lower, 'amount') || str_contains($lower, 'cost')
                    => 'currency',
                str_contains($lower, 'date') => 'date',
                str_contains($lower, 'description') || str_contains($lower, 'note') => 'textarea',
                str_contains($lower, 'phone') || str_contains($lower, 'mobile') => 'phone',
                default => 'text',
            };
        }

        $allCatalog = self::getAll();
        $meta = self::getDefinition($uitypeName) ?? self::get($uitypeName) ?? $allCatalog['string_input'];

        $cleanKey = self::slugify($label);
        $sqlType = (string) ($meta['defaultColumnType'] ?? $meta['sql_type'] ?? self::SQL_VARCHAR_255);
        $columnExpr = ($tableAlias !== '' ? $tableAlias . '.' : '') . $cleanKey;
        $isSearchable = isset($meta['is_searchable_type'])
            ? (bool) $meta['is_searchable_type']
            : in_array($meta['category'] ?? '', ['textual', 'relational', 'text'], true);

        return [
            'field_key' => $cleanKey,
            'fieldKey' => $cleanKey,
            'column_name' => $cleanKey,
            'columnName' => $cleanKey,
            'label' => $label,
            'uitype' => $uitypeName,
            'uitype_name' => $meta['name'],
            'uitype_id' => $meta['id'] ?? UiTypeId::StringInput->value,
            'column_expression' => $columnExpr,
            'sql_type' => $sqlType,
            'columnType' => $sqlType,
            'placeholder' => ($meta['supports_placeholder'] ?? true) ? ($meta['default_placeholder'] ?? '') : '',
            'is_mandatory' => false,
            'is_unique' => false,
            'is_sortable' => true,
            'is_filterable' => true,
            'is_summary' => false,
            'is_quick_create' => false,
            'is_global_search' => $isSearchable,
        ];
    }

    /**
     * Converts human label into clean snake_case slug.
     */
    public static function slugify(string $text): string
    {
        // Polish transliteration
        $map = [
            "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l', "\u{0144}" => 'n',
            "\u{00f3}" => 'o', "\u{015b}" => 's', "\u{017a}" => 'z', "\u{017c}" => 'z',
            "\u{0104}" => 'a', "\u{0106}" => 'c', "\u{0118}" => 'e', "\u{0141}" => 'l', "\u{0143}" => 'n',
            "\u{00d3}" => 'o', "\u{015a}" => 's', "\u{0179}" => 'z', "\u{017b}" => 'z',
        ];
        $text = strtr($text, $map);

        $slug = strtolower((string) preg_replace('/\W/', '_', $text));
        $slug = trim((string) preg_replace('/_+/', '_', $slug), '_');

        return $slug !== '' ? $slug : 'custom_field';
    }
}
