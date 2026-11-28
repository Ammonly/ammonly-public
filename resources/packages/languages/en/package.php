<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'record_id' => 1,
    'name' => 'language_en',
    'type' => 'language',
    'code' => 'en',
    'locale' => 'en_US',
    'label' => 'English',
    'native_name' => 'English (US)',
    'direction' => 'ltr',
    'flag_icon' => 'bi bi-globe',
    'version' => '1.0.0',
    'is_active' => true,
    'is_default' => true,
    'sort_order' => 10,
    'translations_path' => 'resources/translations/en',
    'allowed_profiles' => ['panel', 'helpdesk', 'crm', 'shop'],
    'associations' => [
        ['context' => 'shop_pages', 'entity_id' => 5, 'language_code' => 'en', 'association_key' => 'assoc_page_about'],
        ['context' => 'shop_pages', 'entity_id' => 6, 'language_code' => 'en', 'association_key' => 'assoc_page_terms'],
        [
            'context' => 'shop_pages',
            'entity_id' => 7,
            'language_code' => 'en',
            'association_key' => 'assoc_page_privacy',
        ],
        [
            'context' => 'shop_pages',
            'entity_id' => 8,
            'language_code' => 'en',
            'association_key' => 'assoc_page_contact',
        ],
    ],
];
