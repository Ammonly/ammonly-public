<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Domain\Repository\LanguageLookupRepositoryInterface;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageLookupRepository;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use PDO;

/**
 * Service for querying translation catalogs, language messages, statistics and categories.
 *
 * @package App\Core\Translation\Application\Service
 */
final class LanguageTranslationQueryService
{
    private const int DEFAULT_PER_PAGE = 50;
    private const int MAX_PER_PAGE = 200;

    private readonly string $tablePrefix;
    private readonly string $translationsDir;
    private readonly string $overridesDir;
    private readonly string $modulesBasePath;
    private readonly SafeTranslationFileStorage $fileStorage;
    private readonly LanguageLookupRepositoryInterface $languageLookupRepository;

    public function __construct(
        PDO|LanguageLookupRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?string $translationsDir = null,
        ?string $overridesDir = null,
        ?string $modulesBasePath = null,
        ?SafeTranslationFileStorage $fileStorage = null,
        ?TierStoragePathResolverInterface $tierStorageResolver = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->languageLookupRepository = $pdo instanceof PDO
            ? new SqlLanguageLookupRepository($pdo, $this->tablePrefix)
            : $pdo;
        $root = dirname(__DIR__, 5);
        $resolver = $tierStorageResolver ?? new TierStoragePathResolver();

        $this->translationsDir = $translationsDir ?? $root . '/resources/translations';
        $this->overridesDir = $overridesDir ?? $resolver->getTranslationOverridesPath($root);
        $this->modulesBasePath = $modulesBasePath ?? $root . '/src/Modules';
        $this->fileStorage = $fileStorage ?? new SafeTranslationFileStorage();
    }

    public function findLanguage(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        return $this->languageLookupRepository->findLanguageRow($id);
    }

    public function findSource(int $id): ?array
    {
        foreach ($this->fetchCategories() as $cat) {
            $enCatalog = $this->loadCatalog($cat, 'en');
            foreach ($enCatalog as $key => $msg) {
                $strKey = (string) $key;
                if ($this->generateSourceId($cat, $strKey) === $id) {
                    return [
                        'id'              => $id,
                        'category'        => $cat,
                        'message_key'     => $strKey,
                        'default_message' => (string) $msg,
                    ];
                }
            }
        }

        return null;
    }

    public function keyExists(string $category, string $key): bool
    {
        if (!TranslationSecurityValidator::isValidCategory($category)) {
            return false;
        }

        $en = $this->loadCatalog($category, 'en');
        if (isset($en[$key])) {
            return true;
        }

        return isset($this->loadCatalog($category, 'pl')[$key]);
    }

    public function calculateLanguageStats(string $code): array
    {
        TranslationSecurityValidator::assertValidLocale($code);
        $total = 0;
        $translated = 0;

        foreach ($this->fetchCategories() as $cat) {
            $enCatalog = $this->loadCatalog($cat, 'en');
            $targetCatalog = $this->loadCatalog($cat, $code);

            foreach ($enCatalog as $key => $defaultMsg) {
                $total++;
                $val = ($code === 'en')
                    ? (string) $defaultMsg
                    : (string) ($targetCatalog[(string) $key] ?? $targetCatalog[$key] ?? '');
                if (trim($val) !== '') {
                    $translated++;
                }
            }
        }

        $percentage = $total > 0 ? round(($translated / $total) * 100, 1) : 0.0;

        return [
            'total_keys'      => $total,
            'translated_keys' => $translated,
            'percentage'      => $percentage,
        ];
    }

    public function fetchCategories(): array
    {
        $cats = [];
        $paths = [
            "{$this->translationsDir}/en/*.php",
            "{$this->translationsDir}/pl/*.php",
            "{$this->overridesDir}/*/*.php",
            "{$this->modulesBasePath}/*/*/*/Resources/translations/*/*.php",
            "{$this->modulesBasePath}/*/*/Resources/translations/*/*.php",
            "{$this->modulesBasePath}/*/Resources/translations/*/*.php",
        ];

        foreach ($paths as $pattern) {
            $files = glob($pattern) ?: [];
            foreach ($files as $file) {
                $base = basename($file, '.php');
                if (preg_match('/_part\d+$/', $base) === 1) {
                    continue;
                }
                if (TranslationSecurityValidator::isValidCategory($base)) {
                    $cats[$base] = true;
                }
            }
        }

        foreach (['action', 'app', 'calendar', 'field', 'filter', 'menu', 'module', 'msg', 'picklist'] as $d) {
            $cats[$d] = true;
        }
        $result = array_keys($cats);
        sort($result);

        return $result;
    }

