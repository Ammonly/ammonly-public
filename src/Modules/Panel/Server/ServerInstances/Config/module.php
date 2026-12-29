<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 335,
    'name' => 'server_instances',
    'is_configuration' => true,
    'label' => 'Server Instances',
    'type' => 'crud',
    'tier' => 'panel',
    'pack' => 'Server',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('tiers'),
    'table_alias' => 'tier',
    'route_url' => '/server/instances',
    'api_endpoint' => '/api/v1/admin/server/instances',
    'icon_class' => 'bi bi-hdd-network',
    'description' => 'Provisioned SaaS tenant instances catalog',
    'allowed_profiles' => ['panel'],
    'has_list' => true,
    'has_grid' => false,
];
