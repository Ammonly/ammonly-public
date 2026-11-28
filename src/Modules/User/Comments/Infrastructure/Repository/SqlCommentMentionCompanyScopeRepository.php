<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Comments\Domain\Repository\CommentMentionCompanyScopeRepositoryInterface;
use PDO;

/**
 * SQL repository for Helpdesk (`tier_id = 2`) company-isolated @mention user resolution.
 *
 * @package App\Modules\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentMentionCompanyScopeRepository implements CommentMentionCompanyScopeRepositoryInterface
{
    private const string HELPDESK_USERS_TABLE = 'h_mod_users_records';
    private const string COL_COMPANY_ID = 'company_id';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    public function __construct(
        private PDO $pdo
    ) {
    }

    /** {@inheritdoc} */
    public function findActiveUserCompanyId(int $userId): int
    {
        if (
            $userId <= 0
            || !SqlTableSchemaHelper::hasColumn($this->pdo, self::HELPDESK_USERS_TABLE, self::COL_COMPANY_ID)
        ) {
            return 0;
        }

        $safeTable = SqlIdentifierValidator::quote(self::HELPDESK_USERS_TABLE);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, self::HELPDESK_USERS_TABLE, self::COL_SPECIAL_ACCESS)
            ? ' AND special_access = 1'
            : '';
        $stmt = $this->pdo->prepare(
            'SELECT company_id FROM ' . $safeTable . ' WHERE id = :id' . $accessSql . ' LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function findUserCompanyId(int $userId): int
    {
        if (
            $userId <= 0
            || !SqlTableSchemaHelper::hasColumn($this->pdo, self::HELPDESK_USERS_TABLE, self::COL_COMPANY_ID)
        ) {
            return 0;
        }

        $safeTable = SqlIdentifierValidator::quote(self::HELPDESK_USERS_TABLE);
        $stmt = $this->pdo->prepare('SELECT company_id FROM ' . $safeTable . ' WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function searchCompanyUsers(int $companyId, string $query, int $limit): array
    {
        if (
            $companyId <= 0
            || !SqlTableSchemaHelper::hasColumn($this->pdo, self::HELPDESK_USERS_TABLE, self::COL_COMPANY_ID)
        ) {
            return [];
        }

        $where = ['company_id = :cid'];
        $params = [':cid' => $companyId];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, self::HELPDESK_USERS_TABLE, self::COL_SPECIAL_ACCESS)) {
            $where[] = 'special_access = 1';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, self::HELPDESK_USERS_TABLE, 'status')) {
            $where[] = "status = 'active'";
        }
        if ($query !== '') {
            $escapeClause = $this->resolveLikeEscapeClause();
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
            $where[] = '(username LIKE :q_user ' . $escapeClause . ' OR email LIKE :q_mail ' . $escapeClause . ')';
            $params[':q_user'] = '%' . $escaped . '%';
            $params[':q_mail'] = '%' . $escaped . '%';
        }

        $safeTable = SqlIdentifierValidator::quote(self::HELPDESK_USERS_TABLE);
        $sql = 'SELECT id, username, email, company_id FROM ' . $safeTable . ' '
            . 'WHERE ' . implode(' AND ', $where)
            . sprintf(' ORDER BY username ASC LIMIT %d', max(1, $limit));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var array<int, array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function resolveLikeEscapeClause(): string
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return $driver === 'sqlite' ? "ESCAPE '\\'" : "ESCAPE '\\\\'";
    }
}
