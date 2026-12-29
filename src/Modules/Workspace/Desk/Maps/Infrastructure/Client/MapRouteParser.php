<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\RouteResultDto;
use App\Modules\Workspace\Desk\Maps\Domain\Model\RouteStepDto;

/**
 * Parses routing and trip optimization responses from OSRM map service.
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\Client
 */
final readonly class MapRouteParser
{
    /**
     * Parses standard point-to-point route response.
     */
    public function parseRouteResponse(mixed $data): ?RouteResultDto
    {
        if (!is_array($data) || ($data['code'] ?? '') !== 'Ok' || empty($data['routes'][0])) {
            return null;
        }

        $route = $data['routes'][0];
        $distance = (float) ($route['distance'] ?? 0.0);
        $duration = (float) ($route['duration'] ?? 0.0);
        $geometry = is_array($route['geometry'] ?? null) ? $route['geometry'] : [];
        $rawSteps = is_array($route['legs'][0]['steps'] ?? null) ? $route['legs'][0]['steps'] : [];

        return new RouteResultDto(
            distanceMeters: $distance,
            durationSeconds: $duration,
            geometryGeoJson: $geometry,
            steps: $this->parseSteps($rawSteps),
            summary: (string) ($route['summary'] ?? '')
        );
    }

    /**
     * Parses multi-point optimized trip response.
     */
    public function parseTripResponse(mixed $data): ?RouteResultDto
    {
        if (!is_array($data) || ($data['code'] ?? '') !== 'Ok' || empty($data['trips'][0])) {
            return null;
        }

        $trip = $data['trips'][0];
        $distance = (float) ($trip['distance'] ?? 0.0);
        $duration = (float) ($trip['duration'] ?? 0.0);
        $geometry = is_array($trip['geometry'] ?? null) ? $trip['geometry'] : [];
        $legs = is_array($trip['legs'] ?? null) ? $trip['legs'] : [];
        $waypoints = is_array($data['waypoints'] ?? null) ? $data['waypoints'] : [];

        return new RouteResultDto(
            distanceMeters: $distance,
            durationSeconds: $duration,
            geometryGeoJson: $geometry,
            steps: $this->extractTripSteps($legs),
            summary: (string) ($trip['summary'] ?? ''),
            waypoints: $waypoints
        );
    }

    /**
     * @param array<int, mixed> $legs
     * @return list<RouteStepDto>
     */
    public function extractTripSteps(array $legs): array
    {
        $steps = [];
        foreach ($legs as $leg) {
            if (is_array($leg) && !empty($leg['steps']) && is_array($leg['steps'])) {
                $parsedSteps = $this->parseSteps($leg['steps']);
                if ($parsedSteps !== []) {
                    array_push($steps, ...$parsedSteps);
                }
            }
        }
        return $steps;
    }

    /**
     * @param array<int, mixed> $rawSteps
     * @return list<RouteStepDto>
     */
    public function parseSteps(array $rawSteps): array
    {
        $steps = [];
        foreach ($rawSteps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $steps[] = $this->createRouteStep($step);
        }
        return $steps;
    }

    /**
     * @param array<string, mixed> $step
     */
    public function createRouteStep(array $step): RouteStepDto
    {
        $maneuver = is_array($step['maneuver'] ?? null) ? $step['maneuver'] : [];
        $type = (string) ($maneuver['type'] ?? 'turn');
        $name = (string) ($step['name'] ?? '');
        $instruction = trim($type . ($name !== '' ? ' on ' . $name : ''));

        return new RouteStepDto(
            instruction: $instruction !== '' ? $instruction : 'Continue',
            distanceMeters: (float) ($step['distance'] ?? 0.0),
            durationSeconds: (float) ($step['duration'] ?? 0.0),
            maneuverType: $type
        );
    }
}
