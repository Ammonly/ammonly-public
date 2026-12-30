<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionCompanyScopeRepositoryInterface;
use PDO;

/**
 * SQL repository for Helpdesk (`tier_id = 2`) company-isolated @mention user resolution.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentMentionCompanyScopeRepository implements CommentMentionCompanyScopeRepositoryInterface
{
    private const string COL_COMPANY_ID = 'company_id';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    public function __construct(
        private PDO $pdo
    ) {
    }

    private function resolveIsolatedUsersTable(): ?string
    {
        foreach (AppTier::cases() as $tier) {
            if ($tier->hasCapability('company_isolation')) {
                return $tier->usersTable();
            }
        }

        return null;
    }

    /** {@inheritdoc} */
    public function findActiveUserCompanyId(int $userId): int
    {
        $usersTable = $this->resolveIsolatedUsersTable();
        if (
            $userId <= 0
            || $usersTable === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, self::COL_COMPANY_ID)
        ) {
            return 0;
        }

        $safeTable = SqlIdentifierValidator::quote($usersTable);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, self::COL_SPECIAL_ACCESS)
            ? ' AND special_access = ' . SpecialAccess::AVAILABLE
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
        $usersTable = $this->resolveIsolatedUsersTable();
        if (
            $userId <= 0
            || $usersTable === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, self::COL_COMPANY_ID)
        ) {
            return 0;
        }

        $safeTable = SqlIdentifierValidator::quote($usersTable);
        $stmt = $this->pdo->prepare('SELECT company_id FROM ' . $safeTable . ' WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function searchCompanyUsers(int $companyId, string $query, int $limit): array
    {
        $usersTable = $this->resolveIsolatedUsersTable();
        if (
            $companyId <= 0
            || $usersTable === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, self::COL_COMPANY_ID)
        ) {
            return [];
        }

        $where = ['company_id = :cid'];
        $params = [':cid' => $companyId];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, self::COL_SPECIAL_ACCESS)) {
            $where[] = 'special_access = ' . SpecialAccess::AVAILABLE;
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'status')) {
            $where[] = "status = 'active'";
        }
        if ($query !== '') {
            $escapeClause = $this->resolveLikeEscapeClause();
            $escaped = SqlParameterSanitizer::escapeLikeWildcards($query);
            $where[] = '(username LIKE :q_user ' . $escapeClause . ' OR email LIKE :q_mail ' . $escapeClause . ')';
            $params[':q_user'] = '%' . $escaped . '%';
            $params[':q_mail'] = '%' . $escaped . '%';
        }

        $safeTable = SqlIdentifierValidator::quote($usersTable);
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
        return SqlParameterSanitizer::likeEscapeClause($this->pdo);
    }
}
