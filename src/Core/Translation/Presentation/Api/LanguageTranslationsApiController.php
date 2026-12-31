<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Translation\Application\Dto\CreateTranslationKeyDto;
use App\Core\Translation\Application\Dto\TranslationListQueryDto;
use App\Core\Translation\Application\Dto\UpdateTranslationDto;
use App\Core\Translation\Application\Service\LanguageTranslationMutationService;
use App\Core\Translation\Application\Service\LanguageTranslationQueryService;
use App\Core\Translation\Application\Service\LanguageTranslationsApiService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST and HTMX API Controller for Language Translations Management.
 *
 * Enforces explicit authentication (401), granular CBAC (`view`, `create`, `edit`, `delete` -> 403),
 * fail-closed missing-guard policy (zero bare `new PermissionGuard()`), declarative Profile MFA,
 * and centralized DTO hydration (`TranslationListQueryDto`, `CreateTranslationKeyDto`, `UpdateTranslationDto`).
 * Holds zero persistence or SQL service dependencies inside Presentation.
 *
 * @package App\Core\Translation\Presentation\Api
 */
final readonly class LanguageTranslationsApiController
{
    use ApiResponseTrait;

    private const string ERROR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERROR_ACCESS_DENIED = 'Access denied.';
    private const string ERROR_INTERNAL = 'An internal error occurred while processing translations.';
    private const string MODULE_LANGUAGES = 'system_languages';

    private LanguageTranslationsApiService $apiService;
    private RequestValidationService $validationService;

    /**
     * @param LanguageTranslationsApiService|LanguageTranslationQueryService|object $queryServiceOrPdo
     * @param object|null                                                           $settingsRepo
     * @param object|null                                                           $profileMfaRepo
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $queryServiceOrPdo,
        string $cacheDir = '',
        ?string $tablePrefix = null,
        ?LanguageTranslationQueryService $queryService = null,
        ?LanguageTranslationMutationService $mutationService = null,
        private ?object $settingsRepo = null,
        ?RequestValidationService $validationService = null,
        ?TierStoragePathResolverInterface $tierStorageResolver = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?object $profileMfaRepo = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
    ) {
        $this->apiService = LanguageTranslationsApiService::fromSource($queryServiceOrPdo, [
            'cacheDir'            => $cacheDir,
            'tablePrefix'         => $tablePrefix,
            'queryService'        => $queryService,
            'mutationService'     => $mutationService,
            'settingsRepo'        => $this->settingsRepo,
            'tierStorageResolver' => $tierStorageResolver,
            'profileMfaRepo'      => $this->profileMfaRepo,
        ]);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists translations for a specific language using validated `TranslationListQueryDto`. */
    public function list(
        ServerRequestInterface $request,
        int $languageId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->authorizeAccess($request, $context, 'view');
        if ($authError !== null) {
            return $authError;
        }

        $defaultLimit = $this->apiService->resolveDefaultLimit();
        $valResult = $this->validationService->validateRequest(
            $this->normalizeListQueryRequest($request, $defaultLimit),
            TranslationListQueryDto::class
        );
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !$dto instanceof TranslationListQueryDto) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid translation list query parameters.',
                'errors'  => $valResult->getErrors(),
            ], 422);
        }

        return $this->fetchAndRespondList($languageId, $dto, $defaultLimit);
    }

    private function fetchAndRespondList(
        int $languageId,
        TranslationListQueryDto $dto,
        int $defaultLimit,
    ): ResponseInterface {
        try {
            $listData = $this->apiService->listTranslations($languageId, $dto, $defaultLimit);

            return $listData !== null
                ? $this->jsonResponse($listData)
                : $this->errorResponse(LanguageTranslationsApiService::ERROR_LANGUAGE_NOT_FOUND, 404);
        } catch (Exception $e) {
            return $this->errorResponse(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERROR_INTERNAL), 500);
        }
    }

    /** Updates translation message for a specific language and translation source key. */
    public function update(
        ServerRequestInterface $request,
        int $languageId,
        int $sourceId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->authorizeAccess($request, $context, 'edit');
        if ($authError !== null) {
            return $authError;
        }
        try {
            return $this->performUpdate($request, $languageId, $sourceId);
        } catch (Exception $e) {
            return $this->errorResponse(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERROR_INTERNAL), 500);
        }
    }

    /** Creates a new translation source key and message (requires `create` capability + Profile MFA). */
    public function create(
        ServerRequestInterface $request,
        int $languageId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->authorizeAccess($request, $context, 'create');
        if ($authError !== null) {
            return $authError;
        }
        try {
            return $this->performCreate($request, $languageId);
        } catch (Exception $e) {
            return $this->errorResponse(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERROR_INTERNAL), 500);
        }
    }

    /** Resets or deletes custom translation message (requires `delete` capability + Profile MFA). */
    public function delete(
        int $languageId,
        int $sourceId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->authorizeAccess($request, $context, 'delete');
        if ($authError !== null) {
            return $authError;
        }
        try {
            $result = $this->apiService->deleteTranslation($languageId, $sourceId);

            return $this->jsonResponse($result['body'], $result['status']);
        } catch (Exception $e) {
            return $this->errorResponse(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERROR_INTERNAL), 500);
        }
    }

    private function performUpdate(ServerRequestInterface $request, int $languageId, int $sourceId): ResponseInterface
    {
        $resolved = $this->apiService->resolveLanguageAndSource($languageId, $sourceId);
        if (isset($resolved['error'])) {
            return $this->errorResponse($resolved['error'], 404);
        }
        $valResult = $this->validationService->validateRequest($request, UpdateTranslationDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !$dto instanceof UpdateTranslationDto) {
            return $this->errorResponse($valResult->getFirstError() ?? 'Field "translation" is required.', 400);
        }

        return $this->jsonResponse(
            $this->apiService->saveResolvedTranslation(
                $resolved['language'] ?? [],
                $resolved['source'] ?? [],
                $dto->translation
            )
        );
    }

    private function performCreate(ServerRequestInterface $request, int $languageId): ResponseInterface
    {
        $lang = $this->apiService->findLanguageRow($languageId);
        if ($lang === null) {
            return $this->errorResponse(LanguageTranslationsApiService::ERROR_LANGUAGE_NOT_FOUND, 404);
        }
        $valResult = $this->validationService->validateRequest($request, CreateTranslationKeyDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !$dto instanceof CreateTranslationKeyDto) {
            $msg = $valResult->getFirstError() ?? 'Category, message key, and English reference are required.';

            return $this->errorResponse($msg, 400);
        }
        $result = $this->apiService->createForResolvedLanguage($lang, $dto);

        return $this->jsonResponse($result['body'], $result['status']);
    }

    private function normalizeListQueryRequest(
        ServerRequestInterface $request,
        int $defaultLimit,
    ): ServerRequestInterface {
        $params = $request->getQueryParams();
        $params['search'] ??= $params['q'] ?? null;
        $params['limit'] ??= $params['per_page'] ?? $defaultLimit;
        $params['sort'] ??= $params['sort_by'] ?? null;
        $params['dir'] ??= $params['sort_order'] ?? null;

        foreach (['category', 'search', 'sort', 'dir'] as $key) {
            if (isset($params[$key]) && is_string($params[$key]) && trim($params[$key]) === '') {
                unset($params[$key]);
            }
        }
        if (isset($params['status']) && is_string($params['status']) && trim($params['status']) === '') {
            $params['status'] = 'all';
        }

        return $request->withQueryParams(array_filter($params, static fn(mixed $v): bool => $v !== null));
    }

    private function authorizeAccess(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
        string $operation,
    ): ?ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->errorResponse(self::ERROR_AUTH_REQUIRED, 401);
        }
        if ($this->permissionGuard === null || !$this->hasOperationCapability($ctx, $operation)) {
            return $this->errorResponse(self::ERROR_ACCESS_DENIED, 403);
        }

        return $operation !== 'view' ? $this->checkDeclarativeProfileMfa($request, $ctx, $operation) : null;
    }

    private function hasOperationCapability(PermissionContext $ctx, string $operation): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return match ($operation) {
            'view' => $this->permissionGuard->canView($ctx, self::MODULE_LANGUAGES)
                || $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_LANGUAGES),
            default => $this->permissionGuard->canAction($ctx, $operation, self::MODULE_LANGUAGES),
        };
    }

    private function checkDeclarativeProfileMfa(
        ?ServerRequestInterface $request,
        PermissionContext $ctx,
        string $operation,
    ): ?ResponseInterface {
        $requiresMfa = $this->apiService->requiresProfileMfa(
            $ctx->actorProfileId,
            $request?->getAttribute('auth_type'),
            self::MODULE_LANGUAGES,
            $operation
        );
        if (!$requiresMfa) {
            return null;
        }
        if ($this->sudoMiddleware === null || $request === null) {
            return $this->jsonResponse([
                'success' => false, 'error' => 'MFA step-up verification required.', 'mfa_required' => true,
            ], 403);
        }

        return $this->evaluateSudoMfaFreshness($this->sudoMiddleware, $request);
    }

    private function evaluateSudoMfaFreshness(
        SudoModeMiddleware $sudoMiddleware,
        ServerRequestInterface $request,
    ): ?ResponseInterface {
        $session = $sudoMiddleware->resolveRequestSession($request);
        $userId = $sudoMiddleware->resolveRequestUserId($request);
        $reAuth = $sudoMiddleware->getReAuthService();
        if ($session === null || $userId === null || !$reAuth instanceof ReAuthenticationService) {
            return $sudoMiddleware->buildMfaDecisionResponse($request, false);
        }
        $enrolled = $reAuth->hasActiveMfaForUser($userId);
        $fresh = $enrolled && $reAuth->hasFreshMfa($session, HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS);

        return $fresh ? null : $sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attrCtx = $request?->getAttribute('permission_context');
        if ($attrCtx instanceof PermissionContext) {
            return $attrCtx;
        }

        return ($this->contextFactory !== null && $request !== null)
            ? $this->contextFactory->createFromRequest($request)
            : null;
    }

    private function jsonResponse(mixed $data, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $data, $status);
    }

    private function errorResponse(string $message, int $status): ResponseInterface
    {
        return $this->jsonResponse(['success' => false, 'error' => $message], $status);
    }
}
