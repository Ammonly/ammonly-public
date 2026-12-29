<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * Handles database persistent caching for geocoded queries with strict tier-prefix isolation,
 * TTL expiry pruning, and maximum entry capacity bounds.
 */
final readonly class MapGeocodeCache
{
    private const int DEFAULT_MAX_ENTRIES = 10000;
    private const int DEFAULT_TTL_DAYS = 30;
    private string $cacheTable;

    public function __construct(
        ?string $tablePrefix = null,
        private ?int $maxEntriesOverride = null,
        private ?int $ttlSecondsOverride = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $safePrefix = TierRegistry::isValidPrefix((string) $resolved) ? (string) $resolved
            : AppTier::workspace()->prefix();
        $this->cacheTable = $safePrefix . 'core_geocode_cache';
    }

    /**
     * Attempts to fetch cached coordinates from local database cache, evicting expired entries.
     */
    public function fetch(PDO $pdo, string $query, ?DateTimeImmutable $now = null): ?GeoPoint
    {
        $result = null;
        try {
            $hash = hash('sha256', mb_strtolower(trim($query)));
            $quoted = SqlIdentifierValidator::quote($this->cacheTable);
            $hasUpdatedAt = SqlTableSchemaHelper::hasColumn($pdo, $this->cacheTable, 'updated_at');
            $tsCol = $hasUpdatedAt ? ', updated_at' : '';
            $stmt = $pdo->prepare(
                "SELECT latitude, longitude, display_name, raw_payload{$tsCol} FROM {$quoted} WHERE query_hash = :hash"
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && isset($row['latitude'], $row['longitude'])) {
                if ($hasUpdatedAt && $this->isRowExpired($pdo, $row, $now ?? new DateTimeImmutable())) {
                    $pdo->prepare("DELETE FROM {$quoted} WHERE query_hash = :hash")->execute([':hash' => $hash]);
                } else {
                    $pdo->prepare("UPDATE {$quoted} SET hits = hits + 1 WHERE query_hash = :hash")
                        ->execute([':hash' => $hash]);
                    $result = $this->hydrateCachedGeoPoint($row, $query);
                }
            }
        } catch (Exception $e) {
            error_log('Geocode cache read failed: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Persists resolved geocoding point to local database cache and enforces TTL and row-count caps.
     */
    public function save(PDO $pdo, string $query, GeoPoint $point, ?DateTimeImmutable $now = null): void
    {
        try {
            $hash = hash('sha256', mb_strtolower(trim($query)));
            $rawJson = json_encode($point->metadata, JSON_UNESCAPED_UNICODE);
            $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $quoted = SqlIdentifierValidator::quote($this->cacheTable);
            $hasUpdatedAt = SqlTableSchemaHelper::hasColumn($pdo, $this->cacheTable, 'updated_at');
            $refNow = $now ?? new DateTimeImmutable();

            $sql = $this->buildUpsertSql($driver, $quoted, $hasUpdatedAt);
            $params = [
                ':hash'         => $hash,
                ':text'         => mb_substr(trim($query), 0, 255),
                ':lat'          => $point->latitude,
                ':lon'          => $point->longitude,
                ':display_name' => mb_substr($point->address, 0, 255),
                ':raw'          => $rawJson,
            ];
            if ($driver === 'sqlite' && $hasUpdatedAt) {
                $params[':updated_at'] = $refNow->format('Y-m-d H:i:s');
            }
            $pdo->prepare($sql)->execute($params);
            $this->pruneCache($pdo, $quoted, $hasUpdatedAt, $refNow);
        } catch (Exception $e) {
            error_log('Geocode cache save failed: ' . $e->getMessage());
        }
    }

    private function buildUpsertSql(string $driver, string $quoted, bool $hasUpdatedAt): string
    {
        if ($driver === 'sqlite') {
            $cols = $hasUpdatedAt
                ? '(query_hash, query_text, latitude, longitude, display_name, raw_payload, hits, updated_at)'
                : '(query_hash, query_text, latitude, longitude, display_name, raw_payload, hits)';
            $vals = $hasUpdatedAt
                ? '(:hash, :text, :lat, :lon, :display_name, :raw, 1, :updated_at)'
                : '(:hash, :text, :lat, :lon, :display_name, :raw, 1)';

            return "INSERT OR REPLACE INTO {$quoted} {$cols} VALUES {$vals}";
        }

        return "INSERT INTO {$quoted} "
            . '(query_hash, query_text, latitude, longitude, display_name, raw_payload, hits) '
            . 'VALUES (:hash, :text, :lat, :lon, :display_name, :raw, 1) '
            . 'ON DUPLICATE KEY UPDATE hits = hits + 1, updated_at = CURRENT_TIMESTAMP(6)';
    }

    private function pruneCache(PDO $pdo, string $quoted, bool $hasUpdatedAt, DateTimeImmutable $now): void
    {
        if ($hasUpdatedAt) {
            $cutoff = $now->modify('-' . $this->resolveTtlSeconds($pdo) . ' seconds')->format('Y-m-d H:i:s');
            $pdo->prepare("DELETE FROM {$quoted} WHERE updated_at < :cutoff")->execute([':cutoff' => $cutoff]);
        }

        $maxEntries = $this->resolveMaxEntries($pdo);
        $countStmt = $pdo->query("SELECT COUNT(*) FROM {$quoted}");
        $total = $countStmt !== false ? (int) $countStmt->fetchColumn() : 0;
        if ($total <= $maxEntries) {
            return;
        }

        $orderBy = $hasUpdatedAt ? 'updated_at DESC, hits DESC' : 'hits DESC, query_hash ASC';
        $keepLimit = max(1, $maxEntries);
        $pdo->exec(
            "DELETE FROM {$quoted} WHERE query_hash NOT IN ("
            . "SELECT query_hash FROM (SELECT query_hash FROM {$quoted} ORDER BY {$orderBy} LIMIT {$keepLimit}) "
            . 'AS keep_set)'
        );
    }

    /** @param array<string, mixed> $row */
    private function isRowExpired(PDO $pdo, array $row, DateTimeImmutable $now): bool
    {
        $rawUpdated = isset($row['updated_at']) ? trim((string) $row['updated_at']) : '';
        if ($rawUpdated === '') {
            return false;
        }
        $ts = new DateTimeImmutable($rawUpdated);

        return ($now->getTimestamp() - $ts->getTimestamp()) > $this->resolveTtlSeconds($pdo);
    }

    private function resolveMaxEntries(PDO $pdo): int
    {
        if ($this->maxEntriesOverride !== null && $this->maxEntriesOverride > 0) {
            return $this->maxEntriesOverride;
        }
        $cfg = RuntimeSettingResolver::getInt('maps.geocode_cache_max_entries', $pdo, null, 500000);

        return $cfg > 0 ? $cfg : self::DEFAULT_MAX_ENTRIES;
    }

    private function resolveTtlSeconds(PDO $pdo): int
    {
        if ($this->ttlSecondsOverride !== null && $this->ttlSecondsOverride > 0) {
            return $this->ttlSecondsOverride;
        }
        $days = RuntimeSettingResolver::getInt('maps.geocode_cache_ttl_days', $pdo, null, 365);

        return ($days > 0 ? $days : self::DEFAULT_TTL_DAYS) * 86400;
    }

    /** @param array<string, mixed> $row */
    private function hydrateCachedGeoPoint(array $row, string $query): GeoPoint
    {
        $rawPayload = [];
        if (!empty($row['raw_payload'])) {
            $decoded = json_decode((string) $row['raw_payload'], true);
            if (is_array($decoded)) {
                $rawPayload = $decoded;
            }
        }

        return new GeoPoint(
            latitude: (float) $row['latitude'],
            longitude: (float) $row['longitude'],
            label: (string) ($row['display_name'] ?? $query),
            address: (string) ($row['display_name'] ?? ''),
            metadata: $rawPayload
        );
    }
}
