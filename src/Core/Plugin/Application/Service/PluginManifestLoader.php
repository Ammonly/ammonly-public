<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Support\{BoundedLruMap, RuntimeMemoryRegistry};
use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Plugin\Domain\Exception\InvalidPluginManifestException;
use App\Core\Plugin\Domain\Model\PluginManifest;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;

/**
 * Discovers, validates, and merges independent plugin manifests (`Config/plugin.php` + `Config/plugin.extend.php`)
 * across `src/Plugins/<Group>/<Plugin>` and `extensions/<slug>/overlay/Plugins/<Group>/<Plugin>`.
 */
final class PluginManifestLoader implements ResettableCacheInterface
{
    private const string KEY_PATTERN = '/\A[a-z][a-z0-9_]{1,63}\z/';
    private const string FQCN_PATTERN = '/\A(?:[A-Za-z_\x80-\xff]\w*\\\\)*[A-Za-z_\x80-\xff]\w*\z/';
    private const int MAX_FILE_CACHE = 256;
    private const array ALLOWED_ORIGINS = [
        PluginManifest::ORIGIN_CORE,
        PluginManifest::ORIGIN_EXTENSION,
        PluginManifest::ORIGIN_CUSTOM,
    ];
    private const array EXTENSION_PLUGIN_SUBDIRS = ['/overlay/Plugins', '/src/Plugins', '/Plugins'];

    /** @var array<string, array<string, mixed>> */
    private static array $rawFileCache = [];

    public static function resetMemoryState(): void
    {
        self::$rawFileCache = [];
    }

    /**
     * Loads and validates a single `Config/plugin.php` file from disk.
     */
    public function loadFromFile(string $filePath, string $defaultOrigin = PluginManifest::ORIGIN_CORE): PluginManifest
    {
        $data = $this->readPhpArrayFile($filePath);
        $pluginDir = str_replace('\\', '/', dirname($filePath, 2));
        if (!isset($data['group']) || !is_string($data['group']) || trim($data['group']) === '') {
            $data['group'] = basename(dirname($pluginDir));
        }

        return $this->loadFromArray($data, $filePath, $defaultOrigin, $pluginDir);
    }

    /**
     * Hydrates and validates a `PluginManifest` value object from an associative array.
     *
     * @param array<string, mixed> $data
     */
    public function loadFromArray(
        array $data,
        string $source = 'array',
        string $defaultOrigin = PluginManifest::ORIGIN_CORE,
        string $sourceDir = '',
    ): PluginManifest {
        [$key, $blockClass, $origin, $label, $profiles] = $this->validateRequiredCoreFields(
            $data,
            $source,
            $defaultOrigin
        );
        $archetype = self::normalizeEditorArchetype(
            (string) ($data['editor_archetype'] ?? PluginManifest::ARCHETYPE_SYSTEM),
        );
        [$shortcodeEnabled, $shortcodeAliases] = $this->parseShortcodeConfig($data);
        $paramsDto = $this->validateOptionalDtoClass($data['params_dto'] ?? null, $source);
        $variants = self::normalizeStringList($data['variants'] ?? ['default'], true);

        return new PluginManifest(
            key: $key,
            origin: $origin,
            version: self::nonEmptyString($data['version'] ?? null, '1.0.0'),
            profiles: $profiles,
            group: self::nonEmptyString($data['group'] ?? null, 'General'),
            pluginType: self::nonEmptyString($data['plugin_type'] ?? null, 'layout_block'),
            editorArchetype: $archetype,
            label: $label,
            summary: trim((string) ($data['summary'] ?? $data['description'] ?? '')),
            icon: self::nonEmptyString($data['icon'] ?? null, 'bi bi-plug'),
            blockClass: $blockClass,
            paramsDtoClass: $paramsDto,
            shortcodeEnabled: $shortcodeEnabled,
            shortcodeAliases: $shortcodeAliases,
            classAliases: self::normalizeStringList($data['class_aliases'] ?? [], false),
            variants: $variants !== [] ? $variants : ['default'],
            defaultChrome: self::nonEmptyString($data['default_chrome'] ?? null, 'inherited'),
            cachePolicy: $this->parseCachePolicy($data['cache'] ?? null),
            parameters: $this->parseParameters($data['parameters'] ?? null),
            assets: $this->parseAssets($data['assets'] ?? null),
            sourceUrl: trim((string) ($data['source_url'] ?? '')),
            sourceLabel: trim((string) ($data['source_label'] ?? '')),
            sourceDir: $sourceDir,
        );
    }

    /**
     * Discovers all base and `.extend.php` plugin manifests across Core and `extensions`, filtered by `$profile`.
     *
     * @return array<string, PluginManifest> Keyed by canonical plugin `key`.
     */
    public function discoverForProfile(string $projectRoot, ?string $activeProfile = null): array
    {
        $all = $this->discoverAll($projectRoot);
        if ($activeProfile === null || trim($activeProfile) === '') {
            return $all;
        }
        $normProfile = trim($activeProfile);
        $filtered = [];
        foreach ($all as $key => $manifest) {
            if (ProfileAllowListMatcher::isAllowed($manifest->profiles, $normProfile, $manifest->isCoreOrigin())) {
                $filtered[$key] = $manifest;
            }
        }

        return $filtered;
    }

