<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Modules\Panel\Server\About\Application\DataSource\AboutLicensesDataProvider;
use App\Modules\Panel\Server\About\Application\DataSource\AboutRequirementsDataProvider;
use App\Modules\Panel\Server\About\Application\DataSource\NotificationsDynamicDataProvider;
use App\Modules\Panel\Server\About\Application\Service\Detector\WorkloadMetricsDetector;
use App\Modules\Panel\Server\About\Application\Service\RemoteTierDiagnosticsClientInterface;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsService;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsServiceInterface;
use App\Modules\Panel\Server\About\Domain\Repository\NotificationGridRepositoryInterface;
use App\Modules\Panel\Server\About\Domain\Repository\SystemRequirementsRepositoryInterface;
use App\Modules\Panel\Server\About\Domain\Repository\WorkloadDatabaseMetricsRepositoryInterface;
use App\Modules\Panel\Server\About\Infrastructure\Remote\RemoteTierDiagnosticsClient;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlNotificationGridRepository;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlSystemRequirementsRepository;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlWorkloadDatabaseMetricsRepository;
use App\Modules\Panel\Server\About\Presentation\Api\AboutLicensesApiController;
use App\Modules\Panel\Server\About\Presentation\Api\AboutRequirementsApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * AboutModuleServiceProvider.
 *
 * Configures and registers system diagnostics, benchmarks, requirements, and licenses API services.
 *
 * @package App\Modules\Panel\Server\About\Config
 */
final class AboutModuleServiceProvider implements ServiceProviderInterface
{
    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            SqlSystemRequirementsRepository::class => static fn(
                PDO $pdo,
            ): SqlSystemRequirementsRepository => new SqlSystemRequirementsRepository($pdo),

            SystemRequirementsRepositoryInterface::class => static fn(
                SqlSystemRequirementsRepository $r,
            ): SystemRequirementsRepositoryInterface => $r,

            SqlWorkloadDatabaseMetricsRepository::class => static fn(
                PDO $pdo,
            ): SqlWorkloadDatabaseMetricsRepository => new SqlWorkloadDatabaseMetricsRepository($pdo),

            WorkloadDatabaseMetricsRepositoryInterface::class => static fn(
                SqlWorkloadDatabaseMetricsRepository $r,
            ): WorkloadDatabaseMetricsRepositoryInterface => $r,

            WorkloadMetricsDetector::class => static fn(
                WorkloadDatabaseMetricsRepositoryInterface $repo,
            ): WorkloadMetricsDetector => new WorkloadMetricsDetector($repo, dirname(__DIR__, 6)),

            SqlNotificationGridRepository::class => static fn(
                PDO $pdo,
            ): SqlNotificationGridRepository => new SqlNotificationGridRepository($pdo),

            NotificationGridRepositoryInterface::class => static fn(
                SqlNotificationGridRepository $r,
            ): NotificationGridRepositoryInterface => $r,

            NotificationsDynamicDataProvider::class => static fn(
                NotificationGridRepositoryInterface $repo,
            ): NotificationsDynamicDataProvider => new NotificationsDynamicDataProvider($repo),

            SystemDiagnosticsService::class => static fn(
                SqlSystemRequirementsRepository $repo,
                PDO $pdo,
                WorkloadMetricsDetector $workloadDetector,
            ): SystemDiagnosticsService => new SystemDiagnosticsService(
                $repo,
                $pdo,
                dirname(__DIR__, 6),
                workloadDetector: $workloadDetector
            ),

            SystemDiagnosticsServiceInterface::class => static fn(
                SystemDiagnosticsService $s,
            ): SystemDiagnosticsServiceInterface => $s,

            RemoteTierDiagnosticsClient::class => static fn(
                SystemDiagnosticsService $localDiagnostics,
                TierTopologyService $topologyService,
            ): RemoteTierDiagnosticsClient => new RemoteTierDiagnosticsClient(
                $localDiagnostics,
                $topologyService,
                dirname(__DIR__, 6)
            ),

            RemoteTierDiagnosticsClientInterface::class => static fn(
                RemoteTierDiagnosticsClient $c,
            ): RemoteTierDiagnosticsClientInterface => $c,

            AboutRequirementsApiController::class => static fn(
                Psr17Factory $psr17,
                SystemDiagnosticsService $diagnostics,
                RemoteTierDiagnosticsClient $remote,
                ?PermissionGuard $guard = null,
                ?PermissionContextFactory $contextFactory = null,
            ): AboutRequirementsApiController => new AboutRequirementsApiController(
                $psr17,
                $diagnostics,
                $remote,
                $guard,
                $contextFactory
            ),

            AboutLicensesApiController::class => static fn(
                Psr17Factory $psr17,
                ?PermissionGuard $guard = null,
                ?PermissionContextFactory $contextFactory = null,
            ): AboutLicensesApiController => new AboutLicensesApiController($psr17, $guard, $contextFactory),

            AboutLicensesDataProvider::class => static fn(): AboutLicensesDataProvider => (
                new AboutLicensesDataProvider()
            ),

            AboutRequirementsDataProvider::class => static fn(
                SystemDiagnosticsService $d,
            ): AboutRequirementsDataProvider => new AboutRequirementsDataProvider($d),
        ];
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }
}
