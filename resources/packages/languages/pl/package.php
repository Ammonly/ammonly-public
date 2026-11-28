<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'record_id' => 2,
    'name' => 'language_pl',
    'type' => 'language',
    'code' => 'pl',
    'locale' => 'pl_PL',
    'label' => 'Polish',
    'native_name' => 'Polski',
    'direction' => 'ltr',
    'flag_icon' => 'bi bi-flag',
    'version' => '1.0.0',
    'is_active' => true,
    'is_default' => false,
    'sort_order' => 20,
    'translations_path' => 'resources/translations/pl',
    'allowed_profiles' => ['panel', 'helpdesk', 'crm', 'shop'],
    'associations' => [
        ['context' => 'shop_pages', 'entity_id' => 1, 'language_code' => 'pl', 'association_key' => 'assoc_page_about'],
        ['context' => 'shop_pages', 'entity_id' => 2, 'language_code' => 'pl', 'association_key' => 'assoc_page_terms'],
        [
            'context' => 'shop_pages',
            'entity_id' => 3,
            'language_code' => 'pl',
            'association_key' => 'assoc_page_privacy',
        ],
        [
            'context' => 'shop_pages',
            'entity_id' => 4,
            'language_code' => 'pl',
            'association_key' => 'assoc_page_contact',
        ],
        [
            'context' => 'shop_categories',
            'entity_id' => 1,
            'language_code' => 'pl',
            'association_key' => 'assoc_cat_cloud_infra',
        ],
        [
            'context' => 'shop_categories',
            'entity_id' => 2,
            'language_code' => 'pl',
            'association_key' => 'assoc_cat_dedicated_servers',
        ],
        [
            'context' => 'shop_categories',
            'entity_id' => 3,
            'language_code' => 'pl',
            'association_key' => 'assoc_cat_cybersecurity',
        ],
        [
            'context' => 'shop_categories',
            'entity_id' => 4,
            'language_code' => 'pl',
            'association_key' => 'assoc_cat_licenses_support',
        ],
        [
            'context' => 'menu_items',
            'entity_id' => 400,
            'language_code' => 'pl',
            'association_key' => 'assoc_menu_shop_home',
        ],
        [
            'context' => 'menu_items',
            'entity_id' => 401,
            'language_code' => 'pl',
            'association_key' => 'assoc_menu_shop_catalog',
        ],
        [
            'context' => 'menu_items',
            'entity_id' => 402,
            'language_code' => 'pl',
            'association_key' => 'assoc_menu_shop_services',
        ],
        [
            'context' => 'menu_items',
            'entity_id' => 403,
            'language_code' => 'pl',
            'association_key' => 'assoc_menu_shop_cart',
        ],
        [
            'context' => 'menu_items',
            'entity_id' => 404,
            'language_code' => 'pl',
            'association_key' => 'assoc_menu_shop_orders',
        ],
        [
            'context' => 'menu_items',
            'entity_id' => 405,
            'language_code' => 'pl',
            'association_key' => 'assoc_menu_shop_account',
        ],
    ],
];
