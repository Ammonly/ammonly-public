<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Data Transfer Object representing geolocated IP address coordinates and location metadata.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Model
 */
final readonly class IpLocationDto
{
    /**
     * @param string      $ipAddress   Resolved IPv4 or IPv6 address.
     * @param float|null  $latitude    WGS-84 latitude coordinate (null for country-only GeoIP databases).
     * @param float|null  $longitude   WGS-84 longitude coordinate (null for country-only GeoIP databases).
     * @param string|null $countryCode ISO 3166-1 alpha-2 country code (e.g. "PL", "DE", "US").
     * @param string|null $countryName Human-readable country name.
     * @param string|null $cityName    City or locality name.
     * @param string|null $timezone    IANA timezone identifier (e.g. "UTC").
     */
    public function __construct(
        public string $ipAddress,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?string $countryCode = null,
        public ?string $countryName = null,
        public ?string $cityName = null,
        public ?string $timezone = null,
    ) {
    }

    /**
     * Converts DTO to array representation for JSON API responses.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ip_address'   => $this->ipAddress,
            'latitude'     => $this->latitude,
            'longitude'    => $this->longitude,
            'country_code' => $this->countryCode,
            'country_name' => $this->countryName,
            'city_name'    => $this->cityName,
            'timezone'     => $this->timezone,
        ];
    }
}
