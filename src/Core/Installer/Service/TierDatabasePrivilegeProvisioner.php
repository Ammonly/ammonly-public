<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\InstallerException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * Provisions least-privilege database access per application tier (`usr_panel`, `usr_workspace`, `usr_cms`)
 * plus the database-scoped schema DDL account (`usr_schema_admin`).
 */
readonly class TierDatabasePrivilegeProvisioner
{
    public const string CONTROL_PLANE_PRIVILEGES = 'SELECT, INSERT, UPDATE, DELETE';
    public const string SCHEMA_ADMIN_USER = 'usr_schema_admin';
    public const string SCHEMA_ADMIN_PRIVILEGES =
        'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, CREATE VIEW, SHOW VIEW, REFERENCES';
    private const string ERR_UNKNOWN = 'Unknown error';

    /**
     * Highly sensitive Control Plane tables strictly inaccessible by non-control-plane tier database users.
     * @return list<string>
     */
    public static function forbiddenTierTables(): array
    {
        $p = AppTier::panel();

        return [
            $p->coreTable('settings_records'), $p->coreTable('api_tokens_records'), $p->coreTable('encryption_keys'),
            $p->logsTable('user_auth'), $p->logsTable('sessions'), $p->sessionsTable(),
            $p->moduleTable('mail_smtp'), $p->moduleTable('mail_servers'), $p->usersTable(),
            $p->moduleSubTable('user_mfa_tokens'), $p->moduleSubTable('user_mfa_recovery_codes'),
            $p->moduleSubTable('user_impersonation_grants'), $p->moduleTable('user_password_resets'),
        ];
    }

    private TierDatabaseCredentialConfigResolver $credentialResolver;

    public function __construct(private ?string $rootDir = null)
    {
        $this->credentialResolver = new TierDatabaseCredentialConfigResolver($this->rootDir);
    }

    /**
     * @param array<string, mixed> $tierConfigs
     * @param list<string>|null    $enabledTiers
     * @return array<string, array{user: string, tables_count: int, status: string, configured_password: string}>
     */
    public function provision(
        PDO $adminPdo, string $databaseName, array $tierConfigs = [], ?array $enabledTiers = null,
    ): array {
        if ((string) $adminPdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return [];
        }
        SqlIdentifierValidator::assertIdentifier($databaseName, 'database');
        $existingDb = $this->credentialResolver->loadExistingDatabaseConfig();
        $configs = $this->credentialResolver->resolveTierConfigs($tierConfigs, $existingDb);
        $enabledLookup = $enabledTiers !== null
            ? array_fill_keys(array_map(static fn(string $t): string => strtolower(trim($t)), $enabledTiers), true)
            : null;
        $allTables = $this->fetchTables($adminPdo, $databaseName);
        $summary = [];

        foreach ($configs as $tierKey => $tierDef) {
            $username = $tierDef['user'];
            SqlIdentifierValidator::assertIdentifier($username, 'db_user');
            if ($enabledLookup !== null && !isset($enabledLookup[$tierKey])) {
                $this->dropUserAcrossAllHosts($adminPdo, $username);
                continue;
            }
            $this->createOrUpdateUser($adminPdo, $username, $tierDef['password']);
            $grantedCount = $this->grantTierTableAccess(
                $adminPdo, $databaseName, $username, $allTables, $tierDef['prefixes']
            );
            $summary[$tierKey] = [
                'user' => $username, 'tables_count' => $grantedCount,
                'status' => sprintf('DML on %d tables (%s)', $grantedCount, implode(', ', $tierDef['prefixes'])),
                'configured_password' => $tierDef['password'],
            ];
        }

        $schemaOverride = is_array($tierConfigs['schema_admin'] ?? null) ? $tierConfigs['schema_admin'] : [];
        $schemaUser = $this->credentialResolver->resolveUsername($schemaOverride, self::SCHEMA_ADMIN_USER);
        SqlIdentifierValidator::assertIdentifier($schemaUser, 'db_user');
        if ($enabledLookup !== null && !isset($enabledLookup['panel'])) {
            $this->dropUserAcrossAllHosts($adminPdo, $schemaUser);
        } else {
            $schemaPass = $this->credentialResolver->resolveSchemaAdminPassword($schemaOverride, $existingDb);
            $this->createOrUpdateUser($adminPdo, $schemaUser, $schemaPass);
            $this->grantSchemaAdminAccess($adminPdo, $databaseName, $schemaUser);
            $summary['schema_admin'] = [
                'user' => $schemaUser, 'tables_count' => count($allTables),
                'status' => 'SCHEMA ADMIN PRIVILEGES (DML + DDL + GRANT OPTION)',
                'configured_password' => $schemaPass,
            ];
        }

        $adminPdo->exec('FLUSH PRIVILEGES;');

        return $summary;
    }

    /**
     * Grants least-privilege DML on newly created tier tables to existing tier accounts without altering passwords.
     */
    public function grantMissingTablePrivilegesToExistingTierUsers(PDO $adminPdo, ?string $databaseName = null): int
    {
        $dbName = $this->resolveMysqlDatabaseName($adminPdo, $databaseName);
        if ($dbName === null) {
            return 0;
        }
        $allTables = $this->fetchTables($adminPdo, $dbName);
        $configs = $this->credentialResolver->resolveTierConfigs(
            [], $this->credentialResolver->loadExistingDatabaseConfig()
        );
        $grantedTotal = 0;
        foreach ($configs as $tierDef) {
            $username = $tierDef['user'];
            if (SqlIdentifierValidator::isValid($username)) {
                $grantedTotal += $this->grantAdditiveUserTables(
                    $adminPdo, $dbName, $username,
                    $this->filterAllowedTierTables($username, $allTables, $tierDef['prefixes'])
                );
            }
        }
        $this->ensureAdditiveSchemaAdminGrant($adminPdo, $dbName, $allTables);

        return $grantedTotal;
    }

    /** @param list<string> $allTables */
    private function ensureAdditiveSchemaAdminGrant(PDO $adminPdo, string $dbName, array $allTables): void
    {
        if (!in_array(AppTier::panel()->coreTable('module_records'), $allTables, true)
            || $this->discoverExistingUserHosts($adminPdo, self::SCHEMA_ADMIN_USER) === []
        ) {
            return;
        }
        $qDb = SqlIdentifierValidator::quote($dbName);
        $privs = self::SCHEMA_ADMIN_PRIVILEGES;
        try {
            $adminPdo->exec("GRANT {$privs} ON {$qDb}.* TO '" . self::SCHEMA_ADMIN_USER . "'@'%' WITH GRANT OPTION;");
        } catch (Exception $e) {
            error_log('[TierDatabasePrivilegeProvisioner] Schema admin grant skipped: ' . $e->getMessage());
        }
    }

    private function resolveMysqlDatabaseName(PDO $pdo, ?string $databaseName): ?string
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $pdo->inTransaction()) {
            return null;
        }
        $candidate = $databaseName !== null ? trim($databaseName) : '';
        if ($candidate === '') {
            $stmt = $pdo->query('SELECT DATABASE();');
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            $candidate = is_string($raw) ? trim($raw) : '';
        }

        return $candidate !== '' && SqlIdentifierValidator::isValid($candidate) ? $candidate : null;
    }

    /** @return list<string> */
    private function fetchTables(PDO $pdo, string $databaseName): array
    {
        $tables = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::listTables(
            $pdo,
            null,
            $databaseName
        );
        sort($tables);

        return $tables;
    }

    private function createOrUpdateUser(PDO $pdo, string $username, string $password): void
    {
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');
        $quotedPass = $pdo->quote($password);
        if ($quotedPass === false || $quotedPass === '') {
            throw new InstallerException(sprintf("Failed to quote password for database user '%s'.", $username));
        }

        $this->dropStaleLocalHostAccounts($pdo, $username);
        $pdo->exec("CREATE USER IF NOT EXISTS '{$username}'@'%' IDENTIFIED BY {$quotedPass};");
        $alterRes = $pdo->exec("ALTER USER '{$username}'@'%' IDENTIFIED BY {$quotedPass};");
        if ($alterRes === false) {
            $err = $pdo->errorInfo();
            throw new InstallerException(
                sprintf("Failed to set password for database user '%s': %s", $username, $err[2] ?? self::ERR_UNKNOWN)
            );
        }
    }

    private function dropUserAcrossAllHosts(PDO $pdo, string $username): void
    {
        $this->dropUserMatchingHosts($pdo, $username, ['%', 'localhost', '127.0.0.1', '::1'], false);
    }

    private function dropStaleLocalHostAccounts(PDO $pdo, string $username): void
    {
        $this->dropUserMatchingHosts($pdo, $username, ['localhost', '127.0.0.1', '::1'], true);
    }

    /** @param list<string> $seedHosts */
    private function dropUserMatchingHosts(PDO $pdo, string $username, array $seedHosts, bool $skipWildcard): void
    {
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');
        $hosts = $seedHosts;
        foreach ($this->discoverExistingUserHosts($pdo, $username) as $discoveredHost) {
            if ((!$skipWildcard || $discoveredHost !== '%') && !in_array($discoveredHost, $hosts, true)) {
                $hosts[] = $discoveredHost;
            }
        }
        foreach ($hosts as $host) {
            $quotedHost = $pdo->quote($host);
            if ($quotedHost !== false && $quotedHost !== '') {
                $pdo->exec("DROP USER IF EXISTS '{$username}'@{$quotedHost};");
            }
        }
    }

    /** @return list<string> */
    private function discoverExistingUserHosts(PDO $pdo, string $username): array
    {
        try {
            $stmt = $pdo->prepare('SELECT `Host` FROM `mysql`.`user` WHERE `User` = :u');
            if ($stmt === false) {
                return [];
            }
            $stmt->execute([':u' => $username]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            $hosts = [];
            foreach ($rows as $rowHost) {
                if (is_string($rowHost) && $rowHost !== '') {
                    $hosts[] = $rowHost;
                }
            }

            return $hosts;
        } catch (Exception $e) {
            error_log('[TierDatabasePrivilegeProvisioner] Host lookup skipped: ' . $e->getMessage());

            return [];
        }
    }

    private function grantSchemaAdminAccess(PDO $pdo, string $databaseName, string $username): void
    {
        $quotedDb = SqlIdentifierValidator::quote($databaseName);
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');

        $this->revokeAllPrivilegesSafely($pdo, $username);
        $privs = self::SCHEMA_ADMIN_PRIVILEGES;
        $res = $pdo->exec("GRANT {$privs} ON {$quotedDb}.* TO '{$username}'@'%' WITH GRANT OPTION;");
        if ($res === false) {
            $err = $pdo->errorInfo();
            throw new InstallerException(
                sprintf("Failed to grant schema admin access to '%s': %s", $username, $err[2] ?? self::ERR_UNKNOWN)
            );
        }
    }

    /** @param list<string> $allTables @param list<string> $allowedPrefixes */
    private function grantTierTableAccess(
        PDO $pdo, string $databaseName, string $username, array $allTables, array $allowedPrefixes,
    ): int {
        $quotedDb = SqlIdentifierValidator::quote($databaseName);
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');

        $this->revokeAllPrivilegesSafely($pdo, $username);

        $isPanelUser = $username === 'usr_panel'
            || (in_array(AppTier::panel()->prefix(), $allowedPrefixes, true) && count($allowedPrefixes) === 1);
        $matchedTables = $this->filterAllowedTierTables($username, $allTables, $allowedPrefixes);
        $privs = self::CONTROL_PLANE_PRIVILEGES;
        $count = 0;

        foreach ($matchedTables as $table) {
            $quotedTable = SqlIdentifierValidator::quote($table);
            $grantRes = $pdo->exec("GRANT {$privs} ON {$quotedDb}.{$quotedTable} TO '{$username}'@'%';");
            if ($grantRes === false) {
                $err = $pdo->errorInfo();
                $msg = sprintf("Failed to grant privileges on %s to '%s': %s", $table, $username, $err[2] ?? 'Unknown');
                throw new InstallerException($msg);
            }
            $count++;
        }

        if ($isPanelUser) {
            $this->revokeLegacySchemaDdlRole($pdo);
        }

        return $count;
    }

    /** @param list<string> $allTables @param list<string> $allowedPrefixes @return list<string> */
    private function filterAllowedTierTables(string $username, array $allTables, array $allowedPrefixes): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $isPanelUser = $username === 'usr_panel'
            || (in_array(AppTier::panel()->prefix(), $allowedPrefixes, true) && count($allowedPrefixes) === 1);
        $validTierPrefixes = $isPanelUser ? [$panelPrefix] : TierRegistry::workloadPrefixes($this->rootDir);
        $safePrefixes = array_values(array_filter(
            $allowedPrefixes,
            static fn(string $p): bool => in_array($p, $validTierPrefixes, true)
        ));
        $forbiddenTables = self::forbiddenTierTables();
        $matched = [];

        foreach ($allTables as $table) {
            $isForbidden = !$isPanelUser
                && (str_starts_with($table, $panelPrefix) || in_array($table, $forbiddenTables, true));
            if (
                SqlIdentifierValidator::isValid($table)
                && !$isForbidden
                && array_any($safePrefixes, static fn(string $p): bool => str_starts_with($table, $p))
            ) {
                $matched[] = $table;
            }
        }

        return $matched;
    }

    /** @param list<string> $tables */
    private function grantAdditiveUserTables(PDO $pdo, string $databaseName, string $username, array $tables): int
    {
        $quotedDb = SqlIdentifierValidator::quote($databaseName);
        $privs = self::CONTROL_PLANE_PRIVILEGES;
        $granted = 0;

        foreach ($tables as $table) {
            $quotedTable = SqlIdentifierValidator::quote($table);
            try {
                if ($pdo->exec("GRANT {$privs} ON {$quotedDb}.{$quotedTable} TO '{$username}'@'%';") === false) {
                    $err = $pdo->errorInfo();
                    error_log(sprintf(
                        '[TierDatabasePrivilegeProvisioner] Additive grant failed on %s.%s for %s: %s',
                        $databaseName, $table, $username, $err[2] ?? self::ERR_UNKNOWN
                    ));
                    continue;
                }
                $granted++;
            } catch (Exception $e) {
                error_log(sprintf(
                    '[TierDatabasePrivilegeProvisioner] Additive grant exception on %s.%s for %s: %s',
                    $databaseName, $table, $username, $e->getMessage()
                ));
                continue;
            }
        }

        return $granted;
    }

    private function revokeAllPrivilegesSafely(PDO $pdo, string $username): void
    {
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');
        try {
            $pdo->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '{$username}'@'%';");
        } catch (Exception $e) {
            if (!str_contains($e->getMessage(), '1141') && !str_contains($e->getMessage(), 'no such grant')) {
                throw new InstallerException(
                    sprintf("Failed to revoke privileges from '%s': %s", $username, $e->getMessage()),
                    0,
                    $e
                );
            }
        }
    }

    private function revokeLegacySchemaDdlRole(PDO $pdo): void
    {
        try {
            $pdo->exec("DROP ROLE IF EXISTS 'r_schema_ddl';");
        } catch (Exception $e) {
            error_log('[TierDatabasePrivilegeProvisioner] Legacy role cleanup skipped: ' . $e->getMessage());
        }
    }
}
