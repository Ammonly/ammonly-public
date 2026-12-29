<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Model\RouteResultDto;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;

/**
 * Map Routing Application Service.
 *
 * Coordinates turn-by-turn driving route calculations and multi-point travel itineraries.
 *
 * @package App\Modules\Workspace\Desk\Maps\Application\Service
 */
final class MapRoutingService
{
    /**
     * MapRoutingService constructor.
     *
     * @param MapApiClientInterface $client Maps API client.
     */
    public function __construct(
        private readonly MapApiClientInterface $client
    ) {
    }

    /**
     * Calculates driving route between two points.
     *
     * @param GeoPoint $origin      Starting location.
     * @param GeoPoint $destination Target destination location.
     * @return RouteResultDto|null Calculated route geometry and steps or null.
     */
    public function calculateRoute(GeoPoint $origin, GeoPoint $destination): ?RouteResultDto
    {
        return $this->client->calculateRoute($origin, $destination);
    }

    /**
     * Calculates optimal multi-point trip route (TSP).
     *
     * @param array<int, GeoPoint> $points    List of stop points to visit.
     * @param bool                 $roundtrip Whether to return to starting point.
     * @return RouteResultDto|null Calculated optimal trip itinerary or null.
     */
    public function optimizeTrip(array $points, bool $roundtrip = true): ?RouteResultDto
    {
        return $this->client->optimizeTrip($points, $roundtrip);
    }
}
