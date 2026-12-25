<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Application\Dto\ExportModalQueryDto;
use App\Core\DataExchange\Application\Dto\ExportRequestDto;
use App\Core\DataExchange\Application\Dto\StartImportRequestDto;
use App\Core\DataExchange\Application\Security\DataExchangeCapabilityPolicy;
use App\Core\DataExchange\Application\Service\DataExchangePortalService;
use App\Core\DataExchange\Application\Service\DataExportService;
use App\Core\DataExchange\Application\Service\DataExportServiceInterface;
use App\Core\DataExchange\Application\Service\DataImportServiceInterface;
use App\Core\DataExchange\Application\Service\ExportStorageManager;
use App\Core\DataExchange\Application\Service\ImportStagingPathResolver;
use App\Core\DataExchange\Application\Service\ImportUploadStagingService;
use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\DataExchange\Infrastructure\Reader\XmlPayloadSecurityGuard;
use App\Core\DataExchange\Presentation\Http\ExportDownloadResponseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Security\Validation\FileValidatorService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX & Web Controller managing Data Import and Export workflows across all engine modules.
 *
 * Enforces DTO validation via `RequestValidationService`, fail-closed DI `PermissionGuard` CBAC,
 * upload byte/XXE validation via `ImportUploadStagingService`, and non-privileged queue payloads.
 *
 * @package App\Core\DataExchange\Presentation\Htmx
 */
