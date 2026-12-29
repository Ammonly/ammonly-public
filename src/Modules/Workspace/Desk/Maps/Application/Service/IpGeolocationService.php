<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeoCacheRepositoryInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MaxMindMmdbReaderInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp\MaxMindMmdbReader;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Repository\SqlIpGeoCacheRepository;
use Exception;
use PDO;

/**
 * Service resolving IP geolocation with SQL persistent cache, MaxMind MMDB, and HTTP fallback.
 *
 * @package App\Modules\Workspace\Desk\Maps\Application\Service
 */
final class IpGeolocationService implements IpGeolocationServiceInterface
{
    private const string DEFAULT_FALLBACK_URL = '';

    /** @var callable|null */
    private $httpRequester;

    private readonly IpGeoCacheRepositoryInterface $cacheRepository;

    public function __construct(
        PDO|IpGeoCacheRepositoryInterface|null $pdo = null,
        private readonly ?MaxMindMmdbReaderInterface $mmdbReader = null,
        ?callable $httpRequester = null,
        private readonly string $fallbackApiUrl = self::DEFAULT_FALLBACK_URL,
        ?string $tablePrefix = null,
        private readonly bool $enableHttpFallback = false
    ) {
        $this->httpRequester = $httpRequester;
        $this->cacheRepository = $pdo instanceof IpGeoCacheRepositoryInterface
            ? $pdo
            : new SqlIpGeoCacheRepository($pdo, $tablePrefix);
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
     * @param list<string> $ips
     * @return array<string, IpLocationDto>
     */
    private function fetchManyFromCache(array $ips): array
    {
        return $this->cacheRepository->findManyAndIncrementHits($ips);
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
            latitude:    0.0,
            longitude:   0.0,
            countryName: 'Local Network',
            countryCode: null,
            cityName:    'Localhost',
            timezone:    'UTC'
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

    private function saveToCache(IpLocationDto $dto): void
    {
        $this->cacheRepository->upsertLocation($dto);
    }
}
