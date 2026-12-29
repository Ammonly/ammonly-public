<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Kernel;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Bootstrap\Configurator\ModuleDiRegistry;
use App\Core\Database\MultiDbRouter;
use App\Core\Event\SystemEventDispatcherFactory;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Builds a lightweight, tier-scoped PSR-11 container for CLI workers (`bin/cron`, `cron:run`, `queue:run`).
 *
 * The HTTP application container depends on session, current user, Twig, and the API dispatcher, which do not exist
 * in CLI workers. This container merges module and extension `Config/di.php` definitions and `ServiceProviderInterface`
 * extensions (respecting the `release` < `<slug>` < `custom` extension precedence) with the tier-scoped `PDO`
 * connection and active `AppTier`.
 *
 * Strict mode is enabled so only explicitly registered services are resolvable: unregistered classes are never
 * autowired, which keeps optional constructor dependencies of built-in tasks on their proven defaults.
 */
final class CliTierContainerFactory
{
    public static function create(string $basePath, AppTier $tier, PDO $pdo): ContainerInterface
    {
        $definitions = ModuleDiKeyAggregator::mergeDefinitions(
            ModuleDiRegistry::loadModuleDefinitions($basePath, $tier->value),
            ModuleDiRegistry::loadExtensionOverrideDefinitions($basePath, $tier->value),
            [
                PDO::class                        => $pdo,
                AppTier::class                    => $tier,
                EncryptionServiceInterface::class => static fn(): EncryptionServiceInterface => (
                    new AesGcmEncryptionService()
                ),
                AesGcmEncryptionService::class    => static fn(): AesGcmEncryptionService => (
                    new AesGcmEncryptionService()
                ),
                EventDispatcherInterface::class   => static fn(): EventDispatcherInterface => (
                    SystemEventDispatcherFactory::createForPdo($pdo, $tier->prefix())
                ),
            ]
        );
        $extensionProviders = [];
        foreach (ModuleDiRegistry::loadModuleProviders($basePath, $tier->value) as $providerClass) {
            $instance = new $providerClass();
            if ($instance->getExtensions() !== []) {
                $extensionProviders[] = new class ($instance->getExtensions()) implements ServiceProviderInterface {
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

        return new Container(
            ContainerConfig::create()
                ->withDefinitions($definitions)
                ->withProviders($extensionProviders)
                ->withStrictMode()
        );
    }

    /**
     * Builds the container for the tier configured in the active CLI environment (`config/settings` + profile).
     */
    public static function createForConfiguredTier(string $basePath): ContainerInterface
    {
        $config = InstallerConfigLoader::load();
        $dbParams = is_array($config['db'] ?? null) ? $config['db'] : [];
        $prefix = (string) ($dbParams['table_prefix'] ?? $dbParams['prefix']
            ?? (new TierPrefixResolver())->resolvePrefix());
        $pdo = (new MultiDbRouter(['default' => $dbParams]))->getConnection('default');

        return self::create($basePath, AppTier::requireFromPrefix($prefix), $pdo);
    }
}
