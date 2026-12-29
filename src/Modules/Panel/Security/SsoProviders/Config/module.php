<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 285,
    'name' => 'sso_providers',
    'is_configuration' => true,
    'is_panel_managed' => true,
    'label' => 'SSO Providers',
    'type' => 'crud',
    'tier' => 'panel',
    'pack' => 'Security',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleSubTable('sso_providers'),
    'table_alias' => 'ssop',
    'route_url' => '/security/sso-providers',
    'api_endpoint' => '/api/v1/engine/sso_providers/list',
    'icon_class' => 'bi bi-person-check',
    'description' => 'SAML 2.0 and OpenID Connect federated identity providers manager',
    'allowed_profiles' => ['panel'],
    'has_list' => true,
    'has_grid' => false,
];
