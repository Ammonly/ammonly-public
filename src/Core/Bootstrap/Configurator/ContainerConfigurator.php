<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Container\ContainerInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * ContainerConfigurator.
 *
 * Configures and constructs the PSR-11 dependency injection container for Yii3 services.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class ContainerConfigurator
{
    /**
     * Builds and configures the DI container with definitions and optional providers.
     *
     * Explicit `$definitions` take precedence over default definitions from `$providers`.
     *
     * @param array<string, mixed> $definitions Service definitions map.
     * @param array<int, class-string<ServiceProviderInterface>|ServiceProviderInterface> $providers Service providers.
     * @return ContainerInterface Configured PSR-11 container.
     */
    public static function create(array $definitions = [], array $providers = []): ContainerInterface
    {
        $providerDefinitions = [];
        $extensionProviders = [];
        foreach ($providers as $provider) {
            $instance = is_object($provider) ? $provider : new $provider();
            if ($instance instanceof ServiceProviderInterface) {
                foreach ($instance->getDefinitions() as $key => $def) {
                    ModuleDiKeyAggregator::mergeEntry($providerDefinitions, (string) $key, $def);
                }
                if ($instance->getExtensions() !== []) {
                    $extensionProviders[] = new class($instance->getExtensions()) implements ServiceProviderInterface {
                        /** @param array<string, mixed> $extensions */
                        public function __construct(private array $extensions)
                        {
                        }

                        public function getDefinitions(): array
                        {
                            return [];
                        }

                        public function getExtensions(): array
                        {
                            return $this->extensions;
                        }
                    };
                }
            }
        }

        $filteredDefinitions = array_filter(
            $definitions,
            static fn(mixed $val): bool => $val !== null
        );

        $config = ContainerConfig::create()
            ->withDefinitions(array_merge($providerDefinitions, $filteredDefinitions))
            ->withProviders($extensionProviders);

        return new Container($config);
    }
}
