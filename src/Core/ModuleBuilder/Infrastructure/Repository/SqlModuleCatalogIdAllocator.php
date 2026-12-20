<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;

/**
 * Infrastructure surrogate ID allocator keeping auto-allocated primary keys above static core SQL seed ranges.
 */
final readonly class SqlModuleCatalogIdAllocator
{
    public static function nextCustomModuleId(PDO $pdo, string $tablePrefix, int $floor = 10_000): int
    {
        $catalogTable = SqlIdentifierValidator::quote($tablePrefix . 'core_module_records');
        $isMysqlTx = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $pdo->inTransaction();
        $lockSuffix = $isMysqlTx ? ' FOR UPDATE' : '';
        $maxStmt = $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$catalogTable}{$lockSuffix}");
        $currentMax = $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;

        return max($floor, $currentMax + 1);
    }
}
