<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Panel\Finance\Discounts\Application\Service\DiscountApplicationService;
use App\Modules\Panel\Finance\Discounts\Infrastructure\Repository\SqlDiscountRepository;
use App\Modules\Panel\Finance\Discounts\Presentation\Api\DiscountRatesApiController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Service provider for Discount domain module dependency injection bindings.
 *
 * @package App\Modules\Platform\Discount\Config
 */
final class DiscountModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            SqlDiscountRepository::class => static fn(PDO $pdo): SqlDiscountRepository
                => new SqlDiscountRepository($pdo),

            DiscountApplicationService::class => static fn(ContainerInterface $c): DiscountApplicationService
                => new DiscountApplicationService($c->get(SqlDiscountRepository::class)),

            DiscountRatesApiController::class => static fn(ContainerInterface $c): DiscountRatesApiController
                => new DiscountRatesApiController(
                    $c->get(DiscountApplicationService::class),
                    $c->get(Psr17Factory::class),
                    $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null
                ),

            DiscountHtmxController::class => static fn(ContainerInterface $c): DiscountHtmxController
                => new DiscountHtmxController(
                    $c->get(DiscountApplicationService::class),
                    $c->get(TwigEnvironment::class),
                    $c->get(Psr17Factory::class),
                    $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
                    $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null
                ),

            DiscountSettingsWebController::class => static fn(ContainerInterface $c): DiscountSettingsWebController
                => new DiscountSettingsWebController(
                    $c->get(DiscountApplicationService::class),
                    $c->get(TwigEnvironment::class),
                    $c->get(Psr17Factory::class),
                    $c->has(InstanceContextManagerInterface::class)
                        ? $c->get(InstanceContextManagerInterface::class)
                        : null,
                    'admin',
                    $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
                    $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null
                ),
        ];
    }
}
