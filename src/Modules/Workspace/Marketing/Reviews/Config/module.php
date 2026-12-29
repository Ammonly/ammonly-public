<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 104,
    'name' => 'reviews',
    'label' => 'Product Reviews',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('reviews'),
    'table_alias' => 'crev',
    'route_url' => '/reviews',
    'api_endpoint' => '/api/v1/engine/reviews/list',
    'icon_class' => 'bi bi-star-half',
    'description' => 'Storefront customer product reviews, star ratings, moderation, and seller replies',
    'tier' => 'workspace',
    'pack' => 'Marketing',
    'allowed_profiles' => ['workspace'],
    'has_kanban' => true,
    'kanban_field_name' => 'review_status',
    'prefix' => [
        'code' => 'REV',
        'field_key' => 'review_number',
        'pattern' => 'REV/{YYYY}/{NR}',
        'leading_zeros' => 5,
    ],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access product reviews module',
        'create' => 'Create new product review',
        'edit' => 'Moderate and reply to product review',
        'delete' => 'Delete product review',
    ],
    'settings' => [],
    'cron' => [],
];
