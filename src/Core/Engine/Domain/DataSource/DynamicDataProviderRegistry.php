<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Dynamic Data Provider Registry.
 *
 * Catalog and lookup registry for all registered DynamicDataProviderInterface instances.
 *
 * @package App\Core\Engine\Domain\DataSource
 */
final class DynamicDataProviderRegistry
{
    /**
     * @var array<int, DynamicDataProviderInterface>
     */
    private array $providers = [];

    /**
     * DynamicDataProviderRegistry constructor.
     *
     * @param iterable<DynamicDataProviderInterface> $providers Initial provider list.
     */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            $this->register($provider);
        }
    }

    /**
     * Registers a new data provider.
     *
     * @param DynamicDataProviderInterface $provider Data provider instance.
     * @return void
     */
    public function register(DynamicDataProviderInterface $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * Finds matching data provider for module name.
     *
     * @param string $moduleName Machine name of the module.
     * @return DynamicDataProviderInterface|null Provider instance or null if none registered.
     */
    public function findProvider(string $moduleName): ?DynamicDataProviderInterface
    {
        return array_find(
            $this->providers,
            static fn(DynamicDataProviderInterface $provider): bool => $provider->supports($moduleName)
        );
    }
}
