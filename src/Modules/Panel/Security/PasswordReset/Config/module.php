<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'user_password_resets',
    'is_configuration' => true,
    'label' => 'Password Reset',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('user_password_resets'),
    'table_alias' => 'upr',
    'route_url' => '/security/password-resets',
    'api_endpoint' => '/api/v1/engine/user_password_resets/list',
    'icon_class' => 'bi bi-shield-lock',
    'description' => 'Password reset token generation and audit registry',
    'tier' => 'panel',
    'pack' => 'Security',
    'allowed_profiles' => array (
      0 => 'panel',
    ),
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-shield-check',
        'sort_order' => 20,
        'label' => 'Password Reset',
        'icon' => 'bi bi-key',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access password reset tokens registry',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
