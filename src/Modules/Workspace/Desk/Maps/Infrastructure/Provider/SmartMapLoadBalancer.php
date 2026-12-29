<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\GeoPoint;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapProviderInterface;

/**
 * Smart Load Balancer and Regional Router evaluating provider latencies and geographical bounds.
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\Provider
 */
final class SmartMapLoadBalancer
{
    /**
     * @var array<string, MapProviderInterface>
     */
    private array $providers = [];

    /**
     * @param array<int, MapProviderInterface> $providers Initial provider list.
     */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $provider) {
            $this->addProvider($provider);
        }
    }

    public function addProvider(MapProviderInterface $provider): void
    {
        $this->providers[$provider->getName()] = $provider;
    }

    /**
     * @return array<string, MapProviderInterface>
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    public function getProvider(string $name): ?MapProviderInterface
    {
        return $this->providers[$name] ?? null;
    }

    /**
     * Selects best provider for given geographic coordinate.
     */
    public function getProviderForCoordinates(float $latitude, float $longitude): MapProviderInterface
    {
        // 1. Check local Ammonly provider if within Poland bounds
        $local = $this->getProvider('ammonly_local');
        if ($local !== null && $local->isAvailable() && $local->supportsRegion($latitude, $longitude)) {
            return $local;
        }

        // 2. Otherwise return MapTiler or fastest global provider
        $maptiler = $this->getProvider('maptiler');
        if ($maptiler !== null && $maptiler->isAvailable()) {
            return $maptiler;
        }

        return $this->getFastestProvider();
    }

    /**
     * Resolves geocoding query routing across regional and global providers.
     *
     * @param string      $query       Search query.
     * @param int         $limit       Max results.
     * @param string|null $countryCode ISO country code hint if known.
     * @return array<int, GeoPoint>
     */
    public function geocode(string $query, int $limit = 5, ?string $countryCode = null): array
    {
        $isPoland = $countryCode === null || strtoupper(trim($countryCode)) === 'PL';
        $local = $this->getProvider('ammonly_local');

        if ($isPoland && $local !== null && $local->isAvailable()) {
            $results = $local->geocode($query, $limit);
            if ($results !== []) {
                return $results;
            }
        }

        $global = $this->getProvider('maptiler');
        if ($global !== null && $global->isAvailable()) {
            $results = $global->geocode($query, $limit);
            if ($results !== []) {
                return $results;
            }
        }

        return [];
    }

    /**
     * Returns provider with lowest measured latency.
     */
    public function getFastestProvider(): MapProviderInterface
    {
        $best = null;
        $bestLatency = PHP_FLOAT_MAX;

        foreach ($this->providers as $provider) {
            if (!$provider->isAvailable()) {
                continue;
            }
            $latency = $provider->getLatencyMs();
            if ($latency < $bestLatency) {
                $bestLatency = $latency;
                $best = $provider;
            }
        }

        $fallback = $this->providers['ammonly_local'] ?? array_first($this->providers);
        $selected = $best ?? $fallback;
        if ($selected === null) {
            throw new \OutOfBoundsException('No map providers are registered.');
        }

        return $selected;
    }

    /**
     * Exports all tile URL templates for frontend hybrid rendering and seamless fallback.
     *
     * @return array{
     *     tile_url_template: string,
     *     tile_dark_url_template: string,
     *     tile_maptiler_url: string,
     *     tile_dark_maptiler_url: string
     * }
     */
    public function exportTileTemplates(): array
    {
        $local = $this->getProvider('ammonly_local');
        $maptiler = $this->getProvider('maptiler');

        $lightLocal = $local !== null ? $local->getTileUrlTemplate(false) : '';
        $darkLocal = $local !== null ? $local->getTileUrlTemplate(true) : $lightLocal;

        $lightMaptiler = $maptiler !== null ? $maptiler->getTileUrlTemplate(false) : '';
        $darkMaptiler = $maptiler !== null ? $maptiler->getTileUrlTemplate(true) : $lightMaptiler;

        $light = $lightLocal !== '' ? $lightLocal : $lightMaptiler;
        $dark = $darkLocal !== '' ? $darkLocal : $darkMaptiler;

        return [
            'tile_url_template'      => $light,
            'tile_dark_url_template' => $dark,
            'tile_maptiler_url'      => $lightMaptiler,
            'tile_dark_maptiler_url' => $darkMaptiler,
        ];
    }
}
