<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Cms\Start\Pages\Application\DTO\RestoreContentVersionDto;
use App\Modules\Cms\Start\Pages\Application\Service\ContentVersionManagerService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller exposing CMS content version history and snapshot restore endpoints.
 *
 * Strictly enforces authentication, cross-tier boundaries, CBAC (`canView`, `canAction`, `canRecord`),
 * and centralized DTO validation via `RequestValidationService`.
 *
 * @package App\Modules\Cms\Start\Pages\Presentation\Api
 */
final readonly class ContentVersionsApiController
{
    use ApiResponseTrait;

    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_RECORD_NOT_FOUND = 'Record not found.';

    public function __construct(
        private ContentVersionManagerService $versionService,
        private UniversalCrudServiceInterface $crudService,
        private ResponseFactoryInterface $factory,
        private PermissionGuard $guard,
        private RequestValidationService $validator = new RequestValidationService(),
    ) {
    }

    /** Handles GET `/api/v1/engine/{module}/{id}/content-versions`. */
    public function actionList(
        ServerRequestInterface $request,
        string $module,
        int $recordId,
        PermissionContext $context,
    ): ResponseInterface {
        [$error, $entityType] = $this->preflightModule($module, $context);
        if ($error !== null) {
            return $error;
        }

        try {
            $level = $this->resolveLevel($request, $module, $context);
            $response = $this->assertReadAccess($module, $recordId, $context);
            if ($response === null) {
                if ($this->crudService instanceof UniversalCrudService) {
                    $this->crudService->read($module, $recordId, $context, $level);
                } else {
                    $this->crudService->read($module, $recordId, $context);
                }
                $versions = $this->versionService->listVersions((string) $entityType, $recordId);
                $response = $this->jsonSuccess($this->factory, [
                    'module'    => $module,
                    'record_id' => $recordId,
                    'versions'  => $versions,
                    'count'     => count($versions),
                ]);
            }
        } catch (RecordNotFoundException) {
            $response = $this->jsonError($this->factory, self::ERR_RECORD_NOT_FOUND, 404);
        } catch (PermissionDeniedException) {
            $response = $this->jsonError($this->factory, self::ERR_ACCESS_DENIED, 403);
        }

        return $response;
    }

    /** Handles POST `/api/v1/engine/{module}/{id}/content-versions-restore`. */
    public function actionRestore(
        ServerRequestInterface $request,
        string $module,
        int $recordId,
        PermissionContext $context,
    ): ResponseInterface {
        [$error, $entityType] = $this->preflightModule($module, $context);
        if ($error !== null) {
            return $error;
        }

        $validation = $this->validator->validateRequest($request, RestoreContentVersionDto::class);
        if (!$validation->isValid || !$validation->dto instanceof RestoreContentVersionDto) {
            return $this->jsonValidation($this->factory, $validation->errors);
        }

        try {
            $level = $this->resolveLevel($request, $module, $context);
            $response = $this->executeRestore(
                $module,
                (string) $entityType,
                $recordId,
                $validation->dto,
                $context,
                $level
            );
        } catch (RecordNotFoundException) {
            $response = $this->jsonError($this->factory, self::ERR_RECORD_NOT_FOUND, 404);
        } catch (PermissionDeniedException) {
            $response = $this->jsonError($this->factory, self::ERR_ACCESS_DENIED, 403);
        }

        return $response;
    }

    /** @return array{0: ?ResponseInterface, 1: ?string} */
    private function preflightModule(string $module, PermissionContext $context): array
    {
        if ($context->actorUserId <= 0) {
            return [$this->jsonError($this->factory, 'Authentication required.', 401), null];
        }
        $entityType = ContentVersionManagerService::resolveEntityType($module);
        if ($entityType === null) {
            $err = $this->jsonError($this->factory, 'Content versioning is not enabled for this module.', 404);

            return [$err, null];
        }

        return [null, $entityType];
    }

    private function assertReadAccess(
        string $module,
        int $recordId,
        PermissionContext $context,
    ): ?ResponseInterface {
        if (!$this->guard->canView($context, 'module', $module)) {
            return $this->jsonError($this->factory, self::ERR_ACCESS_DENIED, 403);
        }
        if ($this->crudService instanceof UniversalCrudService
            && !$this->crudService->canAccessRecord($module, $recordId, $context, 'read')
        ) {
            return $this->jsonError($this->factory, 'Record access denied.', 403);
        }

        return null;
    }

    private function executeRestore(
        string $module,
        string $entityType,
        int $recordId,
        RestoreContentVersionDto $dto,
        PermissionContext $context,
        ?string $level,
    ): ResponseInterface {
        if (!$this->guard->canView($context, 'module', $module)
            || !$this->guard->canAction($context, 'edit', $module)
        ) {
            return $this->jsonError($this->factory, 'Edit permission required.', 403);
        }
        if ($this->crudService instanceof UniversalCrudService
            && !$this->crudService->canAccessRecord($module, $recordId, $context, 'update')
        ) {
            return $this->jsonError($this->factory, 'Record write access denied.', 403);
        }

        $restored = $this->versionService->restoreVersion(
            $module,
            $entityType,
            $recordId,
            $dto->versionId,
            $context,
            $level,
            $dto->versionNote
        );

        return $restored === null
            ? $this->jsonError($this->factory, 'Version snapshot not found for this record.', 404)
            : $this->jsonSuccess($this->factory, $restored);
    }

    private function resolveLevel(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context,
    ): ?string {
        CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
        $raw = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($request);
        $level = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;

        return CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
    }
}
