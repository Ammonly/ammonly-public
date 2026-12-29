<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Model\RouteResultDto;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;
use Exception;
use PDO;

/**
 * Ammonly Maps Engine HTTP Client Implementation.
 *
 * Communicates with Nominatim/Photon/OSRM endpoints with optional country and language scoping.
 */
final class AmmonlyMapApiClient implements MapApiClientInterface
{
    private const array COUNTRY_NAME_TO_ISO = [
        'polska' => 'pl', 'poland' => 'pl', 'niemcy' => 'de', 'germany' => 'de', 'deutschland' => 'de',
        'czechy' => 'cz', 'czechia' => 'cz', 'czech republic' => 'cz', 'slowacja' => 'sk', 'slovakia' => 'sk',
        'ukraina' => 'ua', 'ukraine' => 'ua', 'litwa' => 'lt', 'lithuania' => 'lt', 'wielka brytania' => 'gb',
        'united kingdom' => 'gb', 'uk' => 'gb', 'great britain' => 'gb', 'stany zjednoczone' => 'us',
        'united states' => 'us', 'usa' => 'us', 'francja' => 'fr', 'france' => 'fr', 'hiszpania' => 'es',
        'spain' => 'es', 'wlochy' => 'it', 'italy' => 'it', 'holandia' => 'nl', 'niderlandy' => 'nl',
        'netherlands' => 'nl', 'belgia' => 'be', 'belgium' => 'be', 'austria' => 'at', 'szwajcaria' => 'ch',
        'switzerland' => 'ch', 'szwecja' => 'se', 'sweden' => 'se', 'norwegia' => 'no', 'norway' => 'no',
        'dania' => 'dk', 'denmark' => 'dk', 'kanada' => 'ca', 'canada' => 'ca',
    ];

    private string $apiUrl;
    private string $apiKey;
    /** @var (callable(string): mixed)|null */
    private mixed $httpRequester;
    private readonly MapGeocodeCache $cache;
    private readonly MapRouteParser $routeParser;

    public function __construct(
        string $apiUrl,
        string $apiKey,
        ?callable $httpRequester = null,
        private readonly ?PDO $pdo = null,
        ?MapGeocodeCache $cache = null,
        ?MapRouteParser $routeParser = null,
        private readonly bool $allowPrivateIps = false,
        private readonly string $defaultCountryCodes = '',
        private readonly string $defaultLanguage = '',
        private readonly bool $geocodingEnabled = true,
        private readonly string $geocodingUrl = ''
    ) {
        $this->apiUrl = rtrim($apiUrl, '/');
        $this->apiKey = trim($apiKey);
        $this->httpRequester = $httpRequester;
        $this->cache = $cache ?? new MapGeocodeCache();
        $this->routeParser = $routeParser ?? new MapRouteParser();
    }

    public function isGeocodingEnabled(): bool
    {
        $base = rtrim($this->geocodingUrl !== '' ? $this->geocodingUrl : $this->apiUrl, '/');
        return $this->geocodingEnabled && $base !== '' && !str_contains($base, '{z}');
    }

    /** {@inheritdoc} */
    public function geocode(
        string $query,
        int $limit = 5,
        ?string $countryCode = null,
        ?string $language = null
    ): array {
        $trimmed = trim($query);
        if ($trimmed === '' || !$this->isGeocodingEnabled()) {
            return [];
        }

        $countries = $this->resolveCountryCodes($countryCode ?? $this->defaultCountryCodes);
        $lang = $this->normalizeLanguage($language ?? $this->defaultLanguage);

        $points = $this->queryNominatim($trimmed, $limit, $countries, $lang);
        if ($points === []) {
            $stripped = $this->stripStreetPrefix($trimmed);
            if ($stripped !== $trimmed && $stripped !== '') {
                $points = $this->queryNominatim($stripped, $limit, $countries, $lang);
            }
        }

        return $points;
    }

