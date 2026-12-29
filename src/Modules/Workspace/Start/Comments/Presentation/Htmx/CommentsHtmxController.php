<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Modules\Workspace\Start\Comments\Application\DTO\CreateCommentDto;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentServiceInterface;
use App\Modules\Workspace\Start\Comments\Application\Service\TicketCommentLifecycleCoordinator;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Exception;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Controller for ultra-fast conversational comments timeline swapping.
 *
 * @package App\Modules\Workspace\Start\Comments\Presentation\Htmx
 */
final readonly class CommentsHtmxController
{
    private const string TEMPLATE_TIMELINE = 'modules/comments/timeline.twig';
    private const string TEMPLATE_ITEM = 'modules/comments/partials/comment_item.twig';
    private const string ERR_PERMISSION_DENIED = 'Permission denied.';
    private const string ERR_DELETE_DENIED = 'Permission denied to delete comment.';

    /**
     * CommentsHtmxController constructor.
     */
    public function __construct(
        private CommentServiceInterface $commentService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private PermissionContextFactory $contextFactory,
        ?object $unusedApiController = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        private ?TicketCommentLifecycleCoordinator $ticketLifecycleCoordinator = null,
    ) {
        unset($unusedApiController);
    }

    /**
     * Handles GET /htmx/comments/{module}/{id}
     */
    public function actionStream(ServerRequestInterface $request, string $module, int $id): ResponseInterface
    {
        $ctx = $this->contextFactory->createFromRequest($request);
        if (!$this->canAccessParentRecord($ctx, $module, $id, 'read')) {
            return $this->htmlError('Access denied to view comments for this record.', 403);
        }

        $params = $request->getQueryParams();
        $scope = CommentFilterScope::fromValue($params['scope'] ?? 'all');

        $stream = $this->commentService->getStream(
            module:        $module,
            recordId:      $id,
            scope:         $scope,
            currentUserId: $ctx->actorUserId,
            context:       $ctx
        );

        $template = !empty($params['partial']) ? self::TEMPLATE_ITEM : self::TEMPLATE_TIMELINE;
        $html = $this->twig->render($template, [
            'stream'          => $stream,
            'comments'        => $stream->comments,
            'counts'          => $stream->counts,
            'active_scope'    => $scope->value,
            'target_module'   => $module,
            'target_id'       => $id,
            'current_user_id' => $ctx->actorUserId,
        ]);

        return $this->htmlResponse($html);
    }

    /** Handles POST /htmx/comments/{module}/{id} */
    public function actionCreate(ServerRequestInterface $request, string $module, int $id): ResponseInterface
    {
        $ctx = $this->contextFactory->createFromRequest($request);
        if (
            $this->permissionGuard === null
            || !$this->permissionGuard->canAction($ctx, 'create', 'comments')
            || !$this->canAccessParentRecord($ctx, $module, $id, 'read')
        ) {
            return $this->htmlError('Access denied to add comment for this record.', 403);
        }

        $parsed = RequestValidationService::extractBody($request);
        $content = (string) ($parsed['content'] ?? '');
        $parentId = !empty($parsed['parent_id']) ? (int) $parsed['parent_id'] : null;
        $canEditParent = $this->canAccessParentRecord($ctx, $module, $id, 'edit');
        $isPinned = !empty($parsed['is_pinned'])
            && $this->permissionGuard->canAction($ctx, 'pin', 'comments')
            && $canEditParent;
        $isVerified = !empty($parsed['is_verified'])
            && $this->permissionGuard->canAction($ctx, 'verify', 'comments')
            && $canEditParent;

        $uploadedFiles = $this->extractUploadedFiles($request);

        $dto = new CreateCommentDto(
            targetModule:   $module,
            targetRecordId: $id,
            content:        $content,
            parentId:       $parentId,
            isPinned:       $isPinned,
            isVerified:     $isVerified,
            attachments:    $uploadedFiles
        );

        return $this->executeCommentCreation($request, $ctx, $dto, $module, $id, $parsed, $canEditParent);
    }

    /** @param array<string, mixed> $parsed */
    private function executeCommentCreation(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        CreateCommentDto $dto,
        string $module,
        int $id,
        array $parsed,
        bool $canEditParent,
    ): ResponseInterface {
        try {
            $this->permissionGuard?->assertOperationMfaStepUp($ctx, 'comments', 'create');
            $coordinator = $this->lifecycleCoordinator();
            $authorName = $coordinator->resolveActorAuthorName($ctx);
            $created = $this->commentService->createComment($dto, $ctx->getAuditActorUserId(), $authorName);
            $coordinator->handleTicketCommentSideEffects($module, $id, $created->id, $parsed, $ctx, $canEditParent);

            return $this->actionStream($request, $module, $id);
        } catch (\App\Core\Security\StepUp\Exception\MfaStepUpRequiredException $e) {
            return \App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder::buildFromException(
                $this->responseFactory,
                $e,
                $request
            );
        } catch (Exception $e) {
            return $this->htmlError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to add comment.'));
        }
    }

    /**
     * Handles POST /htmx/comments/{id}/toggle-pin
     */
    public function actionTogglePin(ServerRequestInterface $request, int $id): ResponseInterface
    {
        return $this->toggleModerationFlag($request, $id, 'pin');
    }

    /**
     * Handles POST /htmx/comments/{id}/toggle-verify
     */
    public function actionToggleVerify(ServerRequestInterface $request, int $id): ResponseInterface
    {
        return $this->toggleModerationFlag($request, $id, 'verify');
    }

    private function toggleModerationFlag(
        ServerRequestInterface $request,
        int $id,
        string $action
    ): ResponseInterface {
        $ctx = $this->contextFactory->createFromRequest($request);
        try {
            $this->permissionGuard?->assertOperationMfaStepUp($ctx, 'comments', 'edit');

            return $this->executeModerationToggle($ctx, $id, $action);
        } catch (\App\Core\Security\StepUp\Exception\MfaStepUpRequiredException $e) {
            return \App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder::buildFromException(
                $this->responseFactory, $e, $request
            );
        } catch (Exception $e) {
            return $this->htmlError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to update comment.'));
        }
    }

    private function executeModerationToggle(PermissionContext $ctx, int $id, string $action): ResponseInterface
    {
        $targetComment = $this->commentService->findCommentById($id);
        if ($targetComment === null) {
            return $this->htmlResponse('');
        }
        $canModerate = $this->permissionGuard !== null
            && $this->permissionGuard->canAction($ctx, $action, 'comments')
            && $this->canAccessParentRecord($ctx, $targetComment->targetModule, $targetComment->targetRecordId, 'edit');
        if (!$canModerate) {
            return $this->htmlError(self::ERR_PERMISSION_DENIED, 403);
        }
        if ($action === 'pin') {
            $this->commentService->togglePin($id);
        } else {
            $this->commentService->toggleVerify($id);
        }
        $updated = $this->commentService->findCommentById($id);

        return $updated !== null
            ? $this->renderCommentItemResponse($updated, $ctx->actorUserId)
            : $this->htmlResponse('');
    }

    /**
     * Handles DELETE /htmx/comments/{id}
     */
    public function actionDelete(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $ctx = $this->contextFactory->createFromRequest($request);
        try {
            $this->permissionGuard?->assertOperationMfaStepUp($ctx, 'comments', 'delete');

            return $this->executeHtmxDelete($ctx, $id);
        } catch (\App\Core\Security\StepUp\Exception\MfaStepUpRequiredException $e) {
            return \App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder::buildFromException(
                $this->responseFactory, $e, $request
            );
        } catch (Exception $e) {
            return $this->htmlError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to delete comment.'));
        }
    }

    private function executeHtmxDelete(PermissionContext $ctx, int $id): ResponseInterface
    {
        $targetComment = $this->commentService->findCommentById($id);
        if ($targetComment === null) {
            return $this->htmlResponse('');
        }
        if (
            $this->permissionGuard === null
            || !$this->canAccessParentRecord($ctx, $targetComment->targetModule, $targetComment->targetRecordId, 'read')
        ) {
            return $this->htmlError(self::ERR_PERMISSION_DENIED, 403);
        }
        $canDelete = $targetComment->owner === $ctx->actorUserId
            || $this->permissionGuard->canAction($ctx, 'delete_any', 'comments');
        $deleted = $canDelete && $this->commentService->deleteComment($id, $ctx->getAuditActorUserId(), true);
        $errorStatus = $canDelete ? 422 : 403;

        return $deleted ? $this->htmlResponse('') : $this->htmlError(self::ERR_DELETE_DENIED, $errorStatus);
    }

    private function canAccessParentRecord(
        PermissionContext $ctx,
        string $module,
        int $recordId,
        string $op = 'read'
    ): bool {
        if (!$ctx->isAuthenticated() || $this->crudService === null) {
            return false;
        }
        if ($this->crudService instanceof UniversalCrudService) {
            return $this->crudService->canAccessRecord($module, $recordId, $ctx, $op);
        }
        $allowed = false;
        try {
            $record = $this->crudService->read($module, $recordId, $ctx);
            $allowed = $this->permissionGuard !== null
                && ($op !== 'read' || $this->permissionGuard->canView($ctx, 'detail', $module))
                && $this->permissionGuard->canRecord($ctx, $record + ['module_name' => $module], $op);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $allowed;
    }

    private function renderCommentItemResponse(Comment $comment, int $userId): ResponseInterface
    {
        $html = $this->twig->render(self::TEMPLATE_ITEM, [
            'comment'         => $comment,
            'current_user_id' => $userId,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractUploadedFiles(ServerRequestInterface $request): array
    {
        $files = [];
        $uploaded = $request->getUploadedFiles();

        $rawAttachments = $uploaded['attachments'] ?? [];
        if ($rawAttachments instanceof UploadedFileInterface) {
            $rawAttachments = [$rawAttachments];
        }

        if (is_array($rawAttachments)) {
            foreach ($rawAttachments as $file) {
                if ($file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK) {
                    $rawName = $file->getClientFilename() ?? 'attachment';
                    $cleanName = GlobalInputSanitizer::sanitizeFilename($rawName);
                    $files[] = [
                        'tmp_name' => $file->getStream()->getMetadata('uri') ?? '',
                        'name'     => $cleanName,
                        'size'     => $file->getSize() ?? 0,
                    ];
                }
            }
        }

        return $files;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function htmlError(string $message, int $status = 422): ResponseInterface
    {
        $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $html = '<div class="alert alert-danger py-2 px-3 small m-2" role="alert">' . $safeMsg . '</div>';

        return $this->htmlResponse($html, $status);
    }

    private function lifecycleCoordinator(): TicketCommentLifecycleCoordinator
    {
        return $this->ticketLifecycleCoordinator ?? new TicketCommentLifecycleCoordinator(
            $this->crudService instanceof UniversalCrudService ? $this->crudService : null,
            $this->permissionGuard
        );
    }
}
