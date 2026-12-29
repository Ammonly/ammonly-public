<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Route Result Data Transfer Object.
 *
 * Encapsulates full driving route calculation output, including GeoJSON geometry,
 * total distance, duration, and turn-by-turn steps.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Model
 */
final readonly class RouteResultDto
{
    /**
     * RouteResultDto constructor.
     *
     * @param float                  $distanceMeters  Total path distance in meters.
     * @param float                  $durationSeconds Total expected travel duration in seconds.
     * @param array<string, mixed>   $geometryGeoJson GeoJSON LineString geometry array.
     * @param array<int, RouteStepDto> $steps           Ordered list of navigation steps.
     * @param string                 $summary         Route summary description (e.g. via S7).
     */
    public function __construct(
        public float $distanceMeters,
        public float $durationSeconds,
        public array $geometryGeoJson,
        public array $steps = [],
        public string $summary = '',
        public array $waypoints = []
    ) {
    }

    /**
     * Returns total route distance in kilometers, rounded to 1 decimal.
     */
    public function getDistanceKm(): float
    {
        return round($this->distanceMeters / 1000.0, 1);
    }

    /**
     * Returns total route travel time in minutes.
     */
    public function getDurationMinutes(): int
    {
        return (int) round($this->durationSeconds / 60.0);
    }

    /**
     * Serializes result into associative array.
     *
     * @return array{
     *     distance_km: float,
     *     distance_meters: float,
     *     duration_minutes: int,
     *     duration_seconds: float,
     *     summary: string,
     *     geometry: array<string, mixed>,
     *     steps: array<int, array{
     *         instruction: string,
     *         distance_meters: float,
     *         duration_seconds: float,
     *         maneuver_type: string
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'distance_km'      => $this->getDistanceKm(),
            'distance_meters'  => $this->distanceMeters,
            'duration_minutes' => $this->getDurationMinutes(),
            'duration_seconds' => $this->durationSeconds,
            'summary'          => $this->summary,
            'geometry'         => $this->geometryGeoJson,
            'steps'            => array_map(static fn(RouteStepDto $s): array => $s->toArray(), $this->steps),
            'waypoints'        => $this->waypoints,
        ];
    }
}
