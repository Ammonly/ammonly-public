<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Comments\Application\DTO\CommentMentionItemDto;
use App\Modules\Comments\Application\DTO\CommentMentionsInboxDto;
use Exception;
use PDO;

/**
 * Application service for querying and managing comment mentions (@) inbox across tiers (p_, h_, c_, s_).
 */
final readonly class CommentMentionsQueryService implements CommentMentionsQueryServiceInterface
{
    private string $effectivePrefix;
    private string $tableComments;
    private string $tableUsers;
    private string $tableStructure;
    private string $tableRelStructure;

    private CommentMentionItemMapper $itemMapper;
    private CommentMentionsUserTokenResolver $tokenResolver;
    private CommentMentionsScopeBuilder $scopeBuilder;

    public function __construct(
        private PDO $pdo,
        private CommentMentionParserService $parserService,
        ?CommentMentionItemMapper $itemMapper = null,
        ?string $tablePrefix = null,
        ?CommentMentionsUserTokenResolver $tokenResolver = null,
        ?CommentMentionsScopeBuilder $scopeBuilder = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->effectivePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix('comments');
        $this->tableComments = $this->effectivePrefix . 'mod_comments_records';
        $this->tableUsers = $this->effectivePrefix . 'mod_users_records';
        $this->tableStructure = $this->effectivePrefix . 'mod_structure_records';
        $this->tableRelStructure = $this->effectivePrefix . 'rel_users_structure';
        $this->itemMapper = $itemMapper ?? new CommentMentionItemMapper(
            $this->pdo,
            $this->parserService,
            $this->effectivePrefix,
            $this->permissionGuard
        );
        $this->tokenResolver = $tokenResolver ?? new CommentMentionsUserTokenResolver(
            $this->pdo,
            $this->tableUsers,
            $this->tableStructure,
            $this->tableRelStructure,
            $this->tableComments
        );
        $this->scopeBuilder = $scopeBuilder ?? new CommentMentionsScopeBuilder();
    }

    /** Retrieves full Mentions Inbox DTO for the given user with fail-closed CBAC filtering. */
    public function getInbox(
        int $userId,
        string $scope = 'unread',
        string $searchQuery = '',
        int $limit = 50,
        int $offset = 0,
        ?PermissionContext $context = null
    ): CommentMentionsInboxDto {
        if ($this->isCbacContextDenied($context)) {
            return new CommentMentionsInboxDto(
                items: [],
                scope: $scope,
                counts: [],
                unreadCount: 0,
                searchQuery: $searchQuery,
                watermarkAt: null
            );
        }

        $watermark = $this->tokenResolver->getUserWatermark($userId);
        $userTokens = $this->tokenResolver->resolveUserMentionTokens($userId);
        $counts = $this->scopeBuilder
            ->withAccessFilter(fn(array $row): bool => $this->isTargetRecordAccessible($row, $context))
            ->getCountsByScope(
                $this->pdo,
                $this->tableComments,
                $this->tableUsers,
                $userId,
                $userTokens,
                $watermark,
                $searchQuery
            );

        $items = $this->fetchMentionItems(
            $userId,
            $userTokens,
            $watermark,
            [
                'scope'  => $scope,
                'search' => $searchQuery,
                'limit'  => $limit,
                'offset' => $offset,
            ],
            $context
        );
        $unreadCount = $context !== null
            ? $this->getUnreadCount($userId, $context)
            : ($counts['unread'] ?? 0);

        return new CommentMentionsInboxDto(
            items: $items,
            scope: $scope,
            counts: $counts,
            unreadCount: $unreadCount,
            searchQuery: $searchQuery,
            watermarkAt: $watermark
        );
    }

    /** Returns total unread mentions count for header notification badge. */
    public function getUnreadCount(int $userId, ?PermissionContext $context = null): int
    {
        if ($this->isCbacContextDenied($context)) {
            return 0;
        }

        try {
            $watermark = $this->tokenResolver->getUserWatermark($userId);
            $userTokens = $this->tokenResolver->resolveUserMentionTokens($userId);
            $count = 0;
            if (!empty($userTokens['all'])) {
                [$tokenSql, $tokenParams] = $this->scopeBuilder->buildTokenMatchSql($userTokens['all']);
                $sql = 'SELECT DISTINCT c.id, c.target_module, c.target_record_id FROM ' . $this->tableComments . ' c '
                    . 'WHERE c.special_access = 1 AND c.owner != :uid '
                    . 'AND c.created_at > :watermark AND (' . $tokenSql . ')';

                $stmt = $this->pdo->prepare($sql);
                $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
                $stmt->bindValue(':watermark', $watermark ?? '1970-01-01 00:00:00.000000');
                foreach ($tokenParams as $k => $v) {
                    $stmt->bindValue($k, $v);
                }
                $stmt->execute();

                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if ($this->isTargetRecordAccessible($row, $context)) {
                        $count++;
                    }
                }
            }

            return $count;
        } catch (Exception $e) {
            error_log('[CommentMentionsQueryService] Unread count calculation error: ' . $e->getMessage());
            return 0;
        }
    }

    /** Marks all mentions as read up to current timestamp. */
    public function markAllAsRead(int $userId): void
    {
        $this->tokenResolver->markAllAsRead($userId);
    }

    /** Marks mentions as read up to the creation date of a specific comment. */
    public function markAsReadUpToComment(int $userId, int $commentId): void
    {
        $this->tokenResolver->markAsReadUpToComment($userId, $commentId);
    }

    /**
     * @param array{direct: array<int, string>, structure: array<int, string>, all: array<int, string>} $userTokens
     * @param array{scope: string, search: string, limit: int, offset: int}                             $filter
     * @return array<int, CommentMentionItemDto>
     */
    private function fetchMentionItems(
        int $userId,
        array $userTokens,
        ?string $watermark,
        array $filter,
        ?PermissionContext $context = null
    ): array {
        if (empty($userTokens['all'])) {
            return [];
        }

        [$tokenSql, $tokenParams] = $this->scopeBuilder->buildTokenMatchSql($userTokens['all']);
        [$scopeSql, $scopeParams] = $this->scopeBuilder->buildScopeCondition($filter['scope'], $userId, $watermark);

        $searchSql = '';
        $searchParams = [];
        if (trim($filter['search']) !== '') {
            $term = '%' . trim($filter['search']) . '%';
            $searchSql = ' AND (c.content LIKE :sq_body OR u.username LIKE :sq_user OR u.first_name LIKE :sq_fn)';
            $searchParams[':sq_body'] = $term;
            $searchParams[':sq_user'] = $term;
            $searchParams[':sq_fn'] = $term;
        }

        $sql = 'SELECT c.id, c.content, c.created_at, c.owner, c.target_module, c.target_record_id, '
            . 'c.company_id, c.project_id, c.ticket_id, c.task_id, '
            . 'u.username, u.first_name, u.last_name, u.avatar_url '
            . 'FROM ' . $this->tableComments . ' c '
            . 'LEFT JOIN ' . $this->tableUsers . ' u ON u.id = c.owner '
            . 'WHERE c.special_access = 1 AND (' . $tokenSql . ')'
            . $scopeSql . $searchSql . ' '
            . 'ORDER BY c.created_at DESC, c.id DESC '
            . 'LIMIT :limit OFFSET :offset';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', $filter['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $filter['offset'], PDO::PARAM_INT);
        foreach (array_merge($tokenParams, $scopeParams, $searchParams) as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

        $rows = array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn(array $row): bool => $this->isTargetRecordAccessible($row, $context)
        ));
        if ($rows === []) {
            return [];
        }

        $titles = $this->itemMapper->resolveBatchTitles($rows, $context);
        $watermarkTs = $watermark ? strtotime($watermark) : 0;

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->itemMapper->mapRowToDto($row, $userTokens, $watermarkTs, $userId, $titles);
        }

        return $items;
    }

    /** @param array<string, mixed> $row */
    private function isTargetRecordAccessible(array $row, ?PermissionContext $context): bool
    {
        $module = trim((string) ($row['target_module'] ?? ''));
        $recordId = (int) ($row['target_record_id'] ?? 0);
        if (
            $module === ''
            || $recordId <= 0
            || !preg_match('/^[a-z0-9_]+$/', $module)
            || !$this->canViewTargetModule($module, $context)
        ) {
            return false;
        }

        $table = $this->effectivePrefix . 'mod_' . $module . '_records';
        $targetRow = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'id')
            ? $this->fetchAccessibleTargetRow($table, $recordId)
            : ['id' => $recordId];
        if ($targetRow === null) {
            return false;
        }

        return $this->permissionGuard === null
            || $context === null
            || $this->permissionGuard->canRecord($context, $targetRow + ['module_name' => $module], 'read');
    }

    private function isCbacContextDenied(?PermissionContext $context): bool
    {
        return ($context !== null || $this->permissionGuard !== null)
            && ($context === null || $this->permissionGuard === null || !$context->isAuthenticated());
    }

    private function canViewTargetModule(string $module, ?PermissionContext $context): bool
    {
        if ($context === null && $this->permissionGuard === null) {
            return true;
        }
        if ($context === null || $this->permissionGuard === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'detail', $module);
    }

    /** @return array<string, mixed>|null */
    private function fetchAccessibleTargetRow(string $table, int $recordId): ?array
    {
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
        $cols = ['`id`'];
        foreach (['owner', 'co_owners', 'special_access'] as $col) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, $col)) {
                $cols[] = "`{$col}`";
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $cols) . " FROM `{$table}` WHERE `id` = :id{$accessSql} LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($targetRow) ? $targetRow : null;
    }
}
