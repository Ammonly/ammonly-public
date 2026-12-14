<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Service\ChunkedUpdateUploadService;
use App\Modules\Admin\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Admin\Updates\Presentation\Dto\{
    ApplyStagedUpdateRequestDto, FinalizeStagedUpdateRequestDto, InspectRemoteHotfixUrlRequestDto,
    InspectUpdatePackageRequestDto, UploadUpdateChunkRequestDto
};
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface, UploadedFileInterface};

/** Versioned REST API Controller for `/api/v1/system/updates*` (Panel Tier 1 Control Plane). */
final readonly class SystemUpdatesApiController
{
    use ApiResponseTrait;

    public const string MODULE_NAME = 'system_updates';
    public const string ACTION_APPLY = 'apply_update';
    private const int MAX_UPLOAD_BYTES = 134_217_728;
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

    public function createHotfixesController(): SystemHotfixesApiController
    {
        return new SystemHotfixesApiController(
            $this->updatesService, $this->permissionGuard, $this->responseFactory,
            $this->basePath, $this->validator, $this->profileMfaRepo, $this->sudoMiddleware, $this
        );
    }

    public function overview(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeRead($request, $ctx)) !== null) {
            return $denied;
        }
        $ov = $this->updatesService->getTierOverview($this->resolveQueryTier($request));
        return $this->jsonResponse($this->responseFactory, [
            'success' => true, 'data' => ['overview' => $ov, 'tier_cards' => $this->updatesService->getAllTierCards()],
        ]);
    }
    public function verifyIntegrity(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($request, $ctx)) !== null) {
            return $denied;
        }
        $dto = $this->validateDto($request, InspectUpdatePackageRequestDto::class);
        if (!$dto instanceof InspectUpdatePackageRequestDto) {
            return $dto;
        }
        $data = $this->updatesService->verifyIntegrity($this->resolveRequestedTier($dto->targetTier, $request));
        return $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $data]);
    }
    public function history(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeRead($request, $ctx)) !== null) {
            return $denied;
        }
        $q = $request->getQueryParams();
        $tier = $this->resolveQueryTier($request);
        $res = $this->updatesService->listHistory(
            $tier, max(1, (int) ($q['page'] ?? 1)), min(100, max(1, (int) ($q['per_page'] ?? 25)))
        );
        return $this->jsonResponse($this->responseFactory, [
            'success' => true, 'data' => array_map(static fn($r): array => $r->toArray(), $res['items']),
            'meta' => [
                'tier' => $tier->value, 'page' => $res['page'], 'per_page' => $res['per_page'],
                'total_count' => $res['total'], 'total_pages' => max(1, (int) ceil($res['total'] / $res['per_page'])),
            ],
        ]);
    }
    public function historyDetail(int $id, ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeRead($request, $ctx)) !== null) {
            return $denied;
        }
        $record = $this->updatesService->findHistoryEntry($this->resolveQueryTier($request), $id);
        return $record === null
            ? $this->jsonError($this->responseFactory, 'Update history entry not found.', 404)
            : $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $record->toArray()]);
    }
    public function inspect(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($request, $ctx)) !== null) {
            return $denied;
        }
        $dto = $this->validateDto($request, InspectUpdatePackageRequestDto::class);
        $upload = !$dto instanceof InspectUpdatePackageRequestDto ? $dto : $this->extractVerifiedZipUpload($request);
        if ($upload instanceof ResponseInterface) {
            return $upload;
        }
        return $this->executeArchiveInspection(
            $this->resolveRequestedTier($dto->targetTier, $request), $upload, $ctx->actorUserId
        );
    }
    public function uploadChunk(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($request, $ctx)) !== null) {
            return $denied;
        }
        $dto = $this->validateDto($request, UploadUpdateChunkRequestDto::class);
        $chunk = !$dto instanceof UploadUpdateChunkRequestDto
            ? $dto : $this->extractUploadedPackageFile($request, 'Missing binary archive chunk upload.');
        return $chunk instanceof ResponseInterface
            ? $chunk : $this->executeChunkAppend($dto, $chunk, $request, $ctx->actorUserId);
    }
    public function inspectUrl(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($request, $ctx)) !== null) {
            return $denied;
        }
        $dto = $this->validateDto($request, InspectRemoteHotfixUrlRequestDto::class);
        if (!$dto instanceof InspectRemoteHotfixUrlRequestDto) {
            return $dto;
        }
        $tier = $this->resolveRequestedTier($dto->targetTier, $request);
        return $this->executeRemoteReleaseInspection($tier, $dto, $ctx->actorUserId);
    }

    public function apply(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($request, $ctx)) !== null) {
            return $denied;
        }
        $dto = $this->validateApplyDto($request);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }
        $tier = $this->resolveRequestedTier($dto->targetTier, $request);
        $uid = $ctx->actorUserId;
        return $this->runServiceMutation(
            fn(): array => $this->updatesService
                ->applyStagedUpdate($tier, $dto->stagingToken, $uid, 'panel:user#' . $uid, $dto->deferFinalize),
            'Apply failed', 'Platform update execution failed.'
        );
    }

    public function finalize(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($request, $ctx)) !== null) {
            return $denied;
        }
        $dto = $this->validateDto($request, FinalizeStagedUpdateRequestDto::class);
        if (!$dto instanceof FinalizeStagedUpdateRequestDto) {
            return $dto;
        }
        $tier = $this->resolveRequestedTier($dto->targetTier, $request);
        return $this->runServiceMutation(
            fn(): array => $this->updatesService->finalizeStagedUpdate($tier, $dto->finalizeToken, $ctx->actorUserId),
            'Finalize failed', 'Platform update finalization failed.'
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return T|ResponseInterface
     */
    private function validateDto(ServerRequestInterface $req, string $dtoClass): object
    {
        $val = $this->validator->validateRequest($req, $dtoClass);
        $dto = $val->getDto();
        return ($val->isValid() && is_object($dto) && is_a($dto, $dtoClass))
            ? $dto : $this->jsonError($this->responseFactory, self::ERR_VALIDATION, 422, $val->getErrors());
    }

    public function discardStaged(string $token, ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        if (($denied = $this->authorizeMutation($req, $ctx)) !== null) {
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

    private function executeRemoteReleaseInspection(
        AppTier $tier, InspectRemoteHotfixUrlRequestDto $dto, int $actorId,
    ): ResponseInterface {
        return $this->runPreviewCallback(
            fn(): StagedUpdatePreviewDto => $this->updatesService
                ->inspectRemoteReleaseUrl($tier, $dto->url, $actorId, $dto->expectedSha256),
            'inspectUrl failed', 'Failed to download and inspect remote release.'
        );
    }

    private function validateApplyDto(ServerRequestInterface $request): ApplyStagedUpdateRequestDto|ResponseInterface
    {
        $dto = $this->validateDto($request, ApplyStagedUpdateRequestDto::class);
        if (!$dto instanceof ApplyStagedUpdateRequestDto) {
            return $dto;
        }
        $backupMsg = 'Explicit confirmation (confirmBackup=true) is required before applying a system update.';
        return $dto->confirmBackup ? $dto : $this->jsonError($this->responseFactory, $backupMsg, 422);
    }

    private function executeArchiveInspection(
        AppTier $tier, UploadedFileInterface $upload, int $actorId,
    ): ResponseInterface {
        $tempPath = '';
        $inspectFn = function () use ($tier, $upload, $actorId, &$tempPath): StagedUpdatePreviewDto {
            $tempPath = $this->writeTempUpload($upload);
            $name = (string) ($upload->getClientFilename() ?? 'update-package.zip');
            return $this->updatesService->inspectUploadedPackage($tier, $tempPath, $name, $actorId);
        };
        try {
            return $this->runPreviewCallback($inspectFn, 'Inspect failed', 'Failed to inspect update archive.');
        } finally {
            if ($tempPath !== '' && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /** @param callable(): StagedUpdatePreviewDto $fn */
    private function runPreviewCallback(callable $fn, string $logTag, string $fallbackMsg): ResponseInterface
    {
        try {
            $p = $fn();
            return $this->jsonResponse($this->responseFactory, [
                'success' => $p->readyToInstall, 'data' => $p->toArray(),
                'error'   => $p->readyToInstall ? null : implode(' ', $p->validationErrors),
            ], $p->readyToInstall ? 200 : 422);
        } catch (UpdaterException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        } catch (Exception $e) {
            error_log('[SystemUpdatesApiController] ' . $logTag . ': ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, $fallbackMsg, 500);
        }
    }

    private function executeChunkAppend(
        UploadUpdateChunkRequestDto $dto, UploadedFileInterface $chunk, ServerRequestInterface $request, int $actorId,
    ): ResponseInterface {
        $tempChunk = '';
        try {
            $tempChunk = (new ChunkedUpdateUploadService($this->basePath))
                ->writeTempChunkStream($chunk, $dto->chunkIndex === 0);
            $tier = $this->resolveRequestedTier($dto->targetTier, $request);
            $data = $this->updatesService->appendAndInspectChunk(
                $tier, $dto->uploadId, $dto->chunkIndex, $dto->totalChunks, $dto->fileName, $tempChunk, $actorId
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

    public function authorizeRead(ServerRequestInterface $request, PermissionContext $ctx): ?ResponseInterface
    {
        if (($denied = $this->authorizeActorAndScope($request, $ctx, false)) !== null) {
            return $denied;
        }
        return ($this->isVerifiedPanelControlPlaneCall($request)
            || $this->permissionGuard->canView($ctx, self::MODULE_NAME))
            ? null : $this->jsonError($this->responseFactory, 'Access denied: missing view capability.', 403);
    }

    public function authorizeMutation(ServerRequestInterface $request, PermissionContext $ctx): ?ResponseInterface
    {
        if (($denied = $this->authorizeActorAndScope($request, $ctx, true)) !== null) {
            return $denied;
        }
        if ($this->isVerifiedPanelControlPlaneCall($request)) {
            return null;
        }
        return $this->permissionGuard->canAction($ctx, self::ACTION_APPLY, self::MODULE_NAME)
            ? SystemHotfixesApiController::verifyProfileMfa(
                $request, $ctx, $this->profileMfaRepo, $this->sudoMiddleware
            )
            : $this->jsonError($this->responseFactory, 'Access denied: missing apply_update capability.', 403);
    }
    private function isVerifiedPanelControlPlaneCall(ServerRequestInterface $request): bool
    {
        $issuer = $request->getAttribute('issuer_tier');
        $appTier = $request->getAttribute('app_tier');
        return $issuer instanceof AppTier && $issuer->isControlPlane()
            && $request->getAttribute('tier_signature_verified') === true
            && $appTier instanceof AppTier && !$appTier->isControlPlane();
    }
    private function authorizeActorAndScope(
        ServerRequestInterface $request, PermissionContext $ctx, bool $mutation,
    ): ?ResponseInterface {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        if ($ctx->actorTierId !== AppTier::panel()->tierId()) {
            return $this->jsonError($this->responseFactory, 'Access denied: Panel tier required.', 403);
        }
        $scopes = $request->getAttribute('api_key_scopes');
        $allowed = $mutation ? ['*', 'system:write', 'system_updates:write']
            : ['*', 'system:read', 'system:write', 'system_updates:read', 'system_updates:write'];
        return is_array($scopes) && array_intersect($allowed, $scopes) === []
            ? $this->jsonError($this->responseFactory, 'Insufficient API key scopes.', 403) : null;
    }
    public function extractVerifiedZipUpload(
        ServerRequestInterface $request, int $maxBytes = self::MAX_UPLOAD_BYTES, string $kind = 'update',
    ): UploadedFileInterface|ResponseInterface {
        $file = $request->getUploadedFiles()['package'] ?? $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->jsonError($this->responseFactory, "Missing or failed .zip {$kind} package upload.", 400);
        }
        $err = SystemHotfixesApiController::validateZipUploadFile($file, $maxBytes, $kind);
        return $err !== null ? $this->jsonError($this->responseFactory, $err, 422) : $file;
    }
    private function extractUploadedPackageFile(
        ServerRequestInterface $req, string $msg,
    ): UploadedFileInterface|ResponseInterface {
        $files = $req->getUploadedFiles();
        $f = $files['chunk'] ?? $files['package'] ?? $files['file'] ?? null;
        return !$f instanceof UploadedFileInterface || $f->getError() !== UPLOAD_ERR_OK
            ? $this->jsonError($this->responseFactory, $msg, 400) : $f;
    }
    public function writeTempUpload(UploadedFileInterface $file): string
    {
        return SystemHotfixesApiController::persistVerifiedTempUpload($this->basePath, $file);
    }
    private function resolveQueryTier(ServerRequestInterface $request): AppTier
    {
        return $this->resolveRequestedTier(null, $request);
    }

    public function resolveRequestedTier(?string $explicit, ServerRequestInterface $request): AppTier
    {
        $attrTier = $request->getAttribute('app_tier');
        $runtimeTier = $attrTier instanceof AppTier ? $attrTier : (new TierPrefixResolver())->resolveTier();
        if (!$runtimeTier->isControlPlane()) {
            return $runtimeTier;
        }
        $expTier = ($explicit !== null && trim($explicit) !== '')
            ? AppTier::tryFromProfile(strtolower(trim($explicit))) : null;
        $q = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($request);
        $qTier = is_string($q) && trim($q) !== '' ? AppTier::tryFromProfile(strtolower(trim($q))) : null;
        return $expTier ?? $qTier ?? $runtimeTier;
    }
}
