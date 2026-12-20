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
use App\Core\Security\Validation\FileValidatorService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Dto\StagedHotfixPreviewDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Modules\Admin\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Admin\Updates\Presentation\Dto\ApplyStagedUpdateRequestDto;
use App\Modules\Admin\Updates\Presentation\Dto\InspectRemoteHotfixUrlRequestDto;
use App\Modules\Admin\Updates\Presentation\Dto\InspectUpdatePackageRequestDto;
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Versioned REST API Controller for `/api/v1/system/updates/hotfixes*` (List 2 — Manual Hotfixes).
 *
 * @package App\Modules\Admin\Updates\Presentation\Api
 */
final readonly class SystemHotfixesApiController
{
    use ApiResponseTrait;

    private const int MAX_HOTFIX_UPLOAD_BYTES = 26_214_400;
    private const string ERR_VALIDATION_FAILED = 'Validation failed.';

    private RequestValidationService $validator;
    private SystemUpdatesApiController $parentController;

    public function __construct(
        private SystemUpdatesServiceInterface $updatesService,
        PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $responseFactory,
        string $basePath,
        ?RequestValidationService $validator = null,
        mixed ...$extraDeps
    ) {
        $profileMfaRepo = $extraDeps['profileMfaRepo'] ?? ($extraDeps[0] ?? null);
        $sudoMiddleware = $extraDeps['sudoMiddleware'] ?? ($extraDeps[1] ?? null);
        $parentCtrl = $extraDeps['parentController'] ?? ($extraDeps[2] ?? null);
        $this->validator = $validator ?? new RequestValidationService();
        if ($parentCtrl instanceof SystemUpdatesApiController) {
            $this->parentController = $parentCtrl;
        } else {
            $mfaRepo = $profileMfaRepo instanceof ProfileMfaPermissionRepositoryInterface ? $profileMfaRepo : null;
            $sudoMw = $sudoMiddleware instanceof SudoModeMiddleware ? $sudoMiddleware : null;
            $this->parentController = new SystemUpdatesApiController(
                $updatesService,
                $permissionGuard,
                $responseFactory,
                $basePath,
                $this->validator,
                $mfaRepo,
                $sudoMw
            );
        }
    }

    public function list(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->parentController->authorizeRead($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $q = $request->getQueryParams();
        $tier = $this->parentController->resolveRequestedTier(null, $request);
        $res = $this->updatesService->listHotfixes(
            $tier,
            max(1, (int) ($q['page'] ?? 1)),
            min(100, max(1, (int) ($q['per_page'] ?? 25)))
        );

        return $this->jsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => array_map(static fn($r): array => $r->toArray(), $res['items']),
            'meta'    => [
                'tier' => $tier->value, 'page' => $res['page'], 'per_page' => $res['per_page'],
                'total_count' => $res['total'], 'total_pages' => max(1, (int) ceil($res['total'] / $res['per_page'])),
            ],
        ]);
    }

    public function detail(int $id, ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->parentController->authorizeRead($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $tier = $this->parentController->resolveRequestedTier(null, $request);
        $record = $this->updatesService->findHotfixEntry($tier, $id);

        return $record === null
            ? $this->jsonError($this->responseFactory, 'Hotfix history entry not found.', 404)
            : $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $record->toArray()]);
    }

    public function inspectZip(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->parentController->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validator->validateRequest($request, InspectUpdatePackageRequestDto::class);
        $dto = $validation->getDto();
        $upload = !$validation->isValid() || !$dto instanceof InspectUpdatePackageRequestDto
            ? $this->jsonError($this->responseFactory, self::ERR_VALIDATION_FAILED, 422, $validation->getErrors())
            : $this->parentController->extractVerifiedZipUpload($request, self::MAX_HOTFIX_UPLOAD_BYTES, 'hotfix');
        if ($upload instanceof ResponseInterface) {
            return $upload;
        }
        $tier = $this->parentController->resolveRequestedTier($dto->targetTier, $request);

        return $this->executeZipInspection($tier, $upload, $ctx->actorUserId);
    }

    public function inspectUrl(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->parentController->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validator->validateRequest($request, InspectRemoteHotfixUrlRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof InspectRemoteHotfixUrlRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION_FAILED, 422, $validation->getErrors());
        }
        $tier = $this->parentController->resolveRequestedTier($dto->targetTier, $request);

        return $this->executeRemoteUrlInspection($tier, $dto, $ctx->actorUserId);
    }

    public function apply(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->parentController->authorizeMutation($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }
        $dto = $this->validateApplyDto($request);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }
        $tier = $this->parentController->resolveRequestedTier($dto->targetTier, $request);

        return $this->executeHotfixApply($tier, $dto->stagingToken, $ctx->actorUserId);
    }

    private function validateApplyDto(ServerRequestInterface $request): ApplyStagedUpdateRequestDto|ResponseInterface
    {
        $validation = $this->validator->validateRequest($request, ApplyStagedUpdateRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof ApplyStagedUpdateRequestDto) {
            return $this->jsonError($this->responseFactory, self::ERR_VALIDATION_FAILED, 422, $validation->getErrors());
        }
        $msg = 'Explicit confirmation (confirmBackup=true) is required before applying a hotfix.';

        return $dto->confirmBackup ? $dto : $this->jsonError($this->responseFactory, $msg, 422);
    }

    private function executeRemoteUrlInspection(
        AppTier $tier,
        InspectRemoteHotfixUrlRequestDto $dto,
        int $actorId,
    ): ResponseInterface {
        try {
            $preview = $this->updatesService->inspectRemoteHotfixUrl($tier, $dto->url, $actorId, $dto->expectedSha256);

            return $this->buildPreviewResponse($preview);
        } catch (UpdaterException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        } catch (Exception $e) {
            error_log('[SystemHotfixesApiController] inspectUrl failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to download and inspect remote hotfix.', 500);
        }
    }

    private function executeHotfixApply(AppTier $tier, string $token, int $actorId): ResponseInterface
    {
        try {
            $res = $this->updatesService->applyStagedHotfix($tier, $token, $actorId, 'panel:user#' . $actorId);

            return $this->jsonResponse($this->responseFactory, ['success' => true, 'data' => $res]);
        } catch (UpdaterException $e) {
            $code = str_contains(strtolower($e->getMessage()), 'belongs to another') ? 403 : 422;

            return $this->jsonError($this->responseFactory, $e->getMessage(), $code);
        } catch (Exception $e) {
            error_log('[SystemHotfixesApiController] apply failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Hotfix installation execution failed.', 500);
        }
    }

    private function executeZipInspection(
        AppTier $tier,
        UploadedFileInterface $upload,
        int $actorId,
    ): ResponseInterface {
        $tempPath = '';
        $response = null;
        try {
            $tempPath = $this->parentController->writeTempUpload($upload);
            $name = (string) ($upload->getClientFilename() ?? 'hotfix.zip');
            $response = $this->buildPreviewResponse(
                $this->updatesService->inspectUploadedHotfix($tier, $tempPath, $name, $actorId)
            );
        } catch (UpdaterException $e) {
            $response = $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        } catch (Exception $e) {
            error_log('[SystemHotfixesApiController] inspectZip failed: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Failed to inspect hotfix archive.', 500);
        } finally {
            if ($tempPath !== '' && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }

        return $response;
    }

    private function buildPreviewResponse(StagedHotfixPreviewDto $preview): ResponseInterface
    {
        $hasErr = $preview->validationErrors !== [];

        return $this->jsonResponse($this->responseFactory, [
            'success' => !$hasErr,
            'data'    => $preview->toArray(),
            'error'   => $hasErr ? implode(' ', $preview->validationErrors) : null,
        ], $hasErr ? 422 : 200);
    }

    public static function validateZipUploadFile(UploadedFileInterface $file, int $maxBytes, string $kind): ?string
    {
        $clientName = strtolower((string) ($file->getClientFilename() ?? ''));
        $size = $file->getSize();
        if ($clientName !== '' && !str_ends_with($clientName, '.zip')) {
            return "Only .zip {$kind} archives are accepted.";
        }
        $limitMb = (int) round($maxBytes / 1_048_576);
        if ($size === null || $size < 22 || $size > $maxBytes) {
            return ucfirst($kind) . " archive must be non-empty and <= {$limitMb} MB.";
        }
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $hdr = $stream->read(4);
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return (new FileValidatorService())->hasZipMagicBytes($hdr)
            ? null
            : 'Invalid ZIP magic bytes rejected.';
    }

    public static function persistVerifiedTempUpload(string $basePath, UploadedFileInterface $file): string
    {
        $tempDir = $basePath . '/storage/temp';
        SafeDirectory::ensure($tempDir, 0750);
        $tempPath = $tempDir . '/upload_upd_' . bin2hex(random_bytes(8)) . '.zip';
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        file_put_contents($tempPath, $stream->getContents());
        @chmod($tempPath, 0600);
        try {
            (new FileValidatorService())->assertValidZipFile($tempPath);
        } catch (InvalidArgumentException $e) {
            @unlink($tempPath);
            throw new UpdaterException($e->getMessage(), 0, $e);
        }

        return $tempPath;
    }

    public static function verifyProfileMfa(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?ProfileMfaPermissionRepositoryInterface $profileMfaRepo,
        ?SudoModeMiddleware $sudoMiddleware,
    ): ?ResponseInterface {
        $profileId = $ctx->actorProfileId;
        $needsCheck = \App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate::isOperationStepUpEnabled()
            && $profileMfaRepo !== null
            && $sudoMiddleware !== null
            && $profileId !== null && $profileId > 0
            && $request->getAttribute('auth_type') === 'session'
            && ($profileMfaRepo->requiresMfaForAction(
                $profileId,
                SystemUpdatesApiController::ACTION_APPLY,
                SystemUpdatesApiController::MODULE_NAME
            ) || $profileMfaRepo->requiresMfaForModuleOperation(
                $profileId,
                SystemUpdatesApiController::MODULE_NAME,
                'edit'
            ));
        if (!$needsCheck || $sudoMiddleware === null) {
            return null;
        }
        $session = $sudoMiddleware->resolveRequestSession($request);
        $userId = $sudoMiddleware->resolveRequestUserId($request);
        $reAuth = $sudoMiddleware->getReAuthService();
        if ($session === null || $userId === null) {
            return $sudoMiddleware->buildMfaDecisionResponse($request, false);
        }
        $enrolled = $reAuth instanceof ReAuthenticationService && $reAuth->hasActiveMfaForUser($userId);
        $fresh = $enrolled && $reAuth->hasFreshMfa($session, HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS);

        return !$reAuth instanceof ReAuthenticationService || $fresh
            ? null
            : $sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }
}
