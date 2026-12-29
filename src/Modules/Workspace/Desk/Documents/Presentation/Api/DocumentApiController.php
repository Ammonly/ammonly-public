<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException as AccessDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Documents\Application\DTO\CreateDocumentVersionDto;
use App\Modules\Workspace\Desk\Documents\Application\DTO\DocumentBulkUploadContextDto;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentUploadService;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentVersioningService;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\DocumentNotFoundException;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\FileSizeExceededException;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\InvalidExtensionException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for document files, bulk drag-and-drop upload, and versioning.
 *
 * @package App\Modules\Workspace\Desk\Documents\Presentation\Api
 */
final readonly class DocumentApiController
{
    use ApiResponseTrait;

    private const string DEFAULT_MIME_TYPE = 'application/octet-stream';
    private const string MODULE_DOCUMENTS = 'documents';
    private const string ERR_DOC_ACCESS_DENIED = 'Access denied to document record.';
    private const string ERR_DOC_NOT_FOUND = 'Document not found.';
    private const string ERR_FILE_TOO_LARGE = 'Uploaded file exceeds the maximum allowed size.';
    private const string ERR_INVALID_EXT = 'Uploaded file extension is not permitted.';

    private RequestValidationService $requestValidator;

    public function __construct(
        private DocumentUploadService $uploadService,
        private DocumentVersioningService $versioningService,
        private ResponseFactoryInterface $factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        ?RequestValidationService $requestValidator = null,
        private ?DocumentFolderApiController $folderController = null,
    ) {
        $this->requestValidator = $requestValidator ?? new RequestValidationService();
    }

    public function getFolderController(): ?DocumentFolderApiController
    {
        return $this->folderController;
    }

    /** Returns current document module parameters (extensions, max size). */
    public function actionSettings(?PermissionContext $ctx = null): ResponseInterface
    {
        return $this->authorizeDocument($ctx, 'view')
            ?? $this->jsonSuccess($this->factory, $this->uploadService->getSettings());
    }

    /** Handles bulk file upload: creates records automatically with zero user friction. */
    public function actionBulkUpload(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $files = [];
        try {
            $validation = $this->requestValidator->validateRequest($request, DocumentBulkUploadContextDto::class);
            $dto = $validation->isValid() ? $validation->getDto() : null;
            $companyId = $dto instanceof DocumentBulkUploadContextDto ? $dto->company_id : null;
            $projectId = $dto instanceof DocumentBulkUploadContextDto ? $dto->project_id : null;
            $denied = !$validation->isValid()
                ? $this->jsonError($this->factory, 'Validation failed.', 422)
                : (
                    $this->authorizeDocument($ctx, 'create')
                    ?? $this->authorizeLinkedContext($ctx, $companyId, $projectId)
                );
            $files = $denied === null ? $this->extractUploadedFiles($request) : [];
            if ($denied !== null || $files === []) {
                return $denied ?? $this->jsonError($this->factory, 'No files were uploaded.', 400);
            }
            $actorId = $ctx !== null ? $ctx->actorUserId : 1;
            $created = $this->uploadService->bulkCreateDocumentsFromFiles(
                $files, $actorId, $companyId, $projectId
            );

            return $this->jsonSuccess($this->factory, ['count' => count($created), 'documents' => $created], 201);
        } catch (Exception $e) {
            return $this->handleFileUploadException($e, 'Upload failed.', false);
        } finally {
            $this->cleanupStagedFiles($files);
        }
    }

    private function handleFileUploadException(
        Exception $e,
        string $fallbackMsg,
        bool $allowNotFound
    ): ResponseInterface {
        if ($allowNotFound && $e instanceof DocumentNotFoundException) {
            return $this->jsonError($this->factory, self::ERR_DOC_NOT_FOUND, 404);
        }
        if (
            $e instanceof FileSizeExceededException
            || $e instanceof InvalidExtensionException
            || $e instanceof InvalidArgumentException
        ) {
            $msg = match (true) {
                $e instanceof FileSizeExceededException => self::ERR_FILE_TOO_LARGE,
                $e instanceof InvalidExtensionException => self::ERR_INVALID_EXT,
                default                                 => 'Uploaded file failed security validation.',
            };

            return $this->jsonError($this->factory, $msg, 422);
        }
        error_log('[DocumentApiController] ' . $fallbackMsg . ' ' . $e->getMessage());

        return $this->jsonError($this->factory, $fallbackMsg, 500);
    }

    /** Attaches single or multiple files to an existing document. */
    public function actionUploadFiles(
        ServerRequestInterface $request, int $documentId, ?PermissionContext $ctx = null
    ): ResponseInterface {
        $files = [];
        try {
            $denied = $this->authorizeDocument($ctx, 'edit', $documentId);
            $files = $denied === null ? $this->extractUploadedFiles($request) : [];
            if ($denied !== null || $files === []) {
                return $denied ?? $this->jsonError($this->factory, 'No files provided.', 400);
            }
            $payload = $this->attachFilesToDocument($files, $documentId, $ctx?->actorUserId);
            return $this->jsonSuccess($this->factory, $payload, 201);
        } catch (Exception $e) {
            return $this->handleFileUploadException($e, 'Failed to attach file.', true);
        } finally {
            $this->cleanupStagedFiles($files);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private function attachFilesToDocument(array $files, int $documentId, ?int $userId): array
    {
        $attached = [];
        $actorId = $userId ?? 1;
        foreach ($files as $f) {
            $mimeType = $f['type'] ?? self::DEFAULT_MIME_TYPE;
            $docFile = $this->uploadService->attachFileToDocument(
                $f['tmp_name'], $f['name'], $f['size'], $mimeType, $documentId, null, $actorId
            );
            $attached[] = [
                'id' => $docFile->id, 'file_name' => $docFile->fileName, 'file_size' => $docFile->fileSize,
                'file_size_fmt' => $docFile->formatSize(), 'file_extension' => $docFile->fileExtension,
                'created_at' => $docFile->createdAt,
            ];
        }

        return $attached;
    }

    /** Returns list of files attached to the document. */
    public function actionListFiles(int $documentId, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeDocument($ctx, 'view', $documentId);
        if ($denied !== null) {
            return $denied;
        }

        $payload = array_map(static fn($f): array => [
            'id' => $f->id, 'document_id' => $f->documentId, 'file_name' => $f->fileName,
            'file_size' => $f->fileSize, 'file_size_fmt' => $f->formatSize(),
            'file_extension' => $f->fileExtension, 'created_at' => $f->createdAt,
        ], $this->uploadService->getAttachedFiles($documentId));

        return $this->jsonSuccess($this->factory, $payload);
    }

    /** Deletes an attached file from a document. */
    public function actionDeleteFile(int $documentId, int $fileId, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeDocument($ctx, 'edit', $documentId);
        if ($denied !== null) {
            return $denied;
        }

        return $this->uploadService->deleteFile($documentId, $fileId)
            ? $this->jsonSuccess($this->factory, ['deleted' => true])
            : $this->jsonError($this->factory, 'File not found or could not be deleted.', 404);
    }

    /** Returns version history for a given document. */
    public function actionListVersions(int $documentId, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeDocument($ctx, 'view', $documentId);
        if ($denied !== null) {
            return $denied;
        }

        $payload = array_map(static fn($v): array => [
            'id' => $v->id, 'document_id' => $v->documentId, 'version_number' => $v->versionNumber,
            'version_type' => $v->versionType, 'version_tag' => $v->versionTag,
            'change_summary' => $v->changeSummary, 'is_current' => $v->isCurrent,
            'created_by' => $v->createdBy, 'created_at' => $v->createdAt,
        ], $this->versioningService->getVersionHistory($documentId));

        return $this->jsonSuccess($this->factory, $payload);
    }

    /** Creates a new version milestone for the document. */
    public function actionCreateVersion(
        ServerRequestInterface $request,
        int $documentId,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $denied = $this->authorizeDocument($ctx, 'edit', $documentId);
        $validation = $denied === null
            ? $this->requestValidator->validateRequest($request, CreateDocumentVersionDto::class)
            : null;
        if ($denied !== null || $validation === null || !$validation->isValid()) {
            return $denied ?? $this->jsonError($this->factory, 'Validation failed.', 422);
        }

        try {
            $dto = $validation->getDto();
            $versionType = $dto instanceof CreateDocumentVersionDto ? $dto->version_type : 'minor';
            $versionTag = $dto instanceof CreateDocumentVersionDto ? $dto->version_tag : null;
            $changeSummary = $dto instanceof CreateDocumentVersionDto ? $dto->change_summary : null;
            $actorId = $ctx !== null ? $ctx->actorUserId : 1;
            $v = $this->versioningService->createNewVersion(
                $documentId,
                $versionType,
                $versionTag,
                $changeSummary,
                $actorId
            );

            return $this->jsonSuccess($this->factory, [
                'id' => $v->id, 'document_id' => $v->documentId, 'version_number' => $v->versionNumber,
                'version_type' => $v->versionType, 'version_tag' => $v->versionTag,
                'change_summary' => $v->changeSummary, 'created_at' => $v->createdAt,
            ], 201);
        } catch (Exception $e) {
            return $this->handleVersionException($e, 'Failed to create version.');
        }
    }

    /** Reverts document to a historical version. */
    public function actionRollbackVersion(
        int $documentId, int $versionId, ?PermissionContext $ctx = null
    ): ResponseInterface {
        $denied = $this->authorizeDocument($ctx, 'edit', $documentId);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $actorId = $ctx !== null ? $ctx->actorUserId : 1;
            $version = $this->versioningService->rollbackToVersion($documentId, $versionId, $actorId);

            return $this->jsonSuccess($this->factory, [
                'message' => 'Document rolled back successfully.',
                'new_version' => $version->versionNumber, 'version_id' => $version->id,
            ]);
        } catch (Exception $e) {
            return $this->handleVersionException($e, 'Rollback failed.');
        }
    }

    private function handleVersionException(Exception $e, string $fallbackMsg): ResponseInterface
    {
        if ($e instanceof DocumentNotFoundException) {
            return $this->jsonError($this->factory, self::ERR_DOC_NOT_FOUND, 404);
        }
        error_log('[DocumentApiController] Version action failed: ' . $e->getMessage());

        return $this->jsonError($this->factory, $fallbackMsg, 500);
    }

    private function authorizeDocument(?PermissionContext $ctx, string $action, int $documentId = 0): ?ResponseInterface
    {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->factory, 'Authentication required.', 401);
        }
        $allowed = $this->permissionGuard !== null && ($action === 'view'
            ? $this->permissionGuard->canView($ctx, self::MODULE_DOCUMENTS)
            : $this->permissionGuard->canAction($ctx, $action, self::MODULE_DOCUMENTS));
        if (!$allowed) {
            return $this->jsonError($this->factory, 'Access denied to documents module.', 403);
        }

        return $documentId > 0
            ? $this->authorizeDocumentRecord($this->permissionGuard, $ctx, $documentId, $action)
            : null;
    }

    private function authorizeDocumentRecord(
        PermissionGuard $guard, PermissionContext $ctx, int $documentId, string $action
    ): ?ResponseInterface {
        if ($this->crudService === null) {
            return $this->jsonError($this->factory, self::ERR_DOC_ACCESS_DENIED, 403);
        }
        try {
            $record = $this->crudService->read(self::MODULE_DOCUMENTS, $documentId, $ctx);
            $op = $action === 'view' ? 'read' : 'edit';
            $isHidden = isset($record['special_access']) && (int) $record['special_access'] !== 1;

            return match (true) {
                $isHidden => $this->jsonError($this->factory, self::ERR_DOC_NOT_FOUND, 404),
                !$guard->canRecord($ctx, $record + ['module_name' => self::MODULE_DOCUMENTS], $op) => $this->jsonError(
                    $this->factory,
                    self::ERR_DOC_ACCESS_DENIED,
                    403
                ),
                default => null,
            };
        } catch (AccessDeniedException | RecordNotFoundException $e) {
            $isNotFound = $e instanceof RecordNotFoundException;
            $msg = $isNotFound ? self::ERR_DOC_NOT_FOUND : self::ERR_DOC_ACCESS_DENIED;

            return $this->jsonError($this->factory, $msg, $isNotFound ? 404 : 403);
        }
    }

    private function authorizeLinkedContext(
        ?PermissionContext $ctx, ?int $companyId, ?int $projectId
    ): ?ResponseInterface {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->factory, 'Authentication required.', 401);
        }
        $denied = $this->permissionGuard === null ? $this->jsonError($this->factory, 'Access denied.', 403) : null;
        foreach (['companies' => $companyId, 'projects' => $projectId] as $module => $recordId) {
            if ($denied === null && $recordId !== null && $recordId > 0 && $this->permissionGuard !== null) {
                $denied = $this->authorizeSingleLinkedRecord($this->permissionGuard, $ctx, $module, $recordId);
            }
        }

        return $denied;
    }

    private function authorizeSingleLinkedRecord(
        PermissionGuard $guard, PermissionContext $ctx, string $module, int $recordId
    ): ?ResponseInterface {
        if (!$guard->canView($ctx, $module) || $this->crudService === null) {
            return $this->jsonError($this->factory, "Access denied to {$module} module.", 403);
        }
        try {
            $record = $this->crudService->read($module, $recordId, $ctx);
            $isHidden = isset($record['special_access']) && (int) $record['special_access'] !== 1;

            return match (true) {
                $isHidden => $this->jsonError($this->factory, "Linked {$module} record not found.", 404),
                !$guard->canRecord($ctx, $record + ['module_name' => $module], 'read') => $this->jsonError(
                    $this->factory,
                    "Access denied to linked {$module} record.",
                    403
                ),
                default => null,
            };
        } catch (AccessDeniedException | RecordNotFoundException $e) {
            $isNotFound = $e instanceof RecordNotFoundException;
            $msg = $isNotFound ? "Linked {$module} record not found." : "Access denied to linked {$module} record.";

            return $this->jsonError($this->factory, $msg, $isNotFound ? 404 : 403);
        }
    }

    /** @return array<array{tmp_name: string, name: string, size: int, type: string}> */
    private function extractUploadedFiles(ServerRequestInterface $request): array
    {
        return (new DocumentApiUploadStagingHelper($this->uploadService))->extractUploadedFiles($request);
    }

    /** @param array<int, array<string, mixed>> $files */
    private function cleanupStagedFiles(array $files): void
    {
        (new DocumentApiUploadStagingHelper($this->uploadService))->cleanupStagedFiles($files);
    }
}
