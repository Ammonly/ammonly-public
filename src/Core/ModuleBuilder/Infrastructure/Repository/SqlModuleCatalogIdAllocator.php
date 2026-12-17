<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;

/**
 * Infrastructure ID allocator ensuring custom Module Builder records start at or above the `>= 10000` floor.
 */
final readonly class SqlModuleCatalogIdAllocator
{
    public static function nextCustomModuleId(PDO $pdo, string $tablePrefix, int $floor = 10_000): int
    {
        $catalogTable = SqlIdentifierValidator::quote($tablePrefix . 'core_module_records');
        $maxStmt = $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$catalogTable}");
        $currentMax = $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;

        return max($floor, $currentMax + 1);
    }
}
