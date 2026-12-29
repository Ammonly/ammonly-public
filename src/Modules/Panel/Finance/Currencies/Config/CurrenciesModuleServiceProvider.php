<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencyApiApplicationService;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencySyncService;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencySyncServiceInterface;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencyTierScopeResolver;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Panel\Finance\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use App\Modules\Panel\Finance\Currencies\Presentation\Api\CurrenciesApiController;
use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Service provider for Currencies domain module dependency injection bindings.
 *
 * @package App\Modules\Platform\Currencies\Config
 */
final class CurrenciesModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            CurrencyRepositoryInterface::class => static fn(PDO $pdo): CurrencyRepositoryInterface
                => new SqlCurrencyRepository($pdo),

            SqlCurrencyRepository::class => static fn(PDO $pdo): SqlCurrencyRepository
                => new SqlCurrencyRepository($pdo),

            CurrencySyncServiceInterface::class => static fn(ContainerInterface $c): CurrencySyncServiceInterface
                => new CurrencySyncService(
                    new TierExchangeRatesProviderResolver($c->has(PDO::class) ? $c->get(PDO::class) : null),
                    $c->get(CurrencyRepositoryInterface::class)
                ),

            CurrencyTierScopeResolver::class => static fn(ContainerInterface $c): CurrencyTierScopeResolver
                => new CurrencyTierScopeResolver(
                    $c->get(CurrencyRepositoryInterface::class),
                    $c->get(CurrencySyncServiceInterface::class),
                    $c->has(PDO::class) ? $c->get(PDO::class) : null
                ),

            CurrencyApiApplicationService::class => static fn(ContainerInterface $c): CurrencyApiApplicationService
                => new CurrencyApiApplicationService($c->get(CurrencyTierScopeResolver::class)),

            CurrenciesApiController::class => static fn(ContainerInterface $c): CurrenciesApiController
                => new CurrenciesApiController(
                    $c->has(CurrencyApiApplicationService::class)
                        ? $c->get(CurrencyApiApplicationService::class)
                        : new CurrencyApiApplicationService($c->get(CurrencyTierScopeResolver::class)),
                    $c->get(CurrencySyncServiceInterface::class),
                    $c->get(Psr17Factory::class),
                    null,
                    $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
                    $c->get(CurrencyTierScopeResolver::class)
                ),

            CurrenciesWebController::class => static fn(ContainerInterface $c): CurrenciesWebController
                => new CurrenciesWebController(
                    $c->get(CurrencyTierScopeResolver::class),
                    $c->get(TwigEnvironment::class),
                    $c->get(Psr17Factory::class),
                    $c->has(InstanceContextManagerInterface::class)
                        ? $c->get(InstanceContextManagerInterface::class)
                        : null,
                    'panel',
                    $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
                    $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null
                ),
        ];
    }
}
