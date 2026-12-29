<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Infrastructure SQL query repository supporting AccessManagerService and UserAccessMatrixCompiler.
 *
 * @package App\Core\Access\Infrastructure\Repository
 */
final readonly class SqlAccessMatrixQueryRepository
{
    /**
     * Fetches all module metadata rows ordered by name for the access matrix.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchModulesForMatrix(PDO $pdo, ?string $scope = null): array
    {
        $rawTable = self::resolveModuleTable($pdo, $scope);
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $activeCol = self::resolveActiveColumn($pdo, $rawTable);
        $stmt = $pdo->query(
            "SELECT `id`, `name`, `label`, `type`, `icon_class`, `{$activeCol}` AS `special_access`, `tier_id` "
            . "FROM {$quotedTable} ORDER BY `name` ASC"
        );
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Resolves module type (`crud` or `single`) by module name.
     */
    public static function fetchModuleType(PDO $pdo, string $moduleName, ?string $scope = null): string
    {
        $quotedTable = SqlIdentifierValidator::quote(self::resolveModuleTable($pdo, $scope));
        $typeStmt = $pdo->prepare("SELECT `type` FROM {$quotedTable} WHERE `name` = :n LIMIT 1");
        $typeStmt->execute([':n' => $moduleName]);

        return (string) ($typeStmt->fetchColumn() ?: 'crud');
    }

    /**
     * Checks whether a module supports write access rules (`crud` or table-backed `dynamic` module).
     */
    public static function isModuleWritable(PDO $pdo, string $moduleName, ?string $scope = null): bool
    {
        $quotedTable = SqlIdentifierValidator::quote(self::resolveModuleTable($pdo, $scope));
        try {
            $stmt = $pdo->prepare("SELECT `type`, `table_name` FROM {$quotedTable} WHERE `name` = :n LIMIT 1");
            $stmt->execute([':n' => $moduleName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return true;
            }
            $type = (string) ($row['type'] ?? 'crud');
            $tableName = trim((string) ($row['table_name'] ?? ''));

            return $type === 'crud' || ($type === 'dynamic' && $tableName !== '');
        } catch (Exception) {
            return self::fetchModuleType($pdo, $moduleName, $scope) === 'crud';
        }
    }

    /**
     * Finds user identity record in the active tier user table for access matrix compilation.
     *
     * @return array<string, mixed>|null
     */
    public static function findUserForMatrix(PDO $pdo, int $userId, ?string $tablePrefix = null): ?array
    {
        $prefix = self::validatePrefix($tablePrefix);
        $primaryTable = $prefix . 'mod_users_records';
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $candidates = $driver === 'sqlite'
            ? array_values(array_unique([$primaryTable, ...AppTier::allUsersTables(true)]))
            : [$primaryTable];

        foreach ($candidates as $tbl) {
            try {
                $quotedTable = SqlIdentifierValidator::quote($tbl);
                $userStmt = $pdo->prepare(
                    'SELECT `id`, `username`, `first_name`, `last_name`, `is_superuser`, `profile_id` '
                    . "FROM {$quotedTable} WHERE `id` = :uid LIMIT 1"
                );
                $userStmt->execute([':uid' => $userId]);
                $user = $userStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($user)) {
                    return $user;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return null;
    }

    /**
     * Fetches active modules ordered by type and label for user access matrix compilation.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchActiveModulesForUserMatrix(PDO $pdo, string $tablePrefix): array
    {
        $validatedPrefix = self::validatePrefix($tablePrefix);
        $rawTable = self::resolveTable($pdo, $validatedPrefix, 'core_module_records');
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $activeCol = self::resolveActiveColumn($pdo, $rawTable);
        $stmt = $pdo->query(
            'SELECT `id`, `name`, `label`, `type`, `icon_class` '
            . "FROM {$quotedTable} WHERE `{$activeCol}` = 1 "
            . 'ORDER BY `type` ASC, `label` ASC'
        );
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Fetches precalculated non-denied user owners map grouped by module name.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function fetchUserOwnersMap(PDO $pdo, int $userId, string $tablePrefix): array
    {
        $validatedPrefix = self::validatePrefix($tablePrefix);
        $quotedTable = SqlIdentifierValidator::quote(
            self::resolveTable($pdo, $validatedPrefix, 'core_access_user_owners')
        );
        $stmt = $pdo->prepare(
            'SELECT `module_name`, `owner_type`, `owner_id`, `can_read`, `can_edit`, `can_delete`, `is_deny` '
            . "FROM {$quotedTable} WHERE `user_id` = :uid AND `is_deny` = 0"
        );
        $stmt->execute([':uid' => $userId]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $row) {
            $mod = (string) $row['module_name'];
            $map[$mod][] = $row;
        }

        return $map;
    }

    private static function resolveActiveColumn(PDO $pdo, string $rawTable): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $rawTable);

        return (!isset($cols['special_access']) && isset($cols['is_active'])) ? 'is_active' : 'special_access';
    }

    private static function validatePrefix(?string $tablePrefix): string
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }

        return $tier->prefix();
    }

    private static function resolveModuleTable(PDO $pdo, ?string $scope = null): string
    {
        $normalizedScope = null;
        if ($scope !== null && trim($scope) !== '') {
            $trimmed = trim($scope);
            if (preg_match('/^[\w-]{1,32}$/', $trimmed) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid access scope: "%s".', $scope));
            }
            $byId = ctype_digit($trimmed) ? AppTier::tryFromTierId((int) $trimmed) : null;
            $normalizedScope = $byId !== null ? $byId->value : $trimmed;
        }

        $primary = (new TierPrefixResolver())->table('core_module_records', $normalizedScope);

        return self::probeTableWithFallback($pdo, $primary, 'core_module_records');
    }

    private static function resolveTable(PDO $pdo, string $tablePrefix, string $suffix): string
    {
        $primary = $tablePrefix . $suffix;

        return self::probeTableWithFallback($pdo, $primary, $suffix);
    }

    private static function probeTableWithFallback(PDO $pdo, string $primary, string $suffix): string
    {
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if (self::canSelectFromTable($pdo, $primary) || !$isSqlite) {
            return $primary;
        }

        foreach (\App\Core\Tier\Domain\Service\TierRegistry::prefixes() as $p) {
            $cand = $p . $suffix;
            if (self::canSelectFromTable($pdo, $cand)) {
                return $cand;
            }
        }

        return $primary;
    }

    private static function canSelectFromTable(PDO $pdo, string $table): bool
    {
        try {
            $quoted = SqlIdentifierValidator::quote($table);

            return $pdo->query("SELECT 1 FROM {$quoted} LIMIT 1") !== false;
        } catch (Exception $e) {
            error_log($e->getMessage());

            return false;
        }
    }
}
