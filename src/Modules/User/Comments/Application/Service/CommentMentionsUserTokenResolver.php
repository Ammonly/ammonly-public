<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use DateTimeImmutable;
use PDO;
use Exception;

/**
 * Resolves user tokens, mention entities, and watermark read timestamps for comments inbox.
 *
 * @package App\Modules\Comments\Application\Service
 */
final readonly class CommentMentionsUserTokenResolver
{
    public function __construct(
        private PDO $pdo,
        private string $tableUsers,
        private string $tableStructure,
        private string $tableRelStructure,
        private string $tableComments
    ) {
    }

    /**
     * Resolves user watermark timestamp from database.
     */
    public function getUserWatermark(int $userId): ?string
    {
        if (
            SqlIdentifierValidator::isValid($this->tableUsers)
            && !SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableUsers, 'comments_read_watermark_at')
        ) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT comments_read_watermark_at FROM ' . $this->tableUsers . ' WHERE id = :uid'
            );
            $stmt->execute([':uid' => $userId]);
            $val = $stmt->fetchColumn();

            return is_string($val) && $val !== '' ? $val : null;
        } catch (\PDOException $e) {
            error_log('[CommentMentionsUserTokenResolver] Watermark fetch error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Marks all mentions as read up to current timestamp.
     */
    public function markAllAsRead(int $userId): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $sql = 'UPDATE ' . $this->tableUsers . ' ' .
               'SET comments_read_watermark_at = :now ' .
               'WHERE id = :uid';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':now' => $now, ':uid' => $userId]);
    }

    /**
     * Marks mentions as read up to the creation date of a specific comment.
     */
    public function markAsReadUpToComment(int $userId, int $commentId): void
    {
        $sqlComment = 'SELECT created_at FROM ' . $this->tableComments . ' WHERE id = :cid';
        $stmtC = $this->pdo->prepare($sqlComment);
        $stmtC->execute([':cid' => $commentId]);
        $targetCreatedAt = $stmtC->fetchColumn();
        if ($targetCreatedAt === false) {
            return;
        }

        $sql = 'UPDATE ' . $this->tableUsers . ' ' .
               'SET comments_read_watermark_at = CASE ' .
               '    WHEN comments_read_watermark_at IS NULL THEN :target ' .
               '    WHEN comments_read_watermark_at < :target2 THEN :target3 ' .
               '    ELSE comments_read_watermark_at ' .
               'END ' .
               'WHERE id = :uid';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':target'  => (string) $targetCreatedAt,
            ':target2' => (string) $targetCreatedAt,
            ':target3' => (string) $targetCreatedAt,
            ':uid'     => $userId,
        ]);
    }

    /**
     * Resolves all direct user tokens and associated structure tokens for the user.
     *
     * @return array{direct: array<int, string>, structure: array<int, string>, all: array<int, string>}
     */
    public function resolveUserMentionTokens(int $userId): array
    {
        $directTokens = $this->fetchDirectTokens($userId);
        $structureTokens = $this->fetchStructureTokens($userId);

        $directTokens = array_values(array_unique($directTokens));
        $structureTokens = array_values(array_unique($structureTokens));
        $all = array_values(array_unique(array_merge($directTokens, $structureTokens)));

        return [
            'direct'    => $directTokens,
            'structure' => $structureTokens,
            'all'       => $all,
        ];
    }

    /**
     * @return list<string>
     */
    private function fetchDirectTokens(int $userId): array
    {
        $tokens = [];
        try {
            $stmtUser = $this->pdo->prepare(
                'SELECT username, first_name, last_name FROM ' . $this->tableUsers . ' WHERE id = :uid'
            );
            $stmtUser->execute([':uid' => $userId]);
            $userRow = $stmtUser->fetch(PDO::FETCH_ASSOC);

            if ($userRow && !empty($userRow['username'])) {
                $tokens[] = (string) $userRow['username'];
            }
        } catch (Exception $e) {
            error_log('[CommentMentionsUserTokenResolver] Direct tokens fetch error: ' . $e->getMessage());
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    private function fetchStructureTokens(int $userId): array
    {
        $tokens = [];
        try {
            $stmtStruct = $this->pdo->prepare(
                'SELECT s.name, s.code FROM ' . $this->tableStructure . ' s ' .
                'JOIN ' . $this->tableRelStructure . ' rel ON rel.structure_id = s.id ' .
                "WHERE rel.user_id = :uid AND s.status = 'active' AND s.special_access = 1"
            );
            $stmtStruct->execute([':uid' => $userId]);
            $structRows = $stmtStruct->fetchAll(PDO::FETCH_ASSOC) ?: [];

            foreach ($structRows as $sRow) {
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
            error_log('[CommentMentionsUserTokenResolver] Structure tokens fetch error: ' . $e->getMessage());
        }

        return $tokens;
    }
}
