<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Map\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Map\Domain\Model\GeoPoint;
use Exception;
use PDO;

/**
 * Handles database persistent caching for geocoded queries with strict tier-prefix isolation.
 *
 * @package App\Modules\Map\Infrastructure\Client
 */
final readonly class MapGeocodeCache
{
    private string $cacheTable;

    public function __construct(?string $tablePrefix = null)
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $safePrefix = TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::crm()->prefix();
        $this->cacheTable = $safePrefix . 'core_geocode_cache';
    }

    /**
     * Attempts to fetch cached coordinates from local database cache.
     */
    public function fetch(PDO $pdo, string $query): ?GeoPoint
    {
        try {
            $hash = hash('sha256', mb_strtolower(trim($query)));
            $quoted = SqlIdentifierValidator::quote($this->cacheTable);
            $stmt = $pdo->prepare(
                'SELECT latitude, longitude, display_name, raw_payload '
                . "FROM {$quoted} WHERE query_hash = :hash"
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !isset($row['latitude'], $row['longitude'])) {
                return null;
            }

            $pdo->prepare("UPDATE {$quoted} SET hits = hits + 1 WHERE query_hash = :hash")
                ->execute([':hash' => $hash]);

            return $this->hydrateCachedGeoPoint($row, $query);
        } catch (Exception $e) {
            error_log('Geocode cache read failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Persists resolved geocoding point to local database cache.
     */
    public function save(PDO $pdo, string $query, GeoPoint $point): void
    {
        try {
            $hash = hash('sha256', mb_strtolower(trim($query)));
            $rawJson = json_encode($point->metadata, JSON_UNESCAPED_UNICODE);
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $quoted = SqlIdentifierValidator::quote($this->cacheTable);

            if ($driver === 'sqlite') {
                $sql = "INSERT OR REPLACE INTO {$quoted} "
                    . '(query_hash, query_text, latitude, longitude, display_name, raw_payload, hits) '
                    . 'VALUES (:hash, :text, :lat, :lon, :display_name, :raw, 1)';
            } else {
                $sql = "INSERT INTO {$quoted} "
                    . '(query_hash, query_text, latitude, longitude, display_name, raw_payload, hits) '
                    . 'VALUES (:hash, :text, :lat, :lon, :display_name, :raw, 1) '
                    . 'ON DUPLICATE KEY UPDATE hits = hits + 1, updated_at = CURRENT_TIMESTAMP(6)';
            }

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':hash'         => $hash,
                ':text'         => mb_substr(trim($query), 0, 255),
                ':lat'          => $point->latitude,
                ':lon'          => $point->longitude,
                ':display_name' => mb_substr($point->address, 0, 255),
                ':raw'          => $rawJson,
            ]);
        } catch (Exception $e) {
            error_log('Geocode cache save failed: ' . $e->getMessage());
        }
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
