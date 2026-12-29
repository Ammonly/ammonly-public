<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Modules\Workspace\Desk\Emails\Application\Hook\MailCredentialAadLifecycleHook;
use Psr\Container\ContainerInterface;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['all'],
    ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY => static fn(ContainerInterface $c): array => [
        new MailCredentialAadLifecycleHook($c->has(PDO::class) ? $c->get(PDO::class) : null),
    ],
];
