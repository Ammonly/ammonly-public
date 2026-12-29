<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionsInboxRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation for comment @mentions inbox token resolution, watermarks, scope counts, and feed queries.
 */
final readonly class SqlCommentMentionsInboxRepository implements CommentMentionsInboxRepositoryInterface
{
    private string $tableComments;
    private string $tableUsers;
    private string $tableStructure;
    private string $tableRelStructure;

    public function __construct(
        private PDO $pdo,
        ?string $tableComments = null,
        ?string $tableUsers = null,
        ?string $tableStructure = null,
        ?string $tableRelStructure = null,
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix('comments');
        $this->tableComments = ($tableComments !== null && $tableComments !== '')
            ? $tableComments
            : $prefix . 'mod_comments_records';
        $this->tableUsers = ($tableUsers !== null && $tableUsers !== '')
            ? $tableUsers
            : $prefix . 'mod_users_records';
        $this->tableStructure = ($tableStructure !== null && $tableStructure !== '')
            ? $tableStructure
            : $prefix . 'mod_structure_records';
        $this->tableRelStructure = ($tableRelStructure !== null && $tableRelStructure !== '')
            ? $tableRelStructure
            : $prefix . 'rel_users_structure';
    }

    public function getUserWatermark(int $userId): ?string
    {
        if (
            SqlIdentifierValidator::isValid($this->tableUsers)
            && !SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'comments_read_watermark_at')
        ) {
            return null;
        }

        try {
            $safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
            $stmt = $this->pdo->prepare(
                "SELECT comments_read_watermark_at FROM {$safeUsers} WHERE id = :uid"
            );
            $stmt->execute([':uid' => $userId]);
            $val = $stmt->fetchColumn();

            return is_string($val) && $val !== '' ? $val : null;
        } catch (PDOException $e) {
            error_log('[SqlCommentMentionsInboxRepository] Watermark fetch error: ' . $e->getMessage());
            return null;
        }
    }

    public function markAllAsRead(int $userId, string $watermarkAt): void
    {
        $safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
        $stmt = $this->pdo->prepare(
            "UPDATE {$safeUsers} SET comments_read_watermark_at = :now WHERE id = :uid"
        );
        $stmt->execute([':now' => $watermarkAt, ':uid' => $userId]);
    }

    public function markAsReadUpToComment(int $userId, int $commentId): void
    {
        $safeComments = SqlIdentifierValidator::quote($this->tableComments);
        $stmtComment = $this->pdo->prepare("SELECT created_at FROM {$safeComments} WHERE id = :cid");
        $stmtComment->execute([':cid' => $commentId]);
        $targetCreatedAt = $stmtComment->fetchColumn();
        if ($targetCreatedAt === false) {
            return;
        }

        $safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
        $sql = "UPDATE {$safeUsers} SET comments_read_watermark_at = CASE "
            . 'WHEN comments_read_watermark_at IS NULL THEN :target '
            . 'WHEN comments_read_watermark_at < :target2 THEN :target3 '
            . 'ELSE comments_read_watermark_at END WHERE id = :uid';

        $target = (string) $targetCreatedAt;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':target' => $target,
            ':target2' => $target,
            ':target3' => $target,
            ':uid' => $userId,
        ]);
    }

    public function resolveUserMentionTokens(int $userId): array
    {
        $directTokens = array_values(array_unique($this->fetchDirectTokens($userId)));
        $structureTokens = array_values(array_unique($this->fetchStructureTokens($userId)));
        $all = array_values(array_unique(array_merge($directTokens, $structureTokens)));

        return [
            'direct' => $directTokens,
            'structure' => $structureTokens,
            'all' => $all,
        ];
    }

    public function fetchScopeCandidateRows(
        string $tokenSql,
        string $scopeSql,
        string $searchSql,
        array $params,
    ): array {
        if ($tokenSql === '') {
            return [];
        }
        $safeComments = SqlIdentifierValidator::quote($this->tableComments);
        $safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
        $joinSql = $searchSql !== '' ? "LEFT JOIN {$safeUsers} u ON u.id = c.owner " : '';
        $hasTargetCols = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableComments, 'target_module')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableComments, 'target_record_id');
        $selectCols = $hasTargetCols ? 'c.id, c.target_module, c.target_record_id' : 'c.id';

        $sql = "SELECT DISTINCT {$selectCols} FROM {$safeComments} c "
            . $joinSql
            . "WHERE c.special_access = 1 AND ({$tokenSql})"
            . $scopeSql . $searchSql;

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchMentionFeedRows(
        string $tokenSql,
        string $scopeSql,
        string $searchSql,
        array $params,
        int $limit,
        int $offset,
    ): array {
        if ($tokenSql === '') {
            return [];
        }
        $safeComments = SqlIdentifierValidator::quote($this->tableComments);
        $safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
        $sql = 'SELECT c.id, c.content, c.created_at, c.owner, c.target_module, c.target_record_id, '
            . 'c.company_id, c.project_id, c.ticket_id, c.task_id, '
            . 'u.username, u.first_name, u.last_name, u.avatar_url '
            . "FROM {$safeComments} c "
            . "LEFT JOIN {$safeUsers} u ON u.id = c.owner "
            . "WHERE c.special_access = 1 AND ({$tokenSql})"
            . $scopeSql . $searchSql
            . ' ORDER BY c.created_at DESC, c.id DESC LIMIT :limit OFFSET :offset';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<string> */
    private function fetchDirectTokens(int $userId): array
    {
        $tokens = [];
        try {
            $safeUsers = SqlIdentifierValidator::quote($this->tableUsers);
            $stmt = $this->pdo->prepare(
                "SELECT username, first_name, last_name FROM {$safeUsers} WHERE id = :uid"
            );
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && !empty($row['username'])) {
                $tokens[] = (string) $row['username'];
            }
        } catch (Exception $e) {
            error_log('[SqlCommentMentionsInboxRepository] Direct tokens fetch error: ' . $e->getMessage());
        }

        return $tokens;
    }

    /** @return list<string> */
    private function fetchStructureTokens(int $userId): array
    {
        $tokens = [];
        try {
            $safeStruct = SqlIdentifierValidator::quote($this->tableStructure);
            $safeRel = SqlIdentifierValidator::quote($this->tableRelStructure);
            $stmt = $this->pdo->prepare(
                "SELECT s.name, s.code FROM {$safeStruct} s "
                . "JOIN {$safeRel} rel ON rel.structure_id = s.id "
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
            error_log('[SqlCommentMentionsInboxRepository] Structure tokens fetch error: ' . $e->getMessage());
        }

        return $tokens;
    }
}
