<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapProviderInterface;

/**
 * Provider adapter for MapTiler Cloud services (Global raster tiles & geocoding).
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\Provider
 */
final class MapTilerMapProvider implements MapProviderInterface
{
    public const string DEFAULT_KEY = '';
    public const string DEFAULT_API_URL = '';
    private const string TILE_LIGHT_PATH = '/maps/streets-v2/{z}/{x}/{y}.png?key=%s';
    private const string TILE_DARK_PATH = '/maps/streets-v2-dark/{z}/{x}/{y}.png?key=%s';
    private const string GEOCODE_PATH = '/geocoding/%s.json?key=%s&limit=%d';

    /**
     * @var callable|null
     */
    private $httpRequester;
    private float $lastLatencyMs = 25.0;

    public function __construct(
        private readonly string $apiKey = self::DEFAULT_KEY,
        ?callable $httpRequester = null,
        private readonly bool $allowPrivateIps = false,
        private readonly string $apiUrl = self::DEFAULT_API_URL
    ) {
        $this->httpRequester = $httpRequester;
    }

    public function getName(): string
    {
        return 'maptiler';
    }

    public function getLabel(): string
    {
        return 'MapTiler Cloud (Global)';
    }

    public function getTileUrlTemplate(bool $darkMode = false): string
    {
        if (!$this->isAvailable()) {
            return '';
        }

        return $darkMode
            ? '/api/v1/maps/tiles/maptiler/dark/{z}/{x}/{y}.png'
            : '/api/v1/maps/tiles/maptiler/light/{z}/{x}/{y}.png';
    }

    public function buildUpstreamTileUrl(int $z, int $x, int $y, bool $darkMode = false): string
    {
        if (!$this->isAvailable()) {
            return '';
        }
        $baseUrl = rtrim(trim($this->apiUrl), '/');
        $tpl = $baseUrl . sprintf($darkMode ? self::TILE_DARK_PATH : self::TILE_LIGHT_PATH, urlencode($this->apiKey));

        return strtr($tpl, ['{z}' => (string) $z, '{x}' => (string) $x, '{y}' => (string) $y]);
    }

    public function fetchTilePng(int $z, int $x, int $y, bool $darkMode = false): ?string
    {
        $url = $this->buildUpstreamTileUrl($z, $x, $y, $darkMode);
        if ($url === '') {
            return null;
        }
        if ($this->httpRequester !== null) {
            $raw = ($this->httpRequester)($url);

            return is_string($raw) && $raw !== '' ? $raw : null;
        }

        return $this->executeBinaryCurlRequest($url);
    }

    public function supportsRegion(float $latitude, float $longitude): bool
    {
        return $latitude >= -90.0 && $latitude <= 90.0 && $longitude >= -180.0 && $longitude <= 180.0;
    }

    public function geocode(string $query, int $limit = 5): array
    {
        $clean = trim($query);
        if ($clean === '' || !$this->isAvailable()) {
            return [];
        }

        $baseUrl = rtrim(trim($this->apiUrl), '/');
        $url = $baseUrl . sprintf(
            self::GEOCODE_PATH,
            rawurlencode($clean),
            urlencode($this->apiKey),
            max(1, min($limit, 20))
        );
        $start = microtime(true);
        $data = $this->requestJson($url);
        $this->lastLatencyMs = (microtime(true) - $start) * 1000.0;

        if (!is_array($data) || empty($data['features']) || !is_array($data['features'])) {
            return [];
        }

        $points = [];
        foreach ($data['features'] as $feature) {
            $coords = $feature['geometry']['coordinates'] ?? null;
            if (!is_array($coords) || count($coords) < 2) {
                continue;
            }
            $points[] = new GeoPoint(
                latitude:  (float) $coords[1],
                longitude: (float) $coords[0],
                label:     (string) ($feature['text'] ?? $feature['place_name'] ?? $clean),
                address:   (string) ($feature['place_name'] ?? ''),
                metadata:  is_array($feature['properties'] ?? null) ? $feature['properties'] : []
            );
        }

        return $points;
    }

    public function reverseGeocode(float $latitude, float $longitude): ?GeoPoint
    {
        if (!$this->isAvailable()) {
            return null;
        }

        $query = sprintf('%.6f,%.6f', $longitude, $latitude);
        $baseUrl = rtrim(trim($this->apiUrl), '/');
        $url = $baseUrl . sprintf(self::GEOCODE_PATH, rawurlencode($query), urlencode($this->apiKey), 1);
        $start = microtime(true);
        $data = $this->requestJson($url);
        $this->lastLatencyMs = (microtime(true) - $start) * 1000.0;

        if (!is_array($data) || empty($data['features'][0]['geometry']['coordinates'])) {
            return null;
        }

        $feature = $data['features'][0];
        $coords = $feature['geometry']['coordinates'];

        return new GeoPoint(
            latitude:  (float) $coords[1],
            longitude: (float) $coords[0],
            label:     (string) ($feature['text'] ?? $feature['place_name'] ?? 'Location'),
            address:   (string) ($feature['place_name'] ?? ''),
            metadata:  is_array($feature['properties'] ?? null) ? $feature['properties'] : []
        );
    }

    public function isAvailable(): bool
    {
        return trim($this->apiKey) !== '' && trim($this->apiUrl) !== '';
    }

    public function getLatencyMs(): float
    {
        return $this->lastLatencyMs;
    }

    private function requestJson(string $url): ?array
    {
        if ($this->httpRequester !== null) {
            $raw = ($this->httpRequester)($url);
            return is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        }

        return $this->executeCurlRequest($url);
    }

    private function executeCurlRequest(string $url): ?array
    {
        if (!function_exists('curl_init') || !SsrfGuard::isUrlSafe($url, $this->allowPrivateIps)) {
            return null;
        }

        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, $this->allowPrivateIps);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: Ammonly-Map-Engine/1.0',
                'Accept: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($ch);
        $decoded = (is_string($response) && trim($response) !== '') ? json_decode($response, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    private function executeBinaryCurlRequest(string $url): ?string
    {
        if (!function_exists('curl_init') || !SsrfGuard::isUrlSafe($url, $this->allowPrivateIps)) {
            return null;
        }
        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, $this->allowPrivateIps);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: Ammonly-Map-Engine/1.0',
                'Accept: image/png,image/*;q=0.8',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);

        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
