<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Module\Domain\Contract\ExtensionManifestInterface;
use App\Core\Module\Domain\Contract\LanguagePackageManifestInterface;
use App\Core\Module\Domain\Exception\InvalidManifestException;
use App\Core\Module\Domain\Model\LanguagePackageManifest;
use App\Core\Module\Domain\Model\TemplatePackageManifest;

/**
 * Discovers and parses declarative extension packages (`resources/packages/{templates,languages}/<slug>/package.php`)
 * as well as runtime package installation descriptors, delegating module manifests to `ModuleManifestLoader`.
 */
final class ExtensionPackageCatalogLoader implements ResettableCacheInterface
{
    private const string DEFAULT_VERSION = '1.0.0';
    private const int MAX_PACKAGE_CACHE = 128;

    /** @var array<string, array<string, mixed>> */
    private static array $fileCache = [];

    public function __construct(
        private readonly ModuleManifestLoader $moduleManifestLoader = new ModuleManifestLoader(),
    ) {
    }

    public static function resetMemoryState(): void
    {
        self::$fileCache = [];
    }

    /**
     * Loads a package or module manifest from a PHP descriptor file.
     *
     * @throws InvalidManifestException When file is unreadable or invalid.
     */
    public function loadFromFile(string $filePath): ExtensionManifestInterface
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new InvalidManifestException($filePath, 'Package descriptor file does not exist or is unreadable.');
        }

        $normalizedPath = realpath($filePath) ?: $filePath;
        $data = BoundedLruMap::get(self::$fileCache, $normalizedPath);
        if (!is_array($data)) {
            $data = (static fn(string $f): mixed => include $f)($normalizedPath);
            if (is_array($data)) {
                BoundedLruMap::put(self::$fileCache, $normalizedPath, $data, self::MAX_PACKAGE_CACHE, self::class);
            }
        }

        if (!is_array($data)) {
            throw new InvalidManifestException($filePath, 'Package descriptor must return a PHP array.');
        }

        return $this->loadFromArray($data, $filePath);
    }

    /**
     * Builds a package or module manifest from an associative configuration array.
     *
     * @param array<string, mixed> $data
     * @throws InvalidManifestException When mandatory fields are missing.
     */
    public function loadFromArray(array $data, string $source = 'array'): ExtensionManifestInterface
    {
        $name = trim((string) ($data['name'] ?? ''));
        $label = trim((string) ($data['label'] ?? ''));
        if ($name === '' || $label === '') {
            throw new InvalidManifestException($source, "Mandatory fields 'name' and 'label' are required.");
        }

        $type = strtolower(trim((string) ($data['type'] ?? 'crud')));
        if ($type === 'language') {
            return $this->buildLanguagePackage($name, $label, $data);
        }
        if ($type === 'template' || $type === 'layout') {
            return $this->buildTemplatePackage($name, $label, $data);
        }

        return $this->moduleManifestLoader->loadFromArray($data, $source);
    }

    /**
     * Discovers all declarative template and language record packages under `resources/packages`
     * (or a direct `templates` / `languages` subdirectory).
     *
     * @return array<string, ExtensionManifestInterface>
     */
    public function discoverPackages(string $packagesRoot): array
    {
        if (!is_dir($packagesRoot)) {
            return [];
        }

        $rootClean = rtrim(str_replace('\\', '/', $packagesRoot), '/');
        $files = array_unique([
            ...(glob($rootClean . '/templates/*/package.php') ?: []),
            ...(glob($rootClean . '/languages/*/package.php') ?: []),
            ...(glob($rootClean . '/*/package.php') ?: []),
        ]);
        natsort($files);

        $manifests = [];
        foreach ($files as $file) {
            try {
                $manifest = $this->loadFromFile($file);
                $manifests[$manifest->getName()] = $manifest;
            } catch (InvalidManifestException $e) {
                error_log($e->getMessage());
            }
        }

        uasort($manifests, static function (ExtensionManifestInterface $a, ExtensionManifestInterface $b): int {
            if ($a instanceof LanguagePackageManifestInterface && $b instanceof LanguagePackageManifestInterface) {
                return ($a->getSortOrder() <=> $b->getSortOrder()) ?: strcmp($a->getName(), $b->getName());
            }

            return strcmp($a->getType(), $b->getType()) ?: strcmp($a->getName(), $b->getName());
        });

        return $manifests;
    }

    /**
     * Discovers both registered modules (`src/Modules`) and record packages (`resources/packages`).
     *
     * @return array<string, ExtensionManifestInterface>
     */
    public function discoverAllExtensions(string $modulesRoot, string $packagesRoot): array
    {
        $modules = is_dir($modulesRoot) ? $this->moduleManifestLoader->discoverManifests($modulesRoot) : [];
        $packages = is_dir($packagesRoot) ? $this->discoverPackages($packagesRoot) : [];

        return [...$modules, ...$packages];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildLanguagePackage(string $name, string $label, array $data): LanguagePackageManifest
    {
        $rawCode = trim((string) ($data['code'] ?? ''));
        $languageCode = $rawCode !== '' ? $rawCode : substr($name, -2);
        $locale = trim((string) ($data['locale'] ?? ($languageCode . '_' . strtoupper($languageCode))));
        $direction = in_array($data['direction'] ?? '', ['ltr', 'rtl'], true) ? (string) $data['direction'] : 'ltr';
        $nativeName = isset($data['native_name']) && is_string($data['native_name']) ? $data['native_name'] : null;
        $flagIcon = trim((string) ($data['flag_icon'] ?? 'bi bi-flag'));
        $translationsPath = trim((string) ($data['translations_path'] ?? ('resources/translations/' . $languageCode)));
        $recordId = isset($data['record_id']) && is_numeric($data['record_id']) ? (int) $data['record_id'] : null;

        return new LanguagePackageManifest(
            name: $name,
            label: $label,
            languageCode: $languageCode,
            locale: $locale,
            nativeName: $nativeName,
            direction: $direction,
            flagIcon: $flagIcon !== '' ? $flagIcon : 'bi bi-flag',
            translationsPath: $translationsPath,
            version: (string) ($data['version'] ?? self::DEFAULT_VERSION),
            isActive: !array_key_exists('is_active', $data) || (bool) $data['is_active'],
            isDefault: !empty($data['is_default']),
            sortOrder: isset($data['sort_order']) && is_numeric($data['sort_order']) ? (int) $data['sort_order'] : 50,
            recordId: $recordId,
            associations: $this->normalizeAssociations($data['associations'] ?? [], $languageCode),
            dependencies: array_values(array_map('strval', (array) ($data['dependencies'] ?? []))),
            allowedProfiles: array_values(array_map(
                'strval',
                (array) ($data['allowed_profiles'] ?? ($data['profiles'] ?? []))
            )),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function buildTemplatePackage(string $name, string $label, array $data): TemplatePackageManifest
    {
        /** @var array{css?: list<string>, js?: list<string>} $assets */
        $assets = is_array($data['assets'] ?? null) ? $data['assets'] : [];
        /** @var list<array{id?: int, theme_name?: string, position_code: string, display_name?: string}> $positions */
        $positions = is_array($data['positions'] ?? null) ? array_values($data['positions']) : [];
        /**
         * @var list<array{id?: int, position_id: int, block_class: string, sort_order?: int, is_active?: int}> $assigns
         */
        $assigns = is_array($data['assignments'] ?? null) ? array_values($data['assignments']) : [];
        /** @var list<array<string, mixed>> $viewTemplates */
        $viewTemplates = is_array($data['view_templates'] ?? null) ? array_values($data['view_templates']) : [];

        return new TemplatePackageManifest(
            name: $name,
            label: $label,
            themeName: (string) ($data['theme_name'] ?? $name),
            version: (string) ($data['version'] ?? self::DEFAULT_VERSION),
            assets: $assets,
            regions: array_values(array_map('strval', (array) ($data['regions'] ?? []))),
            positions: $positions,
            assignments: $assigns,
            viewTemplates: $viewTemplates,
            dependencies: array_values(array_map('strval', (array) ($data['dependencies'] ?? []))),
            allowedProfiles: array_values(array_map(
                'strval',
                (array) ($data['allowed_profiles'] ?? ($data['profiles'] ?? []))
            )),
        );
    }

    /**
     * @return list<array{context: string, entity_id: int, language_code: string, association_key: string}>
     */
    private function normalizeAssociations(mixed $raw, string $defaultLang): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $normalized = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $context = trim((string) ($item['context'] ?? ''));
            $entityId = (int) ($item['entity_id'] ?? 0);
            $assocKey = trim((string) ($item['association_key'] ?? ''));
            if ($context === '' || $entityId <= 0 || $assocKey === '') {
                continue;
            }
            $normalized[] = [
                'context' => $context,
                'entity_id' => $entityId,
                'language_code' => trim((string) ($item['language_code'] ?? $defaultLang)) ?: $defaultLang,
                'association_key' => $assocKey,
            ];
        }

        return $normalized;
    }
}
