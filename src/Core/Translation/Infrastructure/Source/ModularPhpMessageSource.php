<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Source;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use Yiisoft\Translator\MessageReaderInterface;

/**
 * High-performance file-based modular translation reader with OPcache compilation and multi-step fallback chains.
 *
 * Resolves translations from user overrides (`storage/translations/overrides`), module directories,
 * and global translation catalogs with multi-stage fallback chains
 * and optional single-file compiled OPcache persistence (`storage/cache/translations`).
 *
 * @package App\Core\Translation\Infrastructure\Source
 */
final class ModularPhpMessageSource implements MessageReaderInterface
{
    /** @var array<string, array<string, array<string, string>>> In-memory category messages cache. */
    private array $memoryCache = [];
    private readonly SafeTranslationFileStorage $fileStorage;

    /** @var array<string, string> Category alias mappings. */
    public const array CATEGORY_ALIASES = [
        'message' => 'msg',
        'messages' => 'msg',
        'engine' => 'app',
        'auth' => 'app',
        'dashboard' => 'app',
        'filter' => 'app',
        'section' => 'app',
        'general' => 'app',
        'cron' => 'app',
        'project' => 'projects',
        'gantt' => 'projects',
        'uitype' => 'field',
    ];

    /**
     * ModularPhpMessageSource constructor.
     *
     * @param string                          $globalTranslationsDir Directory path for global application translations.
     * @param string                          $overridesDir          Directory path for user instance overrides.
     * @param string                          $modulesBasePath       Base directory path for domain modules.
     * @param SafeTranslationFileStorage|null $fileStorage           Safe translation file storage adapter.
     * @param string                          $compiledCacheDir      Optional directory for compiled OPcache catalogs.
     * @param array<string, string>           $fallbackMap           Optional locale fallback map.
     */
    public function __construct(
        private readonly string $globalTranslationsDir,
        private readonly string $overridesDir = '',
        private readonly string $modulesBasePath = '',
        ?SafeTranslationFileStorage $fileStorage = null,
        private readonly string $compiledCacheDir = '',
        private readonly array $fallbackMap = [],
    ) {
        $this->fileStorage = $fileStorage ?? new SafeTranslationFileStorage();
    }

