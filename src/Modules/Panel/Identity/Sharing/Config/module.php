<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 245,
    'name' => 'system_sharing',
    'is_configuration' => true,
    'is_panel_managed' => true,
    'label' => 'Sharing',
    'type' => 'dynamic',
    'tier' => 'panel',
    'pack' => 'Identity',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('sharing_field_policies'),
    'table_alias' => 'shpol',
    'route_url' => '/system/sharing',
    'api_endpoint' => '/api/v1/security/sharing-policies',
    'icon_class' => 'bi bi-share-fill',
    'description' => 'Per-tier, per-module governance of Owner, Co-owners, and Shared With fields',
    'allowed_profiles' => ['panel'],
    'default_view' => 'tree',
    'has_list' => 0,
    'has_grid' => 0,
    'has_tree' => true,
];
