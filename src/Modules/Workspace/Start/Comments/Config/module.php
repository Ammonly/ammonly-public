<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-chat-dots';

return [
    'id' => 85,
    'name' => 'comments',
    'label' => 'Comments',
    'type' => 'crud',
    'archetype' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('comments'),
    'table_alias' => 'cmm',
    'route_url' => '/comments',
    'api_endpoint' => '/api/v1/engine/comments/list',
    'icon_class' => $icon,
    'description' => 'Modern comment timeline and multi-level discussions',
    'tier' => 'workspace',
    'pack' => 'Start',
    'allowed_profiles' => ['workspace'],
    'assets' => [
        'workload_only' => true,
        'shell_scripts' => [
            '/assets/modules/comments/comments-caret.js',
            '/assets/modules/comments/comments-editor.js',
            '/assets/modules/comments/comments-autocomplete.js',
            '/assets/modules/comments/comments-timeline.js',
        ],
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access comments module',
      'create' => 'Create new comment',
      'edit' => 'Edit comment',
      'delete' => 'Delete comment',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
    'menu' => [
        'parent' => 'tools',
        'sort_order' => 40,
        'parent_label' => 'Tools',
        'parent_icon' => 'bi bi-tools',
        'label' => 'Comments',
        'icon' => $icon,
    ],
];
