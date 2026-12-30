<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Commerce\Catalog\Application\DTO\CmsCatalogTranslationUpsertDto;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogTranslationService;
use App\Core\Commerce\Catalog\Domain\Model\CatalogEntityTranslation;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Authenticated & signed Control-Plane REST API controller managing `1:M` localized
 * product (`/api/v1/cms/products/{id}/translations*`) and service (`/api/v1/cms/services/{id}/translations*`) rows.
 */
final readonly class CmsCatalogTranslationApiController
{
    use ApiResponseTrait;

    private const string LANG_REGEX = '/^[a-z]{2,5}(?:-[a-z]{2,4})?$/i';
    private RequestValidationService $validationService;

    public function __construct(
        private CmsCatalogTranslationService $translationService,
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function listProductTranslations(ServerRequestInterface $request, int $id): ResponseInterface
    {
        return $this->handleList($request, 'product', 'cms_products', $id);
    }

    public function upsertProductTranslation(ServerRequestInterface $request, int $id, string $lang): ResponseInterface
    {
        return $this->handleUpsert($request, 'product', 'cms_products', $id, $lang);
    }

    public function deleteProductTranslation(ServerRequestInterface $request, int $id, string $lang): ResponseInterface
    {
        return $this->handleDelete($request, 'product', 'cms_products', $id, $lang);
    }

    public function listServiceTranslations(ServerRequestInterface $request, int $id): ResponseInterface
    {
        return $this->handleList($request, 'service', 'cms_services', $id);
    }

    public function upsertServiceTranslation(ServerRequestInterface $request, int $id, string $lang): ResponseInterface
    {
        return $this->handleUpsert($request, 'service', 'cms_services', $id, $lang);
    }

    public function deleteServiceTranslation(ServerRequestInterface $request, int $id, string $lang): ResponseInterface
    {
        return $this->handleDelete($request, 'service', 'cms_services', $id, $lang);
    }

    /** @param 'product'|'service' $entityType */
    private function handleList(
        ServerRequestInterface $request, string $entityType, string $moduleSlug, int $id
    ): ResponseInterface {
        $authErr = $this->authorize($request, $moduleSlug, 'view');
        if ($authErr !== null) {
            return $authErr;
        }
        $rows = $this->translationService->listTranslations($entityType, $id);
        if ($rows === null) {
            return $this->jsonErrorCode(404, 'NOT_FOUND', ucfirst($entityType) . ' not found.');
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => [
                'entity_type'  => $entityType,
                'entity_id'    => $id,
                'translations' => array_map(
                    static fn(CatalogEntityTranslation $t): array => $t->toArray(),
                    $rows
                ),
            ],
        ], 200);
    }

    /** @param 'product'|'service' $entityType */
    private function handleUpsert(
        ServerRequestInterface $request, string $entityType, string $moduleSlug, int $id, string $lang
    ): ResponseInterface {
        $precheckError = $this->authorize($request, $moduleSlug, 'edit') ?? $this->validateLangError($lang);
        if ($precheckError !== null) {
            return $precheckError;
        }
        $normLang = (string) $this->normalizeLanguageCode($lang);
        $val = $this->validationService->validateRequest($request, CmsCatalogTranslationUpsertDto::class);
        if (!$val->isValid || !$val->dto instanceof CmsCatalogTranslationUpsertDto) {
            return $this->jsonValidation($this->responseFactory, $val->errors);
        }

        return $this->persistUpsert($entityType, $id, $normLang, $val->dto);
    }

    /** @param 'product'|'service' $entityType */
    private function persistUpsert(
        string $entityType, int $id, string $normLang, CmsCatalogTranslationUpsertDto $dto
    ): ResponseInterface {
        try {
            $saved = $this->translationService->upsertTranslation($entityType, $id, $normLang, $dto);
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => true,
                'data'    => $saved->toArray(),
            ], 200);
        } catch (InvalidArgumentException $e) {
            $isMissing = str_contains(strtolower($e->getMessage()), 'does not exist');
            return $isMissing
                ? $this->jsonErrorCode(404, 'NOT_FOUND', $e->getMessage())
                : $this->jsonErrorCode(422, 'VALIDATION_ERROR', $e->getMessage());
        }
    }

    /** @param 'product'|'service' $entityType */
    private function handleDelete(
        ServerRequestInterface $request, string $entityType, string $moduleSlug, int $id, string $lang
    ): ResponseInterface {
        $precheckError = $this->authorize($request, $moduleSlug, 'delete') ?? $this->validateLangError($lang);
        if ($precheckError !== null) {
            return $precheckError;
        }
        $normLang = (string) $this->normalizeLanguageCode($lang);
        if (!$this->translationService->deleteTranslation($entityType, $id, $normLang)) {
            return $this->jsonErrorCode(404, 'NOT_FOUND', 'Translation not found.');
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => ['deleted' => true, 'entity_id' => $id, 'language_code' => $normLang],
        ], 200);
    }

    private function authorize(ServerRequestInterface $req, string $moduleSlug, string $intent): ?ResponseInterface
    {
        if ($this->isVerifiedControlPlaneIssuer($req)) {
            return null;
        }
        $rawCtx = $req->getAttribute('permission_context');
        $ctx = $rawCtx instanceof PermissionContext ? $rawCtx : $this->contextFactory?->createFromRequest($req);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonErrorCode(401, 'UNAUTHORIZED', 'Authentication required.');
        }
        $allowed = $this->permissionGuard !== null && $this->hasModuleCapability($ctx, $moduleSlug, $intent);

        return $allowed ? null : $this->jsonErrorCode(403, 'FORBIDDEN', 'Insufficient catalog permissions.');
    }

    private function hasModuleCapability(PermissionContext $ctx, string $moduleSlug, string $intent): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        return match ($intent) {
            'view'   => $this->permissionGuard->canView($ctx, $moduleSlug)
                || $this->permissionGuard->canTool($ctx, $moduleSlug),
            'delete' => $this->permissionGuard->canAction($ctx, 'delete', $moduleSlug),
            default  => $this->permissionGuard->canAction($ctx, 'edit', $moduleSlug)
                || $this->permissionGuard->canAction($ctx, 'create', $moduleSlug),
        };
    }

    private function isVerifiedControlPlaneIssuer(ServerRequestInterface $req): bool
    {
        $issuer = $req->getAttribute('issuer_tier');
        $issuerTier = is_string($issuer) ? AppTier::tryFrom($issuer) : $issuer;
        $isPanel = $issuerTier instanceof AppTier && $issuerTier->isControlPlane();

        return $isPanel && (
            $req->getAttribute('tier_signature_verified') === true
            || $req->getAttribute('internal_subrequest') === true
        );
    }

    private function validateLangError(string $raw): ?ResponseInterface
    {
        return $this->normalizeLanguageCode($raw) === null
            ? $this->jsonValidation($this->responseFactory, ['lang' => ['Invalid ISO language code.']])
            : null;
    }

    private function normalizeLanguageCode(string $raw): ?string
    {
        $clean = strtolower(trim(urldecode($raw)));
        return preg_match(self::LANG_REGEX, $clean) === 1 ? $clean : null;
    }

    private function jsonErrorCode(int $status, string $code, string $message): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, [
            'success' => false,
            'error'   => ['code' => $code, 'message' => $message],
        ], $status);
    }
}
