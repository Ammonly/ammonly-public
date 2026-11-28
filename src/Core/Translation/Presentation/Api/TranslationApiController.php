<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Domain\Contract\TranslationSourceProviderInterface;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for System Translations and Languages.
 *
 * Exposes /api/v1/translations/{category} and /api/v1/languages JSON endpoints.
 *
 * @package App\Core\Translation\Presentation\Api
 */
final class TranslationApiController implements TranslationSourceProviderInterface
{
    use ApiResponseTrait;

    private const string CACHE_CONTROL_HEADER = 'private, max-age=3600, must-revalidate';

    private readonly string $translationsDir;
    private readonly string $overridesDir;
    private readonly string $tablePrefix;
    private readonly LanguageRepositoryInterface $languageRepository;
    private readonly SafeTranslationFileStorage $fileStorage;

    /**
     * TranslationApiController constructor.
     *
     * @param ResponseFactoryInterface              $responseFactory     PSR-7 Response factory.
     * @param LanguageRepositoryInterface|PDO       $languageRepository  Language repository or PDO instance.
     * @param string|null                           $tablePrefix         Database table prefix.
     * @param string|null                           $translationsDir     Optional translations directory.
     * @param string|null                           $overridesDir        Optional overrides directory.
     * @param SafeTranslationFileStorage|null       $fileStorage         Safe translation storage adapter.
     * @param TierStoragePathResolverInterface|null $tierStorageResolver Tier storage resolver.
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        LanguageRepositoryInterface|PDO           $languageRepository,
        ?string                                   $tablePrefix = null,
        ?string                                   $translationsDir = null,
        ?string                                   $overridesDir = null,
        ?SafeTranslationFileStorage               $fileStorage = null,
        ?TierStoragePathResolverInterface         $tierStorageResolver = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->languageRepository = $languageRepository instanceof PDO
            ? new SqlLanguageRepository($languageRepository, $this->tablePrefix)
            : $languageRepository;
        $root = dirname(__DIR__, 5);
        $resolver = $tierStorageResolver ?? new TierStoragePathResolver();

        $this->translationsDir = $translationsDir ?? $root . '/resources/translations';
        $this->overridesDir = $overridesDir ?? $resolver->getTranslationOverridesPath($root);
        $this->fileStorage = $fileStorage ?? new SafeTranslationFileStorage();
    }

    /**
     * Handles /api/v1/translations/{category} request.
     *
     * @param ServerRequestInterface $request  PSR-7 Server request.
     * @param string                 $category Translation category name.
     * @return ResponseInterface JSON API response.
     */
    public function categoryMessages(ServerRequestInterface $request, string $category): ResponseInterface
    {
        $locale = $this->resolveValidatedLocale($request, $category);
        if ($locale === null) {
            return $this->errorResponse('Invalid locale or category parameter format.', 400);
        }

        $messages = $this->fetchMessagesFromDb($category, $locale);
        $payload = [
            'success'  => true,
            'status'   => true,
            'category' => $category,
            'locale'   => $locale,
            'messages' => $messages,
        ];
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $etag = '"' . hash('sha256', $json) . '"';

        if ($request->getHeaderLine('If-None-Match') === $etag) {
            return $this->responseFactory->createResponse(304)
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', self::CACHE_CONTROL_HEADER);
        }

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($json);

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', self::CACHE_CONTROL_HEADER);
    }

    private function resolveValidatedLocale(ServerRequestInterface $request, string $category): ?string
    {
        $params = $request->getQueryParams();
        $rawLocaleParam = (string) ($params['locale'] ?? '');
        if (str_contains($rawLocaleParam, "\0") || str_contains($category, "\0")) {
            return null;
        }
        $normalized = TranslationSecurityValidator::normalizeLocale($rawLocaleParam);
        $locale = $normalized !== '' ? $normalized : 'en';

        return TranslationSecurityValidator::isValidLocale($locale)
            && TranslationSecurityValidator::isValidCategory($category)
            ? $locale
            : null;
    }

    /**
     * Handles /api/v1/languages request.
     *
     * @param ServerRequestInterface|null $request Optional PSR-7 Server request.
     * @return ResponseInterface JSON API response containing active languages.
     */
    public function activeLanguages(?ServerRequestInterface $request = null): ResponseInterface
    {
        $languages = $this->languageRepository->getActiveLanguages();

        $payload = [
            'success' => true,
            'status'  => true,
            'data'    => $languages,
        ];
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->jsonCached($this->responseFactory, $json, $request, self::CACHE_CONTROL_HEADER);
    }

    /**
     * Fetches translation messages from file catalogs with multi-casing variant indexing.
     *
     * @param string $category Message category.
     * @param string $locale   Language code.
     * @return array<string, array{message: string, comment: string}> Messages map.
     */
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
            $entry = [
                'message' => $translation,
                'comment' => '',
            ];

            $this->registerMessageEntries($result, $strKey, $defaultMsg, $entry);
        }

        return $result;
    }

    /**
     * Registers standard case and delimiter variants for a given text key.
     *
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
     * Registers all message key aliases, defaults, and sub-keys.
     *
     * @param array<string, array{message: string, comment: string}> $result
     * @param array{message: string, comment: string}                $entry
     */
    private function registerMessageEntries(
        array &$result,
        string $key,
        string $defaultMsg,
        array $entry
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

    /**
     * Returns all distinct translation categories present in the file catalogs.
     *
     * @return array<int, string> List of category names.
     */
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
            if (is_array($matched)) {
                $files = $matched;
            }
        }
        $found = [];
        foreach ($files as $file) {
            $base = basename($file, '.php');
            if (preg_match('/_part\d+$/', $base) === 1) {
                continue;
            }
            if (TranslationSecurityValidator::isValidCategory($base)) {
                $found[] = $base;
            }
        }

        $all = array_values(array_unique(array_merge($defaults, $found)));
        sort($all);

        return $all;
    }

    /**
     * Creates a standardized error JSON response.
     */
    private function errorResponse(string $message, int $status): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($status);
        $res->getBody()->write((string) json_encode([
            'status'  => false,
            'error'   => $message,
            'message' => $message,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $res->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
