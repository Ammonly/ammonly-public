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
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('comments'),
    'table_alias' => 'cmm',
    'route_url' => '/comments',
    'api_endpoint' => '/api/v1/engine/comments/list',
    'icon_class' => $icon,
    'description' => 'Modern comment timeline and multi-level discussions',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'sections' => array (
      0 =>
      array (
        'key' => 'basic',
        'label' => 'Basic',
        'icon' => 'bi bi-chat-left-text',
      ),
      1 =>
      array (
        'key' => 'relations',
        'label' => 'Business Relations',
        'icon' => 'bi bi-diagram-3',
      ),
      2 =>
      array (
        'key' => 'system',
        'label' => 'System',
        'icon' => 'bi bi-gear',
      ),
    ),
    'filters' => array (
      0 =>
      array (
        'name' => 'all',
        'label' => 'All Comments',
        'icon_class' => $icon,
        'visible_fields' =>
        array (
          0 => 'content',
          1 => 'is_pinned',
          2 => 'is_verified',
          3 => 'target_module',
          4 => 'target_record_id',
          5 => 'owner',
          6 => 'created_at',
        ),
        'default_sort' => 'created_at',
        'default_order' => 'DESC',
        'per_page' => 25,
        'is_default' => 1,
      ),
    ),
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