    /** Resolves country names or ISO codes into comma-separated lowercase ISO 3166-1 alpha-2 codes. */
    public function resolveCountryCodes(string $input): string
    {
        $clean = mb_strtolower(trim($input));
        if ($clean === '') {
            return '';
        }

        if (isset(self::COUNTRY_NAME_TO_ISO[$clean])) {
            return self::COUNTRY_NAME_TO_ISO[$clean];
        }

        $parts = array_filter(array_map('trim', explode(',', $clean)));
        $codes = [];
        foreach ($parts as $part) {
            if (isset(self::COUNTRY_NAME_TO_ISO[$part])) {
                $codes[] = self::COUNTRY_NAME_TO_ISO[$part];
            } elseif (preg_match('/^[a-z]{2}$/', $part) === 1) {
                $codes[] = $part;
            }
        }

        return implode(',', array_unique($codes));
    }

    /** @return array<int, GeoPoint> */
    private function queryNominatim(
        string $query,
        int $limit,
        string $countryCodes = '',
        string $language = ''
    ): array {
        $cacheKey = $this->buildCacheKey($query, $countryCodes, $language);
        if ($this->pdo !== null) {
            $cached = $this->cache->fetch($this->pdo, $cacheKey);
            if ($cached !== null) {
                return [$cached];
            }
        }

        $url = $this->buildNominatimSearchUrl($query, $limit, $countryCodes, $language);
        $data = $this->requestJson($url);
        if (!is_array($data)) {
            return [];
        }

        $points = $this->parseNominatimCandidates($data, $query);
        if ($points !== [] && $this->pdo !== null) {
            $this->cache->save($this->pdo, $cacheKey, $points[0]);
        }

        return $points;
    }

    private function buildNominatimSearchUrl(
        string $query,
        int $limit,
        string $countryCodes,
        string $language
    ): string {
        $base = rtrim($this->geocodingUrl !== '' ? $this->geocodingUrl : $this->apiUrl, '/');
        $endpoint = str_ends_with($base, '/search') ? $base : $base . '/search';
        $url = sprintf(
            '%s?format=json&q=%s&limit=%d&addressdetails=1',
            $endpoint,
            rawurlencode($query),
            max(1, min($limit, 20))
        );
        if ($countryCodes !== '') {
            $url .= '&countrycodes=' . rawurlencode($countryCodes);
        }
        if ($language !== '') {
            $url .= '&accept-language=' . rawurlencode($language);
        }
        return $url;
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int, GeoPoint>
     */
    private function parseNominatimCandidates(array $data, string $fallbackLabel): array
    {
        $points = [];
        foreach ($data as $item) {
            if (!is_array($item) || !isset($item['lat'], $item['lon'])) {
                continue;
            }
            $points[] = new GeoPoint(
                latitude: (float) $item['lat'],
                longitude: (float) $item['lon'],
                label: (string) ($item['name'] ?? $item['display_name'] ?? $fallbackLabel),
                address: (string) ($item['display_name'] ?? ''),
                metadata: is_array($item['address'] ?? null) ? $item['address'] : []
            );
        }

        return $points;
    }

    private function stripStreetPrefix(string $query): string
    {
        $pattern = '/^(ul\.|ulica|al\.|aleja|pl\.|plac|os\.|osiedle|st\.|street|ave\.|avenue|'
            . 'str\.|strasse|rue|via|calle)\s+/iu';

        return trim((string) preg_replace($pattern, '', $query));
    }

    private function normalizeLanguage(string $language): string
    {
        $clean = strtolower(trim($language));

        return preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $clean) === 1 ? $clean : '';
    }

    private function buildCacheKey(string $query, string $countryCodes, string $language): string
    {
        return ($countryCodes === '' && $language === '')
            ? $query
            : sprintf('%s|%s|%s', $query, $countryCodes, $language);
    }

    /** {@inheritdoc} */
    public function reverseGeocode(float $latitude, float $longitude): ?GeoPoint
    {
        if (!$this->isGeocodingEnabled()) {
            return null;
        }
        $base = rtrim($this->geocodingUrl !== '' ? $this->geocodingUrl : $this->apiUrl, '/');
        $endpoint = str_ends_with($base, '/reverse') ? $base : $base . '/reverse';
        $url = sprintf('%s?format=json&lat=%.6f&lon=%.6f&addressdetails=1', $endpoint, $latitude, $longitude);

        $item = $this->requestJson($url);
        if (!is_array($item) || !isset($item['lat'], $item['lon'])) {
            return null;
        }

        return new GeoPoint(
            latitude: (float) $item['lat'],
            longitude: (float) $item['lon'],
            label: (string) ($item['name'] ?? ($item['address']['road'] ?? 'Location')),
            address: (string) ($item['display_name'] ?? ''),
            metadata: is_array($item['address'] ?? null) ? $item['address'] : []
        );
    }

