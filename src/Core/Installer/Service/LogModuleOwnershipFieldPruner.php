<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Ensures `log`-archetype modules do not retain record-ownership field metadata rows on workload tiers.
 */
final readonly class LogModuleOwnershipFieldPruner
{
    /** @param array<string, bool> $existingTables */
    public static function prune(PDO $pdo, string $projectRoot, array $existingTables): void
    {
        foreach (TierRegistry::workloadPrefixes($projectRoot) as $pfx) {
            $modTbl = $pfx . 'core_module_records';
            $fldTbl = $pfx . 'core_field_records';
            if (!isset($existingTables[$modTbl], $existingTables[$fldTbl])) {
                continue;
            }
            $qMod = SqlIdentifierValidator::quote($modTbl);
            $qFld = SqlIdentifierValidator::quote($fldTbl);
            try {
                $pdo->exec(
                    "DELETE FROM {$qFld} "
                    . "WHERE `field_key` IN ('owner', 'co_owners', 'shared_with', 'created_by', 'is_shared') "
                    . "AND EXISTS (SELECT 1 FROM {$qMod} m WHERE m.`id` = {$qFld}.`module_id` AND m.`type` = 'log')"
                );
            } catch (PDOException $e) {
                error_log('[LogModuleOwnershipFieldPruner] SQL notice: ' . $e->getMessage());
            }
        }
    }
}
