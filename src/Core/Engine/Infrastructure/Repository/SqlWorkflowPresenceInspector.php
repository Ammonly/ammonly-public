<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Checks whether active `#65 Workflows` rows exist for a module in the given tier table prefix.
 */
final readonly class SqlWorkflowPresenceInspector
{
    public static function hasConfiguredWorkflowForModule(?PDO $pdo, string $moduleName, string $prefix): bool
    {
        $wfTable = $prefix . 'mod_workflows_records';
        if (
            $pdo === null
            || $moduleName === ''
            || !SqlIdentifierValidator::isValid($wfTable)
            || !SqlTableSchemaHelper::hasColumn($pdo, $wfTable, 'target_module')
        ) {
            return false;
        }
        $quotedTable = SqlIdentifierValidator::quote($wfTable);
        $stmt = $pdo->prepare(
            "SELECT 1 FROM {$quotedTable} WHERE `target_module` = :mod AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':mod' => $moduleName]);

        return $stmt->fetchColumn() !== false;
    }
}
