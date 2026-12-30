<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\CommentRecordMentionSyncService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Domain\Repository\TransactionalCommentRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Hydrator\CommentRelationHydrator;
use Exception;
use PDO;

/** SQL database implementation of CommentRepositoryInterface using identifier-quoted prepared statements. */
final readonly class SqlCommentRepository implements
    CommentRepositoryInterface,
    TransactionalCommentRepositoryInterface
{
    private const string PARAM_REC_ID = CommentHierarchyQueryHelper::PARAM_REC_ID;
    private const string PARAM_ROLLUP_REC_ID = CommentHierarchyQueryHelper::PARAM_ROLLUP_REC_ID;
    private const string PARAM_USER_ID = ':user_id';
    private const string SQL_WHERE_ACTIVE_ID = ' WHERE id = :id AND special_access = 1';
    private const string SQL_UPDATE_PREFIX = 'UPDATE ';

    private CommentRelationHydrator $hydrator;
    private SqlCommentAttachmentRepository $attachmentRepo;
    private CommentHierarchyQueryHelper $queryHelper;
    private CommentStreamQueryBuilder $queryBuilder;
    private SqlCommentTargetMetadataRepository $targetMetadataRepo;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?CommentRelationHydrator $hydrator = null,
        ?string $tablePrefix = null,
        ?SqlCommentAttachmentRepository $attachmentRepo = null,
        ?CommentHierarchyQueryHelper $queryHelper = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->tablePrefix = ($tablePrefix !== null && $tablePrefix !== '')
            ? $tablePrefix
            : (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix('comments');
        $tableComments = $this->tablePrefix . 'mod_comments_records';
        $tableUsers = AppTier::requireFromPrefix($this->tablePrefix)->usersTable();

        $this->hydrator = $hydrator ?? new CommentRelationHydrator($this->pdo, $this->tablePrefix);
        $this->attachmentRepo = $attachmentRepo
            ?? new SqlCommentAttachmentRepository($this->pdo, $this->hydrator, $this->tablePrefix);
        $this->queryHelper = $queryHelper ?? new CommentHierarchyQueryHelper();
        $this->queryBuilder = new CommentStreamQueryBuilder(
            $this->pdo, $tableComments, $tableUsers, $this->queryHelper
        );
        $this->targetMetadataRepo = new SqlCommentTargetMetadataRepository($this->pdo, $this->tablePrefix);
    }

    /** Creates an instance scoped to a specific architectural tier. */
    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, null, $tier->prefix(), null, null, $this->permissionGuard);
    }

    /** Creates an instance scoped to a specific table prefix. */
    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, null, $prefix, null, null, $this->permissionGuard);
    }

    /** Exposes the active tier table prefix for downstream wiring. */
    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /** Exposes the tier-scoped target-record metadata repository. */
    public function getTargetMetadataRepository(): CommentTargetMetadataRepositoryInterface
    {
        return $this->targetMetadataRepo;
    }

    /** {@inheritdoc} */
    public function runInTransaction(callable $operation): mixed
    {
        $started = !$this->pdo->inTransaction();
        if ($started) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($started) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Exception $e) {
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function findStream(
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        int $limit = 100,
        int $offset = 0,
        ?PermissionContext $context = null
    ): array {
        if ($this->isStreamDenied($context) || ($scope === CommentFilterScope::MINE && $currentUserId === null)) {
            return [];
        }

        $stmt = $this->pdo->prepare($this->queryBuilder->buildStreamSelectSql($module, $scope));
        $authorizedRows = $this->fetchPaginatedAuthorizedRows(
            $stmt, $module, $recordId, $scope, $currentUserId, [max(1, $limit), max(0, $offset)], $context
        );

        return $authorizedRows === [] ? [] : $this->hydrator->hydrateStream($authorizedRows);
    }

    /** {@inheritdoc} */
    public function countStream(
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): int {
        if ($this->isStreamDenied($context) || ($scope === CommentFilterScope::MINE && $currentUserId === null)) {
            return 0;
        }

        $sql = $this->queryBuilder->buildScopeSummaryRowsSql($module, $scope);
        $stmt = $this->pdo->prepare($sql);
        $this->bindStreamFilterParams($stmt, $module, $recordId, $scope, $currentUserId);
        $stmt->execute();

        $authorized = $this->queryHelper->filterAuthorizedRollupRows(
            $this->pdo, $this->tablePrefix, $stmt->fetchAll(PDO::FETCH_ASSOC),
            $module, $recordId, $context, $this->permissionGuard
        );

        return count($authorized);
    }

    /** {@inheritdoc} */
    public function getStreamCounts(
        string $module,
        int $recordId,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): array {
        return $this->getCountsByScope($module, $recordId, $currentUserId, $context);
    }

    /** @return array{all: int, mine: int, pinned: int, verified: int} */
    public function getCountsByScope(
        string $module,
        int $recordId,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): array {
        if ($this->isStreamDenied($context)) {
            return ['all' => 0, 'pinned' => 0, 'mine' => 0, 'verified' => 0];
        }

        $sql = $this->queryBuilder->buildScopeSummaryRowsSql($module, null);
        $stmt = $this->pdo->prepare($sql);
        $this->bindStreamFilterParams($stmt, $module, $recordId, CommentFilterScope::ALL, null);
        $stmt->execute();

        $authorized = $this->queryHelper->filterAuthorizedRollupRows(
            $this->pdo, $this->tablePrefix, $stmt->fetchAll(PDO::FETCH_ASSOC),
            $module, $recordId, $context, $this->permissionGuard
        );

        return $this->aggregateScopeCounts($authorized, $currentUserId);
    }

    /** {@inheritdoc} */
    public function findById(int $id): ?Comment
    {
        $stmt = $this->pdo->prepare(
            $this->queryBuilder->getSelectCommentsBase() . ' WHERE c.id = :id AND c.special_access = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrator->hydrateSingle($row) : null;
    }

    /** {@inheritdoc} */
    public function save(Comment $comment, ?PermissionContext $context = null): int
    {
        if ($comment->id > 0) {
            $this->pdo->prepare($this->queryBuilder->buildUpdateSql())
                ->execute($this->queryBuilder->extractUpdateParams($comment));
            $savedId = $comment->id;
        } else {
            $this->pdo->prepare($this->queryBuilder->buildInsertSql())
                ->execute($this->queryBuilder->extractInsertParams($comment));
            $savedId = (int) $this->pdo->lastInsertId();
        }
        (new CommentRecordMentionSyncService($this->pdo, $this->permissionGuard))->syncForComment(
            $this->tablePrefix,
            [
                'comment_id'       => $savedId,
                'source_module'    => $comment->targetModule,
                'source_record_id' => $comment->targetRecordId,
                'content'          => $comment->content,
            ],
            $context
        );

        return $savedId;
    }

    /** {@inheritdoc} */
    public function togglePin(int $commentId): bool
    {
        return $this->toggleBooleanFlag($commentId, 'is_pinned');
    }

    /** {@inheritdoc} */
    public function toggleVerify(int $commentId): bool
    {
        return $this->toggleBooleanFlag($commentId, 'is_verified');
    }

    private function toggleBooleanFlag(int $commentId, string $column): bool
    {
        $table = $this->queryBuilder->getSafeCommentsTable();
        $setSql = $column === 'is_pinned' ? 'is_pinned = 1 - is_pinned' : 'is_verified = 1 - is_verified';
        $selectCol = $column === 'is_pinned' ? 'is_pinned' : 'is_verified';
        $this->pdo->prepare(self::SQL_UPDATE_PREFIX . $table . ' SET ' . $setSql . self::SQL_WHERE_ACTIVE_ID)
            ->execute([':id' => $commentId]);
        $check = $this->pdo->prepare('SELECT ' . $selectCol . ' FROM ' . $table . self::SQL_WHERE_ACTIVE_ID);
        $check->execute([':id' => $commentId]);

        return (bool) $check->fetchColumn();
    }

    /** {@inheritdoc} */
    public function delete(int $commentId): bool
    {
        $table = $this->queryBuilder->getSafeCommentsTable();
        $stmt = $this->pdo->prepare(
            self::SQL_UPDATE_PREFIX . $table . ' SET special_access = 3' . self::SQL_WHERE_ACTIVE_ID
        );
        $stmt->execute([':id' => $commentId]);

        return $stmt->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function saveAttachment(CommentAttachment $attachment): int
    {
        return $this->attachmentRepo->saveAttachment($attachment);
    }

    /** {@inheritdoc} */
    public function findAttachmentById(int $attachmentId): ?CommentAttachment
    {
        return $this->attachmentRepo->findAttachmentById($attachmentId);
    }

    /** {@inheritdoc} */
    public function findAttachmentByToken(string $token): ?CommentAttachment
    {
        return $this->attachmentRepo->findAttachmentByToken($token);
    }

    /** {@inheritdoc} */
    public function deleteAttachment(int $attachmentId): bool
    {
        return $this->attachmentRepo->deleteAttachment($attachmentId);
    }

    private function isStreamDenied(?PermissionContext $context): bool
    {
        return ($context !== null || $this->permissionGuard !== null)
            && ($context === null || $this->permissionGuard === null || !$context->isAuthenticated());
    }

    /**
     * @param array{0: int, 1: int} $pagination
     * @return array<int, array<string, mixed>>
     */
    private function fetchPaginatedAuthorizedRows(
        \PDOStatement $stmt,
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        array $pagination,
        ?PermissionContext $context
    ): array {
        [$limit, $offset] = $pagination;
        $needed = $offset + $limit;
        $batchSize = max($limit, 50);
        $dbOffset = 0;
        $authorized = [];

        while (count($authorized) < $needed) {
            $this->bindStreamFilterParams($stmt, $module, $recordId, $scope, $currentUserId);
            $stmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $dbOffset, PDO::PARAM_INT);
            $stmt->execute();
            $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($batch === []) {
                break;
            }
            $filtered = $this->queryHelper->filterAuthorizedRollupRows(
                $this->pdo,
                $this->tablePrefix,
                $batch,
                $module,
                $recordId,
                $context,
                $this->permissionGuard
            );
            array_push($authorized, ...$filtered);
            if (count($batch) < $batchSize) {
                break;
            }
            $dbOffset += $batchSize;
        }

        return array_slice($authorized, $offset, $limit);
    }

    private function bindStreamFilterParams(
        \PDOStatement $stmt,
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId
    ): void {
        $stmt->bindValue(':mod', $module, PDO::PARAM_STR);
        $stmt->bindValue(self::PARAM_REC_ID, $recordId, PDO::PARAM_INT);
        if ($this->queryHelper->hasHierarchyRollup($module)) {
            $stmt->bindValue(self::PARAM_ROLLUP_REC_ID, $recordId, PDO::PARAM_INT);
        }
        if ($scope === CommentFilterScope::MINE && $currentUserId !== null) {
            $stmt->bindValue(self::PARAM_USER_ID, $currentUserId, PDO::PARAM_INT);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{all: int, mine: int, pinned: int, verified: int}
     */
    private function aggregateScopeCounts(array $rows, ?int $currentUserId): array
    {
        $counts = ['all' => 0, 'pinned' => 0, 'mine' => 0, 'verified' => 0];
        foreach ($rows as $row) {
            $counts['all']++;
            if (!empty($row['is_pinned'])) {
                $counts['pinned']++;
            }
            if (!empty($row['is_verified'])) {
                $counts['verified']++;
            }
            if ($currentUserId !== null && (int) ($row['owner'] ?? 0) === $currentUserId) {
                $counts['mine']++;
            }
        }

        return $counts;
    }
}
