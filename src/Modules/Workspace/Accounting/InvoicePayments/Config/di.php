<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Hook\InvoicePaymentMmLinkHook;
use Psr\Container\ContainerInterface;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['all'],
    ModuleDiKeyAggregator::RELATION_MM_HOOKS_KEY => static fn(ContainerInterface $c): array => [
        new InvoicePaymentMmLinkHook(
            $c->has(PDO::class) ? $c->get(PDO::class) : null,
            $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
        ),
    ],
];
