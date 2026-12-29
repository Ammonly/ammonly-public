<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Modules\Workspace\Support\KnowledgeBase\Application\Service\KnowledgeBaseTicketPublisherService;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['@non_cms'],
    ModuleDiKeyAggregator::EXTENDED_ACTION_FACTORIES_KEY => static fn(): array => [
        'kb_publisher' => static fn(PDO $conn, PermissionGuard $guard): KnowledgeBaseTicketPublisherService
            => new KnowledgeBaseTicketPublisherService($conn, $guard),
    ],
];
