<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;

/**
 * Service for creating, updating, and resetting translation overrides in storage PHP files.
 *
 * @package App\Core\Translation\Application\Service
 */
final class LanguageTranslationMutationService
{
    private readonly string $overridesDir;
    private readonly string $cacheDir;
    private readonly SafeTranslationFileStorage $fileStorage;

    /**
     * LanguageTranslationMutationService constructor.
     *
     * @param LanguageTranslationQueryService       $queryService        Translation query service.
     * @param string                                $cacheDir            Directory for compiled translation cache.
     * @param string|null                           $overridesDir        Directory for user instance overrides.
     * @param SafeTranslationFileStorage|null       $fileStorage         Safe translation storage adapter.
     * @param TierStoragePathResolverInterface|null $tierStorageResolver Tier storage resolver.
     */
    public function __construct(
        private readonly LanguageTranslationQueryService $queryService,
        string                                           $cacheDir = '',
        ?string                                          $overridesDir = null,
        ?SafeTranslationFileStorage                      $fileStorage = null,
        ?TierStoragePathResolverInterface                $tierStorageResolver = null,
    ) {
        $root = dirname(__DIR__, 5);
        $resolver = $tierStorageResolver ?? new TierStoragePathResolver();

        $this->overridesDir = $overridesDir ?? $resolver->getTranslationOverridesPath($root);
        $this->cacheDir = $cacheDir !== '' ? $cacheDir : $resolver->getTranslationsCachePath($root);
        $this->fileStorage = $fileStorage ?? new SafeTranslationFileStorage();
    }

    /**
     * Updates or creates translation override in PHP storage file safely.
     *
     * @param array<string, mixed> $lang        Language record.
     * @param array<string, mixed> $source      Source record.
     * @param string               $translation Translated message string.
     * @return array<string, mixed> Mutation result payload.
     */
    public function saveTranslation(
        array  $lang,
        array  $source,
        string $translation,
    ): array {
        $code = (string) $lang['code'];
        $category = (string) $source['category'];
        $key = (string) $source['message_key'];
        $sourceId = (int) $source['id'];

        TranslationSecurityValidator::assertValidLocale($code);
        TranslationSecurityValidator::assertValidCategory($category);
        TranslationSecurityValidator::assertValidMessageKey($key);

        $this->fileStorage->writeOverrideKey($this->overridesDir, $code, $category, $key, $translation);
        $this->invalidateCache($code, $category);

        return [
            'success'     => true,
            'message'     => 'Translation saved successfully.',
            'translation' => $translation,
            'source_id'   => $sourceId,
            'stats'       => $this->queryService->calculateLanguageStats($code),
        ];
    }

    /**
     * Creates new translation key override and optional target language message safely.
     *
     * @param array<string, mixed> $lang        Language record.
     * @param string               $category    Translation category.
     * @param string               $key         Translation key name.
     * @param string               $defaultMsg  Default English message.
     * @param string               $translation Initial language translation.
     * @return array<string, mixed> Created record payload.
     */
    public function createTranslation(
        array  $lang,
        string $category,
        string $key,
        string $defaultMsg,
        string $translation = '',
    ): array {
        $code = (string) $lang['code'];

        TranslationSecurityValidator::assertValidLocale($code);
        TranslationSecurityValidator::assertValidCategory($category);
        TranslationSecurityValidator::assertValidMessageKey($key);

        $this->fileStorage->writeOverrideKey($this->overridesDir, 'en', $category, $key, $defaultMsg);

        if ($translation !== '' && $code !== 'en') {
            $this->fileStorage->writeOverrideKey($this->overridesDir, $code, $category, $key, $translation);
        }

        $this->invalidateCache($code, $category);
        $this->invalidateCache('en', $category);

        $sourceId = $this->queryService->generateSourceId($category, $key);

        return [
            'success'   => true,
            'message'   => 'Translation key created successfully.',
            'source_id' => $sourceId,
            'data'      => [
                'category'        => $category,
                'message_key'     => $key,
                'default_message' => $defaultMsg,
                'translation'     => $translation,
            ],
            'stats'     => $this->queryService->calculateLanguageStats($code),
        ];
    }

    /**
     * Resets or deletes custom translation message for a language and source key safely.
     *
     * @param array<string, mixed> $lang   Language record.
     * @param array<string, mixed> $source Source record.
     * @return array<string, mixed> Result payload.
     */
    public function deleteTranslation(array $lang, array $source): array
    {
        $code = (string) $lang['code'];
        $category = (string) $source['category'];
        $key = (string) $source['message_key'];

        TranslationSecurityValidator::assertValidLocale($code);
        TranslationSecurityValidator::assertValidCategory($category);
        TranslationSecurityValidator::assertValidMessageKey($key);

        $this->fileStorage->removeOverrideKey($this->overridesDir, $code, $category, $key);
        $this->invalidateCache($code, $category);

        return [
            'success' => true,
            'message' => 'Custom translation reset successfully.',
            'stats'   => $this->queryService->calculateLanguageStats($code),
        ];
    }

    /**
     * Invalidates compiled translation cache files on disk safely.
     *
     * @param string $locale   Language code (e.g. 'pl', 'en').
     * @param string $category Translation category (e.g. 'app', 'module').
     */
    public function invalidateCache(string $locale, string $category): void
    {
        if ($this->cacheDir === '' || !is_dir($this->cacheDir)) {
            return;
        }

        if (
            !TranslationSecurityValidator::isValidLocale($locale)
            || !TranslationSecurityValidator::isValidCategory($category)
        ) {
            return;
        }

        $this->fileStorage->deleteCompiledCache($this->cacheDir, $locale, $category);
    }
}
