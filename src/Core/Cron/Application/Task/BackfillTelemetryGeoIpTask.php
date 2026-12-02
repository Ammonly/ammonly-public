<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Http\ClientCountryResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Map\Application\Service\IpGeolocationService;
use App\Modules\Map\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Map\Infrastructure\GeoIp\MaxMindMmdbReader;
use PDO;
use PDOException;

/**
 * Retroactively populates missing `country_code` values across 4-tier telemetry tables.
 *
 * Scans `{prefix}logs_user_auth_records`, `{prefix}mod_user_sessions`, and `{prefix}logs_audit_guest_records`
 * for historical records with `country_code IS NULL`, resolves distinct public IPs via `IpGeolocationService`
 * (populating `{prefix}core_ip_geo_cache`), and updates matching rows in bounded batches.
 *
 * @package App\Core\Cron\Application\Task
 */
final readonly class BackfillTelemetryGeoIpTask implements CronTaskInterface
{
    private const array TELEMETRY_TABLES = [
        'logs_user_auth_records',
        'mod_user_sessions',
        'logs_audit_guest_records',
    ];

    public function __construct(
        private ?PDO $pdo = null,
        private ?IpGeolocationServiceInterface $geoService = null,
        private int $batchLimit = 250,
        private ?string $tierFilter = null,
        private ?string $projectRoot = null,
    ) {
    }

    public function run(): string
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO) {
            return 'Telemetry GeoIP backfill skipped: No database connection available.';
        }

        $summary = $this->executeBackfill($pdo, $this->tierFilter, $this->batchLimit);

        return sprintf(
            'Telemetry GeoIP backfill updated %d row(s) across %d resolved IP(s) (%d checked) in tiers [%s].',
            $summary['rows_updated'],
            $summary['ips_resolved'],
            $summary['distinct_ips_checked'],
            implode(', ', $summary['tiers_scanned'])
        );
    }

    /**
     * Executes bounded GeoIP backfill and returns structured execution metrics.
     *
     * @return array{
     *     tiers_scanned: list<string>,
     *     distinct_ips_checked: int,
     *     ips_resolved: int,
     *     rows_updated: int,
     *     by_table: array<string, int>
     * }
     */
    public function executeBackfill(PDO $pdo, ?string $tierName = null, int $limit = 250): array
    {
        $boundedLimit = max(1, min(2000, $limit));
        $tiers = $this->resolveTargetTiers($tierName);
        $tiersScanned = [];
        $checkedCount = 0;
        $resolvedCount = 0;
        $updatedCount = 0;
        $byTable = [];

        foreach ($tiers as $tier) {
            $tiersScanned[] = $tier->value;
            $tierResult = $this->backfillTier($pdo, $tier, $boundedLimit);
            $checkedCount += $tierResult['checked'];
            $resolvedCount += $tierResult['resolved'];
            $updatedCount += $tierResult['updated'];
            foreach ($tierResult['by_table'] as $table => $count) {
                $byTable[$table] = ($byTable[$table] ?? 0) + $count;
            }
        }

        return [
            'tiers_scanned'        => $tiersScanned,
            'distinct_ips_checked' => $checkedCount,
            'ips_resolved'         => $resolvedCount,
            'rows_updated'         => $updatedCount,
            'by_table'             => $byTable,
        ];
    }

    /** @return list<AppTier> */
    private function resolveTargetTiers(?string $tierName, ?PDO $pdo = null): array
    {
        $normalized = strtolower(trim((string) $tierName));
        if ($normalized === '' || $normalized === 'all') {
            return \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers(
                $pdo ?? $this->pdo,
                null,
                'logs_user_auth_records'
            );
        }

        $tier = AppTier::tryFromProfile($normalized);
        $fallbackPdo = $pdo ?? $this->pdo;

        return $tier !== null
            ? [$tier]
            : \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers($fallbackPdo);
    }

    /**
     * @return array{checked: int, resolved: int, updated: int, by_table: array<string, int>}
     */
    private function backfillTier(PDO $pdo, AppTier $tier, int $limit): array
    {
        $prefix = $tier->prefix();
        $activeTables = $this->discoverEligibleTables($pdo, $prefix);
        if ($activeTables === []) {
            return ['checked' => 0, 'resolved' => 0, 'updated' => 0, 'by_table' => []];
        }

        $candidateIps = $this->collectDistinctMissingIps($pdo, $activeTables, $limit);
        $publicIps = array_values(array_filter($candidateIps, [$this, 'isRoutablePublicIp']));
        $resolver = $this->resolveTierGeoService($pdo, $prefix);
        $resolvedMap = $this->resolveCountryMap($resolver, $publicIps);
        [$updatedTotal, $byTable] = $this->applyCountryUpdates($pdo, $activeTables, $resolvedMap);

        return [
            'checked'  => count($publicIps),
            'resolved' => count($resolvedMap),
            'updated'  => $updatedTotal,
            'by_table' => $byTable,
        ];
    }

    /** @return list<string> */
    private function discoverEligibleTables(PDO $pdo, string $prefix): array
    {
        $tables = [];
        foreach (self::TELEMETRY_TABLES as $baseTable) {
            $fullTable = $prefix . $baseTable;
            if (
                SqlTableSchemaHelper::hasColumn($pdo, $fullTable, 'country_code')
                && SqlTableSchemaHelper::hasColumn($pdo, $fullTable, 'ip_address')
            ) {
                $tables[] = $fullTable;
            }
        }

        return $tables;
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    private function collectDistinctMissingIps(PDO $pdo, array $tables, int $limit): array
    {
        $collected = [];
        foreach ($tables as $table) {
            if (count($collected) >= $limit) {
                break;
            }
            $remaining = $limit - count($collected);
            foreach ($this->fetchMissingIpsFromTable($pdo, $table, $remaining) as $ip) {
                $collected[$ip] = $ip;
            }
        }

        return array_values($collected);
    }

    /** @return list<string> */
    private function fetchMissingIpsFromTable(PDO $pdo, string $table, int $limit): array
    {
        $quoted = SqlIdentifierValidator::quote($table);
        $sql = "SELECT DISTINCT `ip_address` FROM {$quoted} "
            . "WHERE `country_code` IS NULL AND `ip_address` IS NOT NULL AND `ip_address` <> '' "
            . 'LIMIT :lim';
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
            /** @var list<string> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
            $stmt->closeCursor();

            return array_values(array_filter(array_map('trim', $rows), static fn(string $v): bool => $v !== ''));
        } catch (PDOException $e) {
            error_log(sprintf('[BackfillTelemetryGeoIpTask] Failed scanning %s: %s', $table, $e->getMessage()));

            return [];
        }
    }

    private function isRoutablePublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function resolveTierGeoService(PDO $pdo, string $prefix): IpGeolocationServiceInterface
    {
        if ($this->geoService !== null) {
            return $this->geoService;
        }

        $root = $this->projectRoot ?? dirname(__DIR__, 5);
        $mmdbReader = null;
        foreach ([
            $root . '/storage/geoip/GeoLite2-City.mmdb',
            $root . '/storage/geoip/GeoLite2-Country.mmdb',
            $root . '/storage/geoip/dbip-country-lite.mmdb',
        ] as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $mmdbReader = new MaxMindMmdbReader($candidate);
                break;
            }
        }

        return new IpGeolocationService(pdo: $pdo, mmdbReader: $mmdbReader, tablePrefix: $prefix);
    }

    /**
     * @param list<string> $publicIps
     * @return array<string, string>
     */
    private function resolveCountryMap(IpGeolocationServiceInterface $service, array $publicIps): array
    {
        $resolved = [];
        foreach ($publicIps as $ip) {
            $dto = $service instanceof IpGeolocationService
                ? $service->resolveIpLocalOnly($ip)
                : $service->resolveIp($ip);
            $code = ClientCountryResolver::normalizeIsoCountryCode($dto?->countryCode);
            if ($code !== null) {
                $resolved[$ip] = $code;
            }
        }

        return $resolved;
    }

    /**
     * @param list<string> $tables
     * @param array<string, string> $countryMap
     * @return array{0: int, 1: array<string, int>}
     */
    private function applyCountryUpdates(PDO $pdo, array $tables, array $countryMap): array
    {
        if ($countryMap === []) {
            return [0, []];
        }

        $totalUpdated = 0;
        $byTable = [];
        foreach ($tables as $table) {
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $pdo->prepare(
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
}
