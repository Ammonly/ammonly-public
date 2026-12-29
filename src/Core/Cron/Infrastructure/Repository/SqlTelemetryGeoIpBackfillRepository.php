<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Repository\TelemetryGeoIpBackfillRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL persistence implementation for bounded telemetry GeoIP country code backfills.
 */
final readonly class SqlTelemetryGeoIpBackfillRepository implements TelemetryGeoIpBackfillRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function discoverEligibleTables(string $prefix, array $tableSuffixes): array
    {
        $tables = [];
        foreach ($tableSuffixes as $baseTable) {
            $fullTable = $prefix . $baseTable;
            if (
                SqlTableSchemaHelper::hasColumn($this->pdo, $fullTable, 'country_code')
                && SqlTableSchemaHelper::hasColumn($this->pdo, $fullTable, 'ip_address')
            ) {
                $tables[] = $fullTable;
            }
        }

        return $tables;
    }

    public function collectDistinctMissingIps(array $tables, int $limit): array
    {
        $collected = [];
        foreach ($tables as $table) {
            if (count($collected) >= $limit) {
                break;
            }
            $remaining = $limit - count($collected);
            foreach ($this->fetchMissingIpsFromTable($table, $remaining) as $ip) {
                $collected[$ip] = $ip;
            }
        }

        return array_values($collected);
    }

    public function applyCountryUpdates(array $tables, array $countryMap): array
    {
        if ($countryMap === []) {
            return [0, []];
        }

        $totalUpdated = 0;
        $byTable = [];
        foreach ($tables as $table) {
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "UPDATE {$quoted} SET `country_code` = :cc WHERE `country_code` IS NULL AND `ip_address` = :ip"
            );
            $tableCount = 0;
            foreach ($countryMap as $ip => $countryCode) {
                $stmt->execute([':cc' => $countryCode, ':ip' => $ip]);
                $tableCount += (int) $stmt->rowCount();
                $stmt->closeCursor();
            }
            $byTable[$table] = $tableCount;
            $totalUpdated += $tableCount;
        }

        return [$totalUpdated, $byTable];
    }

    /** @return list<string> */
    private function fetchMissingIpsFromTable(string $table, int $limit): array
    {
        $quoted = SqlIdentifierValidator::quote($table);
        $sql = "SELECT DISTINCT `ip_address` FROM {$quoted} "
            . "WHERE `country_code` IS NULL AND `ip_address` IS NOT NULL AND `ip_address` <> '' "
            . 'LIMIT :lim';
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
            /** @var list<string> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
            $stmt->closeCursor();

            return array_values(array_filter(array_map('trim', $rows), static fn(string $v): bool => $v !== ''));
        } catch (PDOException $e) {
            error_log(sprintf(
                '[SqlTelemetryGeoIpBackfillRepository] Failed scanning %s: %s',
                $table,
                $e->getMessage()
            ));

            return [];
        }
    }
}
