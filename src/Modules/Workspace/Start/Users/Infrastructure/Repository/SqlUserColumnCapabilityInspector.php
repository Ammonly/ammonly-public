<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;
use WeakMap;

/**
 * Resolves column projection expressions for user tables across MariaDB and lightweight SQLite test fixtures.
 */
final class SqlUserColumnCapabilityInspector implements ResettableCacheInterface
{
    /** @var WeakMap<PDO, array<string, array<string, true>>>|null */
    private static ?WeakMap $sqliteColumnCache = null;

    public static function clearCache(): void
    {
        self::$sqliteColumnCache = null;
    }

    /** {@inheritdoc} */
    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public static function projectMfaColumn(PDO $pdo, string $usersTable): string
    {
        if (!self::hasColumn($pdo, $usersTable, 'is_mfa_enabled')) {
            return '0 AS `is_mfa_enabled`';
        }

        return '`is_mfa_enabled`';
    }

    public static function projectAuthModeColumn(PDO $pdo, string $usersTable): string
    {
        if (!self::hasColumn($pdo, $usersTable, 'auth_mode')) {
            return "'local_and_sso' AS `auth_mode`";
        }

        return '`auth_mode`';
    }

    public static function projectStatusColumn(PDO $pdo, string $usersTable): string
    {
        if (!self::hasColumn($pdo, $usersTable, 'status')) {
            return "'active' AS `status`";
        }

        return '`status`';
    }

    public static function projectSuperuserColumn(PDO $pdo, AppTier $tier, string $usersTable): string
    {
        unset($tier);
        if (!self::hasColumn($pdo, $usersTable, 'is_superuser')) {
            return '0 AS `is_superuser`';
        }

        return 'COALESCE(`is_superuser`, 0) AS `is_superuser`';
    }

    public static function projectAiAgentColumn(PDO $pdo, string $usersTable): string
    {
        if (!self::hasColumnLive($pdo, $usersTable, 'is_ai_agent')) {
            return '0 AS `is_ai_agent`';
        }

        return 'COALESCE(`is_ai_agent`, 0) AS `is_ai_agent`';
    }

    /**
     * Checks whether a column exists on both SQLite and MariaDB/MySQL tables via SqlTableSchemaHelper.
     */
    public static function hasColumnLive(PDO $pdo, string $table, string $column): bool
    {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (PDOException $e) {
            error_log('[SqlUserColumnCapabilityInspector] Live driver check failed: ' . $e->getMessage());
            return false;
        }

        if ($driver === 'sqlite') {
            return self::hasColumn($pdo, $table, $column);
        }

        return SqlIdentifierValidator::isValid($table)
            && SqlIdentifierValidator::isValid($column)
            && SqlTableSchemaHelper::hasColumn($pdo, $table, $column);
    }

    public static function hasColumn(PDO $pdo, string $usersTable, string $column): bool
    {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (PDOException $e) {
            error_log('[SqlUserColumnCapabilityInspector] Driver check failed: ' . $e->getMessage());
            return true;
        }

        if ($driver !== 'sqlite') {
            return true;
        }

        $safeTable = SqlIdentifierValidator::assertIdentifier($usersTable);
        $cache = self::$sqliteColumnCache ??= new WeakMap();
        $tableMap = $cache[$pdo] ?? [];
        if (!isset($tableMap[$safeTable])) {
            $cols = [];
            try {
                $stmt = $pdo->query("PRAGMA table_info(`{$safeTable}`)");
                $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($rows as $row) {
                    if (isset($row['name']) && is_string($row['name'])) {
                        $cols[strtolower($row['name'])] = true;
                    }
                }
            } catch (PDOException $e) {
                error_log('[SqlUserColumnCapabilityInspector] PRAGMA failed: ' . $e->getMessage());
            }
            $tableMap[$safeTable] = $cols;
            $cache[$pdo] = $tableMap;
        }

        return isset($tableMap[$safeTable][strtolower($column)]);
    }
}
