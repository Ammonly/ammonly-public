<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * GeoPoint Value Object.
 *
 * Encapsulates geographic latitude, longitude, human-readable label, and contextual metadata.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Model
 */
final readonly class GeoPoint
{
    /**
     * GeoPoint constructor.
     *
     * @param float                $latitude  WGS-84 latitude in degrees (-90.0 to +90.0).
     * @param float                $longitude WGS-84 longitude in degrees (-180.0 to +180.0).
     * @param string               $label     Display label or title.
     * @param string               $address   Resolved address string.
     * @param array<string, mixed> $metadata  Arbitrary entity metadata (e.g. record_id, module).
     *
     * @throws InvalidArgumentException When coordinates are outside valid ranges.
     */
    public function __construct(
        public float $latitude,
        public float $longitude,
        public string $label = '',
        public string $address = '',
        public array $metadata = []
    ) {
        if ($latitude < -90.0 || $latitude > 90.0) {
            throw new InvalidArgumentException(
                sprintf('Latitude %.6f out of bounds [-90.0, 90.0].', $latitude)
            );
        }

        if ($longitude < -180.0 || $longitude > 180.0) {
            throw new InvalidArgumentException(
                sprintf('Longitude %.6f out of bounds [-180.0, 180.0].', $longitude)
            );
        }
    }

    /**
     * Formats coordinates into standard "lat, lon" string with 6 decimals.
     */
    public function getCoordinatesFormatted(): string
    {
        return sprintf('%.6f, %.6f', $this->latitude, $this->longitude);
    }

    /**
     * Serializes value object into associative array representation.
     *
     * @return array{
     *     latitude: float,
     *     longitude: float,
     *     label: string,
     *     address: string,
     *     metadata: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'latitude'  => $this->latitude,
            'longitude' => $this->longitude,
            'label'     => $this->label,
            'address'   => $this->address,
            'metadata'  => $this->metadata,
        ];
    }
}
