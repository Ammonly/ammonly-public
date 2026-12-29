<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Http\Application\Service\FileDownloadService;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentUploadService;
use App\Modules\Workspace\Desk\Documents\Domain\Model\DocumentFile;
use Exception;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Web controller handling authorized document file download and streaming.
 */
final readonly class DocumentDownloadWebController
{
    private const string CONTENT_TYPE_PLAIN = 'text/plain';
    private const string ERR_NOT_FOUND = 'Document not found.';
    private const string ERR_FORBIDDEN = 'Forbidden: Insufficient permissions.';

    public function __construct(
        private DocumentUploadService $uploadService,
        private ?UniversalCrudServiceInterface $crudService = null,
        private ?PermissionGuard $permissionGuard = null,
        private mixed $recordLookupBackend = null,
        private ?FileDownloadService $fileDownloadService = null,
    ) {
    }

    /** Downloads an attached document file with mandatory fail-closed CBAC & special_access checks. */
    public function actionDownload(
        int $documentId,
        int $fileId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $accessError = $this->checkDocumentAccess($documentId, $context);
        if ($accessError !== null) {
            return $accessError;
        }

        $file = $this->uploadService->getFile($documentId, $fileId);
        $absPath = $file !== null ? $this->resolveFileAbsolutePath($file->filePath) : null;
        if ($file === null || $absPath === null) {
            return $this->textResponse(404, 'File not found or missing on storage server.');
        }

        return $this->streamFileResponse($file, $absPath);
    }

    private function checkDocumentAccess(int $documentId, ?PermissionContext $context): ?ResponseInterface
    {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->textResponse(401, 'Unauthorized: Authentication required.');
        }

        return $this->crudService !== null
            ? $this->checkCrudDocumentAccess($documentId, $context)
            : $this->checkGuardDocumentAccess($documentId, $context);
    }

    private function checkCrudDocumentAccess(int $documentId, PermissionContext $context): ?ResponseInterface
    {
        try {
            $record = $this->crudService !== null ? $this->crudService->read('documents', $documentId, $context) : [];

            return (isset($record['special_access']) && (int) $record['special_access'] !== 1)
                ? $this->textResponse(404, self::ERR_NOT_FOUND)
                : null;
        } catch (Exception $e) {
            $isForbidden = $e instanceof PermissionDeniedException;

            return $this->textResponse(
                $isForbidden ? 403 : 404,
                $isForbidden ? self::ERR_FORBIDDEN : self::ERR_NOT_FOUND
            );
        }
    }

    private function checkGuardDocumentAccess(int $documentId, PermissionContext $context): ?ResponseInterface
    {
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($context, 'detail', 'documents')) {
            return $this->textResponse(403, self::ERR_FORBIDDEN);
        }

        $recordData = DocumentUploadService::loadDocumentAccessMetadata($documentId, $this->recordLookupBackend);
        if ($recordData === null) {
            return $this->textResponse(404, self::ERR_NOT_FOUND);
        }

        return $this->permissionGuard->canRecord($context, $recordData + ['module_name' => 'documents'], 'read')
            ? null
            : $this->textResponse(403, self::ERR_FORBIDDEN);
    }

    private function resolveFileAbsolutePath(string $relativePath): ?string
    {
        return $this->uploadService->resolveExistingFilePath($relativePath);
    }

    private function streamFileResponse(DocumentFile $file, string $absPath): ResponseInterface
    {
        $fileName = $file->fileName !== '' ? $file->fileName : 'download.bin';
        $mimeType = $file->mimeType ?: 'application/octet-stream';

        try {
            return ($this->fileDownloadService ?? new FileDownloadService())
                ->sendFile($absPath, $fileName, false, $mimeType)
                ->withHeader('Cache-Control', 'private, no-cache, no-store, must-revalidate')
                ->withHeader('Pragma', 'no-cache')
                ->withHeader('Expires', '0');
        } catch (InvalidArgumentException) {
            return $this->textResponse(500, 'Unable to open file resource.');
        }
    }

    private function textResponse(int $status, string $message): ResponseInterface
    {
        return new Response($status, ['Content-Type' => self::CONTENT_TYPE_PLAIN], $message);
    }
}
