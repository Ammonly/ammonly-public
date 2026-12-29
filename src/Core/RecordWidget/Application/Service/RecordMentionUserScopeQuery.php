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
use App\Core\RecordWidget\Domain\Repository\RecordWidgetQueryRepositoryInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordWidgetQueryRepository;
use PDO;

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

    private ?PDO $pdo;
    private ?RecordWidgetQueryRepositoryInterface $queryRepository;
    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        PDO|RecordWidgetQueryRepositoryInterface|null $pdo = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        ?RecordWidgetQueryRepositoryInterface $queryRepository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->queryRepository = $queryRepository ?? (
            $pdo instanceof PDO ? new SqlRecordWidgetQueryRepository($pdo) : $pdo
        );
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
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
        if ($this->pdo === null || $this->queryRepository === null || $usrTable === null || $scopeSql === null) {
            return [];
        }

        $q = '%' . SqlParameterSanitizer::escapeLikeWildcards(strtolower(trim($query))) . '%';
        $escapeSql = SqlParameterSanitizer::likeEscapeClause($this->pdo);

        return $this->queryRepository->searchAutocompleteUsers($usrTable, $q, $escapeSql, $limit, $scopeSql, $params);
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
        if ($this->queryRepository === null || $usrTable === null || $scopeSql === null) {
            return [];
        }

        return $this->queryRepository->findMentionableUserIds($usrTable, $usernames, $scopeSql, $params);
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

        $isCompanyIsolated = TierAccessPolicy::hasCompanyIsolationForPrefix($prefix)
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        if ($isCompanyIsolated && ($guard === null || !$guard->canView($context, 'all_companies', 'users'))) {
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
