<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative module-to-workflow action fallback map for pre-DB / minimal unit-test schemas.
 *
 * At runtime, `#65 Workflows` (`{prefix}mod_workflows_records`) is the authoritative source of truth
 * so administrators can enable, disable, or customize each rule from `/automation/workflows`.
 * When `mod_workflows_records` is absent in minimal unit-test SQLite fixtures or no `WorkflowEngineInterface`
 * is attached, `CrudPostPersistHookDispatcher` dispatches these reusable workflow action nodes directly.
 *
 * @return array<string, mixed>
 */
return [
    'post_persist_actions' => [
        'tickets'          => 'evaluate_ticket_sla',
        'work_time'        => 'recalculate_contract_budget',
        'account_lockouts' => 'sync_account_lockout',
        'mail_reputation'  => 'sync_mail_reputation_override',
    ],
    'create_field_defaults' => [
        'orders' => [
            'order_source' => 'manual',
        ],
    ],
];
