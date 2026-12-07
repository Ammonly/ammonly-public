<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableBackfillService;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableResolver;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * Safely backfills legacy `co_owners` JSON values into relational co-owner tables and drops the
 * obsolete physical `co_owners` column on MySQL/MariaDB upgrades while preserving custom operator tables.
 */
final readonly class LegacyCoOwnersColumnDropReconciler
{
    private const string LOG_PREFIX = '[LegacyCoOwnersColumnDropReconciler] ';

    public function __construct(
        private PDO $pdo,
        private SchemaDriverIntrospector $introspector,
    ) {
    }

    /**
     * @param array<string, bool>                                $liveTables
     * @param array<string, array{columns?: array<string, mixed>}> $expectedTables
     */
    public function reconcileAndDrop(array $liveTables, array $expectedTables, string $driver): int
    {
        if ($driver === 'sqlite' || $liveTables === []) {
            return 0;
        }
        SqlTableSchemaHelper::resetCache();
        CoOwnerTableResolver::clearTableCache();

        $backfill = new CoOwnerTableBackfillService($this->pdo);
        $failedPrefixes = $this->backfillHostedTiers($backfill, $liveTables);
        $moduleByTable = $this->loadCatalogModuleNamesByTable($liveTables, $failedPrefixes);
        $targets = $this->resolveDropTargets($liveTables, $expectedTables, $moduleByTable);

        $dropped = 0;
        foreach ($targets as $tableName) {
            if ($this->dropSingleTableColumn($backfill, $tableName, $driver, $failedPrefixes, $moduleByTable)) {
                $dropped++;
            }
        }
        if ($dropped > 0) {
            $this->introspector->resetCache();
            SqlTableSchemaHelper::resetCache();
        }

        return $dropped;
    }

    /**
     * @param array<string, bool> $liveTables
     * @return array<string, bool> Tier prefixes whose backfill failed and must keep `co_owners`.
     */
    private function backfillHostedTiers(CoOwnerTableBackfillService $backfill, array $liveTables): array
    {
        $failed = [];
        foreach (TierRegistry::prefixes() as $prefix) {
            if (!isset($liveTables[$prefix . 'core_module_records'])) {
                continue;
            }
            try {
                $backfill->backfillTier($prefix);
            } catch (Exception $e) {
                error_log(self::LOG_PREFIX . 'Tier backfill failed for ' . $prefix . ': ' . $e->getMessage());
                $failed[$prefix] = true;
            }
        }

        return $failed;
    }

    /**
     * @param array<string, bool> $liveTables
     * @param array<string, bool> $failedPrefixes
     * @return array<string, array{name: string, type: string}>
     */
    private function loadCatalogModuleNamesByTable(array $liveTables, array $failedPrefixes): array
    {
        $map = [];
        foreach (TierRegistry::prefixes() as $prefix) {
            $catalog = $prefix . 'core_module_records';
            if (isset($failedPrefixes[$prefix]) || !isset($liveTables[$catalog])) {
                continue;
            }
            try {
                $stmt = $this->pdo->query(
                    'SELECT `name`, `table_name`, `type` FROM ' . SqlIdentifierValidator::quote($catalog)
                    . " WHERE `table_name` <> '' ORDER BY `id` ASC"
                );
                foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                    $tbl = trim((string) ($row['table_name'] ?? ''));
                    $mod = trim((string) ($row['name'] ?? ''));
                    if ($tbl !== '' && $mod !== '' && !isset($map[$tbl])) {
                        $map[$tbl] = ['name' => $mod, 'type' => strtolower((string) ($row['type'] ?? 'crud'))];
                    }
                }
            } catch (Exception $e) {
                error_log(self::LOG_PREFIX . 'Catalog read skipped for ' . $catalog . ': ' . $e->getMessage());
            }
        }

        return $map;
    }

    /**
     * @param array<string, bool>                                $liveTables
     * @param array<string, array{columns?: array<string, mixed>}> $expectedTables
     * @param array<string, array{name: string, type: string}>   $moduleByTable
     * @return list<string>
     */
    private function resolveDropTargets(array $liveTables, array $expectedTables, array $moduleByTable): array
    {
        [$targets, $suffixesWithoutCoOwners] = $this->collectExpectedTargetsAndSuffixes($liveTables, $expectedTables);
        foreach (array_keys($liveTables) as $liveName) {
            if (isset($expectedTables[$liveName]['columns'][CoOwnerSnapshotColumn::COLUMN])) {
                continue;
            }
            if ($this->isEligibleLiveDropTarget($liveName, $suffixesWithoutCoOwners, $moduleByTable)) {
                $targets[$liveName] = true;
            }
        }

        return array_keys($targets);
    }

    /**
     * @param array<string, bool>                                $liveTables
     * @param array<string, array{columns?: array<string, mixed>}> $expectedTables
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function collectExpectedTargetsAndSuffixes(array $liveTables, array $expectedTables): array
    {
        $targets = [];
        $suffixes = [];
        foreach ($expectedTables as $tableName => $def) {
            if (isset($def['columns'][CoOwnerSnapshotColumn::COLUMN])) {
                continue;
            }
            if (isset($liveTables[$tableName])) {
                $targets[$tableName] = true;
            }
            $pfx = TierRegistry::extractTablePrefix($tableName);
            if ($pfx !== null && TierRegistry::isValidPrefix($pfx)) {
                $suffixes[substr($tableName, strlen($pfx))] = true;
            }
        }

        return [$targets, $suffixes];
    }

    /**
     * @param array<string, bool>                              $suffixesWithoutCoOwners
     * @param array<string, array{name: string, type: string}> $moduleByTable
     */
    private function isEligibleLiveDropTarget(
        string $liveName,
        array $suffixesWithoutCoOwners,
        array $moduleByTable,
    ): bool {
        if (($moduleByTable[$liveName]['type'] ?? '') === 'dynamic') {
            return true;
        }
        $pfx = TierRegistry::extractTablePrefix($liveName);

        return $pfx !== null
            && TierRegistry::isValidPrefix($pfx)
            && isset($suffixesWithoutCoOwners[substr($liveName, strlen($pfx))]);
    }

    /**
     * @param array<string, bool>                              $failedPrefixes
     * @param array<string, array{name: string, type: string}> $moduleByTable
     */
    private function dropSingleTableColumn(
        CoOwnerTableBackfillService $backfill,
        string $tableName,
        string $driver,
        array $failedPrefixes,
        array $moduleByTable,
    ): bool {
        if (!$this->canDropColumnOnTable($backfill, $tableName, $driver, $failedPrefixes, $moduleByTable)) {
            return false;
        }

        try {
            $sql = sprintf(
                'ALTER TABLE %s DROP COLUMN %s',
                SqlIdentifierValidator::quote($tableName),
                SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN)
            );
            $this->pdo->exec($sql);

            return true;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . 'Drop column failed on ' . $tableName . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, bool>                              $failedPrefixes
     * @param array<string, array{name: string, type: string}> $moduleByTable
     */
    private function canDropColumnOnTable(
        CoOwnerTableBackfillService $backfill,
        string $tableName,
        string $driver,
        array $failedPrefixes,
        array $moduleByTable,
    ): bool {
        $pfx = TierRegistry::extractTablePrefix($tableName);
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $eligible = ($pfx === null || !isset($failedPrefixes[$pfx])) && isset($liveCols[CoOwnerSnapshotColumn::COLUMN]);
        if (!$eligible) {
            return false;
        }

        return $pfx === null || $this->ensureTableBackfilled($backfill, $pfx, $tableName, $moduleByTable);
    }

    /**
     * @param array<string, array{name: string, type: string}> $moduleByTable
     */
    private function ensureTableBackfilled(
        CoOwnerTableBackfillService $backfill,
        string $prefix,
        string $tableName,
        array $moduleByTable,
    ): bool {
        $inferred = CoOwnerTableWriter::inferFallbackModules($tableName);
        $moduleName = $moduleByTable[$tableName]['name'] ?? ($inferred[0] ?? $tableName);
        try {
            $backfill->backfillTable($prefix, $moduleName, $tableName);

            return true;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . 'Table backfill failed on ' . $tableName . ': ' . $e->getMessage());

            return false;
        }
    }
}
