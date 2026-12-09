<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Application\Dto\ExportModalQueryDto;
use App\Core\DataExchange\Application\Dto\ExportRequestDto;
use App\Core\DataExchange\Application\Dto\StartImportRequestDto;
use App\Core\DataExchange\Application\Service\DataExportService;
use App\Core\DataExchange\Application\Service\DataExportServiceInterface;
use App\Core\DataExchange\Application\Service\DataImportServiceInterface;
use App\Core\DataExchange\Application\Service\ImportStagingPathResolver;
use App\Core\DataExchange\Application\Service\ImportUploadStagingService;
use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\DataExchange\Infrastructure\Reader\XmlPayloadSecurityGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Documents\Application\Service\DocumentFileValidator;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Http\ContentDispositionHeader;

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

    public function __construct(
        private DataExportServiceInterface $exportService,
        private DataImportServiceInterface $importService,
        private MetadataRepositoryInterface $metadataRepo,
        private ?QueueRepositoryInterface $queueRepo,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17,
        private ImportJobRepositoryInterface $importJobRepo,
        private ?PermissionGuard $permissionGuard = null,
        ?DocumentFileValidator $fileValidator = null,
        ?ImportStagingPathResolver $stagingPathResolver = null,
        ?RequestValidationService $validationService = null,
        ?XmlPayloadSecurityGuard $xmlSecurityGuard = null
    ) {
        $this->stagingPathResolver = $stagingPathResolver ?? new ImportStagingPathResolver();
        $this->uploadStagingService = new ImportUploadStagingService(
            $fileValidator ?? new DocumentFileValidator(),
            $this->stagingPathResolver,
            $xmlSecurityGuard ?? new XmlPayloadSecurityGuard()
        );
        $this->validationService = $validationService ?? new RequestValidationService();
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

        $module = $this->metadataRepo->findModule($moduleName);
        $guard = $this->permissionGuard;
        $readableFields = array_values(array_filter(
            $this->metadataRepo->findFields($module->id),
            static fn(FieldMetadata $f): bool => $guard->canField($ctx, $moduleName, $f->fieldKey, 'read')
        ));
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

        $result = $this->exportService->export($moduleName, $validation->dto->toExportConfig($moduleName), $ctx);

        return $this->buildDownloadResponse($result);
    }

    /** Renders initial Step 1 of Data Import Wizard. */
    public function actionImportModal(string $moduleName, ?PermissionContext $context = null): ResponseInterface
    {
        if ($context === null || !$this->canModuleExchange($context, $moduleName, 'import', 'import_data')) {
            return $this->psr17->createResponse(403);
        }

        $module = $this->metadataRepo->findModule($moduleName);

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

        $module = $this->metadataRepo->findModule($moduleName);
        $staged = $this->uploadStagingService->stageUpload($request->getUploadedFiles(), $moduleName, $ctx);
        if (!$staged['ok']) {
            return $this->htmlResponse(
                sprintf('<div class="alert alert-danger">%s</div>', $staged['message']),
                $staged['status']
            );
        }

        $analysis = $this->importService->analyzeFile($staged['path'], $moduleName, $ctx);

        return $this->htmlResponse($this->twig->render('@DataMapping/step_mapping.twig', [
            'module'            => $module,
            'temp_file_path'    => basename($staged['path']),
            'file_headers'      => $analysis['file_headers'],
            'sample_rows'       => $analysis['sample_rows'],
            'module_fields'     => $analysis['module_fields'],
            'suggested_mapping' => $analysis['suggested_mapping'],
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

        $module = $this->metadataRepo->findModule($moduleName);
        $job = $this->importJobRepo->findById($jobId);
        if ($job === null || (isset($job['module_name']) && (string) $job['module_name'] !== $moduleName)) {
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
        $module = $this->metadataRepo->findModule($moduleName);
        $tempPath = $this->stagingPathResolver->resolveExistingFilePath($ctx, $dto->tempFilePath);
        if ($tempPath === null) {
            return $this->htmlResponse(self::ERR_INVALID_IMPORT_REF, 400);
        }

        $config = $dto->toImportMappingConfig($moduleName);
        if (!$config->isDryRun && $this->permissionGuard !== null) {
            $this->permissionGuard->assertActionMfaStepUp($ctx, 'import', $moduleName);
            $this->permissionGuard->assertOperationMfaStepUp($ctx, $moduleName, 'create', $module->name);
            if ($config->deduplicationStrategy === ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES) {
                $this->permissionGuard->assertOperationMfaStepUp($ctx, $moduleName, 'edit', $module->name);
            }
        }

        return ($this->queueRepo !== null && !$config->isDryRun)
            ? $this->enqueueBackgroundImport($module, $moduleName, $tempPath, $config, $ctx)
            : $this->executeSyncImport($module, $moduleName, $tempPath, $config, $ctx);
    }

    /**
     * @param array{file_path: string, file_name: string, mime_type: string, total_rows: int, size_bytes: int} $result
     */
    private function buildDownloadResponse(array $result): ResponseInterface
    {
        $handle = $this->openReadStream($result['file_path']);
        if ($handle === null) {
            return $this->psr17->createResponse(500);
        }

        return new Response(200, [
            'Content-Type'            => $result['mime_type'],
            'Content-Disposition'     => ContentDispositionHeader::attachment((string) $result['file_name']),
            'Content-Length'          => (string) $result['size_bytes'],
            'Cache-Control'           => 'no-cache, private',
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'X-Frame-Options'         => 'DENY',
        ], Stream::create($handle));
    }

    /** @return resource|null */
    private function openReadStream(string $filePath)
    {
        if ($filePath === '' || !is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
            return null;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $handle = fopen($filePath, 'rb');
        } finally {
            restore_error_handler();
        }

        return is_resource($handle) ? $handle : null;
    }

    private function enqueueBackgroundImport(
        object $module,
        string $moduleName,
        string $tempPath,
        ImportMappingConfig $config,
        PermissionContext $ctx
    ): ResponseInterface {
        $jobId = $this->importJobRepo->createJob($moduleName, $tempPath, $ctx->actorUserId);
        $this->queueRepo?->enqueue(
            'data_import',
            sprintf('Import %s: %s', $moduleName, basename($tempPath)),
            [
                'import_job_id'  => $jobId,
                'module_name'    => $moduleName,
                'file_path'      => $tempPath,
                'mapping_config' => $config->toArray(),
                'user_id'        => $ctx->actorUserId,
                'tier_id'        => $ctx->actorTierId,
                'structure_ids'  => $ctx->actorStructureIds,
            ],
            $ctx->actorUserId,
            $ctx->actorUserId
        );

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
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, $moduleName, $moduleName)
            && ($this->permissionGuard->canAction($context, $primaryAction, $moduleName)
                || $this->permissionGuard->canAction($context, $fallbackAction, $moduleName));
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17->createResponse($status)->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
