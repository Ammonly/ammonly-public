<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 145,
    'name' => 'forms',
    'label' => 'Forms',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('form_submissions'),
    'table_alias' => 'fsub',
    'route_url' => '/forms',
    'api_endpoint' => '/api/v1/engine/forms/list',
    'icon_class' => 'bi bi-ui-checks-grid',
    'description' => 'Unified immutable form submission, GDPR consent wording, campaign, and DOI event ledger',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'system_key' => 'crm.forms',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'tools',
        'parent_label' => 'Tools',
        'parent_icon' => 'bi bi-tools',
        'label' => 'Forms',
        'icon' => 'bi bi-ui-checks-grid',
        'sort_order' => 35,
    ],
    'dependencies' => ['contacts', 'campaigns'],
    'permissions' => [
        'access' => 'Access forms ledger',
        'create' => 'Create form submission event',
        'edit' => 'Edit form submission event',
        'delete' => 'Delete form submission event',
    ],
    'settings' => [],
    'cron' => [],
];
