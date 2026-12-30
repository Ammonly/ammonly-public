<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 230,
    'name' => 'system_access',
    'is_configuration' => true,
    'is_panel_managed' => true,
    'label' => 'Access Rules',
    'type' => 'crud',
    'tier' => 'panel',
    'pack' => 'Identity',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('access'),
    'table_alias' => 'acc',
    'route_url' => '/system/access',
    'api_endpoint' => '/api/v1/engine/system_access/list',
    'icon_class' => 'bi bi-shield-lock-fill',
    'description' => 'Record visibility and declarative sharing access profiles',
    'allowed_profiles' => ['panel'],
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'default_view' => 'tree',
];