    /**
     * Discovers all valid plugin manifests across Core and extensions (`release` -> `<slug>` -> `custom`).
     *
     * @return array<string, PluginManifest>
     */
    public function discoverAll(string $projectRoot): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $manifests = [];

        foreach ($this->globSafeConfigFiles($root . '/src/Plugins', 'plugin.php') as $coreFile) {
            $this->tryRegisterBaseManifest($manifests, $coreFile, PluginManifest::ORIGIN_CORE);
        }

        $extDirs = ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($root);
        foreach ($extDirs as $extDir) {
            $defaultOrigin = basename($extDir) === ExtensionClassOverlayAutoloader::SLUG_CUSTOM
                ? PluginManifest::ORIGIN_CUSTOM
                : PluginManifest::ORIGIN_EXTENSION;
            foreach (self::EXTENSION_PLUGIN_SUBDIRS as $sub) {
                foreach ($this->globSafeConfigFiles($extDir . $sub, 'plugin.php') as $extFile) {
                    $this->tryRegisterBaseManifest($manifests, $extFile, $defaultOrigin);
                }
            }
        }

        foreach ($extDirs as $extDir) {
            foreach (self::EXTENSION_PLUGIN_SUBDIRS as $sub) {
                foreach ($this->globSafeConfigFiles($extDir . $sub, 'plugin.extend.php') as $extendFile) {
                    $this->tryApplyOverlayFile($manifests, $extendFile);
                }
            }
        }

