<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use InvalidArgumentException;
use PDO;

/**
 * Application facade orchestrating active languages lookup and multi-casing translation catalog hydration
 * so `TranslationApiController` holds zero persistence or repository contracts in Presentation.
 *
 * @package App\Core\Translation\Application\Service
 */
final readonly class TranslationCatalogApiService
{
    private string $translationsDir;
    private string $overridesDir;
    private SafeTranslationFileStorage $fileStorage;

    public function __construct(
        private LanguageRepositoryInterface $languageRepository,
        ?string $translationsDir = null,
        ?string $overridesDir = null,
        ?SafeTranslationFileStorage $fileStorage = null,
        ?TierStoragePathResolverInterface $tierStorageResolver = null,
    ) {
        $root = dirname(__DIR__, 5);
        $resolver = $tierStorageResolver ?? new TierStoragePathResolver();
        $this->translationsDir = $translationsDir ?? $root . '/resources/translations';
        $this->overridesDir = $overridesDir ?? $resolver->getTranslationOverridesPath($root);
        $this->fileStorage = $fileStorage ?? new SafeTranslationFileStorage();
    }

    /**
     * @param array{
     *     tablePrefix?: ?string,
     *     translationsDir?: ?string,
     *     overridesDir?: ?string,
     *     fileStorage?: ?SafeTranslationFileStorage,
     *     tierStorageResolver?: ?TierStoragePathResolverInterface
     * } $options
     */
    public static function fromSource(object $source, array $options = []): self
    {
        if ($source instanceof self) {
            return $source;
        }
        $prefix = $options['tablePrefix'] ?? (new TierPrefixResolver())->resolvePrefix();
        $repo = match (true) {
            $source instanceof LanguageRepositoryInterface => $source,
            $source instanceof PDO => new SqlLanguageRepository($source, $prefix),
            default => throw new InvalidArgumentException(
                'Expected TranslationCatalogApiService, LanguageRepositoryInterface, or PDO.'
            ),
        };

        return new self(
            $repo,
            $options['translationsDir'] ?? null,
            $options['overridesDir'] ?? null,
            $options['fileStorage'] ?? null,
            $options['tierStorageResolver'] ?? null,
        );
    }

    /** @return array<string, array<string, mixed>> */
    public function getActiveLanguages(): array
    {
        $languages = $this->languageRepository->getActiveLanguages();

        return $languages !== [] ? $languages : [];
    }

    /** @return array<string, array{message: string, comment: string}> */
    public function fetchMessagesFromDb(string $category, string $locale): array
    {
        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        $enCatalog = $this->fileStorage->loadCatalog($this->translationsDir, 'en', $category);
        $targetCatalog = $this->fileStorage->loadCatalog($this->translationsDir, $locale, $category);
        $overrides = $this->fileStorage->loadCatalog($this->overridesDir, $locale, $category);
        $targetCatalog = array_replace($targetCatalog, $overrides);

        $allKeys = array_unique(array_merge(array_keys($enCatalog), array_keys($targetCatalog)));
        $result = [];
        foreach ($allKeys as $key) {
            $strKey = (string) $key;
            $defaultMsg = (string) ($enCatalog[$strKey] ?? $strKey);
            $transText = (string) ($targetCatalog[$strKey] ?? '');
            $translation = $transText !== '' ? $transText : $defaultMsg;
            $entry = ['message' => $translation, 'comment' => ''];
            $this->registerMessageEntries($result, $strKey, $defaultMsg, $entry);
        }

        return $result;
    }

    /** @return array<int, string> */
    public function getDistinctCategories(): array
    {
        $dir = "{$this->translationsDir}/en";
        $defaults = [
            'access', 'action', 'app', 'calendar', 'field', 'filter',
            'menu', 'module', 'msg', 'picklist', 'section', 'shop',
        ];
        $files = [];
        if (is_dir($dir)) {
            $matched = glob("{$dir}/*.php");
            $files = is_array($matched) ? $matched : [];
        }
        $found = [];
        foreach ($files as $file) {
            $base = basename($file, '.php');
            if (preg_match('/_part\d+$/', $base) !== 1 && TranslationSecurityValidator::isValidCategory($base)) {
                $found[] = $base;
            }
        }

        $all = array_values(array_unique(array_merge($defaults, $found)));
        sort($all);

        return $all;
    }

    /**
     * @param array<string, array{message: string, comment: string}> $result
     * @param array{message: string, comment: string}                $entry
     */
    private function registerKeyVariants(array &$result, string $text, array $entry): void
    {
        if ($text === '') {
            return;
        }
        $lower = strtolower($text);
        $variants = [
            $text,
            $lower,
            ucfirst($lower),
            str_replace(' ', '_', $lower),
            ucwords(str_replace('_', ' ', $lower)),
        ];
        foreach ($variants as $variant) {
            $result[$variant] ??= $entry;
        }
    }

    /**
     * @param array<string, array{message: string, comment: string}> $result
     * @param array{message: string, comment: string}                $entry
     */
    private function registerMessageEntries(
        array &$result,
        string $key,
        string $defaultMsg,
        array $entry,
    ): void {
        $this->registerKeyVariants($result, $key, $entry);
        if ($defaultMsg !== '') {
            $this->registerKeyVariants($result, $defaultMsg, $entry);
        }
        if (str_contains($key, '.')) {
            $subKey = substr($key, strpos($key, '.') + 1);
            $result[$subKey] ??= $entry;
        }
    }
}