    public function fetchTranslationList(array $lang, array $params): array
    {
        $code = (string) $lang['code'];
        TranslationSecurityValidator::assertValidLocale($code);

        $q = strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        $rawCat = trim((string) ($params['category'] ?? ''));
        $selectedCat = TranslationSecurityValidator::isValidCategory($rawCat) ? $rawCat : '';
        $status = strtolower(trim((string) ($params['status'] ?? 'all')));
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(
            self::MAX_PER_PAGE,
            max(10, (int) ($params['limit'] ?? $params['per_page'] ?? self::DEFAULT_PER_PAGE))
        );
        $sortBy = strtolower(trim((string) ($params['sort'] ?? $params['sort_by'] ?? 'category')));
        $sortDir = strtoupper(trim((string) ($params['dir'] ?? $params['sort_order'] ?? 'ASC'))) === 'DESC'
            ? 'DESC'
            : 'ASC';

        $categories = $this->fetchCategories();
        $catsToScan = $selectedCat !== '' ? [$selectedCat] : $categories;

        $allItems = [];
        foreach ($catsToScan as $cat) {
            $enCatalog = $this->loadCatalog($cat, 'en');
            $targetCatalog = $this->loadCatalog($cat, $code);
            $overrides = $this->loadOverrideCatalog($cat, $code);

            foreach ($enCatalog as $key => $defaultMsg) {
                $strKey = (string) $key;
                $targetMsg = (string) ($targetCatalog[$strKey] ?? $targetCatalog[$key] ?? '');
                $isCustom = isset($overrides[$strKey]) || isset($overrides[$key]);
                $item = $this->buildItem($cat, $strKey, (string) $defaultMsg, $targetMsg, $code, $isCustom);

                if ($this->matchesFilter($item, $q, $status)) {
                    $allItems[] = $item;
                }
            }
        }

        $this->sortItems($allItems, $sortBy, $sortDir);
        $totalItems = count($allItems);
        $offset = ($page - 1) * $perPage;

        return [
            'success'    => true,
            'language'   => $lang,
            'items'      => array_slice($allItems, $offset, $perPage),
            'pagination' => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'limit'        => $perPage,
                'total_items'  => $totalItems,
                'total_pages'  => max(1, (int) ceil($totalItems / $perPage)),
                'sort'         => $sortBy,
                'dir'          => $sortDir,
            ],
            'stats'      => $this->calculateLanguageStats($code),
            'categories' => $categories,
        ];
    }

    private function buildItem(
        string $cat,
        string $key,
        string $defaultMsg,
        string $targetMsg,
        string $code,
        bool $isCustom
    ): array {
        $fallbackTrans = $code === 'en' ? $defaultMsg : '';
        $activeTrans = $targetMsg !== '' ? $targetMsg : $fallbackTrans;
        $isTranslated = trim($activeTrans) !== '';

        return [
            'source_id'          => $this->generateSourceId($cat, $key),
            'category'           => $cat,
            'message_key'        => $key,
            'default_message'    => $defaultMsg,
            'en_message'         => $defaultMsg,
            'description'        => null,
            'message_id'         => null,
            'translation'        => $activeTrans,
            'active_translation' => $activeTrans,
            'has_translation'    => $isTranslated ? 1 : 0,
            'is_translated'      => $isTranslated,
            'is_custom'          => $isCustom,
        ];
    }

    private function sortItems(array &$items, string $sortBy, string $dir): void
    {
        usort($items, static function (array $a, array $b) use ($sortBy, $dir): int {
            $cmp = match ($sortBy) {
                'name', 'key', 'message_key' => strcasecmp((string) $a['message_key'], (string) $b['message_key']),
                'default_message', 'en', 'original' => strcasecmp(
                    (string) $a['default_message'],
                    (string) $b['default_message']
                ),
                'translation', 'target' => strcasecmp((string) $a['translation'], (string) $b['translation']),
                default => [$a['category'], $a['message_key']] <=> [$b['category'], $b['message_key']],
            };
            if ($cmp === 0) {
                $cmp = [$a['category'], $a['message_key']] <=> [$b['category'], $b['message_key']];
            }

            return $dir === 'DESC' ? -$cmp : $cmp;
        });
    }

    private function matchesFilter(array $item, string $q, string $status): bool
    {
        $mismatch = ($status === 'translated' && !$item['is_translated'])
            || ($status === 'missing' && $item['is_translated']);
        if ($mismatch) {
            return false;
        }

        return $q === '' || str_contains(
            strtolower($item['message_key'] . ' ' . $item['default_message'] . ' ' . $item['translation']),
            $q
        );
    }

    public function generateSourceId(string $category, string $key): int
    {
        return crc32("{$category}:{$key}") & 0x7FFFFFFF;
    }

    public function loadCatalog(string $category, string $locale): array
    {
        $merged = $this->fileStorage->loadCatalog($this->translationsDir, $locale, $category);

        foreach ($this->findModuleFiles($category, $locale) as $mFile) {
            $baseDir = dirname($mFile, 2);
            $merged = array_replace($merged, $this->fileStorage->loadCatalog($baseDir, $locale, $category));
        }

        return array_replace($merged, $this->loadOverrideCatalog($category, $locale));
    }

    public function loadOverrideCatalog(string $category, string $locale): array
    {
        return $this->fileStorage->loadCatalog($this->overridesDir, $locale, $category);
    }

    private function findModuleFiles(string $category, string $locale): array
    {
        if (!is_dir($this->modulesBasePath)) {
            return [];
        }

        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        $f0 = glob("{$this->modulesBasePath}/*/*/*/Resources/translations/{$locale}/{$category}.php") ?: [];
        $f1 = glob("{$this->modulesBasePath}/*/*/Resources/translations/{$locale}/{$category}.php") ?: [];
        $f2 = glob("{$this->modulesBasePath}/*/Resources/translations/{$locale}/{$category}.php") ?: [];

        return array_values(array_unique([...$f0, ...$f1, ...$f2]));
    }

    public static function clearFileCache(): void
    {
        SafeTranslationFileStorage::clearFileCache();
    }
}
