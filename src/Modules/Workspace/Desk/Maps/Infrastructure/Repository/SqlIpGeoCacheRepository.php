<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeoCacheRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of persistent IP geolocation cache (`{prefix}core_ip_geo_cache`).
 */
final readonly class SqlIpGeoCacheRepository implements IpGeoCacheRepositoryInterface
{
    private const string CACHE_COLUMNS =
        '(`ip_address`, `country_code`, `country_name`, `city_name`, `latitude`, `longitude`, `timezone`, `hits`)';

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $this->tablePrefix = TierRegistry::isValidPrefix((string) $resolved)
            ? (string) $resolved
            : (new TierPrefixResolver())->resolvePrefix();
    }

    public function findManyAndIncrementHits(array $ips): array
    {
        $found = [];
        if ($this->pdo === null || $ips === []) {
            return $found;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($this->tablePrefix . 'core_ip_geo_cache');
            $marks = implode(', ', array_fill(0, count($ips), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT ip_address, country_code, country_name, city_name, latitude, longitude, timezone '
                . "FROM {$quoted} WHERE `ip_address` IN ({$marks})"
            );
            $stmt->execute($ips);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ip = (string) $row['ip_address'];
                $found[$ip] = self::hydrateCacheRow($ip, $row);
            }
            if ($found !== []) {
                $hitMarks = implode(', ', array_fill(0, count($found), '?'));
                $this->pdo
                    ->prepare("UPDATE {$quoted} SET `hits` = `hits` + 1 WHERE `ip_address` IN ({$hitMarks})")
                    ->execute(array_map(strval(...), array_keys($found)));
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $found;
    }

    public function upsertLocation(IpLocationDto $dto): void
    {
        if ($this->pdo === null) {
            return;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($this->tablePrefix . 'core_ip_geo_cache');
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'sqlite'
                ? "INSERT OR REPLACE INTO {$quoted} " . self::CACHE_COLUMNS
                    . ' VALUES (:ip, :cc, :cname, :city, :lat, :lon, :tz, 1)'
                : "INSERT INTO {$quoted} " . self::CACHE_COLUMNS
                    . ' VALUES (:ip, :cc, :cname, :city, :lat, :lon, :tz, 1) '
                    . 'ON DUPLICATE KEY UPDATE `hits` = `hits` + 1, `updated_at` = CURRENT_TIMESTAMP(6)';

            $this->pdo->prepare($sql)->execute([
                ':ip'    => $dto->ipAddress,
                ':cc'    => $dto->countryCode,
                ':cname' => $dto->countryName,
                ':city'  => $dto->cityName,
                ':lat'   => $dto->latitude,
                ':lon'   => $dto->longitude,
                ':tz'    => $dto->timezone,
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @param array<string, mixed> $row */
    private static function hydrateCacheRow(string $ip, array $row): IpLocationDto
    {
        return new IpLocationDto(
            ipAddress:   $ip,
            latitude:    $row['latitude'] !== null ? (float) $row['latitude'] : null,
            longitude:   $row['longitude'] !== null ? (float) $row['longitude'] : null,
            countryName: !empty($row['country_name']) ? (string) $row['country_name'] : null,
            countryCode: !empty($row['country_code']) ? (string) $row['country_code'] : null,
            cityName:    !empty($row['city_name']) ? (string) $row['city_name'] : null,
            timezone:    !empty($row['timezone']) ? (string) $row['timezone'] : null
        );
    }
}
