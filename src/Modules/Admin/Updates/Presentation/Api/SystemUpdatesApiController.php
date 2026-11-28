<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Service\ChunkedUpdateUploadService;
use App\Modules\Admin\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Admin\Updates\Presentation\Dto\ApplyStagedUpdateRequestDto;
use App\Modules\Admin\Updates\Presentation\Dto\FinalizeStagedUpdateRequestDto;
use App\Modules\Admin\Updates\Presentation\Dto\InspectUpdatePackageRequestDto;
use App\Modules\Admin\Updates\Presentation\Dto\UploadUpdateChunkRequestDto;
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Versioned REST API Controller for `/api/v1/system/updates*` (Panel Tier 1 Control Plane).
 */
final readonly class SystemUpdatesApiController
{
    use ApiResponseTrait;

    public const string MODULE_NAME = 'system_updates';
    public const string ACTION_APPLY = 'apply_update';
    private const string ERR_VALIDATION = 'Validation failed.';
    private const string ERR_OTHER_OWNER = 'belongs to another';

    private RequestValidationService $validator;

    public function __construct(
        private SystemUpdatesServiceInterface $updatesService,
        private PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $responseFactory,
        private string $basePath,
        ?RequestValidationService $validator = null,
        private ?ProfileMfaPermissionRepositoryInterface $profileMfaRepo = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function overview(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeRead($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $tier = $this->resolveQueryTier($request);

        return $this->jsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => [
                'overview'   => $this->updatesService->getTierOverview($tier),
                'tier_cards' => $this->updatesService->getAllTierCards(),
            ],
        ]);
    }

    public function history(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeRead($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $query = $request->getQueryParams();
        $tier = $this->resolveQueryTier($request);
        $res = $this->updatesService->listHistory(
            $tier,
            max(1, (int) ($query['page'] ?? 1)),
            min(100, max(1, (int) ($query['per_page'] ?? 25)))
        );
        $pages = max(1, (int) ceil($res['total'] / $res['per_page']));

        return $this->jsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => array_map(static fn($r): array => $r->toArray(), $res['items']),
            'meta'    => [
                'tier' => $tier->value, 'page' => $res['page'], 'per_page' => $res['per_page'],
                'total_count' => $res['total'], 'total_pages' => $pages,
            ],
        ]);
    }

    public function historyDetail(int $id, ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeRead($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $record = $this->updatesService->findHistoryEntry($this->resolveQueryTier($request), $id);

        return $record === null
            ? $this->jsonError($this->responseFactory, 'Update history entry not found.', 404)
            : $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $record->toArray()]);
    }

    public function inspect(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $val = $this->validator->validateRequest($request, InspectUpdatePackageRequestDto::class);
        $dto = $val->getDto();
        if (!$val->isValid() || !$dto instanceof InspectUpdatePackageRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $upload = $this->extractUploadedPackageFile($request, 'Missing or failed .zip update package upload.');
        $tier = $this->resolveRequestedTier($dto->targetTier, $request);

        return $upload instanceof ResponseInterface
            ? $upload
            : $this->executeArchiveInspection($tier, $upload, $ctx->actorUserId);
    }

    public function uploadChunk(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $val = $this->validator->validateRequest($request, UploadUpdateChunkRequestDto::class);
        $dto = $val->getDto();
        if (!$val->isValid() || !$dto instanceof UploadUpdateChunkRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $chunk = $this->extractUploadedPackageFile($request, 'Missing binary archive chunk upload.');

        return $chunk instanceof ResponseInterface
            ? $chunk
            : $this->executeChunkAppend($dto, $chunk, $request, $ctx->actorUserId);
    }

    public function apply(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $dto = $this->validateApplyDto($request);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }
        $tier = $this->resolveRequestedTier($dto->targetTier, $request);
        $id = $ctx->actorUserId;

        return $this->runServiceMutation(
            fn(): array => $this->updatesService
                ->applyStagedUpdate($tier, $dto->stagingToken, $id, 'panel:user#' . $id, $dto->deferFinalize),
            'Apply failed',
            'Platform update execution failed.'
        );
    }

    private function validateApplyDto(ServerRequestInterface $request): ApplyStagedUpdateRequestDto|ResponseInterface
    {
        $val = $this->validator->validateRequest($request, ApplyStagedUpdateRequestDto::class);
        $dto = $val->getDto();
        if (!$val->isValid() || !$dto instanceof ApplyStagedUpdateRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $backupMsg = 'Explicit confirmation (confirmBackup=true) is required before applying a system update.';

        return $dto->confirmBackup ? $dto : $this->jsonError($this->responseFactory, $backupMsg, 422);
    }

    public function finalize(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $val = $this->validator->validateRequest($request, FinalizeStagedUpdateRequestDto::class);
        $dto = $val->getDto();
        if (!$val->isValid() || !$dto instanceof FinalizeStagedUpdateRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION, 422, $val->getErrors());
        }
        $tier = $this->resolveRequestedTier($dto->targetTier, $request);

        return $this->runServiceMutation(
            fn(): array => $this->updatesService->finalizeStagedUpdate($tier, $dto->finalizeToken, $ctx->actorUserId),
            'Finalize failed',
            'Platform update finalization failed.'
        );
    }

    public function discardStaged(string $token, ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($req, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        try {
            $this->updatesService->discardStagedPackage($this->resolveQueryTier($req), $token, $ctx->actorUserId);

            return $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => ['discarded' => true]]);
        } catch (UpdaterException $e) {
            $code = str_contains(strtolower($e->getMessage()), self::ERR_OTHER_OWNER) ? 403 : 404;

            return $this->jsonError($this->responseFactory, $e->getMessage(), $code);
        }
    }

    private function executeArchiveInspection(
        AppTier $tier,
        UploadedFileInterface $upload,
        int $actorId,
    ): ResponseInterface {
        $tempPath = '';
        try {
            $tempPath = (new ChunkedUpdateUploadService($this->basePath))->writeVerifiedSingleUpload($upload);
            $name = (string) ($upload->getClientFilename() ?? 'update-package.zip');
            $preview = $this->updatesService->inspectUploadedPackage($tier, $tempPath, $name, $actorId);

            return $this->jsonResponse($this->responseFactory, [
                'success' => $preview->readyToInstall, 'data' => $preview->toArray(),
                'error'   => $preview->readyToInstall ? null : implode(' ', $preview->validationErrors),
            ], $preview->readyToInstall ? 200 : 422);
        } catch (UpdaterException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        } catch (Exception $e) {
            error_log('[SystemUpdatesApiController] Inspect failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to inspect update archive.', 500);
        } finally {
            if ($tempPath !== '' && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function executeChunkAppend(
        UploadUpdateChunkRequestDto $dto,
        UploadedFileInterface $chunk,
        ServerRequestInterface $request,
        int $actorId,
    ): ResponseInterface {
        $tempChunk = '';
        try {
            $tempChunk = (new ChunkedUpdateUploadService($this->basePath))
                ->writeTempChunkStream($chunk, $dto->chunkIndex === 0);
            $tier = $this->resolveRequestedTier($dto->targetTier, $request);
            $data = $this->updatesService->appendAndInspectChunk(
                $tier,
                $dto->uploadId,
                $dto->chunkIndex,
                $dto->totalChunks,
                $dto->fileName,
                $tempChunk,
                $actorId
            );
            $ok = !($data['complete'] ?? false) || (bool) ($data['ready_to_install'] ?? false);
            $errs = is_array($data['validation_errors'] ?? null) ? $data['validation_errors'] : [];

            return $this->jsonResponse($this->responseFactory, [
                'success' => $ok, 'data' => $data, 'error' => $ok ? null : implode(' ', $errs),
            ], $ok ? 200 : 422);
        } catch (UpdaterException $e) {
            $code = str_contains(strtolower($e->getMessage()), self::ERR_OTHER_OWNER) ? 403 : 422;

            return $this->jsonError($this->responseFactory, $e->getMessage(), $code);
        } catch (Exception $e) {
            error_log('[SystemUpdatesApiController] Chunk upload failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to process update archive chunk.', 500);
        } finally {
            if ($tempChunk !== '' && is_file($tempChunk)) {
                @unlink($tempChunk);
            }
        }
    }

    /** @param callable(): array<string, mixed> $fn */
    private function runServiceMutation(callable $fn, string $logTag, string $fallbackMsg): ResponseInterface
    {
        try {
            return $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $fn()]);
        } catch (UpdaterException $e) {
            $code = str_contains(strtolower($e->getMessage()), self::ERR_OTHER_OWNER) ? 403 : 422;

            return $this->jsonError($this->responseFactory, $e->getMessage(), $code);
        } catch (Exception $e) {
            error_log('[SystemUpdatesApiController] ' . $logTag . ': ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, $fallbackMsg, 500);
        }
    }

    private function authorizeRead(ServerRequestInterface $request, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->authorizeActorAndScope($request, $ctx, false)
            ?? ($this->permissionGuard->canView($ctx, self::MODULE_NAME)
                ? null
                : $this->jsonError($this->responseFactory, 'Access denied: missing view capability.', 403));
    }

    private function authorizeMutation(ServerRequestInterface $request, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->authorizeActorAndScope($request, $ctx, true)
            ?? ($this->permissionGuard->canAction($ctx, self::ACTION_APPLY, self::MODULE_NAME)
                ? $this->checkDeclarativeProfileMfa($request, $ctx)
                : $this->jsonError($this->responseFactory, 'Access denied: missing apply_update capability.', 403));
    }

    private function authorizeActorAndScope(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        bool $mutation,
    ): ?ResponseInterface {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        if ($ctx->actorTierId !== AppTier::Panel->tierId()) {
            return $this->jsonError($this->responseFactory, 'Access denied: Panel tier required.', 403);
        }
        $scopes = $request->getAttribute('api_key_scopes');
        $allowed = $mutation
            ? ['*', 'system:write', 'system_updates:write']
            : ['*', 'system:read', 'system:write', 'system_updates:read', 'system_updates:write'];

        return is_array($scopes) && array_intersect($allowed, $scopes) === []
            ? $this->jsonError($this->responseFactory, 'Insufficient API key scopes.', 403)
            : null;
    }

    private function checkDeclarativeProfileMfa(
        ServerRequestInterface $request,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $profileId = $ctx->actorProfileId;
        $needsCheck = $this->profileMfaRepo !== null && $this->sudoMiddleware !== null
            && $profileId !== null && $profileId > 0 && $request->getAttribute('auth_type') === 'session'
            && ($this->profileMfaRepo->requiresMfaForAction($profileId, self::ACTION_APPLY, self::MODULE_NAME)
                || $this->profileMfaRepo->requiresMfaForModuleOperation($profileId, self::MODULE_NAME, 'edit'));
        if (!$needsCheck || $this->sudoMiddleware === null) {
            return null;
        }
        $session = $this->sudoMiddleware->resolveRequestSession($request);
        $userId = $this->sudoMiddleware->resolveRequestUserId($request);
        $reAuth = $this->sudoMiddleware->getReAuthService();
        if ($session === null || $userId === null) {
            return $this->sudoMiddleware->buildMfaDecisionResponse($request, false);
        }
        $enrolled = $reAuth instanceof ReAuthenticationService && $reAuth->hasActiveMfaForUser($userId);
        $fresh = $enrolled && $reAuth->hasFreshMfa($session, HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS);

        return !$reAuth instanceof ReAuthenticationService || $fresh
            ? null
            : $this->sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }

    private function extractUploadedPackageFile(
        ServerRequestInterface $req,
        string $msg,
    ): UploadedFileInterface|ResponseInterface {
        $files = $req->getUploadedFiles();
        $f = $files['chunk'] ?? $files['package'] ?? $files['file'] ?? null;

        return !$f instanceof UploadedFileInterface || $f->getError() !== UPLOAD_ERR_OK
            ? $this->jsonError($this->responseFactory, $msg, 400)
            : $f;
    }

    private function resolveQueryTier(ServerRequestInterface $request): AppTier
    {
        $raw = $request->getQueryParams()['tier'] ?? $request->getQueryParams()['target_tier'] ?? null;

        return $this->resolveRequestedTier(is_string($raw) ? $raw : null, $request);
    }

    private function resolveRequestedTier(?string $explicit, ServerRequestInterface $request): AppTier
    {
        $fromExplicit = $explicit !== null && trim($explicit) !== ''
            ? AppTier::tryFromProfile(strtolower(trim($explicit)))
            : null;
        $qTier = $request->getQueryParams()['tier'] ?? null;
        $fromQuery = is_string($qTier) ? AppTier::tryFromProfile(strtolower(trim($qTier))) : null;

        return $fromExplicit ?? $fromQuery ?? AppTier::Panel;
    }
}