    /** {@inheritdoc} */
    public function calculateRoute(GeoPoint $origin, GeoPoint $destination): ?RouteResultDto
    {
        if ($this->apiUrl === '' || str_contains($this->apiUrl, '{z}')) {
            return null;
        }

        $url = sprintf(
            '%s/route/v1/driving/%.6f,%.6f;%.6f,%.6f?overview=full&geometries=geojson&steps=true',
            $this->apiUrl,
            $origin->longitude,
            $origin->latitude,
            $destination->longitude,
            $destination->latitude
        );

        return $this->routeParser->parseRouteResponse($this->requestJson($url));
    }

    /** {@inheritdoc} */
    public function optimizeTrip(array $points, bool $roundtrip = true): ?RouteResultDto
    {
        if ($this->apiUrl === '' || str_contains($this->apiUrl, '{z}') || count($points) < 2) {
            return null;
        }

        $coords = array_map(
            static fn(GeoPoint $p): string => sprintf('%.6f,%.6f', $p->longitude, $p->latitude),
            $points
        );
        $url = sprintf(
            '%s/trip/v1/driving/%s?overview=full&geometries=geojson&steps=true&roundtrip=%s',
            $this->apiUrl,
            implode(';', $coords),
            $roundtrip ? 'true' : 'false'
        );

        return $this->routeParser->parseTripResponse($this->requestJson($url));
    }

    /** {@inheritdoc} */
    public function getTileUrlTemplate(): string
    {
        if ($this->apiUrl === '') {
            return '';
        }

        return $this->apiKey !== ''
            ? '/api/v1/maps/tiles/ammonly_local/light/{z}/{x}/{y}.png'
            : sprintf('%s/tile/{z}/{x}/{y}.png', $this->apiUrl);
    }

    /** {@inheritdoc} */
    public function getDarkTileUrlTemplate(): string
    {
        if ($this->apiUrl === '') {
            return '';
        }

        return $this->apiKey !== ''
            ? '/api/v1/maps/tiles/ammonly_local/dark/{z}/{x}/{y}.png'
            : sprintf('%s/tile-dark/{z}/{x}/{y}.png', $this->apiUrl);
    }

    public function buildUpstreamTileUrl(int $z, int $x, int $y, bool $darkMode = false): string
    {
        if ($this->apiUrl === '') {
            return '';
        }
        $segment = $darkMode ? 'tile-dark' : 'tile';
        $base = sprintf('%s/%s/%d/%d/%d.png', $this->apiUrl, $segment, $z, $x, $y);

        return $this->apiKey !== '' ? $base . '?key=' . urlencode($this->apiKey) : $base;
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

        $payload = null;
        try {
            $payload = $this->fetchHttpPayload($url, 'image/png,image/*;q=0.8');
        } catch (Exception $e) {
            error_log('Map tile fetch failed: ' . $e->getMessage());
        }

        return $payload;
    }

    public function getApiUrl(): string
    {
        return $this->apiUrl;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    private function requestJson(string $url): mixed
    {
        return $this->httpRequester !== null ? ($this->httpRequester)($url) : $this->executeHttpRequest($url);
    }

    private function executeHttpRequest(string $url): mixed
    {
        try {
            $raw = $this->fetchHttpPayload($url);
            return is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        } catch (Exception $e) {
            error_log('HTTP request execution failed: ' . $e->getMessage());
            return null;
        }
    }

    private function fetchHttpPayload(string $url, string $accept = 'application/json'): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $pinnedOpts = SsrfGuard::buildPinnedCurlOptions($url, $this->allowPrivateIps);
        $safeApiKey = (string) preg_replace('/[\r\n\0]+/', '', $this->apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, $pinnedOpts + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                "X-API-Key: {$safeApiKey}",
                'User-Agent: Ammonly-Maps-Client/1.0',
                "Accept: {$accept}",
            ],
            CURLOPT_ENCODING       => '',
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);

        return is_string($raw) ? $raw : null;
    }
}
