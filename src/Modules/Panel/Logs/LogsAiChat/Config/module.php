<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name'             => 'logs_ai_chat',
    'is_configuration' => true,
    'label'            => 'AI Chat Logs',
    'type'             => 'log',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('ai_chat'),
    'table_alias'      => 'laic',
    'route_url'        => '/logs/ai-chat',
    'api_endpoint'     => '/api/v1/engine/logs_ai_chat/list',
    'icon_class'       => 'bi bi-stars',
    'description'      => 'Immutable chronological audit log of AI Copilot prompts, responses, and proposals',
    'tier'             => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu'             => [
        'parent'       => 'group_audit_logs',
        'parent_label' => 'Audit & Logs',
        'parent_icon'  => 'bi bi-shield-check',
        'sort_order'   => 96,
        'label'        => 'AI Chat Logs',
        'icon'         => 'bi bi-stars',
    ],
    'dependencies' => [],
    'permissions'  => [
        'access' => 'Access AI Copilot chronological audit logs',
    ],
    'settings' => [],
    'cron'     => [],
];
