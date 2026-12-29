<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;

/**
 * Interface contract for third-party or local map tile and geocoding providers.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Repository
 */
interface MapProviderInterface
{
    /**
     * Unique identifier name for provider (e.g. "ammonly_local", "maptiler", "osm_public").
     */
    public function getName(): string;

    /**
     * Human-friendly label of the provider.
     */
    public function getLabel(): string;

    /**
     * URL template for raster tiles.
     *
     * @param bool $darkMode Whether to return dark theme tile URL.
     */
    public function getTileUrlTemplate(bool $darkMode = false): string;

    /**
     * Checks if coordinates fall within this provider's primary high-detail coverage.
     *
     * @param float $latitude  WGS-84 latitude.
     * @param float $longitude WGS-84 longitude.
     */
    public function supportsRegion(float $latitude, float $longitude): bool;

    /**
     * Executes forward geocoding query.
     *
     * @param string $query Address search query.
     * @param int    $limit Max candidates.
     * @return array<int, GeoPoint>
     */
    public function geocode(string $query, int $limit = 5): array;

    /**
     * Executes reverse geocoding from latitude and longitude.
     *
     * @param float $latitude  WGS-84 latitude.
     * @param float $longitude WGS-84 longitude.
     */
    public function reverseGeocode(float $latitude, float $longitude): ?GeoPoint;

    /**
     * Returns true if provider is configured with valid credentials/endpoints and active.
     */
    public function isAvailable(): bool;

    /**
     * Returns last measured or estimated response latency in milliseconds.
     */
    public function getLatencyMs(): float;
}
