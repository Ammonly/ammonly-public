<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;

/**
 * Validates geographic coordinates and builds GPX 1.1 route XML payloads with strict waypoint bounds.
 */
final readonly class MapGpxExportService
{
    public const int MAX_WAYPOINTS = 50;

    public function isValidCoordinate(float $lat, float $lon): bool
    {
        return is_finite($lat) && is_finite($lon)
            && $lat >= -90.0 && $lat <= 90.0
            && $lon >= -180.0 && $lon <= 180.0;
    }

    /** @return list<GeoPoint> */
    public function parseTripGeoPoints(string $pointsStr): array
    {
        $pairs = $this->parseCoordinatePairs($pointsStr);
        if (count($pairs) < 2) {
            return [];
        }

        return array_map(
            static fn(array $pt): GeoPoint => new GeoPoint(latitude: $pt['lat'], longitude: $pt['lon']),
            $pairs
        );
    }

    /** @return list<array{lat: float, lon: float}> */
    public function parseCoordinatePairs(string $pointsStr): array
    {
        $points = [];
        foreach (array_filter(explode(';', $pointsStr)) as $part) {
            $coords = explode(',', trim($part));
            if (count($coords) < 2 || !is_numeric(trim($coords[0])) || !is_numeric(trim($coords[1]))) {
                continue;
            }
            $lat = (float) trim($coords[0]);
            $lon = (float) trim($coords[1]);
            if ($this->isValidCoordinate($lat, $lon)) {
                $points[] = ['lat' => $lat, 'lon' => $lon];
                if (count($points) >= self::MAX_WAYPOINTS) {
                    break;
                }
            }
        }

        return $points;
    }

    /** @param list<array{lat: float, lon: float}> $points */
    public function buildGpxXml(string $routeName, array $points): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $safeName = htmlspecialchars($routeName, ENT_XML1, 'UTF-8');
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<gpx version=\"1.1\" creator=\"Ammonly OSM Platform\" "
            . "xmlns=\"http://www.topografix.com/GPX/1/1\">\n"
            . "  <metadata>\n    <name>{$safeName}</name>\n    <time>{$now}</time>\n  </metadata>\n"
            . "  <rte>\n    <name>{$safeName}</name>\n";
        foreach ($points as $index => $pt) {
            $xml .= sprintf(
                "    <rtept lat=\"%.6f\" lon=\"%.6f\"><name>Stop %d</name></rtept>\n",
                $pt['lat'],
                $pt['lon'],
                $index + 1
            );
        }

        return $xml . "  </rte>\n</gpx>\n";
    }
}
