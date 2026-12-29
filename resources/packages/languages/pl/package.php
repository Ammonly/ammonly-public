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
    'special_access' => 1,
    'is_default' => false,
    'sort_order' => 20,
    'translations_path' => 'resources/translations/pl',
    'allowed_profiles' => ['all'],
    'associations' => [
        ['context' => 'cms_pages', 'entity_id' => 1, 'language_code' => 'pl', 'association_key' => 'assoc_page_about'],
        ['context' => 'cms_pages', 'entity_id' => 2, 'language_code' => 'pl', 'association_key' => 'assoc_page_terms'],
        [
            'context' => 'cms_pages',
            'entity_id' => 3,
            'language_code' => 'pl',
            'association_key' => 'assoc_page_privacy',
        ],
        [
            'context' => 'cms_pages',
            'entity_id' => 4,
            'language_code' => 'pl',
            'association_key' => 'assoc_page_contact',
        ],
    ],
];
