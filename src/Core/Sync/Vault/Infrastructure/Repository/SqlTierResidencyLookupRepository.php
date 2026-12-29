<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierResidencyMode;
use Exception;
use PDO;

/**
 * SQL Data-Access Helper for {@see \App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy}.
 *
 * Reads and updates per-tier residency metadata across `{prefix}core_tiers` and
 * `{prefix}mod_sync_profiles_records` without leaking direct SQL into `Application/`.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlTierResidencyLookupRepository
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function updateTierResidencyMode(AppTier $tier, TierResidencyMode $effectiveMode): void
    {
        $tables = array_values(array_unique([AppTier::controlPlaneTiersTable(), $tier->coreTable('tiers')]));
        foreach ($tables as $table) {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            if (!isset($cols['residency_mode'])) {
                continue;
            }
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare("UPDATE {$quoted} SET `residency_mode` = :rm WHERE `id` = :id");
            if ($stmt !== false) {
                $stmt->execute([':rm' => $effectiveMode->value, ':id' => $tier->tierId()]);
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function fetchTierResidencyRow(string $table, int $tierId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $row = null;
        if (isset($cols['residency_mode']) || isset($cols['topology_mode'])) {
            try {
                $quoted = SqlIdentifierValidator::quote($table);
                $selectCols = isset($cols['residency_mode']) ? '`residency_mode`, `topology_mode`' : '`topology_mode`';
                $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM {$quoted} WHERE `id` = :id LIMIT 1");
                if ($stmt !== false) {
                    $stmt->execute([':id' => $tierId]);
                    $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
                    $stmt->closeCursor();
                    $row = is_array($fetched) ? $fetched : null;
                }
            } catch (Exception $e) {
                error_log('[SqlTierResidencyLookupRepository] Tier table lookup skipped: ' . $e->getMessage());
            }
        }

        return $row;
    }

    public function querySyncProfileResidency(string $table, string $tierCode): ?string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $result = null;
        if (isset($cols['residency_mode'])) {
            try {
                $quoted = SqlIdentifierValidator::quote($table);
                $activePred = isset($cols['special_access']) ? '`special_access` = 1' : '`is_active` = 1';
                $stmt = $this->pdo->prepare(
                    "SELECT `residency_mode` FROM {$quoted} "
                    . "WHERE {$activePred} AND (`source_tier` = :t1 OR `target_tier` = :t2) "
                    . 'ORDER BY `id` ASC LIMIT 1'
                );
                if ($stmt !== false) {
                    $stmt->execute([':t1' => $tierCode, ':t2' => $tierCode]);
                    $val = $stmt->fetchColumn();
                    $stmt->closeCursor();
                    $result = (is_string($val) && trim($val) !== '') ? trim($val) : null;
                }
            } catch (Exception $e) {
                error_log('[SqlTierResidencyLookupRepository] SyncProfile lookup skipped: ' . $e->getMessage());
            }
        }

        return $result;
    }
}
