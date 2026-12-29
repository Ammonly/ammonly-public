<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Infrastructure surrogate ID allocator resolving collision-free sequential module IDs under `FOR UPDATE`.
 */
final readonly class SqlModuleCatalogIdAllocator
{
    public static function nextCustomModuleId(PDO $pdo, string $tablePrefix, int $floor = 1): int
    {
        $catalogTable = SqlIdentifierValidator::quote($tablePrefix . 'core_module_records');
        $isMysqlTx = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $pdo->inTransaction();
        $lockSuffix = $isMysqlTx ? ' FOR UPDATE' : '';
        $maxStmt = $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$catalogTable}{$lockSuffix}");
        $currentMax = $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;

        return max(1, $floor, $currentMax + 1);
    }

    public static function resolveDefaultAdminProfileId(PDO $pdo, string $tablePrefix): int
    {
        $profTable = $tablePrefix . 'mod_profiles_records';
        if (!SqlTableSchemaHelper::hasColumn($pdo, $profTable, 'id')) {
            return 1;
        }
        $quoted = SqlIdentifierValidator::quote($profTable);
        $stmt = $pdo->query("SELECT COALESCE(MIN(`id`), 1) FROM {$quoted}");
        $found = $stmt !== false ? (int) $stmt->fetchColumn() : 1;

        return $found > 0 ? $found : 1;
    }
}