        return $manifests;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string, 2: string, 3: string, 4: list<string>}
     */
    private function validateRequiredCoreFields(array $data, string $source, string $defaultOrigin): array
    {
        $key = strtolower(trim((string) ($data['key'] ?? $data['name'] ?? '')));
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw InvalidPluginManifestException::forSource($source, "Invalid or missing snake_case 'key'.");
        }
        $blockClass = ltrim(trim((string) ($data['block_class'] ?? '')), '\\');
        if ($blockClass === '' || preg_match(self::FQCN_PATTERN, $blockClass) !== 1) {
            throw InvalidPluginManifestException::forSource($source, "Invalid or missing 'block_class' FQCN.");
        }
        $origin = strtolower(trim((string) ($data['origin'] ?? $defaultOrigin)));
        if (!in_array($origin, self::ALLOWED_ORIGINS, true)) {
            throw InvalidPluginManifestException::forSource($source, sprintf("Unsupported origin '%s'.", $origin));
        }
        $label = trim((string) ($data['label'] ?? ''));
        if ($label === '') {
            throw InvalidPluginManifestException::forSource($source, "Mandatory field 'label' is required.");
        }
        $profiles = self::normalizeStringList($data['profiles'] ?? ($data['allowed_profiles'] ?? []), true);
        if ($origin !== PluginManifest::ORIGIN_CORE && $profiles === []) {
            throw InvalidPluginManifestException::forSource(
                $source,
                "Non-core plugin manifests must declare a non-empty 'profiles' allowlist (fail-close)."
            );
        }

        return [$key, $blockClass, $origin, $label, $profiles];
    }

    private function validateOptionalDtoClass(mixed $rawDto, string $source): ?string
    {
        if (!is_string($rawDto) || trim($rawDto) === '') {
            return null;
        }
        $paramsDto = ltrim(trim($rawDto), '\\');
        if (preg_match(self::FQCN_PATTERN, $paramsDto) !== 1) {
            throw InvalidPluginManifestException::forSource($source, "Invalid 'params_dto' FQCN.");
        }

        return $paramsDto;
    }

    /** @param array<string, PluginManifest> $manifests */
    private function tryRegisterBaseManifest(array &$manifests, string $file, string $defaultOrigin): void
    {
        try {
            $manifest = $this->loadFromFile($file, $defaultOrigin);
            $manifests[$manifest->key] = $manifest;
        } catch (InvalidPluginManifestException $e) {
            error_log('[PluginManifestLoader] ' . $e->getMessage());
        }
    }

    /** @param array<string, PluginManifest> $manifests */
    private function tryApplyOverlayFile(array &$manifests, string $extendFile): void
    {
        try {
            $overlayData = $this->readPhpArrayFile($extendFile);
            $targetKey = strtolower(trim((string) ($overlayData['extends'] ?? $overlayData['key'] ?? '')));
            if ($targetKey === '' || !isset($manifests[$targetKey])) {
                error_log("[PluginManifestLoader] Overlay {$extendFile} targets unknown key \"{$targetKey}\".");
                return;
            }
            $overlayDir = str_replace('\\', '/', dirname($extendFile, 2));
            $manifests[$targetKey] = $manifests[$targetKey]->withOverlay($overlayData, $overlayDir);
        } catch (InvalidPluginManifestException $e) {
            error_log('[PluginManifestLoader] ' . $e->getMessage());
        }
    }

    /** @return list<string> */
    private function globSafeConfigFiles(string $pluginsRoot, string $fileName): array
    {
        if (is_link($pluginsRoot) || !is_dir($pluginsRoot)) {
            return [];
        }
        $matches = glob($pluginsRoot . '/*/*/Config/' . $fileName) ?: [];
        natsort($matches);
        $safe = [];
        foreach ($matches as $candidate) {
            $configDir = dirname($candidate);
            $pluginDir = dirname($configDir);
            $groupDir = dirname($pluginDir);
            if (!is_link($groupDir) && !is_link($pluginDir) && !is_link($configDir)
                && !is_link($candidate) && is_file($candidate)
            ) {
                $safe[] = $candidate;
            }
        }

        return $safe;
    }

    /** @return array<string, mixed> */
    private function readPhpArrayFile(string $filePath): array
    {
        if (is_link($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            throw InvalidPluginManifestException::forSource($filePath, 'Manifest file is missing or unreadable.');
        }
        $normPath = realpath($filePath);
        if ($normPath === false) {
            throw InvalidPluginManifestException::forSource($filePath, 'Unable to resolve real manifest file path.');
        }
        $cached = BoundedLruMap::get(self::$rawFileCache, $normPath);
        if (is_array($cached)) {
            return $cached;
        }
        RuntimeMemoryRegistry::register(self::class);
        $loaded = (static fn(string $f): mixed => include $f)($normPath);
        if (!is_array($loaded)) {
            throw InvalidPluginManifestException::forSource($filePath, 'Manifest must return a PHP array.');
        }
        BoundedLruMap::put(self::$rawFileCache, $normPath, $loaded, self::MAX_FILE_CACHE, self::class);

        return $loaded;
    }

    /** @param array<string, mixed> $data @return array{0: bool, 1: list<string>} */
    private function parseShortcodeConfig(array $data): array
    {
        $sc = $data['shortcode'] ?? null;
        if (is_bool($sc)) {
            return [$sc, self::normalizeStringList($data['shortcode_aliases'] ?? [], true)];
        }
        if (is_array($sc)) {
            $enabled = (bool) ($sc['enabled'] ?? true);
            $aliases = self::normalizeStringList($sc['aliases'] ?? ($data['shortcode_aliases'] ?? []), true);
            return [$enabled, $aliases];
        }

        return [
            (bool) ($data['shortcode_enabled'] ?? false),
            self::normalizeStringList($data['shortcode_aliases'] ?? [], true),
        ];
    }

    /** @return array{mode: string, ttl: int, vary_by: list<string>, tags: list<string>} */
    private function parseCachePolicy(mixed $raw): array
    {
        if (!is_array($raw)) {
            return ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []];
        }
        $mode = strtolower(trim((string) ($raw['mode'] ?? 'none')));
        $allowedModes = ['none', 'shared', 'role', 'capability', 'user'];

        return [
            'mode'    => in_array($mode, $allowedModes, true) ? $mode : 'none',
            'ttl'     => isset($raw['ttl']) && is_numeric($raw['ttl']) ? max(0, (int) $raw['ttl']) : 0,
            'vary_by' => self::normalizeStringList($raw['vary_by'] ?? [], true),
            'tags'    => self::normalizeStringList($raw['tags'] ?? [], true),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function parseParameters(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $paramKey => $spec) {
            if (is_string($paramKey) && preg_match(self::KEY_PATTERN, $paramKey) === 1 && is_array($spec)) {
                $out[$paramKey] = $spec;
            }
        }

        return $out;
    }

    /** @return array{styles: list<string>, scripts: list<string>, dependencies: list<string>} */
    private function parseAssets(mixed $raw): array
    {
        if (!is_array($raw)) {
            return ['styles' => [], 'scripts' => [], 'dependencies' => []];
        }

        return [
            'styles'       => self::normalizeStringList($raw['styles'] ?? ($raw['css'] ?? []), false),
            'scripts'      => self::normalizeStringList($raw['scripts'] ?? ($raw['js'] ?? []), false),
            'dependencies' => self::normalizeStringList($raw['dependencies'] ?? [], false),
        ];
    }

    private static function normalizeEditorArchetype(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'html', PluginManifest::ARCHETYPE_HTML => PluginManifest::ARCHETYPE_HTML,
            'structured', 'structured_params', PluginManifest::ARCHETYPE_STRUCTURED =>
                PluginManifest::ARCHETYPE_STRUCTURED,
            'dynamic', PluginManifest::ARCHETYPE_DYNAMIC => PluginManifest::ARCHETYPE_DYNAMIC,
            default => PluginManifest::ARCHETYPE_SYSTEM,
        };
    }

    private static function nonEmptyString(mixed $val, string $fallback): string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : $fallback;
    }

    /** @return list<string> */
    private static function normalizeStringList(mixed $raw, bool $lowercase): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $clean = $lowercase ? strtolower(trim($item)) : trim($item);
            if ($clean !== '' && !isset($seen[$clean])) {
                $seen[$clean] = true;
                $out[] = $clean;
            }
        }

        return $out;
    }
}
