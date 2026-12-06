<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Map\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Map\Domain\Model\IpLocationDto;
use App\Modules\Map\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Map\Domain\Repository\MaxMindMmdbReaderInterface;
use App\Modules\Map\Infrastructure\GeoIp\MaxMindMmdbReader;
use Exception;
use PDO;

/**
 * Service resolving IP geolocation with SQL persistent cache, MaxMind MMDB, and HTTP fallback.
 *
 * @package App\Modules\Map\Application\Service
 */
final class IpGeolocationService implements IpGeolocationServiceInterface
{
    private const string DEFAULT_FALLBACK_URL = '';
    private const string CACHE_COLUMNS =
        '(`ip_address`, `country_code`, `country_name`, `city_name`, `latitude`, `longitude`, `timezone`, `hits`)';

    /**
     * @var callable|null
     */
    private $httpRequester;

    private string $tablePrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly ?MaxMindMmdbReaderInterface $mmdbReader = null,
        ?callable $httpRequester = null,
        private readonly string $fallbackApiUrl = self::DEFAULT_FALLBACK_URL,
        ?string $tablePrefix = null,
        private readonly bool $enableHttpFallback = false
    ) {
        $this->httpRequester = $httpRequester;
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::crm()->prefix();
    }

    /**
     * {@inheritdoc}
     */
    public function resolveIp(string $ipAddress): ?IpLocationDto
    {
        $cleanIp = trim($ipAddress);
        if ($cleanIp === '') {
            return null;
        }

        if ($this->isPrivateOrLoopback($cleanIp)) {
            return $this->getLocalhostLocation($cleanIp);
        }

        return $this->fetchFromCache($cleanIp) ?? $this->resolveAndCache($cleanIp);
    }

    /**
     * Resolves an IP using strictly local SQL cache and MaxMind MMDB without external HTTP calls.
     */
    public function resolveIpLocalOnly(string $ipAddress, bool $allowLoopbackMock = false): ?IpLocationDto
    {
        $cleanIp = trim($ipAddress);
        if ($cleanIp === '' || ($this->isPrivateOrLoopback($cleanIp) && !$allowLoopbackMock)) {
            return null;
        }
        if ($this->isPrivateOrLoopback($cleanIp)) {
            return $this->getLocalhostLocation($cleanIp);
        }

        $cached = $this->fetchFromCache($cleanIp);
        if ($cached === null) {
            $cached = $this->lookupLocalMmdb($cleanIp)
                ?? ($this->mmdbReader instanceof MaxMindMmdbReader
                    ? $this->mmdbReader->lookupCountryOnly($cleanIp)
                    : null);
            if ($cached !== null) {
                $this->saveToCache($cached);
            }
        }

        return $cached;
    }

    private function resolveAndCache(string $cleanIp): ?IpLocationDto
    {
        $resolved = $this->resolveFromReaderOrApi($cleanIp);
        if ($resolved !== null) {
            $this->saveToCache($resolved);
        }

        return $resolved;
    }

    /**
     * {@inheritdoc}
     */
    public function resolveBulk(array $ipAddresses): array
    {
        $resolved = [];
        $uniqueIps = array_unique(array_filter(array_map('trim', $ipAddresses)));

        $cached = $this->fetchManyFromCache(array_values(array_filter(
            $uniqueIps,
            fn (string $ip): bool => !$this->isPrivateOrLoopback($ip)
        )));
        foreach ($uniqueIps as $ip) {
            $loc = $cached[$ip] ?? ($this->isPrivateOrLoopback($ip)
                ? $this->getLocalhostLocation($ip)
                : $this->resolveAndCache($ip));
            if ($loc !== null) {
                $resolved[$ip] = $loc;
            }
        }

        return $resolved;
    }

    /**
     * Reads every cached location of the batch with one SELECT and one hit-counter UPDATE.
     *
     * @param list<string> $ips
     * @return array<string, IpLocationDto>
     */
    private function fetchManyFromCache(array $ips): array
    {
        $found = [];
        if ($this->pdo === null || $ips === []) {
            return $found;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($this->getCacheTable());
            $marks = implode(', ', array_fill(0, count($ips), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT ip_address, country_code, country_name, city_name, latitude, longitude, timezone '
                . "FROM {$quoted} WHERE `ip_address` IN ({$marks})"
            );
            $stmt->execute($ips);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[(string) $row['ip_address']] = self::hydrateCacheRow((string) $row['ip_address'], $row);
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

    /**
     * Checks if IP is loopback, private or local.
     */
    private function isPrivateOrLoopback(string $ip): bool
    {
        return !filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
    }

    /**
     * Returns standard mock location for localhost/LAN testing.
     */
    private function getLocalhostLocation(string $ip): IpLocationDto
    {
        return new IpLocationDto(
            ipAddress:   $ip,
            latitude:    52.2297,
            longitude:   21.0122,
            countryName: 'Poland (Localhost)',
            countryCode: 'PL',
            cityName:    'Warsaw (Local)',
            timezone:    'Europe/Warsaw'
        );
    }

    /**
     * Attempts to resolve IP from local MaxMind MMDB reader or external HTTP API.
     */
    private function resolveFromReaderOrApi(string $ip): ?IpLocationDto
    {
        $local = $this->lookupLocalMmdb($ip);
        if ($local !== null) {
            return $local;
        }

        $allowHttp = $this->enableHttpFallback || $this->httpRequester !== null;
        if ($allowHttp && ($this->fallbackApiUrl !== '' || $this->httpRequester !== null)) {
            return $this->resolveFromHttpFallback($ip);
        }

        return null;
    }

    private function lookupLocalMmdb(string $ip): ?IpLocationDto
    {
        if ($this->mmdbReader === null || !$this->mmdbReader->isAvailable()) {
            return null;
        }

        try {
            return $this->mmdbReader->lookup($ip);
        } catch (Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /**
     * Fallback to free HTTP Geolocation API.
     */
    private function resolveFromHttpFallback(string $ip): ?IpLocationDto
    {
        $pattern = $this->fallbackApiUrl !== '' ? $this->fallbackApiUrl : '%s';
        $url = sprintf($pattern, urlencode($ip));

        try {
            $data = $this->requestHttpJsonData($url);
            if (!is_array($data) || ($data['status'] ?? '') !== 'success') {
                return null;
            }

            return new IpLocationDto(
                ipAddress:   $ip,
                latitude:    (float) ($data['lat'] ?? 0.0),
                longitude:   (float) ($data['lon'] ?? 0.0),
                countryName: (string) ($data['country'] ?? '') ?: null,
                countryCode: (string) ($data['countryCode'] ?? '') ?: null,
                cityName:    (string) ($data['city'] ?? '') ?: null,
                timezone:    (string) ($data['timezone'] ?? '') ?: null
            );
        } catch (Exception $e) {
            error_log('IpGeolocationService: Geo lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    private function requestHttpJsonData(string $url): ?array
    {
        if ($this->httpRequester !== null) {
            if (!SsrfGuard::isUrlSafe($url, false)) {
                return null;
            }
            $responseBody = ($this->httpRequester)($url);
        } else {
            $responseBody = $this->executeSafeCurlGet($url);
        }

        if (!is_string($responseBody) || trim($responseBody) === '') {
            return null;
        }

        $decoded = json_decode($responseBody, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function executeSafeCurlGet(string $url): ?string
    {
        if (!function_exists('curl_init') || !\App\Core\Security\Http\SsrfGuard::isUrlSafe($url, false)) {
            return null;
        }

        try {
            $pinned = \App\Core\Security\Http\SsrfGuard::buildPinnedCurlOptions($url, false);
            $ch = curl_init($url);
        } catch (\InvalidArgumentException) {
            $pinned = null;
            $ch = false;
        }

        if ($pinned === null || $ch === false) {
            return null;
        }
        curl_setopt_array($ch, $pinned + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: Ammonly-GeoEngine/1.0'],
        ]);
        $res = curl_exec($ch);

        return is_string($res) ? $res : null;
    }

    /**
     * Looks up IP location in the persistent cache table.
     */
    private function fetchFromCache(string $ip): ?IpLocationDto
    {
        return $this->fetchManyFromCache([$ip])[$ip] ?? null;
    }

    /**
     * Persists resolved IP geolocation to SQL database cache.
     */
    private function saveToCache(IpLocationDto $dto): void
    {
        if ($this->pdo === null) {
            return;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($this->getCacheTable());
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $sql = "INSERT OR REPLACE INTO {$quoted} "
                    . self::CACHE_COLUMNS . ' '
                    . 'VALUES (:ip, :cc, :cname, :city, :lat, :lon, :tz, 1)';
            } else {
                $sql = "INSERT INTO {$quoted} "
                    . self::CACHE_COLUMNS . ' '
                    . 'VALUES (:ip, :cc, :cname, :city, :lat, :lon, :tz, 1) '
                    . 'ON DUPLICATE KEY UPDATE `hits` = `hits` + 1, `updated_at` = CURRENT_TIMESTAMP(6)';
            }

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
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

    private function getCacheTable(): string
    {
        return $this->tablePrefix . 'core_ip_geo_cache';
    }
}
