<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapEngineContext;
use App\Core\Bootstrap\Configurator\BootstrapEngineFactory;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Modules\Panel\Server\About\Application\DataSource\AboutLicensesDataProvider;
use App\Modules\Panel\Server\About\Application\DataSource\AboutRequirementsDataProvider;
use App\Modules\Panel\Server\About\Application\DataSource\NotificationsDynamicDataProvider;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsService;
use App\Modules\Panel\Server\About\Infrastructure\Remote\RemoteTierDiagnosticsClient;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlSystemRequirementsRepository;
use App\Modules\Panel\Server\About\Presentation\Api\AboutLicensesApiController;
use App\Modules\Panel\Server\About\Presentation\Api\AboutRequirementsApiController;
use App\Modules\Panel\Finance\Currencies\Application\DataSource\CurrenciesDynamicDataProvider;
use App\Modules\Panel\Finance\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Cache\CacheInterface;

/**
 * Bootstrap provider encapsulating engine context, diagnostics, and engine factory creation.
 */
final readonly class EngineComponentsBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory
    ) {
    }

    /**
     * Initializes engine context, dynamic data providers, and engine factory.
     *
     * @param array<string, mixed> $dependencies
     * @return array{0: BootstrapEngineFactory, 1: AboutLicensesApiController, 2: AboutRequirementsApiController}
     */
    public function initialize(
        ?PDO $pdo,
        string $prefix,
        string $basePath,
        SecurityAndTemplateConfigurator $sec,
        array $dependencies
    ): array {
        /** @var SqlAuditRepository $auditRepo */
        $auditRepo = $dependencies['audit_repo'];
        /** @var MetadataRepositoryInterface $metadataRepo */
        $metadataRepo = $dependencies['metadata_repo'];
        /** @var CacheInterface $cache */
        $cache = $dependencies['cache'];
        /** @var SystemEventDispatcher $eventDispatcher */
        $eventDispatcher = $dependencies['event_dispatcher'];
        /** @var InstanceContextManager $instanceContextManager */
        $instanceContextManager = $dependencies['instance_context_manager'];
        /** @var RemoteInstanceEngineGateway $remoteEngineGateway */
        $remoteEngineGateway = $dependencies['remote_engine_gateway'];

        $aboutLicensesApiController = new AboutLicensesApiController(
            $this->psr17Factory,
            $sec->permissionGuard ?? null
        );
        $sysReqRepo = new SqlSystemRequirementsRepository($pdo, $prefix);
        $diagnosticsService = new SystemDiagnosticsService($sysReqRepo, $pdo, $basePath);
        $remoteDiagnostics = new RemoteTierDiagnosticsClient(
            $diagnosticsService,
            new TierTopologyService($pdo),
            $basePath
        );
        $aboutRequirementsApiController = new AboutRequirementsApiController(
            $this->psr17Factory,
            $diagnosticsService,
            $remoteDiagnostics,
            $sec->permissionGuard ?? null
        );

        $currencyRepo = new SqlCurrencyRepository(
            $pdo,
            $prefix,
            $instanceContextManager,
            $dependencies['user_pdo'] ?? null
        );

        $dynamicDataProviders = new DynamicDataProviderRegistry([
            new AboutLicensesDataProvider(),
            new AboutRequirementsDataProvider($diagnosticsService),
            new CurrenciesDynamicDataProvider($currencyRepo),
            new NotificationsDynamicDataProvider(),
        ]);

        $engineContext = new BootstrapEngineContext(
            $pdo,
            $prefix,
            $sec->twig,
            $eventDispatcher,
            $auditRepo,
            $metadataRepo,
            $cache,
            $this->psr17Factory,
            $dynamicDataProviders,
            $diagnosticsService,
            $instanceContextManager,
            $remoteEngineGateway,
            $dependencies['access_repo'] ?? null,
            $dependencies['profile_repo'] ?? null,
            $sec->session,
            $sec->activeProfile->name,
            $dependencies['user_pdo'] ?? null,
            $dependencies['translator'] ?? null,
            $dependencies['format_service'] ?? null,
            null,
            isset($sec->permissionGuard) ? $sec->permissionGuard : null,
            $basePath,
        );
        $engineFactory = new BootstrapEngineFactory($engineContext);
        $sec->twigPermissionExtension->setPermissionGuard($engineFactory->permissionGuard);
        if ($sec->twig->hasExtension(\App\Core\Engine\Presentation\Twig\TwigUiTypeExtension::class)) {
            $sec->twig->getExtension(\App\Core\Engine\Presentation\Twig\TwigUiTypeExtension::class)
                ->setRegistry($engineFactory->uiTypeRegistry);
        }

        return [$engineFactory, $aboutLicensesApiController, $aboutRequirementsApiController];
    }
}