final readonly class DataExchangeHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';
    private const string ERR_INVALID_IMPORT_REF =
        '<div class="alert alert-danger">Invalid or unauthorized import file reference.</div>';
    private const string ERR_INVALID_PARAMS =
        '<div class="alert alert-danger">Invalid request parameters.</div>';
    private const string TPL_STEP_PROGRESS = '@DataMapping/step_progress.twig';
    private const string TPL_STEP_SUMMARY = '@DataMapping/step_summary.twig';

    private ImportStagingPathResolver $stagingPathResolver;
    private ImportUploadStagingService $uploadStagingService;
    private RequestValidationService $validationService;
    private ExportStorageManager $exportStorageManager;

    public function __construct(
        private DataExportServiceInterface $exportService,
        private DataImportServiceInterface $importService,
        private DataExchangePortalService $portalService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17,
        private ?PermissionGuard $permissionGuard = null,
        mixed ...$options,
    ) {
        $fileValidator = null;
        $stagingPathResolver = null;
        $validationService = null;
        $xmlSecurityGuard = null;
        $exportStorageManager = null;
        foreach ($options as $option) {
            if ($option instanceof FileValidatorService) {
                $fileValidator = $option;
            } elseif ($option instanceof ImportStagingPathResolver) {
                $stagingPathResolver = $option;
            } elseif ($option instanceof RequestValidationService) {
                $validationService = $option;
            } elseif ($option instanceof XmlPayloadSecurityGuard) {
                $xmlSecurityGuard = $option;
            } elseif ($option instanceof ExportStorageManager) {
                $exportStorageManager = $option;
            }
        }
        $this->stagingPathResolver = $stagingPathResolver ?? new ImportStagingPathResolver();
        $this->uploadStagingService = new ImportUploadStagingService(
            $fileValidator ?? new FileValidatorService(),
            $this->stagingPathResolver,
            $xmlSecurityGuard ?? new XmlPayloadSecurityGuard()
        );
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->exportStorageManager = $exportStorageManager ?? new ExportStorageManager();
    }

    /** Renders modal dialog for exporting data (CSV/XLSX/JSON/XML). */
    public function actionExportModal(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if (
            $ctx === null
            || $this->permissionGuard === null
            || !$this->canModuleExchange($ctx, $moduleName, 'export', 'export_data')
        ) {
            return $this->psr17->createResponse(403);
        }

        $validation = $this->validationService->validateRequest($request, ExportModalQueryDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ExportModalQueryDto) {
            return $this->htmlResponse(self::ERR_INVALID_PARAMS, 422);
        }

        $module = $this->portalService->findModule($moduleName);
        $readableFields = $this->portalService->findReadableFields($module, $ctx, $this->permissionGuard);
        $hasPkg = $this->exportService instanceof DataExportService
            && $this->exportService->hasPackageExport($moduleName);

        return $this->htmlResponse($this->twig->render('@DataMapping/export_modal.twig', [
            'module' => $module, 'fields' => $readableFields,
            'scope' => $validation->dto->scope, 'selected_ids' => $validation->dto->ids,
            'has_package_export' => $hasPkg,
        ]));
    }

    /** Executes streaming file generation and initiates HTTP browser download. */
    public function actionExportDownload(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canModuleExchange($ctx, $moduleName, 'export', 'export_data')) {
            return $this->psr17->createResponse(403);
        }

        $validation = $this->validationService->validateRequest($request, ExportRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ExportRequestDto) {
            return $this->htmlResponse(self::ERR_INVALID_PARAMS, 422);
        }

        return $this->executeValidatedExportDownload($request, $validation->dto, $moduleName, $ctx);
    }

    private function executeValidatedExportDownload(
        ServerRequestInterface $request,
        ExportRequestDto $dto,
        string $moduleName,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $result = $this->exportService->export($moduleName, $dto->toExportConfig($moduleName), $ctx);
            $response = $this->buildDownloadResponse($result);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->psr17, $e, $request);
        } catch (PermissionDeniedException) {
            $response = $this->psr17->createResponse(403);
        } catch (InvalidArgumentException) {
            $response = $this->htmlResponse(self::ERR_INVALID_PARAMS, 422);
        }

        return $response;
    }

    /** Renders initial Step 1 of Data Import Wizard. */
    public function actionImportModal(string $moduleName, ?PermissionContext $context = null): ResponseInterface
    {
        if ($context === null || !$this->canModuleExchange($context, $moduleName, 'import', 'import_data')) {
            return $this->psr17->createResponse(403);
        }

        $module = $this->portalService->findModule($moduleName);

        return $this->htmlResponse($this->twig->render('@DataMapping/import_modal.twig', ['module' => $module]));
    }

    /** Handles file upload and renders Step 2 (Field Mapping). */
    public function actionUploadAndAnalyze(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canModuleExchange($ctx, $moduleName, 'import', 'import_data')) {
            return $this->psr17->createResponse(403);
        }

        $module = $this->portalService->findModule($moduleName);
        $staged = $this->uploadStagingService->stageUpload($request->getUploadedFiles(), $moduleName, $ctx);
        if (!$staged['ok']) {
            return $this->htmlResponse(
                sprintf('<div class="alert alert-danger">%s</div>', $staged['message']),
                $staged['status']
            );
        }

        $analysis = $this->importService->analyzeFile($staged['path'], $moduleName, $ctx);

        return $this->htmlResponse($this->twig->render('@DataMapping/step_mapping.twig', [
            'module'                 => $module,
            'temp_file_path'         => basename($staged['path']),
            'file_headers'           => $analysis['file_headers'],
            'sample_rows'            => $analysis['sample_rows'],
            'module_fields'          => $analysis['module_fields'],
            'suggested_mapping'      => $analysis['suggested_mapping'],
            'duplicate_preview_rows' => $analysis['duplicate_preview_rows'] ?? [],
        ]));
    }

    /** Initiates import process (synchronous or background queue). */
    public function actionStartImport(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canModuleExchange($ctx, $moduleName, 'import', 'import_data')) {
            return $this->psr17->createResponse(403);
        }

        $validation = $this->validationService->validateRequest($request, StartImportRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof StartImportRequestDto) {
            return $this->htmlResponse(self::ERR_INVALID_PARAMS, 422);
        }

        try {
            $response = $this->dispatchValidatedImport($validation->dto, $moduleName, $ctx);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->psr17, $e, $request);
        }

        return $response;
    }

    /** Polls progress of an active background import job with strict actor ownership check. */
    public function actionImportProgress(
        string $moduleName,
        int $jobId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->psr17->createResponse(403);
        }

        $module = $this->portalService->findModule($moduleName);
        $job = $this->portalService->findImportJobForModule($jobId, $moduleName);
        if ($job === null) {
            return $this->htmlResponse('<div class="alert alert-danger">Import job not found.</div>');
        }

        $ownerId = isset($job['created_by']) ? (int) $job['created_by'] : 0;
        $isAllowed = ($ownerId > 0 && $ownerId === $context->actorUserId)
            || ($this->permissionGuard !== null && $this->permissionGuard->canTool($context, 'system_settings'));

        return $isAllowed
            ? $this->renderImportJobState($module, $jobId, $job)
            : $this->psr17->createResponse(403);
    }

    private function dispatchValidatedImport(
        StartImportRequestDto $dto,
        string $moduleName,
        PermissionContext $ctx
    ): ResponseInterface {
        $module = $this->portalService->findModule($moduleName);
        $tempPath = $this->stagingPathResolver->resolveExistingFilePath($ctx, $dto->tempFilePath);
        if ($tempPath === null) {
            return $this->htmlResponse(self::ERR_INVALID_IMPORT_REF, 400);
        }

        $config = $dto->toImportMappingConfig($moduleName);
        if (!$config->isDryRun && $this->permissionGuard !== null) {
            DataExchangeCapabilityPolicy::assertImportMfaStepUp(
                $this->permissionGuard,
                $ctx,
                $moduleName,
                $module->name,
                $config->deduplicationStrategy === ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES
            );
        }

        return ($this->portalService->canEnqueueBackgroundJobs() && !$config->isDryRun)
            ? $this->enqueueBackgroundImport($module, $moduleName, $tempPath, $config, $ctx)
            : $this->executeSyncImport($module, $moduleName, $tempPath, $config, $ctx);
    }

    /**
     * @param array{file_path: string, file_name: string, mime_type: string, total_rows: int, size_bytes: int} $result
     */
    private function buildDownloadResponse(array $result): ResponseInterface
    {
        $downloadResponse = ExportDownloadResponseBuilder::build($result, $this->exportStorageManager);
        if ($downloadResponse !== null) {
            return $downloadResponse;
        }
        if ($result['file_path'] !== '') {
            $this->exportStorageManager->deleteExportFile($result['file_path']);
        }

        return $this->psr17->createResponse(500);
    }

    private function enqueueBackgroundImport(
        object $module,
        string $moduleName,
        string $tempPath,
        ImportMappingConfig $config,
        PermissionContext $ctx
    ): ResponseInterface {
        $jobId = $this->portalService->enqueueBackgroundImport($moduleName, $tempPath, $config, $ctx);

        return $this->htmlResponse($this->twig->render(self::TPL_STEP_PROGRESS, [
            'module' => $module, 'job_id' => $jobId,
            'total_rows' => 0, 'processed_rows' => 0, 'status' => 'pending',
        ]));
    }

    private function executeSyncImport(
        object $module,
        string $moduleName,
        string $tempPath,
        ImportMappingConfig $config,
        PermissionContext $ctx
    ): ResponseInterface {
        $res = $this->importService->executeImport($moduleName, $tempPath, $config, $ctx);

        return $this->htmlResponse($this->twig->render(self::TPL_STEP_SUMMARY, [
            'module' => $module, 'total_rows' => $res->totalRows, 'imported_rows' => $res->importedRows,
            'updated_rows' => $res->updatedRows, 'skipped_rows' => $res->skippedRows,
            'failed_rows' => $res->failedRows, 'errors' => $res->errors,
        ]));
    }

    /** @param array<string, mixed> $job */
    private function renderImportJobState(object $module, int $jobId, array $job): ResponseInterface
    {
        if ($job['status'] === 'completed' || $job['status'] === 'failed') {
            $errors = !empty($job['error_summary']) ? JsonArrayHelper::decode((string) $job['error_summary']) : [];

            return $this->htmlResponse($this->twig->render(self::TPL_STEP_SUMMARY, [
                'module' => $module, 'total_rows' => (int) $job['total_rows'],
                'imported_rows' => (int) $job['imported_rows'], 'updated_rows' => (int) $job['updated_rows'],
                'skipped_rows' => (int) $job['skipped_rows'], 'failed_rows' => (int) $job['failed_rows'],
                'errors' => $errors,
            ]));
        }

        return $this->htmlResponse($this->twig->render(self::TPL_STEP_PROGRESS, [
            'module' => $module, 'job_id' => $jobId, 'total_rows' => (int) $job['total_rows'],
            'processed_rows' => (int) $job['processed_rows'], 'status' => (string) $job['status'],
        ]));
    }

    private function resolveContext(ServerRequestInterface $request, ?PermissionContext $context): ?PermissionContext
    {
        $attr = $context ?? $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : null;
    }

    private function canModuleExchange(
        PermissionContext $context,
        string $moduleName,
        string $primaryAction,
        string $fallbackAction
    ): bool {
        unset($fallbackAction);

        return $primaryAction === 'export'
            ? DataExchangeCapabilityPolicy::canExport($this->permissionGuard, $context, $moduleName)
            : DataExchangeCapabilityPolicy::canImport($this->permissionGuard, $context, $moduleName);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17->createResponse($status)->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
