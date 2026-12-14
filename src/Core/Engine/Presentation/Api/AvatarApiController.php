<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\AvatarCatalogServiceInterface;
use App\Core\Engine\Application\Service\AvatarUploadServiceInterface;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\Dto\GenerateAvatarRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Avatar API Controller.
 *
 * Provides endpoints for retrieving avatar catalog, generating DiceBear avatars,
 * and uploading custom user photos with strict CBAC, tier-boundary, and record BOLA checks.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class AvatarApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const array USER_SELF_MODULES = [
        'users', 'system_users', 'panel.users', 'helpdesk.users', 'crm.users', 'shop.users',
    ];

    private RequestValidationService $validationService;

    public function __construct(
        private AvatarCatalogServiceInterface $catalogService,
        private AvatarUploadServiceInterface $uploadService,
        private Psr17Factory $psr17,
        private ?PermissionGuard $guard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $validationService = null,
        private ?MetadataRepositoryInterface $metadataRepo = null,
        private ?UniversalCrudServiceInterface $crudService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Alias for getCatalog() supporting listCatalog callers. */
    public function listCatalog(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        return $this->getCatalog($request, $context);
    }

    /** Returns categorized avatar catalog and taken avatars list. */
    public function getCatalog(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        try {
            if (!$this->canViewCatalog($ctx)) {
                throw new PermissionDeniedException(self::ERR_ACCESS_DENIED);
            }
            [$moduleId, $recordId] = $this->extractCatalogQueryTargets($request, $ctx);
            $result = $this->catalogService->getCatalog($moduleId, $recordId);
            $payload = isset($result['catalog']) ? $result : [
                'catalog'       => $result,
                'taken_avatars' => [],
                'total_count'   => count($result),
            ];

            return $this->jsonSuccess($this->psr17, $payload);
        } catch (PermissionDeniedException $e) {
            error_log('[AvatarApiController] Catalog target denied: ' . $e->getMessage());

            return $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }
    }

    /** @return array{0: int|null, 1: int|null} */
    private function extractCatalogQueryTargets(?ServerRequestInterface $request, PermissionContext $ctx): array
    {
        if ($request === null) {
            return [null, null];
        }
        $params = $request->getQueryParams();
        $rawTier = $params['tier'] ?? ($params['level'] ?? null);
        if ($rawTier !== null && trim((string) $rawTier) !== '') {
            CrossTierBoundaryGuard::assertAndResolveLevel((string) $rawTier, $ctx);
        }
        $moduleId = isset($params['module_id']) && is_numeric($params['module_id']) ? (int) $params['module_id'] : null;
        $recordId = isset($params['record_id']) && is_numeric($params['record_id']) ? (int) $params['record_id'] : null;

        return [$moduleId, $recordId];
    }

    /** Generates a new unique DiceBear SVG avatar. */
    public function generateAvatar(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        $dtoOrError = $this->validateAndAuthorizeGenerateAvatar($request, $ctx);
        if ($dtoOrError instanceof ResponseInterface) {
            return $dtoOrError;
        }

        return $this->executeAvatarGeneration($dtoOrError);
    }

    private function validateAndAuthorizeGenerateAvatar(
        ServerRequestInterface $request,
        PermissionContext $ctx
    ): GenerateAvatarRequestDto|ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, GenerateAvatarRequestDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !($dto instanceof GenerateAvatarRequestDto)) {
            return $this->jsonError($this->psr17, $valResult->getFirstError() ?? 'Invalid avatar request.', 422);
        }
        $targetModule = $this->resolveTargetModuleName($dto->module, $dto->moduleId);

        return $this->authorizeAvatarMutationTarget($ctx, $targetModule, $dto->recordId) ?? $dto;
    }

    private function executeAvatarGeneration(GenerateAvatarRequestDto $dto): ResponseInterface
    {
        try {
            $result = $this->catalogService->generateAvatar(
                $dto->style,
                $dto->resolveSeed(),
                $dto->moduleId,
                $dto->recordId
            );

            return $this->jsonSuccess($this->psr17, [
                'avatar_url' => $result['avatar_url'],
                'style'      => $result['style'],
                'seed'       => $result['seed'],
                'message'    => 'Avatar generated successfully.',
            ]);
        } catch (Exception $e) {
            return $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }
    }

    /** Uploads and processes a photo image for user avatar. */
    public function uploadPhoto(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        $params = $request->getQueryParams();
        $rawModule = isset($params['module']) && is_string($params['module']) ? trim($params['module']) : null;
        $moduleId = isset($params['module_id']) && is_numeric($params['module_id']) ? (int) $params['module_id'] : null;
        $recordId = isset($params['record_id']) && is_numeric($params['record_id']) ? (int) $params['record_id'] : null;
        $targetModule = $this->resolveTargetModuleName($rawModule, $moduleId);
        $err = $this->authorizeAvatarMutationTarget($ctx, $targetModule, $recordId);
        if ($err !== null) {
            return $err;
        }

        return $this->processUploadedAvatarFile($request);
    }

    private function processUploadedAvatarFile(ServerRequestInterface $request): ResponseInterface
    {
        $file = $this->extractUploadedFile($request->getUploadedFiles());
        if ($file === null) {
            return $this->jsonError($this->psr17, 'No photo file was uploaded.', 400);
        }
        try {
            $result = $this->uploadService->processUpload($file);

            return $this->jsonSuccess($this->psr17, [
                'avatar_url' => $result['avatar_url'],
                'size'       => $result['size'],
                'mime'       => $result['mime'],
                'message'    => 'Photo uploaded successfully.',
            ]);
        } catch (Exception $e) {
            return $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }
    }

    private function authorizeAvatarMutationTarget(
        PermissionContext $ctx,
        ?string $targetModule,
        ?int $recordId
    ): ?ResponseInterface {
        $allowed = false;
        if ($this->guard !== null && $targetModule !== null && $this->isAvatarTierPermitted($targetModule, $ctx)) {
            $isSelfUserProfile = $recordId !== null
                && $recordId > 0
                && $recordId === $ctx->actorUserId
                && in_array($targetModule, self::USER_SELF_MODULES, true);
            $hasEdit = $this->guard->canAction($ctx, 'edit', $targetModule);
            $hasRecord = $this->canEditAvatarTargetRecord($ctx, $targetModule, $recordId);
            $allowed = $isSelfUserProfile || ($hasEdit && $hasRecord);
        }

        return $allowed ? null : $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
    }

    private function canEditAvatarTargetRecord(
        PermissionContext $ctx,
        string $targetModule,
        ?int $recordId,
    ): bool {
        if ($recordId === null || $recordId <= 0 || $this->guard === null) {
            return $this->guard !== null;
        }
        $record = ['id' => $recordId, 'module_name' => $targetModule, 'special_access' => 1];
        if ($this->crudService !== null) {
            try {
                $loaded = $this->crudService->read($targetModule, $recordId, $ctx);
                $record = array_merge($record, $loaded);
            } catch (RecordNotFoundException | PermissionDeniedException | ModuleNotFoundException) {
                return false;
            }
        }

        return $this->guard->canRecord($ctx, $record, 'edit');
    }

    private function isAvatarTierPermitted(string $targetModule, PermissionContext $ctx): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($targetModule, $ctx);
            return true;
        } catch (PermissionDeniedException $e) {
            error_log('[AvatarApiController] Cross-tier avatar mutation denied: ' . $e->getMessage());
            return false;
        }
    }

    private function resolveTargetModuleName(?string $moduleName, ?int $moduleId): ?string
    {
        if ($moduleName !== null && $moduleName !== '') {
            return $moduleName;
        }
        if ($moduleId === null || $this->metadataRepo === null) {
            return 'users';
        }
        $resolved = null;
        try {
            $resolved = $this->metadataRepo->findModuleById($moduleId)->name;
        } catch (ModuleNotFoundException) {
            $resolved = null;
        }

        return $resolved;
    }

    private function canViewCatalog(PermissionContext $ctx): bool
    {
        if ($this->guard === null) {
            return false;
        }

        return $this->guard->canView($ctx, 'users', 'users')
            || $this->guard->canView($ctx, 'dashboard', 'dashboard');
    }

    private function resolveContext(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        if ($request === null) {
            return null;
        }
        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($request);
    }

    /**
     * @param array<string, mixed> $uploadedFiles
     */
    private function extractUploadedFile(array $uploadedFiles): ?UploadedFileInterface
    {
        foreach (['file', 'photo', 'avatar'] as $key) {
            if (($uploadedFiles[$key] ?? null) instanceof UploadedFileInterface) {
                return $uploadedFiles[$key];
            }
        }

        foreach ($uploadedFiles as $entry) {
            $candidate = match (true) {
                $entry instanceof UploadedFileInterface => $entry,
                is_array($entry)                        => $this->extractUploadedFile($entry),
                default                                 => null,
            };
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }
}
