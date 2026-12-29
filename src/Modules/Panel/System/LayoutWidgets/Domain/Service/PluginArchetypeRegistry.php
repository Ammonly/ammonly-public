<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\LayoutWidgets\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative registry classifying UI & CMS plugins (`layout_widgets`) into visual editor archetypes:
 *   - `html_content`: Editable rich HTML blocks with snippets, store tokens, and live preview.
 *   - `structured_visual`: Structured JSON blocks with dedicated visual card/CTA builders.
 *   - `dynamic_config`: Data-driven blocks backed by other domain modules (Menu, Catalog, Pages, Integrations).
 *   - `system_fixed`: Built-in PHP shell/storefront controls with placement/variant toggles only.
 *
 * @package App\Modules\Panel\System\LayoutWidgets\Domain\Service
 */
final readonly class PluginArchetypeRegistry
{
    public const string MODE_HTML_CONTENT = 'html_content';
    public const string MODE_STRUCTURED_VISUAL = 'structured_visual';
    public const string MODE_DYNAMIC_CONFIG = 'dynamic_config';
    public const string MODE_SYSTEM_FIXED = 'system_fixed';

    /**
     * Resolves the visual editor archetype descriptor for a `layout_widgets` record.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function resolve(array $record): array
    {
        $widgetType = self::normalizeWidgetType($record);
        $blockClass = trim((string) ($record['block_class'] ?? ''));

        $isHtml = $widgetType === 'custom_html'
            || str_ends_with($blockClass, 'CustomHtmlWidgetBlock')
            || ($widgetType === '' && $blockClass === '');

        return match (true) {
            $isHtml => self::buildHtmlDescriptor(),
            isset(PluginArchetypeCatalogMap::STRUCTURED_MAP[$widgetType]) =>
                self::buildStructuredDescriptor($widgetType),
            isset(PluginArchetypeCatalogMap::DYNAMIC_MAP[$widgetType]) =>
                self::buildDynamicDescriptor($widgetType),
            default => self::buildSystemDescriptor($widgetType),
        };
    }

    /** @param array<string, mixed> $record */
    public static function extractHtmlContent(array $record): string
    {
        $direct = trim((string) ($record['content_html'] ?? ''));

        return $direct !== ''
            ? $direct : trim((string) (($p = self::extractParamsArray($record))['html'] ?? $p['content'] ?? ''));
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public static function extractParamsArray(array $record): array
    {
        foreach (['params_json', 'config_json'] as $key) {
            $raw = $record[$key] ?? null;
            if (is_array($raw)) {
                return $raw;
            }
            if (is_string($raw) && trim($raw) !== '' && is_array($decoded = json_decode($raw, true))) {
                return $decoded;
            }
        }

        return [];
    }

    /** @return list<string> */
    public static function allTypes(): array
    {
        return array_values(array_unique([
            'custom_html',
            ...array_keys(PluginArchetypeCatalogMap::STRUCTURED_MAP),
            ...array_keys(PluginArchetypeCatalogMap::DYNAMIC_MAP),
            ...array_keys(PluginArchetypeCatalogMap::SYSTEM_MAP),
        ]));
    }

    /** @return array<string, array{label: string, tone: string, icon: string}> */
    public static function catalog(): array
    {
        return [
            self::MODE_HTML_CONTENT => ['label' => 'Editable HTML', 'tone' => 'primary', 'icon' => 'bi bi-code-square'],
            self::MODE_STRUCTURED_VISUAL => ['label' => 'Visual Block', 'tone' => 'info', 'icon' => 'bi bi-grid-1x2'],
            self::MODE_DYNAMIC_CONFIG => ['label' => 'Dynamic Module', 'tone' => 'success', 'icon' => 'bi bi-database'],
            self::MODE_SYSTEM_FIXED => ['label' => 'System Plugin', 'tone' => 'secondary', 'icon' => 'bi bi-cpu'],
        ];
    }

    /** @return array<string, mixed> */
    private static function buildHtmlDescriptor(): array
    {
        return [
            'editor_mode' => self::MODE_HTML_CONTENT, 'widget_type' => 'custom_html',
            'badge_label' => 'Editable HTML', 'badge_tone' => 'primary', 'icon' => 'bi bi-code-square',
            'summary' => 'Custom rich HTML block supporting snippets, store tokens, and live preview.',
            'schema_kind' => 'custom_html', 'source_url' => '', 'source_label' => '',
            'supported_variants' => ['default', 'card', 'minimal', 'wcag'],
            'config_fields' => [], 'supports_html' => true, 'supports_structured' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildStructuredDescriptor(string $widgetType): array
    {
        $meta = PluginArchetypeCatalogMap::STRUCTURED_MAP[$widgetType];

        return [
            'editor_mode' => self::MODE_STRUCTURED_VISUAL, 'widget_type' => $widgetType,
            'badge_label' => 'Visual Block', 'badge_tone' => 'info', 'icon' => $meta[0],
            'summary' => $meta[1], 'schema_kind' => $widgetType,
            'source_url' => '', 'source_label' => '', 'supported_variants' => $meta[2],
            'config_fields' => [], 'supports_html' => false, 'supports_structured' => true,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildDynamicDescriptor(string $widgetType): array
    {
        $meta = PluginArchetypeCatalogMap::DYNAMIC_MAP[$widgetType];

        return [
            'editor_mode' => self::MODE_DYNAMIC_CONFIG, 'widget_type' => $widgetType,
            'badge_label' => 'Dynamic Module', 'badge_tone' => 'success', 'icon' => $meta[0],
            'summary' => $meta[1], 'schema_kind' => '',
            'source_url' => $meta[2], 'source_label' => $meta[3],
            'supported_variants' => $meta[4], 'config_fields' => $meta[5],
            'supports_html' => false, 'supports_structured' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildSystemDescriptor(string $widgetType): array
    {
        $sys = PluginArchetypeCatalogMap::SYSTEM_MAP[$widgetType] ?? [
            'bi bi-plug',
            'Built-in system plugin controlled via placement, display variant, and visibility rules.',
        ];

        return [
            'editor_mode' => self::MODE_SYSTEM_FIXED,
            'widget_type' => $widgetType !== '' ? $widgetType : 'system_plugin',
            'badge_label' => 'System Plugin', 'badge_tone' => 'secondary',
            'icon' => $sys[0], 'summary' => $sys[1], 'schema_kind' => '',
            'source_url' => $sys[2] ?? '', 'source_label' => $sys[3] ?? '',
            'supported_variants' => ['default', 'compact', 'icon_only', 'pill', 'labeled', 'minimal', 'wcag'],
            'config_fields' => [], 'supports_html' => false, 'supports_structured' => false,
        ];
    }

    /** @param array<string, mixed> $record */
    private static function normalizeWidgetType(array $record): string
    {
        $explicit = strtolower(trim((string) ($record['widget_type'] ?? '')));
        if ($explicit !== '') {
            return $explicit;
        }
        $blockClass = trim((string) ($record['block_class'] ?? ''));
        $short = str_contains($blockClass, '\\')
            ? substr($blockClass, strrpos($blockClass, '\\') + 1)
            : $blockClass;

        return PluginArchetypeCatalogMap::BLOCK_CLASS_MAP[$short] ?? '';
    }
}
