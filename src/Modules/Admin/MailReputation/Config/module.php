<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 58,
    'name' => 'mail_reputation',
    'label' => 'Mail Reputation',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('mail_reputation'),
    'table_alias' => 'mrep',
    'route_url' => '/mail/reputation',
    'api_endpoint' => '/htmx/engine/mail_reputation/list',
    'icon_class' => 'bi bi-shield-check',
    'description' => 'Domain and IP email reputation, trusted senders, RBL/CERT.pl telemetry, and admin overrides',
    'tier' => 'panel',
    'is_panel_managed' => true,
    'allowed_profiles' => array_values(array_map(
        static fn($d): string => $d->name,
        array_filter(
            \App\Core\Tier\Domain\Service\TierRegistry::all(),
            static fn($d): bool => !$d->hasCapability('storefront')
        )
    )),
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'section_id' => 5802,
            'sort_order' => 10,
        ],
        'name' => [
            'label' => 'Target Label',
            'uitype' => 1001,
            'is_mandatory' => true,
            'validation_rules' => ['is_link' => true],
            'section_id' => 5801,
            'sort_order' => 20,
        ],
        'target_type' => [
            'label' => 'Target Type',
            'uitype' => 6001,
            'picklist_id' => 5801,
            'is_mandatory' => true,
            'default_value' => 'domain',
            'section_id' => 5801,
            'sort_order' => 30,
        ],
        'target_value' => [
            'label' => 'Domain / IP / Email',
            'uitype' => 1001,
            'is_mandatory' => true,
            'section_id' => 5801,
            'sort_order' => 40,
        ],
        'effective_status' => [
            'label' => 'Effective Status',
            'uitype' => 6001,
            'picklist_id' => 5802,
            'is_mandatory' => true,
            'default_value' => 'neutral',
            'section_id' => 5801,
            'sort_order' => 50,
        ],
        'computed_status' => [
            'label' => 'Automated Status',
            'uitype' => 6001,
            'picklist_id' => 5802,
            'is_readonly' => true,
            'default_value' => 'neutral',
            'section_id' => 5801,
            'sort_order' => 60,
        ],
        'user_trusted' => [
            'label' => 'Added to Trusted Senders',
            'uitype' => 5001,
            'default_value' => '0',
            'section_id' => 5801,
            'sort_order' => 70,
        ],
        'admin_override' => [
            'label' => 'Admin Override Policy',
            'uitype' => 6001,
            'picklist_id' => 5803,
            'default_value' => 'none',
            'section_id' => 5801,
            'sort_order' => 80,
        ],
        'override_reason' => [
            'label' => 'Override Justification',
            'uitype' => 1002,
            'section_id' => 5801,
            'sort_order' => 90,
        ],
        'incidents_window_count' => [
            'label' => 'Incidents (Lookback Window)',
            'uitype' => 2001,
            'is_readonly' => true,
            'default_value' => '0',
            'section_id' => 5801,
            'sort_order' => 100,
        ],
        'last_incident_at' => [
            'label' => 'Last Incident At',
            'uitype' => 4002,
            'is_readonly' => true,
            'section_id' => 5801,
            'sort_order' => 110,
        ],
        'last_incident_summary' => [
            'label' => 'Last Incident Summary',
            'uitype' => 1002,
            'is_readonly' => true,
            'section_id' => 5801,
            'sort_order' => 120,
        ],
        'special_access' => [
            'label' => 'Special Access',
            'uitype' => 6001,
            'picklist_id' => 80,
            'default_value' => '1',
            'is_system' => true,
            'is_readonly' => true,
            'section_id' => 5802,
            'sort_order' => 960,
        ],
    ],
    'menu' => [
        'parent' => 'group_mail',
        'parent_label' => 'Mail',
        'parent_icon' => 'bi bi-envelope',
        'sort_order' => 45,
        'label' => 'Mail Reputation',
        'icon' => 'bi bi-shield-check',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access mail reputation registry',
        'create' => 'Create mail reputation rule',
        'edit' => 'Edit mail reputation rule and override status',
        'delete' => 'Archive or delete mail reputation rule',
    ],
    'settings' => [],
    'cron' => [],
];
