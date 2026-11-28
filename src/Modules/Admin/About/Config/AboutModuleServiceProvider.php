<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\About\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\About\Application\DataSource\AboutLicensesDataProvider;
use App\Modules\About\Application\DataSource\AboutRequirementsDataProvider;
use App\Modules\About\Application\Service\SystemDiagnosticsService;
use App\Modules\About\Application\Service\SystemDiagnosticsServiceInterface;
use App\Modules\About\Domain\Repository\SystemRequirementsRepositoryInterface;
use App\Modules\About\Infrastructure\Repository\SqlSystemRequirementsRepository;
use App\Modules\About\Presentation\Api\AboutLicensesApiController;
use App\Modules\About\Presentation\Api\AboutRequirementsApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * AboutModuleServiceProvider.
 *
 * Configures and registers system diagnostics, benchmarks, requirements, and licenses API services.
 *
 * @package App\Modules\About\Config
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
                PDO $pdo
            ): SqlSystemRequirementsRepository => new SqlSystemRequirementsRepository($pdo),

            SystemRequirementsRepositoryInterface::class => static fn(
                SqlSystemRequirementsRepository $r
            ): SystemRequirementsRepositoryInterface => $r,

            SystemDiagnosticsService::class => static fn(
                SqlSystemRequirementsRepository $repo,
                PDO $pdo
            ): SystemDiagnosticsService => new SystemDiagnosticsService(
                $repo,
                $pdo,
                dirname(__DIR__, 5)
            ),

            SystemDiagnosticsServiceInterface::class => static fn(
                SystemDiagnosticsService $s
            ): SystemDiagnosticsServiceInterface => $s,

            \App\Modules\About\Infrastructure\Remote\RemoteTierDiagnosticsClient::class => static fn(
                SystemDiagnosticsService $localDiagnostics,
                \App\Core\Tier\Application\Service\TierTopologyService $topologyService
            ): \App\Modules\About\Infrastructure\Remote\RemoteTierDiagnosticsClient => (
                new \App\Modules\About\Infrastructure\Remote\RemoteTierDiagnosticsClient(
                    $localDiagnostics,
                    $topologyService,
                    dirname(__DIR__, 5)
                )
            ),

            \App\Modules\About\Application\Service\RemoteTierDiagnosticsClientInterface::class => static fn(
                \App\Modules\About\Infrastructure\Remote\RemoteTierDiagnosticsClient $c
            ): \App\Modules\About\Application\Service\RemoteTierDiagnosticsClientInterface => $c,

            AboutRequirementsApiController::class => static fn(
                Psr17Factory $psr17,
                SystemDiagnosticsService $diagnostics,
                \App\Modules\About\Infrastructure\Remote\RemoteTierDiagnosticsClient $remote,
                ?\App\Core\Engine\Application\Security\PermissionGuard $guard = null,
                ?\App\Core\Engine\Application\Security\PermissionContextFactory $contextFactory = null
            ): AboutRequirementsApiController => new AboutRequirementsApiController(
                $psr17,
                $diagnostics,
                $remote,
                $guard,
                $contextFactory
            ),

            AboutLicensesApiController::class => static fn(
                Psr17Factory $psr17,
                ?\App\Core\Engine\Application\Security\PermissionGuard $guard = null,
                ?\App\Core\Engine\Application\Security\PermissionContextFactory $contextFactory = null
            ): AboutLicensesApiController => new AboutLicensesApiController($psr17, $guard, $contextFactory),

            AboutLicensesDataProvider::class => static fn(): AboutLicensesDataProvider => (
                new AboutLicensesDataProvider()
            ),

            AboutRequirementsDataProvider::class => static fn(
                SystemDiagnosticsService $d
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
