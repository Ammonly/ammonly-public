<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 250,
    'name' => 'impersonation',
    'is_configuration' => true,
    'is_panel_managed' => true,
    'label' => 'Impersonation',
    'type' => 'dynamic',
    'tier' => 'panel',
    'pack' => 'Identity',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleSubTable('user_impersonation_grants'),
    'table_alias' => 'imp',
    'route_url' => '/system/impersonation',
    'api_endpoint' => '/api/v1/system/impersonation',
    'icon_class' => 'bi bi-arrow-left-right',
    'description' => 'User impersonation and session proxy management',
    'allowed_profiles' => ['panel'],
    'has_list' => 1,
    'has_grid' => 0,
];
