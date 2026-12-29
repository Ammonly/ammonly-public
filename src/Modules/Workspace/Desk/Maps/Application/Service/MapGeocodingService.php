<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Client\AmmonlyMapApiClient;

/**
 * Map Geocoding Application Service.
 *
 * Coordinates worldwide address-to-coordinates and coordinates-to-address resolution.
 *
 * @package App\Modules\Workspace\Desk\Maps\Application\Service
 */
final class MapGeocodingService
{
    /**
     * MapGeocodingService constructor.
     *
     * @param MapApiClientInterface $client Maps API client.
     */
    public function __construct(
        private readonly MapApiClientInterface $client
    ) {
    }

    /**
     * Returns whether external geocoding integration is currently enabled and configured.
     */
    public function isEnabled(): bool
    {
        if ($this->client instanceof AmmonlyMapApiClient) {
            return $this->client->isGeocodingEnabled();
        }

        return trim($this->client->getApiUrl()) !== '';
    }

    /**
     * Resolves a free-form address or city query into coordinate points.
     *
     * @param string      $query       Address or city query text.
     * @param int         $limit       Maximum candidates to return.
     * @param string|null $countryCode Optional ISO 3166-1 alpha-2 country code or country name.
     * @param string|null $language    Optional preferred response language (e.g. 'pl', 'en').
     * @return array<int, GeoPoint> Found points.
     */
    public function searchAddress(
        string $query,
        int $limit = 5,
        ?string $countryCode = null,
        ?string $language = null
    ): array {
        if ($countryCode === null && $language === null) {
            return $this->client->geocode($query, $limit);
        }

        return $this->client->geocode($query, $limit, $countryCode, $language);
    }

    /**
     * Resolves latitude and longitude into address structure.
     *
     * @param float $latitude  WGS-84 latitude.
     * @param float $longitude WGS-84 longitude.
     * @return GeoPoint|null Resolved point or null.
     */
    public function getAddressFromCoordinates(float $latitude, float $longitude): ?GeoPoint
    {
        return $this->client->reverseGeocode($latitude, $longitude);
    }

    /**
     * Resolves coordinates for structured company/contact/unit address fields.
     *
     * @param string $street     Street name and number.
     * @param string $postalCode Zip / postal code.
     * @param string $city       City / town.
     * @param string $country    Country name or ISO code (optional, empty = worldwide).
     * @return GeoPoint|null First matching point or null.
     */
    public function geocodeAddressComponents(
        string $street,
        string $postalCode,
        string $city,
        string $country = ''
    ): ?GeoPoint {
        $parts = array_filter(
            [$street, $postalCode, $city, $country],
            static fn(string $p): bool => trim($p) !== ''
        );

        if ($parts === []) {
            return null;
        }

        $query = implode(', ', $parts);
        $results = $this->client->geocode($query, 1);

        return $results[0] ?? null;
    }
}
