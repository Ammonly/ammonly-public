<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\LayoutWidgets\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Plugin\Domain\Catalog\CorePluginManifestCatalog;
use App\Core\Plugin\Domain\Contract\PluginDescriptorCatalogInterface;

/**
 * Declarative registry classifying UI & CMS plugins (`layout_widgets`) into visual editor archetypes:
 *   - `html_content`: Editable rich HTML blocks with snippets, store tokens, and live preview.
 *   - `structured_visual`: Structured JSON blocks with dedicated visual card/CTA builders.
 *   - `dynamic_config`: Data-driven blocks backed by domain modules (Menu, Catalog, Pages, Integrations).
 *   - `system_fixed`: Built-in PHP shell/storefront controls with placement/variant toggles.
 *
 * Resolved 100% from discovered `Config/plugin.php` manifests via `UnifiedPluginRegistry` (zero hardcoded maps).
 */
final class PluginArchetypeRegistry implements ResettableCacheInterface
{
    public const string MODE_HTML_CONTENT = 'html_content';
    public const string MODE_STRUCTURED_VISUAL = 'structured_visual';
    public const string MODE_DYNAMIC_CONFIG = 'dynamic_config';
    public const string MODE_SYSTEM_FIXED = 'system_fixed';

    private static ?PluginDescriptorCatalogInterface $defaultCatalog = null;
    private static ?PluginDescriptorCatalogInterface $coreFallbackCatalog = null;

    public static function setDefaultCatalog(?PluginDescriptorCatalogInterface $catalog): void
    {
        self::$defaultCatalog = $catalog;
        if ($catalog !== null) {
            RuntimeMemoryRegistry::register(self::class);
        }
    }

    public static function resetMemoryState(): void
    {
        self::$defaultCatalog = null;
        self::$coreFallbackCatalog = null;
    }

    /**
     * Resolves the visual editor archetype descriptor for a `layout_widgets` record.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function resolve(array $record, ?PluginDescriptorCatalogInterface $catalog = null): array
    {
        $primary = $catalog ?? self::$defaultCatalog;
        $fallback = self::coreFallbackCatalog();
        $discovered = $primary?->findForRecord($record) ?? $fallback->findForRecord($record);
        if ($discovered !== null) {
            return $discovered->toStudioDescriptor();
        }

        $widgetType = strtolower(trim((string) ($record['widget_type'] ?? '')));
        $blockClass = trim((string) ($record['block_class'] ?? ''));
        $isHtml = $widgetType === 'custom_html'
            || str_ends_with($blockClass, 'CustomHtmlWidgetBlock')
            || ($widgetType === '' && $blockClass === '');

        if ($isHtml) {
            $htmlManifest = $primary?->findByKey('custom_html') ?? $fallback->findByKey('custom_html');

            return $htmlManifest !== null ? $htmlManifest->toStudioDescriptor() : self::buildHtmlDescriptor();
        }

        return self::buildSystemDescriptor($widgetType);
    }

    /** @param array<string, mixed> $record */
    public static function extractHtmlContent(array $record): string
    {
        $direct = trim((string) ($record['content_html'] ?? ''));

        return $direct !== ''
            ? $direct
            : trim((string) (($p = self::extractParamsArray($record))['html'] ?? $p['content'] ?? ''));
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
    public static function allTypes(?PluginDescriptorCatalogInterface $catalog = null): array
    {
        $primary = $catalog ?? self::$defaultCatalog;
        $primaryKeys = $primary !== null ? array_keys($primary->all()) : [];
        $fallbackKeys = array_keys(self::coreFallbackCatalog()->all());

        return array_values(array_unique(['custom_html', ...$primaryKeys, ...$fallbackKeys]));
    }

    /** @return array<string, array{label: string, tone: string, icon: string}> */
    public static function catalog(): array
    {
        return [
            self::MODE_HTML_CONTENT      => [
                'label' => 'Editable HTML', 'tone' => 'primary', 'icon' => 'bi bi-code-square',
            ],
            self::MODE_STRUCTURED_VISUAL => [
                'label' => 'Visual Block', 'tone' => 'info', 'icon' => 'bi bi-grid-1x2',
            ],
            self::MODE_DYNAMIC_CONFIG    => [
                'label' => 'Dynamic Module', 'tone' => 'success', 'icon' => 'bi bi-database',
            ],
            self::MODE_SYSTEM_FIXED      => [
                'label' => 'System Plugin', 'tone' => 'secondary', 'icon' => 'bi bi-cpu',
            ],
        ];
    }

    private static function coreFallbackCatalog(): PluginDescriptorCatalogInterface
    {
        if (self::$coreFallbackCatalog === null) {
            RuntimeMemoryRegistry::register(self::class);
            self::$coreFallbackCatalog = new CorePluginManifestCatalog(dirname(__DIR__, 7));
        }

        return self::$coreFallbackCatalog;
    }

    /** @return array<string, mixed> */
    private static function buildHtmlDescriptor(): array
    {
        return [
            'editor_mode' => self::MODE_HTML_CONTENT, 'widget_type' => 'custom_html',
            'badge_label' => 'Editable HTML', 'badge_tone' => 'primary', 'icon' => 'bi bi-code-square',
            'summary' => 'Custom rich HTML block supporting snippets, store tokens, and live preview.',
            'schema_kind' => 'custom_html', 'source_url' => '', 'source_label' => '',
            'supported_variants' => ['default', 'card', 'compact'],
            'config_fields' => ['content_html'], 'supports_html' => true, 'supports_structured' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildSystemDescriptor(string $widgetType): array
    {
        return [
            'editor_mode' => self::MODE_SYSTEM_FIXED,
            'widget_type' => $widgetType !== '' ? $widgetType : 'system_plugin',
            'badge_label' => 'System Plugin', 'badge_tone' => 'secondary',
            'icon' => 'bi bi-plug',
            'summary' => 'Built-in system plugin controlled via placement, display variant, and visibility rules.',
            'schema_kind' => '', 'source_url' => '', 'source_label' => '',
            'supported_variants' => ['default', 'compact', 'icon_only', 'pill', 'labeled', 'minimal', 'wcag'],
            'config_fields' => [], 'supports_html' => false, 'supports_structured' => false,
        ];
    }
}
