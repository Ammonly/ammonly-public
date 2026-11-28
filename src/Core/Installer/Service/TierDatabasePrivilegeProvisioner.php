<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\InstallerException;
use Exception;
use PDO;

/**
 * Provisions Least-Privilege database access per application tier plus dedicated schema DDL account.
 *
 * Enforces strict boundary isolation:
 * - Panel (`usr_panel`): Restrictive DML access solely to tables prefixed with `p_`.
 * - Helpdesk (`usr_helpdesk`): Restrictive DML access solely to tables prefixed with `h_`.
 * - CRM (`usr_crm`): Restrictive DML access solely to tables prefixed with `c_`.
 * - Shop (`usr_shop`): Restrictive DML access solely to tables prefixed with `s_`.
 * - Schema Admin (`usr_schema_admin`): Database-scoped DDL + DML + GRANT OPTION (Panel/host only).
 *
 * @package App\Core\Installer\Service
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
     */
    public const array FORBIDDEN_TIER_TABLES = [
        'p_core_settings_records',
        'p_core_api_tokens_records',
        'p_core_encryption_keys',
        'p_logs_user_auth_records',
        'p_logs_sessions_records',
        'p_mod_user_sessions',
        'p_mod_mail_smtp_records',
        'p_mod_mail_servers_records',
        'p_mod_users_records',
        'p_mod_user_mfa_tokens',
        'p_mod_user_mfa_recovery_codes',
        'p_mod_user_impersonation_grants',
        'p_mod_user_password_resets_records',
    ];

    private TierDatabaseCredentialConfigResolver $credentialResolver;

    public function __construct(?string $rootDir = null)
    {
        $this->credentialResolver = new TierDatabaseCredentialConfigResolver($rootDir);
    }

    /**
     * Provisions tier-specific database credentials, least-privilege table grants, and `usr_schema_admin`.
     *
     * @param PDO                  $adminPdo     Privileged PDO connection with GRANT OPTION.
     * @param string               $databaseName Physical database name (e.g. ammonly_dev).
     * @param array<string, mixed> $tierConfigs  Optional custom tier user definitions.
     * @param list<string>|null    $enabledTiers Optional subset of enabled tiers; disabled tier DB users are dropped.
     * @return array<string, array{user: string, tables_count: int, status: string, configured_password: string}>
     */
    public function provision(
        PDO $adminPdo,
        string $databaseName,
        array $tierConfigs = [],
        ?array $enabledTiers = null
    ): array {
        $driver = (string) $adminPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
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
            $password = $tierDef['password'];
            $allowedPrefixes = $tierDef['prefixes'];

            $this->createOrUpdateUser($adminPdo, $username, $password);
            $grantedCount = $this->grantTierTableAccess(
                $adminPdo,
                $databaseName,
                $username,
                $allTables,
                $allowedPrefixes
            );

            $prefixLabel = implode(', ', $allowedPrefixes);
            $summary[$tierKey] = [
                'user'                => $username,
                'tables_count'        => $grantedCount,
                'status'              => sprintf('DML on %d tables (%s)', $grantedCount, $prefixLabel),
                'configured_password' => $password,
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
                'user'                => $schemaUser,
                'tables_count'        => count($allTables),
                'status'              => 'SCHEMA ADMIN PRIVILEGES (DML + DDL + GRANT OPTION)',
                'configured_password' => $schemaPass,
            ];
        }

        $adminPdo->exec('FLUSH PRIVILEGES;');

        return $summary;
    }

    /**
     * @return list<string>
     */
    private function fetchTables(PDO $pdo, string $databaseName): array
    {
        $quotedDb = SqlIdentifierValidator::quote($databaseName);
        $stmt = $pdo->query("SHOW TABLES FROM {$quotedDb};");
        if (!$stmt) {
            return [];
        }

        /** @var list<string> $tables */
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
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
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');
        $hosts = ['%', 'localhost', '127.0.0.1', '::1'];
        foreach ($this->discoverExistingUserHosts($pdo, $username) as $discoveredHost) {
            if (!in_array($discoveredHost, $hosts, true)) {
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

    private function dropStaleLocalHostAccounts(PDO $pdo, string $username): void
    {
        $staleHosts = ['localhost', '127.0.0.1', '::1'];
        foreach ($this->discoverExistingUserHosts($pdo, $username) as $discoveredHost) {
            if ($discoveredHost !== '%' && !in_array($discoveredHost, $staleHosts, true)) {
                $staleHosts[] = $discoveredHost;
            }
        }
        foreach ($staleHosts as $host) {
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

    /**
     * @param list<string> $allTables
     * @param list<string> $allowedPrefixes
     */
    private function grantTierTableAccess(
        PDO $pdo,
        string $databaseName,
        string $username,
        array $allTables,
        array $allowedPrefixes
    ): int {
        $quotedDb = SqlIdentifierValidator::quote($databaseName);
        SqlIdentifierValidator::assertIdentifier($username, 'db_user');

        $this->revokeAllPrivilegesSafely($pdo, $username);

        $isPanelUser = $username === 'usr_panel'
            || (in_array('p_', $allowedPrefixes, true) && count($allowedPrefixes) === 1);
        $validTierPrefixes = $isPanelUser ? ['p_'] : ['h_', 'c_', 's_'];
        $safePrefixes = array_values(array_filter(
            $allowedPrefixes,
            static fn(string $p): bool => in_array($p, $validTierPrefixes, true)
        ));

        $count = 0;
        foreach ($allTables as $table) {
            if (!SqlIdentifierValidator::isValid($table)) {
                continue;
            }
            $isForbiddenTable = str_starts_with($table, 'p_')
                || in_array($table, self::FORBIDDEN_TIER_TABLES, true);
            if (!$isPanelUser && $isForbiddenTable) {
                continue;
            }

            $matches = array_any($safePrefixes, static fn(string $p): bool => str_starts_with($table, $p));
            if (!$matches) {
                continue;
            }

            $privs = self::CONTROL_PLANE_PRIVILEGES;
            $quotedTable = SqlIdentifierValidator::quote($table);
            $grantRes = $pdo->exec("GRANT {$privs} ON {$quotedDb}.{$quotedTable} TO '{$username}'@'%';");
            if ($grantRes === false) {
                $err = $pdo->errorInfo();
                throw new InstallerException(
                    sprintf(
                        "Failed to grant privileges on %s to '%s': %s",
                        $table,
                        $username,
                        $err[2] ?? self::ERR_UNKNOWN
                    )
                );
            }
            $count++;
        }

        if ($isPanelUser) {
            $this->revokeLegacySchemaDdlRole($pdo);
        }

        return $count;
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
