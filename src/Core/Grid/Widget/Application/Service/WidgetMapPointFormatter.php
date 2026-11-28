<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Formats map coordinates, addresses, and centers into widget point payloads.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetMapPointFormatter
{
    public const float POLAND_LAT = 52.0693;
    public const float POLAND_LNG = 19.4803;
    public const int DEFAULT_ZOOM = 6;

    /**
     * Formats raw SQL rows into typed map point objects with address and center calculations.
     *
     * @param list<array<string, mixed>> $rows       Raw database rows.
     * @param string                     $moduleName Source module machine name.
     * @param string                     $routeUrl   Base URL route.
     * @param array<string, mixed>       $params     Widget parameters.
     * @return array{
     *     points: list<array<string, mixed>>,
     *     center: array{latitude: float, longitude: float},
     *     zoom: int,
     *     total_count: int,
     *     module_name: string
     * }
     */
    public function formatMapPoints(
        array  $rows,
        string $moduleName,
        string $routeUrl,
        array  $params
    ): array {
        if ($rows === []) {
            return $this->buildEmptyMapResult($moduleName);
        }

        $points = [];
        $latSum = 0.0;
        $lngSum = 0.0;
        $validCoordsCount = 0;

        foreach ($rows as $row) {
            $lat = (float) ($row['latitude'] ?? 0);
            $lng = (float) ($row['longitude'] ?? 0);

            if ($lat === 0.0 && $lng === 0.0) {
                continue;
            }

            $id = (int) $row['id'];
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                $title = '#' . $id;
            }

            $address = $this->assembleAddressString($row);
            $subtitle = (string) ($row['rel_name'] ?? '');
            if ($subtitle === '') {
                $subtitle = $address;
            }

            $points[] = [
                'id'        => $id,
                'record_id' => $id,
                'title'     => $title,
                'subtitle'  => $subtitle,
                'address'   => $address,
                'latitude'  => $lat,
                'longitude' => $lng,
                'module'    => $moduleName,
                'url'       => rtrim($routeUrl, '/') . '/' . $id,
            ];

            $latSum += $lat;
            $lngSum += $lng;
            $validCoordsCount++;
        }

        if ($validCoordsCount === 0) {
            return $this->buildEmptyMapResult($moduleName);
        }

        $centerLat = round($latSum / $validCoordsCount, 5);
        $centerLng = round($lngSum / $validCoordsCount, 5);
        $defaultZoom = $validCoordsCount === 1 ? 12 : self::DEFAULT_ZOOM;
        $configuredZoom = isset($params['initial_zoom']) && (int) $params['initial_zoom'] > 0
            ? (int) $params['initial_zoom']
            : $defaultZoom;

        return [
            'points'      => $points,
            'center'      => ['latitude' => $centerLat, 'longitude' => $centerLng],
            'zoom'        => $configuredZoom,
            'total_count' => count($points),
            'module_name' => $moduleName,
        ];
    }

    /**
     * Concatenates address components into a clean human-readable string.
     *
     * @param array<string, mixed> $row Record row.
     * @return string Formatted address.
     */
    public function assembleAddressString(array $row): string
    {
        $parts = [];
        $street = trim((string) ($row['street'] ?? ''));
        $bld = trim((string) ($row['building_number'] ?? ''));
        if ($street !== '') {
            $parts[] = $bld !== '' ? "{$street} {$bld}" : $street;
        }

        $zip = trim((string) ($row['postal_code'] ?? ''));
        $city = trim((string) ($row['city'] ?? ''));
        if ($zip !== '' && $city !== '') {
            $parts[] = "{$zip} {$city}";
        } elseif ($city !== '') {
            $parts[] = $city;
        }

        $country = trim((string) ($row['country'] ?? ''));
        if ($country !== '' && $country !== 'PL' && $country !== 'Polska') {
            $parts[] = $country;
        }

        return implode(', ', $parts);
    }

    /**
     * Returns a fallback empty map dataset centered on Poland.
     *
     * @param string $moduleName Machine name of module.
     * @return array{
     *     points: list<array<string, mixed>>,
     *     center: array{latitude: float, longitude: float},
     *     zoom: int,
     *     total_count: int,
     *     module_name: string
     * }
     */
    public function buildEmptyMapResult(string $moduleName): array
    {
        return [
            'points'      => [],
            'center'      => ['latitude' => self::POLAND_LAT, 'longitude' => self::POLAND_LNG],
            'zoom'        => self::DEFAULT_ZOOM,
            'total_count' => 0,
            'module_name' => $moduleName,
        ];
    }
}
