<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'integrations',
    'is_configuration' => true,
    'label' => 'Integrations',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('integrations'),
    'table_alias' => 'integ',
    'route_url' => '/automation/integrations',
    'api_endpoint' => '/api/v1/engine/integrations/list',
    'icon_class' => 'bi bi-plug',
    'description' => 'External third-party API service integrations and tokens',
    'tier' => 'panel',
    'pack' => 'Automation',
    'allowed_profiles' => array_values(array_map(
        static fn($d): string => $d->name,
        array_filter(
            \App\Core\Tier\Domain\Service\TierRegistry::all(),
            static fn($d): bool => !$d->hasCapability('cms') && !$d->exposesGuestPlane()
        )
    )),
    'menu' => [
        'parent' => 'automation',
        'parent_label' => 'Automation',
        'parent_icon' => 'bi bi-robot',
        'label' => 'Integrations',
        'icon' => 'bi bi-plug',
        'sort_order' => 40,
    ],
    'dependencies' => [],
    'assets' => [
        'also_when_modules' => ['logs_ai_chat'],
        'shell_scripts'     => [
            '/assets/engine/ai/ai-copilot-admin.js',
            '/assets/engine/asr/tinyasr-integration-admin.js',
        ],
    ],
    'permissions' => [
        'access' => 'Access integrations module',
        'create' => 'Create integrations record',
        'edit' => 'Edit integrations record',
        'delete' => 'Delete integrations record',
    ],
    'settings' => [],
    'cron' => [],
];
