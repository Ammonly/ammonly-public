<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Start\Comments\Application\DTO\CommentStreamDto;
use App\Modules\Workspace\Start\Comments\Application\DTO\CreateCommentDto;
use App\Modules\Workspace\Start\Comments\Domain\Exception\CommentNotFoundException;
use App\Modules\Workspace\Start\Comments\Domain\Exception\CommentValidationException;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\TransactionalCommentRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentRepository;
use Exception;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Main application service orchestrating timeline conversation flows and atomic comment creation.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
final readonly class CommentService implements CommentServiceInterface
{
    public function __construct(
        private CommentRepositoryInterface $repository,
        private CommentHierarchyRollupServiceInterface $rollupService,
        private CommentAttachmentServiceInterface $attachmentService,
        private CommentMentionParserService $mentionParser,
        private ?CommentTargetMetadataRepositoryInterface $targetMetadataRepository = null,
    ) {
    }

    /** Exposes the backing target-record metadata repository when wired via SqlCommentRepository. */
    public function getTargetMetadataRepository(): ?CommentTargetMetadataRepositoryInterface
    {
        if ($this->targetMetadataRepository !== null) {
            return $this->targetMetadataRepository;
        }

        return $this->repository instanceof SqlCommentRepository
            ? $this->repository->getTargetMetadataRepository()
            : null;
    }

    /** Retrieves conversation stream with filter scope and aggregate tab counts. */
    public function getStream(
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        int $limit = 100,
        int $offset = 0,
        ?PermissionContext $context = null
    ): CommentStreamDto {
        $comments = $context !== null
            ? $this->repository->findStream($module, $recordId, $scope, $currentUserId, $limit, $offset, $context)
            : $this->repository->findStream($module, $recordId, $scope, $currentUserId, $limit, $offset);
        $counts = $this->getStreamCounts($module, $recordId, $currentUserId, $context);
        $total = $counts[$scope->value] ?? count($comments);

        return new CommentStreamDto(
            comments:       $comments,
            scope:          $scope,
            counts:         $counts,
            totalCount:     $total,
            targetModule:   $module,
            targetRecordId: $recordId,
            currentUserId:  $currentUserId
        );
    }

    /**
     * Retrieves aggregate counts for conversation filter scopes [all, mine, pinned, verified].
     *
     * @return array{all: int, mine: int, pinned: int, verified: int}
     */
    public function getStreamCounts(
        string $module,
        int $recordId,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): array {
        return $context !== null
            ? $this->repository->getStreamCounts($module, $recordId, $currentUserId, $context)
            : $this->repository->getStreamCounts($module, $recordId, $currentUserId);
    }

    /**
     * Posts a new comment or reply atomically: validates all attachments before DB insert,
     * executes persistence inside a transaction, and cleans up written files on rollback.
     */
    public function createComment(
        CreateCommentDto $dto,
        int $authorUserId,
        string $authorName,
        ?PermissionContext $context = null,
    ): Comment {
        $trimmedContent = trim($dto->content);
        if ($trimmedContent === '') {
            throw CommentValidationException::forEmptyContent();
        }
        if ($dto->targetRecordId <= 0) {
            throw CommentValidationException::forInvalidTarget($dto->targetModule, $dto->targetRecordId);
        }

        $parent = $this->resolveAndValidateParent($dto);
        $this->validateRawAttachmentsBeforePersist($dto->attachments);

        $hierarchy = $this->rollupService->resolveHierarchy($dto->targetModule, $dto->targetRecordId);
        $now = date('Y-m-d H:i:s');
        $comment = $this->buildNewCommentEntity($dto, $trimmedContent, $hierarchy, $authorUserId, $authorName, $now);

        return $this->persistCommentAndAttachmentsAtomically(
            $comment,
            $dto->attachments,
            $authorUserId,
            $parent,
            $context
        );
    }

    /** Toggles comment pinned highlight state. */
    public function togglePin(int $commentId): bool
    {
        $this->assertCommentExists($commentId);

        return $this->repository->togglePin($commentId);
    }

    /** Toggles comment verified state for user portal. */
    public function toggleVerify(int $commentId): bool
    {
        $this->assertCommentExists($commentId);

        return $this->repository->toggleVerify($commentId);
    }

    /** Deletes a comment with authorization verification. */
    public function deleteComment(int $commentId, ?int $currentUserId, bool $isAuthorized = false): bool
    {
        $comment = $this->repository->findById($commentId);
        if ($comment === null) {
            throw CommentNotFoundException::forId($commentId);
        }
        if (!$isAuthorized && ($currentUserId === null || $comment->owner !== $currentUserId)) {
            return false;
        }

        return $this->repository->delete($commentId);
    }

    /** Finds single comment attachment by secure public token. */
    public function findAttachmentByToken(string $token): ?CommentAttachment
    {
        return $this->repository->findAttachmentByToken($token);
    }

    /** Finds single comment by primary key ID. */
    public function findCommentById(int $commentId): ?Comment
    {
        return $this->repository->findById($commentId);
    }

    /** Transforms comment content to rich sanitized HTML. */
    public function renderFormattedContent(string $rawContent): string
    {
        return $this->mentionParser->parseToHtml($rawContent);
    }

    private function resolveAndValidateParent(CreateCommentDto $dto): ?Comment
    {
        if ($dto->parentId === null || $dto->parentId <= 0) {
            return null;
        }

        $parent = $this->repository->findById($dto->parentId);
        if (
            $parent === null
            || $parent->targetModule !== $dto->targetModule
            || $parent->targetRecordId !== $dto->targetRecordId
        ) {
            throw CommentValidationException::forInvalidParent($dto->parentId);
        }

        return $parent;
    }

    /** @param array<int, array<string, mixed>> $rawFiles */
    private function validateRawAttachmentsBeforePersist(array $rawFiles): void
    {
        foreach ($rawFiles as $file) {
            $this->validateSingleRawAttachment($file);
        }
    }

    /** @param array<string, mixed> $file */
    private function validateSingleRawAttachment(array $file): void
    {
        $uploaded = $file['uploaded_file'] ?? null;
        $name = (string) ($file['name'] ?? '');
        if ($uploaded instanceof UploadedFileInterface) {
            $effectiveName = $name !== '' ? $name : (string) ($uploaded->getClientFilename() ?? '');
            if ($this->attachmentService instanceof CommentAttachmentService) {
                $this->attachmentService->validateUploadedFile($uploaded, $effectiveName);
            } else {
                $this->attachmentService->validateFile($effectiveName, (int) ($uploaded->getSize() ?? 0));
            }
            return;
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmpPath !== '' || $name !== '') {
            $this->attachmentService->validateFile($name, $size, $tmpPath !== '' ? $tmpPath : null);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rawFiles
     */
    private function persistCommentAndAttachmentsAtomically(
        Comment $comment,
        array $rawFiles,
        int $authorUserId,
        ?Comment $parent,
        ?PermissionContext $context = null,
    ): Comment {
        /** @var list<string> $writtenPaths */
        $writtenPaths = [];
        $work = function () use ($comment, $rawFiles, $authorUserId, $parent, $context, &$writtenPaths): Comment {
            $newId = $this->repository instanceof SqlCommentRepository
                ? $this->repository->save($comment, $context)
                : $this->repository->save($comment);
            $storedAttachments = $this->processRawAttachments($rawFiles, $newId, $authorUserId, $writtenPaths);

            return new Comment(
                id:              $newId,
                parentId:        $comment->parentId,
                content:         $comment->content,
                isPinned:        $comment->isPinned,
                isVerified:      $comment->isVerified,
                targetModule:    $comment->targetModule,
                targetRecordId:  $comment->targetRecordId,
                relatedPartyRef: $comment->relatedPartyRef,
                companyId:       $comment->companyId,
                partnerId:       $comment->partnerId,
                contactId:       $comment->contactId,
                processRef:      $comment->processRef,
                projectId:       $comment->projectId,
                contractId:      $comment->contractId,
                subprocessRef:   $comment->subprocessRef,
                ticketId:        $comment->ticketId,
                taskId:          $comment->taskId,
                stageId:         $comment->stageId,
                owner:           $comment->owner,
                authorName:      $comment->authorName,
                authorAvatar:    $comment->authorAvatar,
                createdAt:       $comment->createdAt,
                updatedAt:       $comment->updatedAt,
                attachments:     $storedAttachments,
                parentComment:   $parent
            );
        };

        try {
            return $this->repository instanceof TransactionalCommentRepositoryInterface
                ? $this->repository->runInTransaction($work)
                : $work();
        } catch (Exception $e) {
            $this->cleanupWrittenAttachments($writtenPaths);
            throw $e;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rawFiles
     * @param list<string>                     $writtenPaths
     * @return array<int, CommentAttachment>
     */
    private function processRawAttachments(
        array $rawFiles,
        int $commentId,
        int $userId,
        array &$writtenPaths
    ): array {
        $stored = [];
        foreach ($rawFiles as $file) {
            $attachment = $this->storeSingleRawAttachment($file, $commentId, $userId);
            if ($attachment !== null) {
                $writtenPaths[] = $attachment->filePath;
                $stored[] = $attachment;
            }
        }

        return $stored;
    }

    /** @param array<string, mixed> $file */
    private function storeSingleRawAttachment(array $file, int $commentId, int $userId): ?CommentAttachment
    {
        $uploaded = $file['uploaded_file'] ?? null;
        $name = (string) ($file['name'] ?? '');
        if (
            $uploaded instanceof UploadedFileInterface
            && $this->attachmentService instanceof CommentAttachmentService
        ) {
            $effectiveName = $name !== '' ? $name : (string) ($uploaded->getClientFilename() ?? 'attachment');

            return $this->attachmentService->storeUploadedFile($uploaded, $effectiveName, $commentId, $userId);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmpPath === '' || $name === '' || $size <= 0) {
            return null;
        }

        return $this->attachmentService->storeAttachment($tmpPath, $name, $size, $commentId, $userId);
    }

    /** @param list<string> $writtenPaths */
    private function cleanupWrittenAttachments(array $writtenPaths): void
    {
        if (!$this->attachmentService instanceof CommentAttachmentService) {
            return;
        }
        foreach ($writtenPaths as $relativePath) {
            $this->attachmentService->deleteStoredFile($relativePath);
        }
    }

    /** @param array<string, mixed> $hierarchy */
    private function buildNewCommentEntity(
        CreateCommentDto $dto,
        string $trimmedContent,
        array $hierarchy,
        int $authorUserId,
        string $authorName,
        string $now
    ): Comment {
        return new Comment(
            id:              0,
            parentId:        $dto->parentId,
            content:         $trimmedContent,
            isPinned:        $dto->isPinned,
            isVerified:      $dto->isVerified,
            targetModule:    $dto->targetModule,
            targetRecordId:  $dto->targetRecordId,
            relatedPartyRef: $hierarchy['related_party_ref'],
            companyId:       $hierarchy['company_id'],
            partnerId:       $hierarchy['partner_id'],
            contactId:       $hierarchy['contact_id'],
            processRef:      $hierarchy['process_ref'],
            projectId:       $hierarchy['project_id'],
            contractId:      $hierarchy['contract_id'],
            subprocessRef:   $hierarchy['subprocess_ref'],
            ticketId:        $hierarchy['ticket_id'],
            taskId:          $hierarchy['task_id'],
            stageId:         $hierarchy['stage_id'],
            owner:           $authorUserId,
            authorName:      $authorName,
            authorAvatar:    null,
            createdAt:       $now,
            updatedAt:       $now,
            attachments:     [],
            parentComment:   null
        );
    }

    private function assertCommentExists(int $commentId): void
    {
        if ($this->repository->findById($commentId) === null) {
            throw CommentNotFoundException::forId($commentId);
        }
    }
}
