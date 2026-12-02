<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 59,
    'name' => 'mail_reputation_events',
    'label' => 'Mail Reputation Events',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('mail_reputation'),
    'table_alias' => 'mrepe',
    'route_url' => '/logs/mail-reputation',
    'api_endpoint' => '/htmx/engine/mail_reputation_events/list',
    'icon_class' => 'bi bi-journal-medical',
    'description' => 'Audit and security telemetry events linked 1:M to mail reputation domains and IPs',
    'tier_id' => 1,
    'tier' => 'panel',
    'allowed_profiles' => array_values(array_map(
        static fn($d): string => $d->name,
        array_filter(
            \App\Core\Tier\Domain\Service\TierRegistry::all(),
            static fn($d): bool => !$d->hasCapability('storefront')
        )
    )),
    'menu' => [
        'parent' => 'group_audit_logs',
        'parent_label' => 'Audit & Logs',
        'parent_icon' => 'bi bi-shield-check',
        'sort_order' => 19,
        'label' => 'Mail Reputation Events',
        'icon' => 'bi bi-journal-medical',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access mail reputation telemetry events',
    ],
    'settings' => [],
    'cron' => [],
];
