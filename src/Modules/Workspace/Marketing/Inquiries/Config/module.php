<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 102,
    'name' => 'inquiries',
    'label' => 'Inquiries',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('inquiries'),
    'table_alias' => 'inq',
    'route_url' => '/inquiries',
    'api_endpoint' => '/api/v1/engine/inquiries/list',
    'icon_class' => 'bi bi-chat-square-text',
    'description' => 'Storefront product/service customer inquiries and Q&A thread management',
    'tier' => 'workspace',
    'pack' => 'Marketing',
    'allowed_profiles' => ['workspace'],
    'has_kanban' => true,
    'kanban_field_name' => 'inquiry_status',
    'prefix' => [
        'code' => 'INQ',
        'field_key' => 'inquiry_number',
        'pattern' => 'INQ/{YYYY}/{NR}',
        'leading_zeros' => 5,
    ],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access inquiries module',
        'create' => 'Create new inquiry',
        'edit' => 'Edit existing inquiry',
        'delete' => 'Delete inquiry',
    ],
    'settings' => [],
    'cron' => [],
];
