<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Modules\Workspace\Start\Comments\Application\DTO\CreateCommentDto;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentAccessAndAuthorService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentMentionsQueryService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentMentionsQueryServiceInterface;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentServiceInterface;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Exception;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/** REST API Controller providing JSON endpoints for conversation timeline integration. */
final readonly class CommentsApiController
{
    use ApiResponseTrait {
        jsonError as traitJsonError;
    }

    private const string ERR_MENTIONS_UNAVAILABLE = 'Mentions service unavailable';
    private const string ERR_COMMENT_NOT_FOUND = 'Comment not found.';
    private const string ERR_DELETE_DENIED = 'Permission denied to delete comment.';
    private CommentAccessAndAuthorService $accessService;
    private CommentAutocompleteResolver $autocompleteResolver;

    public function __construct(
        private CommentServiceInterface $commentService,
        private ResponseFactoryInterface $responseFactory,
        mixed $userSource = null,
        ?GlobalSearchServiceInterface $searchService = null,
        private ?CommentMentionsQueryServiceInterface $mentionsQueryService = null,
        mixed $pdo = null,
        ?CommentAutocompleteResolver $autocompleteResolver = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        ?CommentAccessAndAuthorService $accessService = null,
    ) {
        $this->accessService = $accessService ?? new CommentAccessAndAuthorService($userSource, $pdo);
        $this->autocompleteResolver = $autocompleteResolver
            ?? new CommentAutocompleteResolver($userSource, $searchService, $pdo);
    }

    /** Handles GET /api/v1/comments/mentions */
    public function actionMentions(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if ($this->mentionsQueryService === null) {
            return $this->jsonError(self::ERR_MENTIONS_UNAVAILABLE, 503);
        }

        try {
            $params = $request->getQueryParams();
            $scope = (string) ($params['scope'] ?? 'unread');
            $query = (string) ($params['q'] ?? '');
            [$page, $limit, $offset] = self::resolvePagination($params, 50, 100);

            $inbox = $this->mentionsQueryService instanceof CommentMentionsQueryService
                ? $this->mentionsQueryService->getInbox($ctx->actorUserId, $scope, $query, $limit, $offset, $ctx)
                : $this->mentionsQueryService->getInbox($ctx->actorUserId, $scope, $query, $limit, $offset);

            return $this->jsonSuccess($inbox->toArray() + [
                'meta' => ['page' => $page, 'per_page' => $limit, 'limit' => $limit, 'offset' => $offset],
            ]);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to load mentions.'), 400);
        }
    }

    /** Handles GET /api/v1/comments/mentions/unread-count */
    public function actionMentionsUnreadCount(PermissionContext $ctx): ResponseInterface
    {
        if ($this->mentionsQueryService === null) {
            return $this->jsonSuccess(['count' => 0]);
        }

        try {
            $count = $this->mentionsQueryService instanceof CommentMentionsQueryService
                ? $this->mentionsQueryService->getUnreadCount($ctx->actorUserId, $ctx)
                : $this->mentionsQueryService->getUnreadCount($ctx->actorUserId);
            return $this->jsonSuccess(['count' => $count]);
        } catch (Exception $e) {
            error_log('[CommentsApiController] Unread count failed: ' . $e->getMessage());
            return $this->jsonSuccess(['count' => 0]);
        }
    }

    /** Handles POST /api/v1/comments/mentions/mark-all-read */
    public function actionMentionsMarkAllRead(PermissionContext $ctx): ResponseInterface
    {
        if ($this->mentionsQueryService === null) {
            return $this->jsonError(self::ERR_MENTIONS_UNAVAILABLE, 503);
        }

        try {
            $this->mentionsQueryService->markAllAsRead($ctx->actorUserId);
            return $this->jsonSuccess(['message' => 'All mentions marked as read']);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to mark mentions read.'), 400);
        }
    }

    /** Handles POST /api/v1/comments/mentions/{id}/mark-read */
    public function actionMentionsMarkRead(int $commentId, PermissionContext $ctx): ResponseInterface
    {
        if ($this->mentionsQueryService === null) {
            return $this->jsonError(self::ERR_MENTIONS_UNAVAILABLE, 503);
        }

        try {
            $this->mentionsQueryService->markAsReadUpToComment($ctx->actorUserId, $commentId);
            return $this->jsonSuccess(['message' => 'Mention marked as read']);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to mark mention read.'), 400);
        }
    }

    /** Handles GET /api/v1/comments/{module}/{id} */
    public function actionStream(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $ctx
    ): ResponseInterface {
        if (!$this->canAccessParentRecord($ctx, $module, $id, 'read')) {
            return $this->jsonError('Access denied to view comments for this record.', 403);
        }

        try {
            $params = $request->getQueryParams();
            $scope = CommentFilterScope::fromValue($params['scope'] ?? 'all');
            [$page, $limit, $offset] = self::resolvePagination($params, 100, 200);
            $stream = $this->commentService->getStream($module, $id, $scope, $ctx->actorUserId, $limit, $offset, $ctx);

            return $this->jsonSuccess($stream->toArray() + [
                'meta' => ['page' => $page, 'per_page' => $limit, 'limit' => $limit, 'offset' => $offset],
            ]);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to load comments.'), 400);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: int, 1: int, 2: int}
     */
    private static function resolvePagination(array $params, int $defaultLimit, int $maxLimit): array
    {
        $rawSize = $params['per_page'] ?? $params['limit'] ?? $defaultLimit;
        $limit = max(1, min($maxLimit, (int) $rawSize));
        $page = max(1, (int) ($params['page'] ?? 1));
        $offset = isset($params['offset']) && !isset($params['page'])
            ? max(0, (int) $params['offset'])
            : ($page - 1) * $limit;

        return [$page, $limit, $offset];
    }

    /** Handles POST /api/v1/comments/{module}/{id} */
    public function actionCreate(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $ctx
    ): ResponseInterface {
        $guard = $this->permissionGuard;
        if ($guard === null
            || !$guard->canAction($ctx, 'create', 'comments')
            || !$this->canAccessParentRecord($ctx, $module, $id, 'read')
        ) {
            return $this->jsonError('Access denied to add comment for this record.', 403);
        }

        try {
            $body = (new RequestValidationService())->extractSanitizedBody($request);
            $canEditParent = $this->canAccessParentRecord($ctx, $module, $id, 'edit');
            $isPinned = !empty($body['is_pinned']) && $guard->canAction($ctx, 'pin', 'comments') && $canEditParent;
            $isVerified = !empty($body['is_verified'])
                && $guard->canAction($ctx, 'verify', 'comments')
                && $canEditParent;
            $dto = new CreateCommentDto(
                targetModule:   $module,
                targetRecordId: $id,
                content:        (string) ($body['content'] ?? ''),
                parentId:       !empty($body['parent_id']) ? (int) $body['parent_id'] : null,
                isPinned:       $isPinned,
                isVerified:     $isVerified,
                attachments:    []
            );
            $authorName = $this->accessService->resolveAuthorName($ctx);
            $comment = $this->commentService instanceof CommentService
                ? $this->commentService->createComment($dto, $ctx->actorUserId, $authorName, $ctx)
                : $this->commentService->createComment($dto, $ctx->actorUserId, $authorName);

            return $this->jsonSuccess($comment->toArray(), 201);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, 'Failed to create comment.'), 422);
        }
    }

    /** Handles POST /api/v1/comments/{id}/toggle-pin */
    public function actionTogglePin(int $id, ?PermissionContext $ctx = null): ResponseInterface
    {
        try {
            return !$this->canModerateComment($ctx, $id, 'pin')
                ? $this->jsonError('Permission denied.', 403)
                : $this->jsonSuccess(['id' => $id, 'is_pinned' => $this->commentService->togglePin($id)]);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_COMMENT_NOT_FOUND), 404);
        }
    }

    /** Handles POST /api/v1/comments/{id}/toggle-verify */
    public function actionToggleVerify(int $id, ?PermissionContext $ctx = null): ResponseInterface
    {
        try {
            return !$this->canModerateComment($ctx, $id, 'verify')
                ? $this->jsonError('Permission denied.', 403)
                : $this->jsonSuccess(['id' => $id, 'is_verified' => $this->commentService->toggleVerify($id)]);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_COMMENT_NOT_FOUND), 404);
        }
    }

    /** Handles DELETE /api/v1/comments/{id} */
    public function actionDelete(int $id, ?PermissionContext $ctx = null): ResponseInterface
    {
        $hasAccessBackend = $this->crudService !== null || $this->permissionGuard !== null;
        if ($ctx === null || !$ctx->isAuthenticated() || !$hasAccessBackend) {
            return $this->jsonError(self::ERR_DELETE_DENIED, 403);
        }
        try {
            return $this->executeAuthorizedDelete($ctx, $id)
                ? $this->jsonSuccess(['id' => $id, 'deleted' => true])
                : $this->jsonError(self::ERR_DELETE_DENIED, 403);
        } catch (Exception $e) {
            return $this->jsonError(DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_COMMENT_NOT_FOUND), 404);
        }
    }

    private function executeAuthorizedDelete(PermissionContext $ctx, int $id): bool
    {
        $target = $this->commentService->findCommentById($id);
        if ($target !== null && !$this->canAccessParentRecord($ctx, $target->targetModule, $target->targetRecordId)) {
            return false;
        }
        if ($this->permissionGuard === null) {
            return false;
        }
        $isAuthor = $target !== null && $target->owner === $ctx->actorUserId;
        $isAuthorized = $this->permissionGuard->canAction($ctx, 'delete_any', 'comments') || $isAuthor;

        return $this->commentService->deleteComment($id, $ctx->actorUserId, $isAuthorized);
    }

    private function canModerateComment(?PermissionContext $ctx, int $commentId, string $action): bool
    {
        $canAct = $ctx !== null
            && $ctx->isAuthenticated()
            && $this->permissionGuard !== null
            && $this->permissionGuard->canAction($ctx, $action, 'comments');
        if (!$canAct) {
            return false;
        }
        $target = $this->commentService->findCommentById($commentId);

        return $target === null
            || $this->canAccessParentRecord($ctx, $target->targetModule, $target->targetRecordId, 'edit');
    }

    private function canAccessParentRecord(
        ?PermissionContext $ctx,
        string $module,
        int $recordId,
        string $op = 'read'
    ): bool {
        return $this->accessService->canAccessParentRecord(
            $ctx,
            $module,
            $recordId,
            $this->permissionGuard,
            $this->crudService,
            $op
        );
    }

    /** Handles GET /api/v1/comments/autocomplete */
    public function actionAutocomplete(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $params = $request->getQueryParams();
        $type = (string) ($params['type'] ?? 'mention');
        $query = trim((string) ($params['q'] ?? ''));
        $limit = max(1, min(25, (int) ($params['limit'] ?? 8)));
        return $this->jsonSuccess($this->autocompleteResolver->resolve($type, $query, $limit, $ctx));
    }
    /** @param array<mixed> $data */
    private function jsonSuccess(array $data, int $status = 200): ResponseInterface {
        return $this->buildJsonResponse($this->responseFactory, ['success' => true, 'data' => $data], $status);
    }
    private function jsonError(string $message, int $status): ResponseInterface {
        return $this->buildJsonResponse($this->responseFactory, ['success' => false, 'error' => $message], $status);
    }
}
