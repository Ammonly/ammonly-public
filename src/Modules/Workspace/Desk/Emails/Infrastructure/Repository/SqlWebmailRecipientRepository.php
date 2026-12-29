<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL Repository for querying contact, company, user, and partner records for webmail recipient suggestions,
 * strictly enforcing `special_access = 1`, active tier isolation, and CBAC record visibility.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Repository
 */
final readonly class SqlWebmailRecipientRepository
{
    public const string TYPE_CONTACT = 'contact';
    public const string TYPE_COMPANY = 'company';
    public const string TYPE_USER = 'user';
    public const string TYPE_PARTNER = 'partner';

    private const string SQL_WHERE_SPECIAL_ACCESS = 'WHERE `r`.`special_access` = 1 ';
    private const string SQL_AND_VALID_EMAIL = 'AND `r`.`email` IS NOT NULL AND `r`.`email` != "" ';

    private AppTier $activeTier;
    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private ?PDO $pdo = null,
        ?AppTier $activeTier = null,
        private ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolveTier();
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
    }

    /**
     * Searches active contact records matching query.
     *
     * @return list<array<string, mixed>>
     */
    public function searchContacts(
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        if ($this->pdo === null || !$this->canViewModule($context, 'contacts')) {
            return [];
        }

        $safeLimit = max(1, min(100, $limit));
        $table = $this->resolveModuleTable('contacts');

        try {
            $bindings = [];
            $ownerSql = $this->buildOwnerScopeClause('contacts', $table, $context, $bindings);
            $sql = 'SELECT `r`.`id`, `r`.`first_name`, `r`.`last_name`, `r`.`email`, '
                . '`r`.`secondary_email`, `r`.`c_o`, `r`.`job_title` '
                . "FROM `{$table}` `r` "
                . self::SQL_WHERE_SPECIAL_ACCESS
                . self::SQL_AND_VALID_EMAIL
                . $ownerSql;

            if ($query !== '') {
                $sql .= 'AND (`r`.`first_name` LIKE :q1 OR `r`.`last_name` LIKE :q2 OR `r`.`email` LIKE :q3 '
                    . 'OR `r`.`secondary_email` LIKE :q4 OR `r`.`c_o` LIKE :q5) ';
                $pattern = SqlParameterSanitizer::likeContains($query);
                $bindings[':q1'] = $pattern;
                $bindings[':q2'] = $pattern;
                $bindings[':q3'] = $pattern;
                $bindings[':q4'] = $pattern;
                $bindings[':q5'] = $pattern;
            }
            $sql .= 'ORDER BY `r`.`last_name` ASC, `r`.`first_name` ASC LIMIT ' . $safeLimit;

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $results = [];

            foreach ($rows as $row) {
                $firstName = trim((string) ($row['first_name'] ?? ''));
                $lastName = trim((string) ($row['last_name'] ?? ''));
                $fullName = trim($firstName . ' ' . $lastName);
                $email = trim((string) ($row['email'] ?? ''));
                if ($email === '') {
                    continue;
                }

                $formatted = $fullName !== '' ? "{$fullName} <{$email}>" : $email;
                $results[] = [
                    'id'        => (int) $row['id'],
                    'type'      => self::TYPE_CONTACT,
                    'name'      => $fullName !== '' ? $fullName : $email,
                    'email'     => $email,
                    'company'   => trim((string) ($row['c_o'] ?? '')),
                    'title'     => trim((string) ($row['job_title'] ?? '')),
                    'formatted' => $formatted,
                ];
            }

            return $results;
        } catch (Exception $e) {
            error_log('[SqlWebmailRecipientRepository] searchContacts failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Searches company records matching query.
     *
     * @return list<array<string, mixed>>
     */
    public function searchCompanies(
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        if ($this->pdo === null || !$this->canViewModule($context, 'companies')) {
            return [];
        }

        $safeLimit = max(1, min(100, $limit));
        $table = $this->resolveModuleTable('companies');

        try {
            $bindings = [];
            $ownerSql = $this->buildOwnerScopeClause('companies', $table, $context, $bindings);
            $sql = 'SELECT `r`.`id`, `r`.`name`, `r`.`email`, `r`.`secondary_email` '
                . "FROM `{$table}` `r` "
                . self::SQL_WHERE_SPECIAL_ACCESS
                . self::SQL_AND_VALID_EMAIL
                . $ownerSql;

            if ($query !== '') {
                $sql .= 'AND (`r`.`name` LIKE :q1 OR `r`.`email` LIKE :q2 OR `r`.`secondary_email` LIKE :q3) ';
                $pattern = SqlParameterSanitizer::likeContains($query);
                $bindings[':q1'] = $pattern;
                $bindings[':q2'] = $pattern;
                $bindings[':q3'] = $pattern;
            }
            $sql .= 'ORDER BY `r`.`name` ASC LIMIT ' . $safeLimit;

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $results = [];

            foreach ($rows as $row) {
                $name = trim((string) ($row['name'] ?? ''));
                $email = trim((string) ($row['email'] ?? ''));
                if ($email === '') {
                    continue;
                }

                $formatted = $name !== '' ? "{$name} <{$email}>" : $email;
                $results[] = [
                    'id'        => (int) $row['id'],
                    'type'      => self::TYPE_COMPANY,
                    'name'      => $name !== '' ? $name : $email,
                    'email'     => $email,
                    'company'   => $name,
                    'title'     => '',
                    'formatted' => $formatted,
                ];
            }

            return $results;
        } catch (Exception $e) {
            error_log('[SqlWebmailRecipientRepository] searchCompanies failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Searches active tier users matching query.
     *
     * @return list<array<string, mixed>>
     */
    public function searchUsers(
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        if ($this->pdo === null || !$this->canViewModule($context, 'users')) {
            return [];
        }

        $safeLimit = max(1, min(100, $limit));
        $rawTable = $this->resolveUsersTable();
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($rawTable);

        try {
            $bindings = [];
            $ownerClause = $this->buildOwnerScopeClause('users', $rawTable, $context, $bindings);
            $sql = 'SELECT `r`.`id`, `r`.`first_name`, `r`.`last_name`, `r`.`email` '
                . "FROM {$table} `r` "
                . 'WHERE `r`.`status` = "active" AND `r`.`special_access` = 1 '
                . self::SQL_AND_VALID_EMAIL
                . $ownerClause;
            if ($query !== '') {
                $sql .= 'AND (`r`.`first_name` LIKE :q1 OR `r`.`last_name` LIKE :q2 OR `r`.`username` LIKE :q3 '
                    . 'OR `r`.`email` LIKE :q4) ';
                $pattern = SqlParameterSanitizer::likeContains($query);
                $bindings[':q1'] = $pattern;
                $bindings[':q2'] = $pattern;
                $bindings[':q3'] = $pattern;
                $bindings[':q4'] = $pattern;
            }
            $sql .= 'ORDER BY `r`.`last_name` ASC, `r`.`first_name` ASC LIMIT ' . $safeLimit;

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $results = [];

            foreach ($rows as $row) {
                $firstName = trim((string) ($row['first_name'] ?? ''));
                $lastName = trim((string) ($row['last_name'] ?? ''));
                $fullName = trim($firstName . ' ' . $lastName);
                $email = trim((string) ($row['email'] ?? ''));
                if ($email === '') {
                    continue;
                }

                $formatted = $fullName !== '' ? "{$fullName} <{$email}>" : $email;
                $results[] = [
                    'id'        => (int) $row['id'],
                    'type'      => self::TYPE_USER,
                    'name'      => $fullName !== '' ? $fullName : $email,
                    'email'     => $email,
                    'company'   => '',
                    'title'     => '',
                    'formatted' => $formatted,
                ];
            }

            return $results;
        } catch (Exception $e) {
            error_log('[SqlWebmailRecipientRepository] searchUsers failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Searches business partner records matching query.
     *
     * @return list<array<string, mixed>>
     */
    public function searchPartners(
        string $query,
        int $limit,
        ?PermissionContext $context = null
    ): array {
        if ($this->pdo === null || !$this->canViewModule($context, 'partners')) {
            return [];
        }

        $safeLimit = max(1, min(100, $limit));
        $table = $this->resolveModuleTable('partners');

        try {
            $bindings = [];
            $ownerSql = $this->buildOwnerScopeClause('partners', $table, $context, $bindings);
            $sql = 'SELECT `r`.`id`, `r`.`name`, `r`.`email`, `r`.`secondary_email` '
                . "FROM `{$table}` `r` "
                . self::SQL_WHERE_SPECIAL_ACCESS
                . self::SQL_AND_VALID_EMAIL
                . $ownerSql;

            if ($query !== '') {
                $sql .= 'AND (`r`.`name` LIKE :q1 OR `r`.`email` LIKE :q2 OR `r`.`secondary_email` LIKE :q3) ';
                $pattern = SqlParameterSanitizer::likeContains($query);
                $bindings[':q1'] = $pattern;
                $bindings[':q2'] = $pattern;
                $bindings[':q3'] = $pattern;
            }
            $sql .= 'ORDER BY `r`.`name` ASC LIMIT ' . $safeLimit;

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $results = [];

            foreach ($rows as $row) {
                $name = trim((string) ($row['name'] ?? ''));
                $email = trim((string) ($row['email'] ?? ''));
                if ($email === '') {
                    continue;
                }

                $formatted = $name !== '' ? "{$name} <{$email}>" : $email;
                $results[] = [
                    'id'        => (int) $row['id'],
                    'type'      => self::TYPE_PARTNER,
                    'name'      => $name !== '' ? $name : $email,
                    'email'     => $email,
                    'company'   => 'Partner',
                    'title'     => 'Partner',
                    'formatted' => $formatted,
                ];
            }

            return $results;
        } catch (Exception $e) {
            error_log('[SqlWebmailRecipientRepository] searchPartners failed: ' . $e->getMessage());
            throw $e;
        }
    }

    private function canViewModule(?PermissionContext $context, string $module): bool
    {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, $module, $module);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildOwnerScopeClause(
        string $moduleName,
        string $tableName,
        ?PermissionContext $context,
        array &$params
    ): string {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return 'AND 1 = 0 ';
        }
        $moduleMeta = (new \App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator())->hydrateFromRow([
            'id'          => 0,
            'type'        => 'crud',
            'name'        => $moduleName,
            'label'       => ucfirst($moduleName),
            'table_name'  => $tableName,
            'table_alias' => 'r',
        ]);
        if (!$this->permissionGuard->shouldApplyOwnerScope($moduleMeta, $context)) {
            return '';
        }

        return 'AND ' . $this->securityFilterBuilder->buildOwnerCondition($moduleMeta, $context, $params) . ' ';
    }

    private function resolveModuleTable(string $module): string
    {
        return $this->activeTier->moduleTable($module);
    }

    private function resolveUsersTable(): string
    {
        return $this->activeTier->usersTable();
    }
}
