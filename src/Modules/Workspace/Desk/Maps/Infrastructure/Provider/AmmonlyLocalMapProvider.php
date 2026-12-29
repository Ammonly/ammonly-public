<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapProviderInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Client\AmmonlyMapApiClient;

/**
 * Dedicated provider adapter for the self-hosted Ammonly Maps Engine (Poland coverage).
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\Provider
 */
final class AmmonlyLocalMapProvider implements MapProviderInterface
{
    private const float LAT_MIN = 49.00;
    private const float LAT_MAX = 54.90;
    private const float LON_MIN = 14.12;
    private const float LON_MAX = 24.15;

    private float $lastLatencyMs = 5.0;

    public function __construct(private readonly MapApiClientInterface $client)
    {
    }

    public function getName(): string
    {
        return 'ammonly_local';
    }

    public function getLabel(): string
    {
        return 'Ammonly Maps Engine (Poland)';
    }

    public function getTileUrlTemplate(bool $darkMode = false): string
    {
        return $darkMode ? $this->client->getDarkTileUrlTemplate() : $this->client->getTileUrlTemplate();
    }

    public function supportsRegion(float $latitude, float $longitude): bool
    {
        return $latitude >= self::LAT_MIN
            && $latitude <= self::LAT_MAX
            && $longitude >= self::LON_MIN
            && $longitude <= self::LON_MAX;
    }

    public function geocode(string $query, int $limit = 5): array
    {
        $start = microtime(true);
        $res = $this->client->geocode($query, $limit);
        $this->lastLatencyMs = (microtime(true) - $start) * 1000.0;
        return $res;
    }

    public function reverseGeocode(float $latitude, float $longitude): ?GeoPoint
    {
        $start = microtime(true);
        $res = $this->client->reverseGeocode($latitude, $longitude);
        $this->lastLatencyMs = (microtime(true) - $start) * 1000.0;
        return $res;
    }

    public function isAvailable(): bool
    {
        return $this->client->getApiUrl() !== '';
    }

    public function getLatencyMs(): float
    {
        return $this->lastLatencyMs;
    }

    public function fetchTilePng(int $z, int $x, int $y, bool $darkMode = false): ?string
    {
        return $this->client instanceof AmmonlyMapApiClient
            ? $this->client->fetchTilePng($z, $x, $y, $darkMode)
            : null;
    }
}
