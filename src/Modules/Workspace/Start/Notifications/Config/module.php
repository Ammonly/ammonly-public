<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1050,
    'name' => 'notifications',
    'label' => 'Notifications',
    'type' => 'crud',
    'tier' => 'workspace',
    'pack' => 'Start',
    'is_panel_managed' => true,
    'version' => '2.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('notifications'),
    'table_alias' => 'ntf',
    'route_url' => '/notifications',
    'api_endpoint' => '/api/v1/engine/notifications/list',
    'icon_class' => 'bi bi-bell',
    'description' => 'Workspace notifications, banners, and user alerts',
    'allowed_profiles' => ['workspace'],
    'permissions' => ['access' => 'Access workspace notifications'],
];
