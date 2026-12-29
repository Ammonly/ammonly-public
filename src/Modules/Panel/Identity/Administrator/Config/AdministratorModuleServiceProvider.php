<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Administrator\Application\Command\CreateAdministratorHandler;
use App\Modules\Panel\Identity\Administrator\Application\Query\ListAdministratorsHandler;
use App\Modules\Panel\Identity\Administrator\Application\Service\AdministratorSecurityHistoryService;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorRepositoryInterface;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorSecurityHistoryRepositoryInterface;
use App\Modules\Panel\Identity\Administrator\Infrastructure\Repository\SqlAdministratorRepository;
use App\Modules\Panel\Identity\Administrator\Infrastructure\Repository\SqlAdministratorSecurityHistoryRepository;
use App\Modules\Panel\Identity\Administrator\Presentation\Htmx\AdministratorSecurityHistoryHtmxController;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Administrator Module Service Provider.
 *
 * Registers administrator domain services and repository bindings in the DI container.
 *
 * @package App\Modules\Panel\Identity\Administrator\Config
 */
final class AdministratorModuleServiceProvider
{
    /**
     * Returns PSR-11 container definitions for Administrator module.
     *
     * @return array<string, callable> Container definitions.
     */
    public static function definitions(): array
    {
        return [
            AdministratorRepositoryInterface::class => static fn(
                PDO $pdo
            ): AdministratorRepositoryInterface => new SqlAdministratorRepository($pdo),

            AdministratorSecurityHistoryRepositoryInterface::class => static fn(
                PDO $pdo,
                ?IpGeolocationServiceInterface $ipGeo = null
            ): AdministratorSecurityHistoryRepositoryInterface => new SqlAdministratorSecurityHistoryRepository(
                $pdo,
                $ipGeo
            ),

            AdministratorSecurityHistoryService::class => static fn(
                AdministratorRepositoryInterface $adminRepo,
                AdministratorSecurityHistoryRepositoryInterface $historyRepo
            ): AdministratorSecurityHistoryService => new AdministratorSecurityHistoryService(
                $adminRepo,
                $historyRepo
            ),

            AdministratorSecurityHistoryHtmxController::class => static fn(
                TwigEnvironment $twig,
                Psr17Factory $psr17,
                AdministratorSecurityHistoryService $service,
                ?\App\Core\Engine\Application\Security\PermissionGuard $guard = null
            ): AdministratorSecurityHistoryHtmxController => new AdministratorSecurityHistoryHtmxController(
                $twig,
                $psr17,
                $service,
                $guard
            ),

            ListAdministratorsHandler::class => static fn(
                AdministratorRepositoryInterface $repo
            ): ListAdministratorsHandler => new ListAdministratorsHandler($repo),

            CreateAdministratorHandler::class => static fn(
                AdministratorRepositoryInterface $repo
            ): CreateAdministratorHandler => new CreateAdministratorHandler($repo),
        ];
    }
}