    /**
     * {@inheritdoc}
     */
    public function getMessage(string $id, string $category, string $locale, array $parameters = []): ?string
    {
        $resolved = $this->resolveRawMessage($id, $category, $locale);
        if ($resolved !== null) {
            return $this->formatMessage($resolved, $parameters);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function formatMessage(string $message, array $parameters): string
    {
        if ($parameters === []) {
            return $message;
        }

        $replace = [];
        foreach ($parameters as $key => $val) {
            if (!is_scalar($val) && $val !== null) {
                continue;
            }
            $keyStr = (string) $key;
            $valStr = (string) $val;
            $firstChar = $keyStr[0] ?? '';
            if ($firstChar === "\x7b" || $firstChar === ':' || $firstChar === '%') {
                $replace[$keyStr] = $valStr;
                continue;
            }
            $replace['{' . $keyStr . '}'] = $valStr;
            $replace[':' . $keyStr] = $valStr;
        }

        return strtr($message, $replace);
    }

    /** @return array<string, array{message: string}> */
    public function getMessages(string $category, string $locale): array
    {
        $catalog = $this->loadCategoryMessages(
            strtolower(trim($category)),
            TranslationSecurityValidator::normalizeLocale($locale)
        );
        $formatted = [];
        foreach ($catalog as $key => $message) {
            $formatted[$key] = ['message' => $message];
        }

        return $formatted;
    }

    /** @return list<string> */
    public function getFallbackChain(string $locale): array
    {
        $current = TranslationSecurityValidator::normalizeLocale($locale);
        if ($current === '') {
            return ['en'];
        }
        [$chain, $visited] = [[], []];

        while ($current !== '' && !isset($visited[$current])) {
            $visited[$current] = true;
            $chain[] = $current;

            $mapped = $this->fallbackMap[$current] ?? $this->fallbackMap[strtolower($current)] ?? null;
            if ($mapped !== null) {
                $current = TranslationSecurityValidator::normalizeLocale($mapped);
                continue;
            }

            if (str_contains($current, '_')) {
                $baseLang = strtolower(explode('_', $current, 2)[0]);
                if ($baseLang !== '' && !isset($visited[$baseLang])) {
                    $current = $baseLang;
                    continue;
                }
            }

            break;
        }

        if (!isset($visited['en'])) {
            $chain[] = 'en';
        }

        return $chain;
    }

    /**
     * Resolves raw translation string using category, alias, case and multi-step fallback chain.
     */
    private function resolveRawMessage(string $id, string $category, string $locale): ?string
    {
        $normalizedCat = strtolower(trim($category));
        $categoriesToTry = [$normalizedCat];
        if (isset(self::CATEGORY_ALIASES[$normalizedCat])) {
            $categoriesToTry[] = self::CATEGORY_ALIASES[$normalizedCat];
        }
        if ($normalizedCat !== 'app') {
            $categoriesToTry[] = 'app';
        }

        foreach ($this->getFallbackChain($locale) as $candidateLocale) {
            $found = $this->lookupAcrossCategories($id, $categoriesToTry, $candidateLocale);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param list<string> $categoriesToTry
     */
    private function lookupAcrossCategories(string $id, array $categoriesToTry, string $locale): ?string
    {
        foreach ($categoriesToTry as $cat) {
            $found = $this->lookupInCatalog($id, $cat, $locale);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Searches loaded catalog for key with direct, lowercase, and capitalized variations.
     */
    private function lookupInCatalog(string $id, string $category, string $locale): ?string
    {
        $catalog = $this->loadCategoryMessages($category, $locale);

        foreach ([$id, strtolower($id), ucfirst($id)] as $key) {
            if (isset($catalog[$key])) {
                return $catalog[$key];
            }
        }

        return null;
    }

    /**
     * Loads and merges translation catalogs for a category and locale from compiled OPcache, overrides, modules,
     * and global directories safely.
     *
     * @return array<string, string>
     */
    private function loadCategoryMessages(string $category, string $locale): array
    {
        if (
            !TranslationSecurityValidator::isValidCategory($category)
            || !TranslationSecurityValidator::isValidLocale($locale)
        ) {
            return [];
        }

        if (isset($this->memoryCache[$locale][$category])) {
            return $this->memoryCache[$locale][$category];
        }

        $compiled = $this->compiledCacheDir !== ''
            ? $this->fileStorage->loadCompiledCache($this->compiledCacheDir, $locale, $category)
            : null;

        if ($compiled === null) {
            $compiled = $this->buildEnrichedCatalog($category, $locale);
            if ($this->compiledCacheDir !== '' && $compiled !== []) {
                $this->fileStorage->writeCompiledCache($this->compiledCacheDir, $locale, $category, $compiled);
            }
        }

        return $this->memoryCache[$locale][$category] = $compiled;
    }

    /**
     * @return array<string, string>
     */
    private function buildEnrichedCatalog(string $category, string $locale): array
    {
        $merged = $this->loadRawCatalog($category, $locale);

        if ($locale !== 'en') {
            $enCatalog = $this->loadRawCatalog($category, 'en');
            foreach ($enCatalog as $enKey => $enVal) {
                $strKey = (string) $enKey;
                if (isset($merged[$strKey]) && $enVal !== '') {
                    $merged[$enVal] ??= $merged[$strKey];
                    $merged[strtolower($enVal)] ??= $merged[$strKey];
                }
            }
        }

        foreach ($merged as $k => $val) {
            $lowerKey = strtolower((string) $k);
            $merged[$lowerKey] ??= $val;
            $merged[str_replace(' ', '_', $lowerKey)] ??= $val;
            $merged[str_replace('_', ' ', $lowerKey)] ??= $val;
        }

        return $merged;
    }

    /** @return array<string, string> */
    private function loadRawCatalog(string $category, string $locale): array
    {
        $merged = $this->fileStorage->loadCatalog($this->globalTranslationsDir, $locale, $category);

        foreach ($this->discoverModuleTranslationFiles($category, $locale) as $mFile) {
            $baseDir = dirname($mFile, 2);
            $merged = array_replace($merged, $this->fileStorage->loadCatalog($baseDir, $locale, $category));
        }
        foreach ($this->discoverExtensionGlobalTranslationDirs() as $extTransDir) {
            $merged = array_replace($merged, $this->fileStorage->loadCatalog($extTransDir, $locale, $category));
        }

        if ($this->overridesDir !== '') {
            $merged = array_replace(
                $merged,
                $this->fileStorage->loadCatalog($this->overridesDir, $locale, $category)
            );
        }

        return $merged;
    }

    /** @return list<string> */
    private function discoverExtensionGlobalTranslationDirs(): array
    {
        $projectRoot = $this->resolveProjectRootForExtensions();
        if ($projectRoot === '') {
            return [];
        }
        $dirs = [];
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($projectRoot) as $extDir) {
            foreach (['/resources/translations', '/overlay/resources/translations'] as $rel) {
                if (!is_link($extDir . $rel) && is_dir($extDir . $rel)) {
                    $dirs[] = $extDir . $rel;
                }
            }
        }

        return $dirs;
    }

    private function resolveProjectRootForExtensions(): string
    {
        if ($this->modulesBasePath !== '' && is_dir($this->modulesBasePath)) {
            return dirname($this->modulesBasePath, 2);
        }
        if ($this->globalTranslationsDir !== '' && is_dir($this->globalTranslationsDir)) {
            return dirname($this->globalTranslationsDir, 2);
        }

        return '';
    }

    /** @return list<string> */
    private function discoverModuleTranslationFiles(string $category, string $locale): array
    {
        if (
            $this->modulesBasePath === ''
            || !is_dir($this->modulesBasePath)
            || !TranslationSecurityValidator::isValidCategory($category)
            || !TranslationSecurityValidator::isValidLocale($locale)
        ) {
            return [];
        }

        $tail = "/Resources/translations/{$locale}/{$category}.php";
        $files = [
            ...(glob("{$this->modulesBasePath}/*/*/*{$tail}") ?: []),
            ...(glob("{$this->modulesBasePath}/*/*{$tail}") ?: []),
            ...(glob("{$this->modulesBasePath}/*{$tail}") ?: []),
        ];
        $projectRoot = dirname($this->modulesBasePath, 2);
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($projectRoot) as $extDir) {
            foreach (['/src/Modules', '/overlay/Modules', '/Modules'] as $modSub) {
                array_push(
                    $files,
                    ...(glob($extDir . $modSub . '/*/*/*' . $tail) ?: []),
                    ...(glob($extDir . $modSub . '/*/*' . $tail) ?: []),
                    ...(glob($extDir . $modSub . '/*' . $tail) ?: []),
                );
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Invalidates in-memory and compiled catalog cache for all or specific category and locale.
     */
    public function invalidateCache(?string $category = null, ?string $locale = null): void
    {
        if ($category === null && $locale === null) {
            $this->memoryCache = [];
            return;
        }

        if ($locale !== null && $category !== null) {
            unset($this->memoryCache[$locale][$category]);
            if ($this->compiledCacheDir !== '') {
                $this->fileStorage->deleteCompiledCache($this->compiledCacheDir, $locale, $category);
            }
            return;
        }

        if ($locale !== null) {
            unset($this->memoryCache[$locale]);
        }
    }
}
