<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Domain\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Plugin\Domain\Contract\PluginDescriptorCatalogInterface;
use App\Core\Plugin\Domain\Model\PluginManifest;

/**
 * Pure Domain read-only catalog of Core `src/Plugins/<Group>/<Plugin>/Config/plugin.php` manifests.
 *
 * Provides zero-drift fallback descriptors for Domain services (`PluginArchetypeRegistry`) when an
 * Application-level `UnifiedPluginRegistry` (which merges `extensions/`) has not been injected.
 */
final class CorePluginManifestCatalog implements PluginDescriptorCatalogInterface
{
    /** @var array<string, PluginManifest> */
    private array $byKey = [];

    /** @var array<string, PluginManifest> */
    private array $byClass = [];

    /** @var array<string, PluginManifest> */
    private array $byShortcode = [];

    public function __construct(string $projectRoot)
    {
        $pluginsRoot = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/src/Plugins';
        if (!is_dir($pluginsRoot) || is_link($pluginsRoot)) {
            return;
        }
        $files = glob($pluginsRoot . '/*/*/Config/plugin.php') ?: [];
        natsort($files);
        foreach ($files as $file) {
            $this->loadManifestFile($file);
        }
    }

    public function all(): array
    {
        return $this->byKey;
    }

    public function findByKey(string $key): ?PluginManifest
    {
        $clean = strtolower(trim($key));

        return $clean !== '' ? ($this->byKey[$clean] ?? null) : null;
    }

    public function findByBlockClass(string $classOrShortName): ?PluginManifest
    {
        $clean = ltrim(trim($classOrShortName), '\\');
        if ($clean === '') {
            return null;
        }

        return $this->byClass[$clean] ?? $this->byClass[strtolower($clean)] ?? null;
    }

    public function findByShortcode(string $tag): ?PluginManifest
    {
        $clean = strtolower(trim($tag));

        return $clean !== '' ? ($this->byShortcode[$clean] ?? null) : null;
    }

    public function findForRecord(array $widgetRow): ?PluginManifest
    {
        $widgetType = strtolower(trim((string) ($widgetRow['widget_type'] ?? '')));
        if ($widgetType !== '' && isset($this->byKey[$widgetType])) {
            return $this->byKey[$widgetType];
        }
        $blockClass = trim((string) ($widgetRow['block_class'] ?? ''));

        return $blockClass !== '' ? $this->findByBlockClass($blockClass) : null;
    }

    private function loadManifestFile(string $file): void
    {
        if (!is_file($file) || is_link($file)) {
            return;
        }
        $data = (static fn(string $f): mixed => include $f)($file);
        if (!is_array($data)) {
            return;
        }
        $manifest = self::hydrateCoreManifest($data, str_replace('\\', '/', dirname($file, 2)));
        if ($manifest !== null) {
            $this->register($manifest);
        }
    }

    private function register(PluginManifest $manifest): void
    {
        $this->byKey[$manifest->key] = $manifest;
        foreach ($manifest->allClassIdentifiers() as $id) {
            $this->byClass[$id] = $manifest;
            $this->byClass[strtolower($id)] = $manifest;
        }
        foreach ($manifest->allShortcodeTags() as $tag) {
            $this->byShortcode[$tag] = $manifest;
        }
    }

    /** @param array<string, mixed> $data */
    private static function hydrateCoreManifest(array $data, string $dir): ?PluginManifest
    {
        $key = strtolower(trim((string) ($data['key'] ?? '')));
        $blockClass = ltrim(trim((string) ($data['block_class'] ?? '')), '\\');
        $label = trim((string) ($data['label'] ?? ''));
        if ($key === '' || $blockClass === '' || $label === '') {
            return null;
        }
        [$scEnabled, $scAliases] = self::extractShortcodeSpec($data);
        $variants = self::strList($data['variants'] ?? ['default'], true);

        return new PluginManifest(
            key: $key,
            origin: PluginManifest::ORIGIN_CORE,
            version: self::pickStr($data, 'version', '1.0.0'),
            profiles: self::strList($data['profiles'] ?? [], true),
            group: self::pickStr($data, 'group', basename(dirname($dir))),
            pluginType: self::pickStr($data, 'plugin_type', 'layout_block'),
            editorArchetype: self::resolveArchetype((string) ($data['editor_archetype'] ?? '')),
            label: $label,
            summary: trim((string) ($data['summary'] ?? '')),
            icon: self::pickStr($data, 'icon', 'bi bi-plug'),
            blockClass: $blockClass,
            shortcodeEnabled: $scEnabled,
            shortcodeAliases: $scAliases,
            classAliases: self::strList($data['class_aliases'] ?? [], false),
            variants: $variants !== [] ? $variants : ['default'],
            defaultChrome: self::pickStr($data, 'default_chrome', 'inherited'),
            parameters: self::extractParamMap($data['parameters'] ?? null),
            sourceUrl: trim((string) ($data['source_url'] ?? '')),
            sourceLabel: trim((string) ($data['source_label'] ?? '')),
            sourceDir: $dir,
        );
    }

    private static function resolveArchetype(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'html', PluginManifest::ARCHETYPE_HTML => PluginManifest::ARCHETYPE_HTML,
            'structured', 'structured_params', PluginManifest::ARCHETYPE_STRUCTURED =>
                PluginManifest::ARCHETYPE_STRUCTURED,
            'dynamic', PluginManifest::ARCHETYPE_DYNAMIC => PluginManifest::ARCHETYPE_DYNAMIC,
            default => PluginManifest::ARCHETYPE_SYSTEM,
        };
    }

    /** @param array<string, mixed> $data @return array{0: bool, 1: list<string>} */
    private static function extractShortcodeSpec(array $data): array
    {
        $sc = $data['shortcode'] ?? null;
        if (is_bool($sc)) {
            return [$sc, []];
        }
        if (is_array($sc)) {
            return [(bool) ($sc['enabled'] ?? true), self::strList($sc['aliases'] ?? [], true)];
        }

        return [(bool) ($data['shortcode_enabled'] ?? false), []];
    }

    /** @return array<string, array<string, mixed>> */
    private static function extractParamMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $params = [];
        foreach ($raw as $pk => $pv) {
            if (is_string($pk) && $pk !== '' && is_array($pv)) {
                $params[$pk] = $pv;
            }
        }

        return $params;
    }

    /** @param array<string, mixed> $data */
    private static function pickStr(array $data, string $key, string $fallback): string
    {
        $val = $data[$key] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : $fallback;
    }

    /** @return list<string> */
    private static function strList(mixed $raw, bool $lower): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_string($v) && trim($v) !== '') {
                $out[] = $lower ? strtolower(trim($v)) : trim($v);
            }
        }

        return array_values(array_unique($out));
    }
}
