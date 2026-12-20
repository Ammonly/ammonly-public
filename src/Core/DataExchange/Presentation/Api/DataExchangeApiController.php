<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\DataExchange\Application\Dto\ExportRequestDto;
use App\Core\DataExchange\Application\Dto\ImportAnalyzeRequestDto;
use App\Core\DataExchange\Application\Dto\ImportExecuteRequestDto;
use App\Core\DataExchange\Application\Security\DataExchangeCapabilityPolicy;
use App\Core\DataExchange\Application\Service\DataExportServiceInterface;
use App\Core\DataExchange\Application\Service\DataImportServiceInterface;
use App\Core\DataExchange\Application\Service\ExportStorageManager;
use App\Core\DataExchange\Application\Service\ImportJobRepositoryFactory;
use App\Core\DataExchange\Application\Service\ImportStagingPathResolver;
use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\DataExchange\Presentation\Http\ExportDownloadResponseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller serving versioned data exchange endpoints (`/api/v1/engine/{module}/...`).
 *
 * Enforces DTO validation via `RequestValidationService`, fail-closed DI `PermissionGuard` CBAC,
 * staged import sandboxing, and automatic cleanup of generated export artifacts.
 *
 * @package App\Core\DataExchange\Presentation\Api
 */
final readonly class DataExchangeApiController
{
    use ApiResponseTrait;

    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_JOB_ACCESS_DENIED = 'Access denied to this import job.';
    private const string ERR_MISSING_FILE_PATH = 'Valid file_path is required.';
    private const string ERR_UNSAFE_FILE_PATH = 'Unsafe or unauthorized import file path rejected.';

    /** @var list<string> */
    private const array ALLOWED_IMPORT_EXTENSIONS = ['csv', 'xlsx', 'txt', 'json', 'xml', 'tmp'];

    private ImportJobRepositoryInterface $jobRepository;
    private ImportStagingPathResolver $stagingPathResolver;
    private RequestValidationService $validationService;
    private ExportStorageManager $exportStorageManager;

    public function __construct(
        private DataExportServiceInterface $exportService,
        private DataImportServiceInterface $importService,
        private Psr17Factory $psr17,
        object $jobRepoOrConnection,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
        mixed ...$options,
    ) {
        $stagingPathResolver = null;
        $validationService = null;
        $exportStorageManager = null;
        foreach ($options as $option) {
            if ($option instanceof ImportStagingPathResolver) {
                $stagingPathResolver = $option;
            } elseif ($option instanceof RequestValidationService) {
                $validationService = $option;
            } elseif ($option instanceof ExportStorageManager) {
                $exportStorageManager = $option;
            }
        }
        $this->jobRepository = ImportJobRepositoryFactory::resolve($jobRepoOrConnection, $tablePrefix);
        $this->stagingPathResolver = $stagingPathResolver ?? new ImportStagingPathResolver();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->exportStorageManager = $exportStorageManager ?? new ExportStorageManager();
    }

    /**
     * POST /api/v1/engine/{module}/export
     */
    public function actionExport(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canExport($ctx, $moduleName)) {
            return $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        $validation = $this->validationService->validateRequest($request, ExportRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ExportRequestDto) {
            return $this->jsonError(
                $this->psr17,
                $validation->getFirstError() ?? 'Invalid export parameters.',
                422,
                $validation->getErrors()
            );
        }

        return $this->executeExportForDto($request, $validation->dto, $moduleName, $ctx);
    }

    private function executeExportForDto(
        ServerRequestInterface $request,
        ExportRequestDto $dto,
        string $moduleName,
        PermissionContext $ctx
    ): ResponseInterface {
        $exportedPath = '';
        $status = 500;
        $errorMsg = 'Failed to stream generated export file.';
        try {
            $result = $this->exportService->export($moduleName, $dto->toExportConfig($moduleName), $ctx);
            $exportedPath = (string) ($result['file_path'] ?? '');
            $streamResponse = ExportDownloadResponseBuilder::build($result, $this->exportStorageManager);
            if ($streamResponse !== null) {
                return $streamResponse;
            }
        } catch (MfaStepUpRequiredException $e) {
            $this->cleanupExportPath($exportedPath);

            return (new ApiJsonResponder($this->psr17))->fromException($e, $request);
        } catch (PermissionDeniedException $e) {
            $status = 403;
            $errorMsg = DatabaseErrorSanitizer::sanitizeMessage($e);
        } catch (InvalidArgumentException $e) {
            $status = 422;
            $errorMsg = DatabaseErrorSanitizer::sanitizeMessage($e);
        } catch (Exception $e) {
            $status = 400;
            $errorMsg = DatabaseErrorSanitizer::sanitizeMessage($e);
        }
        $this->cleanupExportPath($exportedPath);

        return $this->jsonError($this->psr17, $errorMsg, $status);
    }

    private function cleanupExportPath(string $exportedPath): void
    {
        if ($exportedPath !== '') {
            $this->exportStorageManager->deleteExportFile($exportedPath);
        }
    }

    /**
     * POST /api/v1/engine/{module}/import/analyze
     */
    public function actionAnalyze(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canImport($ctx, $moduleName)) {
            return $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        $validation = $this->validationService->validateRequest($request, ImportAnalyzeRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ImportAnalyzeRequestDto) {
            return $this->jsonError(
                $this->psr17,
                $validation->getFirstError() ?? self::ERR_MISSING_FILE_PATH,
                422,
                $validation->getErrors()
            );
        }

        return $this->executeAnalyzeForFile($request, $validation->dto->filePath, $moduleName, $ctx);
    }

    /**
     * POST /api/v1/engine/{module}/import/execute
     */
    public function actionExecuteImport(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$this->canImport($ctx, $moduleName)) {
            return $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        $validation = $this->validationService->validateRequest($request, ImportExecuteRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ImportExecuteRequestDto) {
            return $this->jsonError(
                $this->psr17,
                $validation->getFirstError() ?? self::ERR_MISSING_FILE_PATH,
                422,
                $validation->getErrors()
            );
        }

        return $this->executeImportForDto($request, $validation->dto, $moduleName, $ctx);
    }

    /**
     * Alias for actionExecuteImport enforcing identical CBAC, DTO validation, and path sandboxing.
     */
    public function actionImport(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->actionExecuteImport($request, $moduleName, $context);
    }

    /**
     * GET /api/v1/engine/{module}/import/jobs/{id}
     */
    public function actionJobStatus(
        string $moduleName,
        int $jobId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_JOB_ACCESS_DENIED, 403);
        }

        $record = $this->jobRepository->findById($jobId);
        if ($record === null || ($record['module_name'] ?? '') !== $moduleName) {
            return $this->jsonError($this->psr17, 'Import job not found.', 404);
        }

        $ownerId = isset($record['created_by']) ? (int) $record['created_by'] : 0;
        $isAllowed = ($ownerId > 0 && $ownerId === $context->actorUserId)
            || ($this->permissionGuard !== null && $this->permissionGuard->canTool($context, 'system_settings'));
        unset($record['file_path']);

        return $isAllowed
            ? $this->jsonSuccess($this->psr17, $record)
            : $this->jsonError($this->psr17, self::ERR_JOB_ACCESS_DENIED, 403);
    }

    private function executeAnalyzeForFile(
        ServerRequestInterface $request,
        string $rawFilePath,
        string $moduleName,
        PermissionContext $ctx
    ): ResponseInterface {
        $target = $this->resolveSafeImportFilePath($rawFilePath, $ctx);
        if ($target === null) {
            return $this->jsonError($this->psr17, self::ERR_UNSAFE_FILE_PATH, 403);
        }

        try {
            $response = $this->jsonSuccess($this->psr17, $this->importService->analyzeFile($target, $moduleName, $ctx));
        } catch (MfaStepUpRequiredException $e) {
            $response = (new ApiJsonResponder($this->psr17))->fromException($e, $request);
        } catch (Exception $e) {
            $response = $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }

        return $response;
    }

    private function executeImportForDto(
        ServerRequestInterface $request,
        ImportExecuteRequestDto $dto,
        string $moduleName,
        PermissionContext $ctx
    ): ResponseInterface {
        $target = $this->resolveSafeImportFilePath($dto->filePath, $ctx);
        if ($target === null) {
            return $this->jsonError($this->psr17, self::ERR_UNSAFE_FILE_PATH, 403);
        }

        try {
            $result = $this->importService->executeImport(
                $moduleName,
                $target,
                $dto->toImportMappingConfig($moduleName),
                $ctx
            );
            $response = $this->jsonSuccess($this->psr17, $result->toArray());
        } catch (MfaStepUpRequiredException $e) {
            $response = (new ApiJsonResponder($this->psr17))->fromException($e, $request);
        } catch (Exception $e) {
            $response = $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }

        return $response;
    }

    private function resolveSafeImportFilePath(string $rawFilePath, PermissionContext $ctx): ?string
    {
        return $this->stagingPathResolver->resolveExistingFilePath(
            $ctx,
            $rawFilePath,
            self::ALLOWED_IMPORT_EXTENSIONS
        );
    }

    private function resolveContext(ServerRequestInterface $request, ?PermissionContext $context): ?PermissionContext
    {
        if ($context !== null) {
            return $context;
        }

        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : null;
    }

    private function canExport(PermissionContext $context, string $moduleName): bool
    {
        return DataExchangeCapabilityPolicy::canExport($this->permissionGuard, $context, $moduleName);
    }

    private function canImport(PermissionContext $context, string $moduleName): bool
    {
        return DataExchangeCapabilityPolicy::canImport($this->permissionGuard, $context, $moduleName);
    }
}
