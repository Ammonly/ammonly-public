<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Http\Application\Service\FileDownloadService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentAttachmentService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentAttachmentServiceInterface;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentServiceInterface;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Web controller handling secure authorized download and streaming of comment attachments.
 */
readonly class CommentAttachmentDownloadWebController
{
    private const string MIME_TEXT_PLAIN = 'text/plain';

    public function __construct(
        private CommentServiceInterface $commentService,
        private CommentAttachmentServiceInterface $attachmentService,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        private mixed $recordLookupBackend = null,
        private ?FileDownloadService $fileDownloadService = null,
    ) {
    }

    /** Downloads or previews an attachment by its secure public token with fail-closed BOLA checks. */
    public function actionDownload(string $token, ?PermissionContext $context = null): ResponseInterface
    {
        $resolved = $this->validateAndResolveAttachment($token, $context);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        [$attachment, $absPath] = $resolved;
        return $this->streamFileResponse($attachment, $absPath);
    }

    /** @return ResponseInterface|array{0: CommentAttachment, 1: string} */
    private function validateAndResolveAttachment(
        string $token,
        ?PermissionContext $context
    ): ResponseInterface|array {
        if ($context === null || !$context->isAuthenticated()) {
            return $this->textError(401, 'Unauthorized.');
        }

        if ($this->crudService === null && $this->permissionGuard === null) {
            return $this->textError(403, 'Forbidden.');
        }

        return $this->resolveAuthorizedAttachment($token, $context);
    }

    /** @return ResponseInterface|array{0: CommentAttachment, 1: string} */
    private function resolveAuthorizedAttachment(string $token, PermissionContext $context): ResponseInterface|array
    {
        $attachment = $this->commentService->findAttachmentByToken($token);
        $comment = $attachment !== null ? $this->commentService->findCommentById($attachment->commentId) : null;
        if ($attachment === null || $comment === null) {
            return $this->textError(404, $attachment === null ? 'Attachment not found.' : 'Comment not found.');
        }

        if (!$this->canAccessParentRecord($context, $comment->targetModule, $comment->targetRecordId)) {
            return $this->textError(403, 'Forbidden.');
        }

        $absPath = $this->attachmentService->resolveAbsolutePath($attachment->filePath);

        return $absPath !== null
            ? [$attachment, $absPath]
            : $this->textError(404, 'File missing on storage server.');
    }

    private function canAccessParentRecord(PermissionContext $context, string $module, int $recordId): bool
    {
        if ($recordId <= 0 || !preg_match('/^[a-z0-9_]+$/', $module)) {
            return false;
        }
        if ($this->crudService !== null) {
            return $this->canReadViaCrudService($context, $module, $recordId);
        }
        $recordData = ($this->permissionGuard !== null && $this->permissionGuard->canView($context, 'detail', $module))
            ? CommentAttachmentService::loadTargetRecordMetadata($module, $recordId, $this->recordLookupBackend)
            : null;

        return $recordData !== null
            && $this->permissionGuard !== null
            && $this->permissionGuard->canRecord($context, $recordData + ['module_name' => $module], 'read');
    }

    private function canReadViaCrudService(PermissionContext $context, string $module, int $recordId): bool
    {
        if ($this->crudService instanceof \App\Core\Engine\Application\Service\UniversalCrudService) {
            return $this->crudService->canAccessRecord($module, $recordId, $context, 'read');
        }
        try {
            return $this->crudService !== null && $this->crudService->read($module, $recordId, $context) !== [];
        } catch (\Exception $e) {
            error_log('Comment attachment parent record access check denied: ' . $e->getMessage());
            return false;
        }
    }

    private function textError(int $status, string $message): ResponseInterface
    {
        return new Response($status, ['Content-Type' => self::MIME_TEXT_PLAIN], $message);
    }

    private function streamFileResponse(CommentAttachment $attachment, string $absPath): ResponseInterface
    {
        $isInline = $attachment->isImage() || $attachment->fileExtension === 'pdf';
        $mimeType = $attachment->mimeType ?: 'application/octet-stream';

        try {
            return ($this->fileDownloadService ?? new FileDownloadService())
                ->sendFile($absPath, $attachment->fileName, $isInline, $mimeType)
                ->withHeader('Cache-Control', 'private, no-cache, no-store, must-revalidate');
        } catch (InvalidArgumentException) {
            return new Response(500, ['Content-Type' => self::MIME_TEXT_PLAIN], 'Unable to open file resource.');
        }
    }
}
