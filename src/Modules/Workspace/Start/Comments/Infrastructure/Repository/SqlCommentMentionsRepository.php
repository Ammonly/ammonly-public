<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionsRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL repository for comment mention tokens, user watermarks, and candidate mention queries.
 *
 * Enforces `SqlIdentifierValidator::quote()` on all table identifiers and escapes LIKE wildcards.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentMentionsRepository implements CommentMentionsRepositoryInterface
{
    private const string COL_WATERMARK = 'comments_read_watermark_at';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    private string $tableUsers;
    private string $tableStructure;
    private string $tableRelStructure;
    private string $tableComments;
    private string $safeUsers;
    private string $safeStructure;
    private string $safeRelStructure;
    private string $safeComments;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?string $tableUsers = null,
        ?string $tableStructure = null,
        ?string $tableRelStructure = null,
        ?string $tableComments = null,
    ) {
        $prefix = ($tablePrefix !== null && $tablePrefix !== '')
            ? $tablePrefix
            : (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix('comments');
        $this->tableUsers = $tableUsers !== null && $tableUsers !== '' ? $tableUsers : $prefix . 'mod_users_records';
        $this->tableStructure = $tableStructure !== null && $tableStructure !== ''
            ? $tableStructure
            : $prefix . 'mod_structure_records';
        $this->tableRelStructure = $tableRelStructure !== null && $tableRelStructure !== ''
            ? $tableRelStructure
            : $prefix . 'rel_users_structure';
        $this->tableComments = $tableComments !== null && $tableComments !== ''
            ? $tableComments
            : $prefix . 'mod_comments_records';

        $this->safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
        $this->safeStructure = SqlIdentifierValidator::quote($this->tableStructure);
        $this->safeRelStructure = SqlIdentifierValidator::quote($this->tableRelStructure);
        $this->safeComments = SqlIdentifierValidator::quote($this->tableComments);
    }

    /** {@inheritdoc} */
    public function findUserProfileAndWatermark(int $userId): array
    {
        $result = ['username' => null, 'watermark' => null];
        if ($userId <= 0) {
            return $result;
        }

        try {
            $hasWatermark = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, self::COL_WATERMARK);
            $select = $hasWatermark ? 'username, ' . self::COL_WATERMARK : 'username';
            $stmt = $this->pdo->prepare('SELECT ' . $select . ' FROM ' . $this->safeUsers . ' WHERE id = :uid LIMIT 1');
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $username = isset($row['username']) && trim((string) $row['username']) !== ''
                    ? (string) $row['username']
                    : null;
                $wmRaw = $hasWatermark ? ($row[self::COL_WATERMARK] ?? null) : null;
                $watermark = is_string($wmRaw) && $wmRaw !== '' ? $wmRaw : null;
                $result = ['username' => $username, 'watermark' => $watermark];
            }
        } catch (Exception $e) {
            error_log('[SqlCommentMentionsRepository] User profile/watermark fetch error: ' . $e->getMessage());
        }

        return $result;
    }

    /** {@inheritdoc} */
    public function getUserWatermark(int $userId): ?string
    {
        return $this->findUserProfileAndWatermark($userId)['watermark'];
    }

    /** {@inheritdoc} */
    public function markAllAsRead(int $userId, string $timestamp): void
    {
        $sql = 'UPDATE ' . $this->safeUsers
            . ' SET ' . self::COL_WATERMARK . ' = :now WHERE id = :uid';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':now' => $timestamp, ':uid' => $userId]);
    }

    /** {@inheritdoc} */
    public function markAsReadUpToComment(int $userId, int $commentId): void
    {
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableComments, self::COL_SPECIAL_ACCESS)
            ? ' AND special_access = 1'
            : '';
        $stmtC = $this->pdo->prepare(
            'SELECT created_at FROM ' . $this->safeComments . ' WHERE id = :cid' . $accessSql
        );
        $stmtC->execute([':cid' => $commentId]);
        $targetCreatedAt = $stmtC->fetchColumn();
        if ($targetCreatedAt === false) {
            return;
        }

        $sql = 'UPDATE ' . $this->safeUsers . ' '
            . 'SET ' . self::COL_WATERMARK . ' = CASE '
            . '    WHEN ' . self::COL_WATERMARK . ' IS NULL THEN :target '
            . '    WHEN ' . self::COL_WATERMARK . ' < :target2 THEN :target3 '
            . '    ELSE ' . self::COL_WATERMARK . ' '
            . 'END WHERE id = :uid';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':target'  => (string) $targetCreatedAt,
            ':target2' => (string) $targetCreatedAt,
            ':target3' => (string) $targetCreatedAt,
            ':uid'     => $userId,
        ]);
    }

    /** {@inheritdoc} */
    public function findDirectTokens(int $userId): array
    {
        $username = $this->findUserProfileAndWatermark($userId)['username'];

        return $username !== null ? [$username] : [];
    }

    /** {@inheritdoc} */
    public function findStructureTokens(int $userId): array
    {
        if (
            $userId <= 0
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableStructure, 'id')
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableRelStructure, 'user_id')
        ) {
            return [];
        }

        $tokens = [];
        try {
            $stmt = $this->pdo->prepare(
                'SELECT s.name, s.code FROM ' . $this->safeStructure . ' s '
                . 'JOIN ' . $this->safeRelStructure . ' rel ON rel.structure_id = s.id '
                . "WHERE rel.user_id = :uid AND s.status = 'active' AND s.special_access = 1"
            );
            $stmt->execute([':uid' => $userId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $sRow) {
                $name = trim((string) ($sRow['name'] ?? ''));
                if ($name !== '') {
                    $tokens[] = $name;
                    $tokens[] = str_replace(' ', '_', $name);
                }
                $code = trim((string) ($sRow['code'] ?? ''));
                if ($code !== '') {
                    $tokens[] = $code;
                }
            }
        } catch (Exception $e) {
            error_log('[SqlCommentMentionsRepository] Structure tokens fetch error: ' . $e->getMessage());
        }

        return $tokens;
    }

    /** {@inheritdoc} */
    public function fetchCandidateMentions(
        array $tokens,
        string $searchQuery = '',
        ?int $excludeOwnerId = null,
        ?string $afterWatermark = null
    ): array {
        if ($tokens === []) {
            return [];
        }

        $escapeClause = $this->resolveLikeEscapeClause();
        [$tokenSql, $params] = $this->buildEscapedTokenSql($tokens, $escapeClause);
        $extraSql = $this->buildCandidateFilters(
            $searchQuery,
            $excludeOwnerId,
            $afterWatermark,
            $escapeClause,
            $params
        );
        $selectCols = $this->buildCandidateSelectColumns();

        $sql = 'SELECT ' . $selectCols . ' FROM ' . $this->safeComments . ' c '
            . 'LEFT JOIN ' . $this->safeUsers . ' u ON u.id = c.owner '
            . 'WHERE c.special_access = 1 AND (' . $tokenSql . ')' . $extraSql . ' '
            . 'ORDER BY c.created_at DESC, c.id DESC';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        /** @var array<int, array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string> $tokens
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildEscapedTokenSql(array $tokens, string $escapeClause): array
    {
        $clauses = [];
        $params = [];
        foreach (array_values($tokens) as $idx => $token) {
            $param = ':tok_' . $idx;
            $clauses[] = 'c.content LIKE ' . $param . ' ' . $escapeClause;
            $params[$param] = '%@' . self::escapeLike($token) . '%';
        }

        return [implode(' OR ', $clauses), $params];
    }

    /** @param array<string, int|string> $params */
    private function buildCandidateFilters(
        string $searchQuery,
        ?int $excludeOwnerId,
        ?string $afterWatermark,
        string $escapeClause,
        array &$params
    ): string {
        $sql = '';
        if ($excludeOwnerId !== null) {
            $sql .= ' AND c.owner != :excl_uid';
            $params[':excl_uid'] = $excludeOwnerId;
        }
        if ($afterWatermark !== null) {
            $sql .= ' AND c.created_at > :after_wm';
            $params[':after_wm'] = $afterWatermark;
        }
        $trimmed = trim($searchQuery);
        if ($trimmed !== '') {
            $term = '%' . self::escapeLike($trimmed) . '%';
            $hasFirstName = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'first_name');
            $sql .= $hasFirstName
                ? ' AND (c.content LIKE :sq_body ' . $escapeClause
                    . ' OR u.username LIKE :sq_user ' . $escapeClause
                    . ' OR u.first_name LIKE :sq_fn ' . $escapeClause . ')'
                : ' AND (c.content LIKE :sq_body ' . $escapeClause
                    . ' OR u.username LIKE :sq_user ' . $escapeClause . ')';
            $params[':sq_body'] = $term;
            $params[':sq_user'] = $term;
            if ($hasFirstName) {
                $params[':sq_fn'] = $term;
            }
        }

        return $sql;
    }

    private function buildCandidateSelectColumns(): string
    {
        $cols = ['c.id', 'c.content', 'c.created_at', 'c.owner'];
        foreach (['target_module', 'target_record_id', 'company_id', 'project_id', 'ticket_id', 'task_id'] as $c) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableComments, $c)) {
                $cols[] = 'c.' . $c;
            }
        }
        foreach (['username', 'first_name', 'last_name', 'avatar_url'] as $u) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, $u)) {
                $cols[] = 'u.' . $u;
            }
        }

        return implode(', ', $cols);
    }

    private function resolveLikeEscapeClause(): string
    {
        return SqlParameterSanitizer::likeEscapeClause($this->pdo);
    }

    public static function escapeLike(string $value): string
    {
        return SqlParameterSanitizer::escapeLikeWildcards($value);
    }
}
