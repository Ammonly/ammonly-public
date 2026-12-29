<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Route Step Data Transfer Object.
 *
 * Encapsulates a single turn-by-turn navigation maneuver instruction.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Model
 */
final readonly class RouteStepDto
{
    /**
     * RouteStepDto constructor.
     *
     * @param string $instruction     Human-readable turn-by-turn maneuver description.
     * @param float  $distanceMeters  Step distance in meters.
     * @param float  $durationSeconds Step estimated duration in seconds.
     * @param string $maneuverType    OSRM maneuver type (e.g. turn, depart, arrive).
     */
    public function __construct(
        public string $instruction,
        public float $distanceMeters,
        public float $durationSeconds,
        public string $maneuverType = 'turn'
    ) {
    }

    /**
     * Serializes step to array.
     *
     * @return array{instruction: string, distance_meters: float, duration_seconds: float, maneuver_type: string}
     */
    public function toArray(): array
    {
        return [
            'instruction'      => $this->instruction,
            'distance_meters'  => $this->distanceMeters,
            'duration_seconds' => $this->durationSeconds,
            'maneuver_type'    => $this->maneuverType,
        ];
    }
}
