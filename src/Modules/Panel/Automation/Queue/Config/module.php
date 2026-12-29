<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'automation_queue',
    'is_configuration' => true,
    'label' => 'Task Queue',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('queue'),
    'table_alias' => 'q',
    'route_url' => '/automation/queue',
    'api_endpoint' => '/api/v1/engine/automation_queue/list',
    'icon_class' => 'bi bi-stack',
    'description' => 'Background task processing and job queue monitor',
    'id' => 20,
    'tier' => 'panel',
    'pack' => 'Automation',
    'assets' => ['disable_engine_create' => true],
    'allowed_profiles' => array_values(array_map(
        static fn($d): string => $d->name,
        array_filter(
            \App\Core\Tier\Domain\Service\TierRegistry::all(),
            static fn($d): bool => !$d->isExtensionTier && !$d->hasCapability('cms') && !$d->exposesGuestPlane()
        )
    )),
    'menu' => [
        'parent' => 'automation',
        'parent_label' => 'Automation',
        'parent_icon' => 'bi bi-robot',
        'sort_order' => 30,
        'label' => 'Task Queue',
        'icon' => 'bi bi-stack',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access task queue',
        'delete' => 'Delete queue task',
    ],
    'settings' => [],
    'cron' => [],
];
