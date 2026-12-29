<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Model\RouteResultDto;

/**
 * Map API Client Interface.
 *
 * Contract for interacting with the Ammonly Maps Engine (tiles, geocoding, reverse geocoding, routing).
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Repository
 */
interface MapApiClientInterface
{
    /**
     * Geocodes an address or query string into matching GeoPoint candidates.
     *
     * @param string      $query       Address or city search query (e.g. "New York Broadway 1").
     * @param int         $limit       Maximum candidate count.
     * @param string|null $countryCode Optional ISO 3166-1 alpha-2 country filter or country name.
     * @param string|null $language    Optional preferred response language code (e.g. "pl", "en").
     * @return array<int, GeoPoint> Found points ordered by relevance.
     */
    public function geocode(
        string $query,
        int $limit = 5,
        ?string $countryCode = null,
        ?string $language = null
    ): array;

    /**
     * Reverse geocodes coordinates into an address GeoPoint.
     *
     * @param float $latitude  WGS-84 latitude.
     * @param float $longitude WGS-84 longitude.
     * @return GeoPoint|null Resolved point with address metadata or null on failure.
     */
    public function reverseGeocode(float $latitude, float $longitude): ?GeoPoint;

    /**
     * Calculates driving route between origin and destination points.
     *
     * @param GeoPoint $origin      Start coordinate point.
     * @param GeoPoint $destination End coordinate point.
     * @return RouteResultDto|null Calculated route or null when no path exists.
     */
    public function calculateRoute(GeoPoint $origin, GeoPoint $destination): ?RouteResultDto;

    /**
     * Returns tile URL template with injected API key.
     *
     * @return string URL template (e.g. "https://map.example.com/tile/{z}/{x}/{y}.png?key=...").
     */
    public function getTileUrlTemplate(): string;

    /**
     * Returns native Dark Mode tile URL template with injected API key.
     *
     * @return string URL template (e.g. "https://map.example.com/tile-dark/{z}/{x}/{y}.png?key=...").
     */
    public function getDarkTileUrlTemplate(): string;

    /**
     * Calculates optimal multi-point trip route (TSP - Travelling Salesperson Problem).
     *
     * @param array<int, GeoPoint> $points    Stop points to visit (minimum 2 points).
     * @param bool                 $roundtrip Whether route should return to start point (default true).
     * @return RouteResultDto|null Calculated optimal itinerary or null on error.
     */
    public function optimizeTrip(array $points, bool $roundtrip = true): ?RouteResultDto;

    /**
     * Returns configured API base URL.
     */
    public function getApiUrl(): string;

    /**
     * Returns configured API key.
     */
    public function getApiKey(): string;
}
