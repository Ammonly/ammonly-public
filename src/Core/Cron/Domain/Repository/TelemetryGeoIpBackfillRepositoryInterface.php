<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract scanning telemetry tables for missing GeoIP country codes and writing backfills.
 */
interface TelemetryGeoIpBackfillRepositoryInterface
{
    /**
     * Discovers eligible telemetry table names under `$prefix` possessing `country_code` and `ip_address`.
     *
     * @param list<string> $tableSuffixes
     * @return list<string>
     */
    public function discoverEligibleTables(string $prefix, array $tableSuffixes): array;

    /**
     * Collects up to `$limit` distinct non-empty `ip_address` values with `country_code IS NULL` across `$tables`.
     *
     * @param list<string> $tables
     * @return list<string>
     */
    public function collectDistinctMissingIps(array $tables, int $limit): array;

    /**
     * Applies resolved `{ip => countryCode}` mappings to rows with `country_code IS NULL` across `$tables`.
     *
     * @param list<string>          $tables
     * @param array<string, string> $countryMap
     * @return array{0: int, 1: array<string, int>}
     */
    public function applyCountryUpdates(array $tables, array $countryMap): array;
}
