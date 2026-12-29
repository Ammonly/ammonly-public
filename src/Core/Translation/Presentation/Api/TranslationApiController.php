<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Translation\Application\Service\TranslationCatalogApiService;
use App\Core\Translation\Domain\Contract\TranslationSourceProviderInterface;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for System Translations and Languages.
 *
 * Exposes /api/v1/translations/{category} and /api/v1/languages JSON endpoints.
 * Holds zero persistence or SQL service dependencies inside Presentation.
 *
 * @package App\Core\Translation\Presentation\Api
 */
final class TranslationApiController implements TranslationSourceProviderInterface
{
    use ApiResponseTrait;

    private const string CACHE_CONTROL_HEADER = 'private, max-age=3600, must-revalidate';

    private readonly TranslationCatalogApiService $catalogService;

    /**
     * @param ResponseFactoryInterface              $responseFactory     PSR-7 Response factory.
     * @param TranslationCatalogApiService|object   $languageRepository  Translation catalog service or backing source.
     * @param string|null                           $tablePrefix         Optional table prefix.
     * @param string|null                           $translationsDir     Optional translations directory.
     * @param string|null                           $overridesDir        Optional overrides directory.
     * @param SafeTranslationFileStorage|null       $fileStorage         Safe translation storage adapter.
     * @param TierStoragePathResolverInterface|null $tierStorageResolver Tier storage resolver.
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        object $languageRepository,
        ?string $tablePrefix = null,
        ?string $translationsDir = null,
        ?string $overridesDir = null,
        ?SafeTranslationFileStorage $fileStorage = null,
        ?TierStoragePathResolverInterface $tierStorageResolver = null,
    ) {
        $this->catalogService = TranslationCatalogApiService::fromSource($languageRepository, [
            'tablePrefix'         => $tablePrefix,
            'translationsDir'     => $translationsDir,
            'overridesDir'        => $overridesDir,
            'fileStorage'         => $fileStorage,
            'tierStorageResolver' => $tierStorageResolver,
        ]);
    }

    /**
     * Handles /api/v1/translations/{category} request.
     */
    public function categoryMessages(ServerRequestInterface $request, string $category): ResponseInterface
    {
        $locale = $this->resolveValidatedLocale($request, $category);
        if ($locale === null) {
            return $this->errorResponse('Invalid locale or category parameter format.', 400);
        }

        $messages = $this->fetchMessagesFromDb($category, $locale);
        $responder = new ApiJsonResponder($this->responseFactory);
        $json = (string) $responder->payload([
            'success'  => true,
            'status'   => true,
            'category' => $category,
            'locale'   => $locale,
            'messages' => $messages,
        ])->getBody();

        return $responder->cached($json, $request, self::CACHE_CONTROL_HEADER);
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
     */
    public function activeLanguages(?ServerRequestInterface $request = null): ResponseInterface
    {
        $responder = new ApiJsonResponder($this->responseFactory);
        $json = (string) $responder->success($this->catalogService->getActiveLanguages())->getBody();

        return $responder->cached($json, $request, self::CACHE_CONTROL_HEADER);
    }

    /**
     * @return array<string, array{message: string, comment: string}>
     */
    public function fetchMessagesFromDb(string $category, string $locale): array
    {
        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        return $this->catalogService->fetchMessagesFromDb($category, $locale);
    }

    /**
     * @return array<int, string>
     */
    public function getDistinctCategories(): array
    {
        $categories = $this->catalogService->getDistinctCategories();

        return array_values($categories);
    }

    private function errorResponse(string $message, int $status): ResponseInterface
    {
        return (new ApiJsonResponder($this->responseFactory))->error($message, $status);
    }
}
