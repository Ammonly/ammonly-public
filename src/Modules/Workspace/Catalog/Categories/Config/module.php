<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 94,
    'name' => 'categories',
    'label' => 'Categories',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('categories'),
    'table_alias' => 'cat',
    'route_url' => '/categories',
    'api_endpoint' => '/api/v1/engine/categories/list',
    'icon_class' => 'bi bi-diagram-3',
    'description' => 'Catalog of content, product, and service categories in the system',
    'tier' => 'workspace',
    'pack' => 'Catalog',
    'is_panel_managed' => true,
    'is_configuration' => false,
    'has_tree' => true,
    'allowed_profiles' => ['workspace'],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access categories module',
        'create' => 'Create category',
        'edit' => 'Edit category',
        'delete' => 'Delete category',
    ],
    'settings' => [],
    'cron' => [],
];
