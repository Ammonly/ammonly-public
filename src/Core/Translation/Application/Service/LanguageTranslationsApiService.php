<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Application\Dto\CreateTranslationKeyDto;
use App\Core\Translation\Application\Dto\TranslationListQueryDto;
use App\Core\Translation\Domain\Repository\LanguageLookupRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use InvalidArgumentException;
use PDO;

/**
 * Application facade orchestrating language translation catalog CRUD, pagination limits, and declarative Profile MFA
 * checks so `LanguageTranslationsApiController` remains 100% free of persistence and repository contracts.
 *
 * @package App\Core\Translation\Application\Service
 */
final readonly class LanguageTranslationsApiService
{
    public const string ERROR_LANGUAGE_NOT_FOUND = 'Language not found.';
    public const string ERROR_SOURCE_NOT_FOUND = 'Translation source key not found.';

    public function __construct(
        private LanguageTranslationQueryService $queryService,
        private LanguageTranslationMutationService $mutationService,
        private ?SettingsRepositoryInterface $settingsRepo = null,
        private ?ProfileMfaPermissionRepositoryInterface $profileMfaRepo = null,
    ) {
    }

    /**
     * @param array{
     *     cacheDir?: string,
     *     tablePrefix?: ?string,
     *     queryService?: ?LanguageTranslationQueryService,
     *     mutationService?: ?LanguageTranslationMutationService,
     *     settingsRepo?: ?object,
     *     tierStorageResolver?: ?TierStoragePathResolverInterface,
     *     profileMfaRepo?: ?object
     * } $options
     */
    public static function fromSource(object $source, array $options = []): self
    {
        if ($source instanceof self) {
            return $source;
        }
        $resolvedPrefix = $options['tablePrefix'] ?? (new TierPrefixResolver())->resolvePrefix();
        $safePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $resolver = $options['tierStorageResolver'] ?? new TierStoragePathResolver();
        $root = dirname(__DIR__, 5);
        $rawCacheDir = $options['cacheDir'] ?? '';
        $resolvedCacheDir = $rawCacheDir !== '' ? $rawCacheDir : $resolver->getTranslationsCachePath($root);

        $querySvc = $options['queryService'] ?? self::resolveQueryService($source, $safePrefix, $resolver);
        $mutationSvc = $options['mutationService']
            ?? new LanguageTranslationMutationService($querySvc, $resolvedCacheDir);
        $settings = ($options['settingsRepo'] ?? null) instanceof SettingsRepositoryInterface
            ? $options['settingsRepo']
            : null;
        $mfaRepo = ($options['profileMfaRepo'] ?? null) instanceof ProfileMfaPermissionRepositoryInterface
            ? $options['profileMfaRepo']
            : null;

        return new self($querySvc, $mutationSvc, $settings, $mfaRepo);
    }

    public function resolveDefaultLimit(): int
    {
        if ($this->settingsRepo === null) {
            return 50;
        }
        $val = $this->settingsRepo->getInt('translations_default_limit', 0);
        if ($val <= 0) {
            $val = $this->settingsRepo->getInt('datagrid_default_limit', 50);
        }

        return $val >= 10 ? min(200, $val) : 50;
    }

    public function requiresProfileMfa(
        ?int $profileId,
        mixed $authType,
        string $moduleName,
        string $operation,
    ): bool {
        return $this->profileMfaRepo !== null
            && $profileId !== null
            && $profileId > 0
            && ($authType === null || $authType === 'session')
            && $this->profileMfaRepo->requiresMfaForModuleOperation($profileId, $moduleName, $operation);
    }

    /** @return array<string, mixed>|null */
    public function findLanguageRow(int $languageId): ?array
    {
        if ($languageId <= 0) {
            return null;
        }

        return $this->queryService->findLanguage($languageId);
    }

    /**
     * @return array{
     *     language?: array<string, mixed>,
     *     source?: array<string, mixed>,
     *     error?: string
     * }
     */
    public function resolveLanguageAndSource(int $languageId, int $sourceId): array
    {
        $lang = $this->findLanguageRow($languageId);
        if ($lang === null) {
            return ['error' => self::ERROR_LANGUAGE_NOT_FOUND];
        }
        $source = $this->queryService->findSource($sourceId);
        if ($source === null) {
            return ['error' => self::ERROR_SOURCE_NOT_FOUND];
        }

        return ['language' => $lang, 'source' => $source];
    }

    /** @return array<string, mixed>|null */
    public function listTranslations(
        int $languageId,
        TranslationListQueryDto $dto,
        int $defaultLimit,
    ): ?array {
        $lang = $this->findLanguageRow($languageId);
        if ($lang === null) {
            return null;
        }
        $listData = $this->queryService->fetchTranslationList($lang, [
            'category' => $dto->category ?? '',
            'search'   => $dto->search ?? '',
            'status'   => $dto->status,
            'page'     => $dto->page,
            'limit'    => $dto->limit,
            'per_page' => $dto->limit,
            'sort'     => $dto->sort,
            'dir'      => $dto->dir,
        ]);
        $listData['default_per_page'] = $defaultLimit;

        return $listData;
    }

    /**
     * @param array<string, mixed> $lang
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public function saveResolvedTranslation(array $lang, array $source, string $translation): array
    {
        return $this->mutationService->saveTranslation($lang, $source, trim($translation));
    }

    /**
     * @param array<string, mixed> $lang
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createForResolvedLanguage(array $lang, CreateTranslationKeyDto $dto): array
    {
        $category = strtolower(trim($dto->category));
        $key = trim($dto->message_key);
        if ($this->queryService->keyExists($category, $key)) {
            return [
                'status' => 409,
                'body'   => [
                    'success' => false,
                    'error'   => "Key '{$key}' already exists in category '{$category}'.",
                ],
            ];
        }

        return [
            'status' => 201,
            'body'   => $this->mutationService->createTranslation(
                $lang,
                $category,
                $key,
                trim($dto->default_message),
                trim($dto->translation)
            ),
        ];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function deleteTranslation(int $languageId, int $sourceId): array
    {
        $resolved = $this->resolveLanguageAndSource($languageId, $sourceId);
        if (isset($resolved['error'])) {
            return [
                'status' => 404,
                'body'   => ['success' => false, 'error' => $resolved['error']],
            ];
        }

        return [
            'status' => 200,
            'body'   => $this->mutationService->deleteTranslation(
                $resolved['language'] ?? [],
                $resolved['source'] ?? []
            ),
        ];
    }

    private static function resolveQueryService(
        object $source,
        string $safePrefix,
        TierStoragePathResolverInterface $resolver,
    ): LanguageTranslationQueryService {
        if ($source instanceof LanguageTranslationQueryService) {
            return $source;
        }
        if ($source instanceof PDO || $source instanceof LanguageLookupRepositoryInterface) {
            return new LanguageTranslationQueryService($source, $safePrefix, tierStorageResolver: $resolver);
        }

        throw new InvalidArgumentException(
            'Expected LanguageTranslationsApiService, LanguageTranslationQueryService, '
            . 'LanguageLookupRepositoryInterface, or PDO.'
        );
    }
}
