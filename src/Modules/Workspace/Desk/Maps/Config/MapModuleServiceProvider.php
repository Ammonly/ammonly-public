<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Maps\Application\Service\IpGeolocationService;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapGeocodingService;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapRoutingService;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapApiClientInterface;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapRecordRepositoryInterface;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Client\AmmonlyMapApiClient;
use App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp\MaxMindMmdbReader;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\AmmonlyLocalMapProvider;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\MapTilerMapProvider;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\SmartMapLoadBalancer;
use App\Modules\Workspace\Desk\Maps\Presentation\Api\MapApiController;
use App\Modules\Workspace\Desk\Maps\Presentation\Htmx\MapHtmxController;
use App\Modules\Workspace\Desk\Maps\Presentation\Web\MapWebController;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\User\CurrentUser;

/**
 * MapModuleServiceProvider.
 *
 * Configures DI container definitions for Ammonly Maps Engine client, services, and controllers.
 *
 * @package App\Modules\Workspace\Desk\Maps\Config
 */
final class MapModuleServiceProvider implements ServiceProviderInterface
{
    public const array PROVIDER_PROFILES = ['all'];

    public const string GEOCODING_INTEGRATION_DRIVER = 'osm_geocoding';

    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            MapApiClientInterface::class => static function (
                ?PDO $pdo = null
            ): MapApiClientInterface {
                $config = InstallerConfigLoader::load();
                $resolved = self::resolveGeocodingIntegrationConfig($pdo, $config);
                $tileBaseUrl = (string) ($config['maps']['api_url'] ?? $_ENV['AMMONLY_MAP_API_URL'] ?? '');

                return new AmmonlyMapApiClient(
                    apiUrl: $tileBaseUrl !== '' ? $tileBaseUrl : $resolved['api_url'],
                    apiKey: $resolved['api_key'],
                    httpRequester: null,
                    pdo: $pdo,
                    defaultCountryCodes: $resolved['country_codes'],
                    defaultLanguage: $resolved['default_language'],
                    geocodingEnabled: $resolved['geocoding_enabled'],
                    geocodingUrl: $resolved['api_url']
                );
            },

            MaxMindMmdbReader::class => static function (): MaxMindMmdbReader {
                $config = InstallerConfigLoader::load();
                $dbPath = (string) ($config['maps']['geoip_db_path']
                    ?? dirname(__DIR__, 6) . '/resources/geoip/GeoLite2-City.mmdb');

                return new MaxMindMmdbReader($dbPath);
            },

            IpGeolocationServiceInterface::class => static function (
                PDO $pdo,
                MaxMindMmdbReader $reader
            ): IpGeolocationServiceInterface {
                $config = InstallerConfigLoader::load();
                $enableFallback = (bool) ($config['maps']['enable_ip_api_fallback'] ?? false);
                return new IpGeolocationService(
                    pdo: $pdo,
                    mmdbReader: $reader,
                    enableHttpFallback: $enableFallback
                );
            },

            SmartMapLoadBalancer::class => static function (
                MapApiClientInterface $client
            ): SmartMapLoadBalancer {
                $config = InstallerConfigLoader::load();
                $maptilerKey = (string) ($config['maps']['maptiler_key'] ?? $_ENV['MAPTILER_API_KEY']
                    ?? MapTilerMapProvider::DEFAULT_KEY);
                $maptilerUrl = (string) ($config['maps']['maptiler_url'] ?? $_ENV['MAPTILER_API_URL']
                    ?? MapTilerMapProvider::DEFAULT_API_URL);

                return new SmartMapLoadBalancer([
                    new AmmonlyLocalMapProvider($client),
                    new MapTilerMapProvider($maptilerKey, null, false, $maptilerUrl),
                ]);
            },

            MapGeocodingService::class => static fn(
                MapApiClientInterface $client
            ): MapGeocodingService => new MapGeocodingService($client),

            MapRoutingService::class => static fn(
                MapApiClientInterface $client
            ): MapRoutingService => new MapRoutingService($client),

            MapWebController::class => static fn(
                TwigEnvironment $twig,
                CurrentUser $user,
                Psr17Factory $psr17,
                MapApiClientInterface $client,
                SmartMapLoadBalancer $balancer,
                \App\Core\Engine\Application\Security\PermissionGuard $guard,
                \App\Core\Engine\Application\Security\PermissionContextFactory $contextFactory
            ): MapWebController => new MapWebController(
                $twig,
                $user,
                $psr17,
                $client,
                $balancer,
                $guard,
                $contextFactory
            ),

