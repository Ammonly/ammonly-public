<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Modules\Panel\Automation\Workflows\Application\Hook\AutomationPostPersistActionHandler;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['all'],
    ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY => static function (): array {
        $handler = new AutomationPostPersistActionHandler();

        return [
            'evaluate_ticket_sla'         => $handler,
            'recalculate_contract_budget' => $handler,
            'sync_account_lockout'        => $handler,
        ];
    },
];
