<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Hook\CostInvoiceCrudLifecycleHook;
use App\Modules\Workspace\Accounting\Invoices\Application\Hook\InvoiceCrudLifecycleHook;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\KsefModuleReadinessInspector;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlKsefIntegrationConfigReader;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Htmx\KsefModalsHtmxController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['all'],
    ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY => static fn(ContainerInterface $c): array => [
        new InvoiceCrudLifecycleHook(
            $c->has(PDO::class) ? $c->get(PDO::class) : null,
            permissionGuard: $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
            stateLockGuard: $c->has(BusinessRecordStateLockGuard::class)
                ? $c->get(BusinessRecordStateLockGuard::class)
                : null,
        ),
        new CostInvoiceCrudLifecycleHook(
            $c->has(PDO::class) ? $c->get(PDO::class) : null,
            $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
        ),
    ],
    KsefModalsHtmxController::class => static function (ContainerInterface $c): ?KsefModalsHtmxController {
        if (!$c->has(PDO::class) || !$c->has(TwigEnvironment::class)) {
            return null;
        }
        $pdo = $c->get(PDO::class);
        if (!$pdo instanceof PDO) {
            return null;
        }

        return new KsefModalsHtmxController(
            new KsefModuleReadinessInspector(new SqlKsefIntegrationConfigReader($pdo, AppTier::workspace())),
            $c->get(TwigEnvironment::class),
            $c->has(Psr17Factory::class) ? $c->get(Psr17Factory::class) : new Psr17Factory(),
            $c->has(PermissionContextFactory::class) ? $c->get(PermissionContextFactory::class) : null,
            $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
        );
    },
];