            MapApiController::class => static fn(
                \Psr\Container\ContainerInterface $c
            ): MapApiController => new MapApiController(
                $c->get(Psr17Factory::class),
                $c->get(MapGeocodingService::class),
                $c->get(MapRoutingService::class),
                $c->get(PDO::class),
                $c->get(IpGeolocationServiceInterface::class),
                $c->get(SmartMapLoadBalancer::class),
                null,
                $c->get(\App\Core\Engine\Application\Security\PermissionGuard::class),
                $c->get(\App\Core\Engine\Application\Security\PermissionContextFactory::class)
            ),

            MapHtmxController::class => static fn(
                \Psr\Container\ContainerInterface $c
            ): MapHtmxController => new MapHtmxController(
                $c->get(TwigEnvironment::class),
                $c->get(Psr17Factory::class),
                $c->get(MapApiClientInterface::class),
                new \App\Modules\Workspace\Desk\Maps\Application\Service\MapModalApplicationService(
                    $c->get(MapRecordRepositoryInterface::class),
                    $c->get(IpGeolocationServiceInterface::class)
                ),
                $c->get(SmartMapLoadBalancer::class),
                $c->get(\App\Core\Engine\Application\Security\PermissionGuard::class),
                $c->get(\App\Core\Engine\Application\Security\PermissionContextFactory::class)
            ),
        ];
    }

    /**
     * Resolves geocoding integration configuration from Panel integrations catalog with config fallback.
     *
     * @param PDO|null             $pdo    Optional database connection.
     * @param array<string, mixed> $config Loaded installer configuration.
     * @return array{
     *     api_url: string,
     *     api_key: string,
     *     country_codes: string,
     *     default_language: string,
     *     geocoding_enabled: bool
     * }
     */
    public static function resolveGeocodingIntegrationConfig(?PDO $pdo, array $config): array
    {
        $mapsCfg = is_array($config['maps'] ?? null) ? $config['maps'] : [];
        $apiUrl = (string) ($mapsCfg['geocoding_url'] ?? ($mapsCfg['api_url'] ?? $_ENV['AMMONLY_MAP_API_URL'] ?? ''));
        $apiKey = (string) ($mapsCfg['api_key'] ?? $_ENV['AMMONLY_MAP_API_KEY'] ?? '');
        $countryCodes = (string) ($mapsCfg['country_codes'] ?? '');
        $defaultLang = (string) ($mapsCfg['default_language'] ?? '');
        $enabled = (bool) ($mapsCfg['geocoding_enabled'] ?? ($apiUrl !== ''));

        if ($pdo === null) {
            return [
                'api_url'           => $apiUrl,
                'api_key'           => $apiKey,
                'country_codes'     => $countryCodes,
                'default_language'  => $defaultLang,
                'geocoding_enabled' => $enabled,
            ];
        }

        try {
            $table = AppTier::from('panel')->moduleTable('integrations');
            $stmt = $pdo->prepare(
                "SELECT status, api_url, api_key, config_parameters FROM `{$table}` "
                . 'WHERE driver = :driver AND special_access = ' . SpecialAccess::AVAILABLE . ' LIMIT 1'
            );
            $stmt->execute([':driver' => self::GEOCODING_INTEGRATION_DRIVER]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($row)) {
                $enabled = (($row['status'] ?? 'inactive') === 'active');
                $dbUrl = trim((string) ($row['api_url'] ?? ''));
                $dbKey = trim((string) ($row['api_key'] ?? ''));
                if ($dbUrl !== '') {
                    $apiUrl = $dbUrl;
                }
                if ($dbKey !== '') {
                    $apiKey = $dbKey;
                }
                $rawParams = (string) ($row['config_parameters'] ?? '');
                $decoded = $rawParams !== '' ? json_decode($rawParams, true) : null;
                if (is_array($decoded)) {
                    $countryCodes = (string) ($decoded['country_codes'] ?? $countryCodes);
                    $defaultLang = (string) ($decoded['default_language'] ?? $defaultLang);
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return [
            'api_url'           => $apiUrl,
            'api_key'           => $apiKey,
            'country_codes'     => $countryCodes,
            'default_language'  => $defaultLang,
            'geocoding_enabled' => $enabled,
        ];
    }

    /**
     * @return array<string, mixed> Extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }
}
