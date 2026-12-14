<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 2085,
    'name' => 'comments',
    'label' => 'Comments',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('comments'),
    'table_alias' => 'cmm',
    'route_url' => '/comments',
    'api_endpoint' => '/api/v1/engine/comments/list',
    'icon_class' => 'bi bi-chat-left-text',
    'description' => 'Discussion timeline, internal notes, and communication history for Helpdesk',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
