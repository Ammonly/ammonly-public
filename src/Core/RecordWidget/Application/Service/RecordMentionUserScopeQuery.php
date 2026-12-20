<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Executes security-scoped queries against `{$prefix}mod_users_records` for `@mention` autocomplete
 * and notification target lookup, enforcing `SecurityFilterClauseBuilder` and Helpdesk `company_id` isolation.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordMentionUserScopeQuery
{
    private const string TABLE_ALIAS = 'u';
    private const string COL_COMPANY_ID = 'company_id';

    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private ?PDO $pdo = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->securityFilterBuilder = $securityFilterBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
    }

    /**
     * Searches active users strictly within the active tier and security scope for `@mention` autocomplete.
     *
     * @return list<array{id: int, username: string, display_name: string}>
     */
    public function autocompleteUsers(
        string $prefix,
        string $query,
        int $limit,
        PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        $usrTable = $this->resolveUsersTable($prefix);
        $params = [];
        $scopeSql = $usrTable !== null
            ? $this->buildUsersSecurityClause($usrTable, $prefix, $context, $guard, $params)
            : null;
        if ($this->pdo === null || $usrTable === null || $scopeSql === null) {
            return [];
        }

        $q = '%' . SqlParameterSanitizer::escapeLikeWildcards(strtolower(trim($query))) . '%';
        $safeLim = max(1, min(20, $limit));
        $escapeSql = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $sql = 'SELECT `u`.`id`, `u`.`username`, `u`.`first_name`, `u`.`last_name` '
             . 'FROM ' . SqlIdentifierValidator::quote($usrTable) . ' AS `u` '
             . 'WHERE ' . $scopeSql . ' AND ('
             . "LOWER(`u`.`username`) LIKE :q1{$escapeSql} "
             . "OR LOWER(`u`.`first_name`) LIKE :q2{$escapeSql} "
             . "OR LOWER(`u`.`last_name`) LIKE :q3{$escapeSql}"
             . ") ORDER BY `u`.`username` ASC LIMIT {$safeLim}";

        return $this->fetchAutocompleteRows($sql, [':q1' => $q, ':q2' => $q, ':q3' => $q] + $params);
    }

    /**
     * Resolves active user IDs for mentioned usernames strictly within the active tier and security scope.
     *
     * @param list<string> $usernames
     * @return list<int>
     */
    public function findMentionableUserIds(
        string $prefix,
        array $usernames,
        PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        $usrTable = $usernames !== [] ? $this->resolveUsersTable($prefix) : null;
        $params = [];
        $scopeSql = $usrTable !== null
            ? $this->buildUsersSecurityClause($usrTable, $prefix, $context, $guard, $params)
            : null;
        if ($this->pdo === null || $usrTable === null || $scopeSql === null) {
            return [];
        }

        $placeholders = [];
        foreach (array_values($usernames) as $idx => $uname) {
            $ph = ':mn_u_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $uname;
        }
        $inSql = implode(', ', $placeholders);
        $ids = [];
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `u`.`id` FROM ' . SqlIdentifierValidator::quote($usrTable) . ' AS `u` '
                . "WHERE LOWER(`u`.`username`) IN ({$inSql}) AND {$scopeSql}"
            );
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawUid) {
                $uid = (int) $rawUid;
                if ($uid > 0) {
                    $ids[] = $uid;
                }
            }
        } catch (PDOException $e) {
            error_log('[RecordMentionUserScopeQuery::findMentionableUserIds] ' . $e->getMessage());
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{id: int, username: string, display_name: string}>
     */
    private function fetchAutocompleteRows(string $sql, array $params): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $results = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $full = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
                $results[] = [
                    'id'           => (int) ($r['id'] ?? 0),
                    'username'     => (string) ($r['username'] ?? ''),
                    'display_name' => $full !== '' ? $full : (string) ($r['username'] ?? ''),
                ];
            }
        } catch (PDOException $e) {
            error_log('[RecordMentionUserScopeQuery::autocompleteUsers] ' . $e->getMessage());
        }

        return $results;
    }

    /**
     * Builds SQL security clause on `mod_users_records` (`u`), enforcing Helpdesk `company_id = :company_id`
     * and `SecurityFilterClauseBuilder` owner scoping. Returns `null` to fail closed.
     *
     * @param array<string, mixed> $params
     */
    private function buildUsersSecurityClause(
        string $usrTable,
        string $prefix,
        PermissionContext $context,
        ?PermissionGuard $guard,
        array &$params,
    ): ?string {
        if ($this->pdo === null) {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $usrTable);
        $parts = ['`u`.`special_access` = 1'];

        $isHelpdesk = $prefix === AppTier::helpdesk()->prefix()
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        if ($isHelpdesk && ($guard === null || !$guard->canView($context, 'all_companies', 'users'))) {
            if (
                $context->actorCompanyId === null
                || $context->actorCompanyId <= 0
                || !isset($cols[self::COL_COMPANY_ID])
            ) {
                return null;
            }
            $parts[] = '`u`.`company_id` = :company_id';
            $params[':company_id'] = $context->actorCompanyId;
        }

        $this->appendOwnerSecurityClause($usrTable, $cols, $prefix, $context, $guard, $parts, $params);

        return implode(' AND ', $parts);
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $parts
     * @param array<string, mixed> $params
     */
    private function appendOwnerSecurityClause(
        string $usrTable,
        array $cols,
        string $prefix,
        PermissionContext $context,
        ?PermissionGuard $guard,
        array &$parts,
        array &$params,
    ): void {
        if ($guard === null || !isset($cols['owner'])) {
            return;
        }
        $usersMeta = new ModuleMetadata(
            1,
            'crud',
            'users',
            'users',
            '/users',
            '',
            '',
            '1.0',
            true,
            '',
            $usrTable,
            self::TABLE_ALIAS,
            'id'
        );
        if (!$guard->shouldApplyOwnerScope($usersMeta, $context)) {
            return;
        }
        if ($this->canRunSecuritySubqueries($prefix)) {
            $parts[] = $this->securityFilterBuilder->buildOwnerCondition($usersMeta, $context, $params);
        } else {
            $parts[] = '`u`.`owner` = :mn_owner_uid';
            $params[':mn_owner_uid'] = $context->actorUserId;
        }
    }

    private function canRunSecuritySubqueries(string $prefix): bool
    {
        if (!$this->isSqliteDriver()) {
            return true;
        }

        return $this->pdo !== null
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'core_access_user_owners') !== [];
    }

    private function isSqliteDriver(): bool
    {
        return $this->pdo !== null && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function resolveUsersTable(string $prefix): ?string
    {
        $table = $prefix . 'mod_users_records';
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [] ? $table : null;
    }
}
