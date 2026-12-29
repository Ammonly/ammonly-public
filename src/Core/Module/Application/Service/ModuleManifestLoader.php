<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Module\Domain\Contract\ExtensionManifestInterface;
use App\Core\Module\Domain\Exception\InvalidManifestException;
use App\Core\Module\Domain\Model\ArchetypeModuleManifest;
use App\Core\Module\Domain\Model\CrudModuleManifest;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Service responsible for discovering and loading real module manifests (`crud`, `dynamic`, `log`) from disk or arrays.
 */
final class ModuleManifestLoader implements ResettableCacheInterface
{
    private const string DEFAULT_VERSION = '1.0.0';
    private const string DEFAULT_ICON = 'bi bi-box';
    private const int MAX_MANIFEST_CACHE = 256;
    private const array ALLOWED_MODULE_TYPES = ['crud', 'dynamic', 'log'];

    /** @var array<string, array<string, mixed>> */
    private static array $fileCache = [];

    public static function resetMemoryState(): void
    {
        self::$fileCache = [];
    }

    /** @throws InvalidManifestException When file does not exist or structure is invalid. */
    public function loadFromFile(string $filePath): ExtensionManifestInterface
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new InvalidManifestException($filePath, 'Manifest file does not exist or is not readable.');
        }

        $normalizedPath = realpath($filePath) ?: $filePath;
        $data = BoundedLruMap::get(self::$fileCache, $normalizedPath);
        if (!is_array($data)) {
            $data = (static fn(string $f): mixed => include $f)($normalizedPath);
            if (is_array($data)) {
                BoundedLruMap::put(self::$fileCache, $normalizedPath, $data, self::MAX_MANIFEST_CACHE, self::class);
            }
        }

        if (!is_array($data)) {
            throw new InvalidManifestException($filePath, 'Manifest must return a PHP array.');
        }

        if (!is_string($data['pack'] ?? null) || trim($data['pack']) === '') {
            $data['pack'] = self::inferPackFromSource($normalizedPath) ?? ($data['pack'] ?? null);
        }

        return $this->loadFromArray($data, $filePath);
    }

    /**
     * Instantiates the appropriate module manifest value object from raw array data.
     *
     * @param array<string, mixed> $data Configuration array.
     * @param string $source Source description for error reporting.
     * @throws InvalidManifestException When required fields are missing or type is not a module type.
     */
    public function loadFromArray(array $data, string $source = 'array'): ExtensionManifestInterface
    {
        $name = (string) ($data['name'] ?? '');
        $label = (string) ($data['label'] ?? '');
        if ($name === '' || $label === '') {
            throw new InvalidManifestException($source, "Mandatory fields 'name' and 'label' are required.");
        }

        $type = strtolower((string) ($data['type'] ?? 'crud'));
        if (!in_array($type, self::ALLOWED_MODULE_TYPES, true)) {
            throw new InvalidManifestException(
                $source,
                sprintf(
                    "Unsupported module type '%s'. Templates and languages must be installed as CRUD records.",
                    $type
                )
            );
        }

        if (isset($data['archetype']) || isset($data['reference']) || isset($data['fields'])) {
            return $this->buildArchetypeManifest($name, $label, $data);
        }

        return $this->buildCrudManifest($name, $label, $data);
    }

    /** @return array<string, ExtensionManifestInterface> */
    public function discoverManifests(string $modulesRoot): array
    {
        if (!is_dir($modulesRoot)) {
            return [];
        }

        $manifestFiles = array_unique([
            ...(glob($modulesRoot . '/*/*/*/Config/module.php') ?: []),
            ...(glob($modulesRoot . '/*/*/Config/module.php') ?: []),
            ...(glob($modulesRoot . '/*/Config/module.php') ?: []),
        ]);
        natsort($manifestFiles);

        $manifests = [];
        foreach ($manifestFiles as $manifestFile) {
            try {
                $manifest = $this->loadFromFile($manifestFile);
                $manifests[$manifest->getName()] = $manifest;
            } catch (InvalidManifestException $e) {
                error_log($e->getMessage());
            }
        }

        return $manifests;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildCrudManifest(string $name, string $label, array $data): CrudModuleManifest
    {
        [$menu, $menuRoute, $menuIcon] = $this->resolveMenuInfo($name, $data);
        $tableName = self::optString($data['table_name'] ?? null);
        $defaultView = $this->resolveDefaultView($data['default_view'] ?? null, $data['type'] ?? '');
        $hasList = self::optBool($data['has_list'] ?? null, ($data['type'] ?? '') !== 'dynamic');
        $hasCalendar = self::optBool(
            $data['has_calendar'] ?? null,
            $name === 'calendar' || str_contains($name, 'calendar')
        );

        return new CrudModuleManifest(
            name: $name,
            label: $label,
            routeUrl: self::optString($data['route_url'] ?? null, $menuRoute),
            iconClass: self::optString($data['icon_class'] ?? null, $menuIcon),
            version: self::optString($data['version'] ?? null, self::DEFAULT_VERSION),
            id: $this->resolveId($data['id'] ?? null),
            tableName: $tableName,
            tableAlias: self::optString($data['table_alias'] ?? null),
            apiEndpoint: self::optString($data['api_endpoint'] ?? null),
            dependencies: array_values((array) ($data['dependencies'] ?? [])),
            allowedProfiles: array_values((array) ($data['allowed_profiles'] ?? ($data['profiles'] ?? []))),
            prefix: self::optNullableArray($data['prefix'] ?? null),
            menu: $menu,
            permissions: (array) ($data['permissions'] ?? []),
            settings: (array) ($data['settings'] ?? []),
            cron: array_values((array) ($data['cron'] ?? [])),
            type: (string) ($data['type'] ?? 'crud'),
            layoutVariants: $this->resolveLayoutVariants($data['layout_variants'] ?? null),
            parameterSchema: self::optArray($data['parameters'] ?? null),
            cachePolicy: $this->resolveCachePolicy($data['cache'] ?? null),
            guidedTour: self::optNullableArray($data['guided_tour'] ?? null),
            tier: $this->resolveTier($data['tier'] ?? null, $tableName),
            description: self::optString($data['description'] ?? null),
            defaultView: $defaultView,
            hasList: $hasList,
            hasGrid: self::optBool($data['has_grid'] ?? null, true),
            hasCalendar: $hasCalendar,
            hasKanban: self::optBool($data['has_kanban'] ?? null, false),
            hasTree: self::optBool($data['has_tree'] ?? null, false),
            actions: array_values((array) ($data['actions'] ?? [])),
            tierModules: $this->resolveTierModules($data['tier_modules'] ?? null),
            widgets: array_values(self::optArray($data['widgets'] ?? null)),
            requirements: self::optArray($data['requirements'] ?? null),
            isConfiguration: self::optBool($data['is_configuration'] ?? null, false),
            assets: self::optAssocArray($data['assets'] ?? ($data['assets_json'] ?? null)),
            uitypes: self::resolveUiTypes($data['uitypes'] ?? null),
            pack: self::optString($data['pack'] ?? null)
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: array<string, mixed>|null, 1: string, 2: string}
     */
    private function resolveMenuInfo(string $name, array $data): array
    {
        $menu = self::optNullableArray($data['menu'] ?? null);
        $defaultRoute = '/' . str_replace('_', '-', $name);
        $menuRoute = is_string($menu['route'] ?? null) ? $menu['route'] : $defaultRoute;
        $menuIcon = is_string($menu['icon'] ?? null) ? $menu['icon'] : self::DEFAULT_ICON;

        return [$menu, $menuRoute, $menuIcon];
    }

    private static function inferPackFromSource(string $path): ?string
    {
        $norm = str_replace('\\', '/', $path);

        return preg_match('#/Modules/[^/]+/([^/]+)/[^/]+/Config/module\.php$#', $norm, $m) === 1 ? $m[1] : null;
    }

    private static function optString(mixed $val, ?string $default = null): ?string
    {
        return is_string($val) && $val !== '' ? $val : $default;
    }

    /**
     * @param array<mixed> $default
     * @return array<mixed>
     */
    private static function optArray(mixed $val, array $default = []): array
    {
        return is_array($val) ? $val : $default;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function optNullableArray(mixed $val): ?array
    {
        return is_array($val) && $val !== [] ? $val : null;
    }

    /** @return array<string, mixed> */
    private static function optAssocArray(mixed $val): array
    {
        $parsed = is_string($val) && trim($val) !== '' ? json_decode($val, true) : $val;
        if (!is_array($parsed)) {
            return [];
        }
        $out = [];
        foreach ($parsed as $k => $v) {
            if (is_string($k) && $k !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private static function resolveUiTypes(mixed $raw): array
    {
        $out = [];
        foreach (self::optAssocArray($raw) as $name => $spec) {
            if (is_array($spec)) {
                $out[$name] = $spec;
            }
        }

        return $out;
    }

    private static function optBool(mixed $val, bool $default = false): bool
    {
        return isset($val) ? (bool) $val : $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildArchetypeManifest(string $name, string $label, array $data): ArchetypeModuleManifest
    {
        $tableName = self::optString($data['table_name'] ?? null);
        $sections = array_values(self::optArray($data['sections'] ?? null));
        $filters = array_values(self::optArray($data['filters'] ?? null));

        return new ArchetypeModuleManifest(
            name: $name,
            label: $label,
            archetype: self::optString($data['archetype'] ?? null, 'crud'),
            referenceModule: self::optString($data['reference'] ?? null),
            declaredFields: self::optArray($data['fields'] ?? null),
            declaredSections: $sections,
            declaredFilters: $filters,
            routeUrl: self::optString($data['route_url'] ?? null),
            iconClass: self::optString($data['icon_class'] ?? null, self::DEFAULT_ICON),
            version: self::optString($data['version'] ?? null, self::DEFAULT_VERSION),
            id: $this->resolveId($data['id'] ?? null),
            tableName: $tableName,
            tableAlias: self::optString($data['table_alias'] ?? null),
            apiEndpoint: self::optString($data['api_endpoint'] ?? null),
            dependencies: array_values((array) ($data['dependencies'] ?? [])),
            allowedProfiles: array_values((array) ($data['allowed_profiles'] ?? ($data['profiles'] ?? []))),
            prefix: self::optNullableArray($data['prefix'] ?? null),
            menu: self::optNullableArray($data['menu'] ?? null),
            permissions: (array) ($data['permissions'] ?? []),
            settings: (array) ($data['settings'] ?? []),
            cron: array_values((array) ($data['cron'] ?? [])),
            layoutVariants: $this->resolveLayoutVariants($data['layout_variants'] ?? null),
            parameterSchema: self::optArray($data['parameters'] ?? null),
            cachePolicy: $this->resolveCachePolicy($data['cache'] ?? null),
            guidedTour: self::optNullableArray($data['guided_tour'] ?? null),
            tier: $this->resolveTier($data['tier'] ?? null, $tableName),
            isSchemaLess: $this->resolveIsSchemaLess($data),
            tierModules: $this->resolveTierModules($data['tier_modules'] ?? null),
            defaultView: $this->resolveDefaultView($data['default_view'] ?? null, $data['type'] ?? ''),
            hasList: self::optBool($data['has_list'] ?? null, true),
            hasGrid: self::optBool($data['has_grid'] ?? null, true),
            hasTree: self::optBool($data['has_tree'] ?? null, false),
            hasCalendar: self::optBool($data['has_calendar'] ?? null, false),
            hasKanban: self::optBool($data['has_kanban'] ?? null, false),
            widgets: array_values(self::optArray($data['widgets'] ?? null)),
            requirements: self::optArray($data['requirements'] ?? null),
            isConfiguration: self::optBool($data['is_configuration'] ?? null, false),
            assets: self::optAssocArray($data['assets'] ?? ($data['assets_json'] ?? null)),
            uitypes: self::resolveUiTypes($data['uitypes'] ?? null),
            pack: self::optString($data['pack'] ?? null)
        );
    }

    /**
     * @return array<string, string>
     */
    private function resolveTierModules(mixed $rawTierModules): array
    {
        if (!is_array($rawTierModules)) {
            return [];
        }
        $normalized = [];
        foreach ($rawTierModules as $tierKey => $moduleKey) {
            if (is_string($tierKey) && is_string($moduleKey) && $tierKey !== '' && $moduleKey !== '') {
                $normalized[strtolower(trim($tierKey))] = trim($moduleKey);
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveIsSchemaLess(array $data): ?bool
    {
        if (isset($data['schema_less'])) {
            return (bool) $data['schema_less'];
        }
        if (isset($data['is_schemaless'])) {
            return (bool) $data['is_schemaless'];
        }
        $type = $data['type'] ?? ($data['archetype'] ?? 'crud');

        return $type === 'dynamic' ? true : null;
    }

    private function resolveId(mixed $rawId): ?int
    {
        if (is_int($rawId)) {
            return $rawId;
        }

        return is_numeric($rawId) ? (int) $rawId : null;
    }

    private function resolveTier(mixed $rawTier, ?string $tableName): string
    {
        if (is_string($rawTier) && $rawTier !== '') {
            return $rawTier;
        }
        $table = (string) $tableName;
        if ($table !== '') {
            $prefix = TierRegistry::extractTablePrefix($table);
            $desc = $prefix !== null ? TierRegistry::findByPrefix($prefix) : null;
            if ($desc !== null) {
                return $desc->name;
            }
        }

        return 'workspace';
    }

    private function resolveDefaultView(mixed $rawView, mixed $type): string
    {
        if (is_string($rawView) && $rawView !== '') {
            return $rawView;
        }

        return $type === 'dynamic' ? 'grid' : 'list';
    }

    /** @return list<string> */
    private function resolveLayoutVariants(mixed $rawVariants): array
    {
        return isset($rawVariants) && is_array($rawVariants) ? array_values($rawVariants) : ['default'];
    }

    /** @return array{mode: string, ttl: int, tags: list<string>} */
    private function resolveCachePolicy(mixed $rawCache): array
    {
        $default = ['mode' => 'none', 'ttl' => 0, 'tags' => []];

        return isset($rawCache) && is_array($rawCache) ? array_merge($default, $rawCache) : $default;
    }
}
