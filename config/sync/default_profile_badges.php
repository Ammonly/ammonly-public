<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative UIType badge mappings for `#1061 sync_profiles` fallback catalog.
 *
 * @return array<string, array<int|string, string>>
 */
$badgeDateTime = 'Date/Time';
$badgeEmailUrl = 'Email/URL';

return [
    'uitype_category_badges' => [
        'textual'   => 'Text',
        'numeric'   => 'Number',
        'currency'  => 'Currency',
        'financial' => 'Currency',
        'temporal'  => $badgeDateTime,
        'datetime'  => $badgeDateTime,
        'boolean'   => 'Boolean',
        'picklist'  => 'Picklist',
        'selection' => 'Picklist',
        'user'      => 'User',
        'relation'  => 'Relation',
        'reference' => 'Relation',
        'contact'   => $badgeEmailUrl,
        'rating'    => 'Rating',
    ],
    'uitype_name_badges' => [
        'string_input'      => 'Text',
        'text_area'         => 'Text',
        'email_input'       => 'Text',
        'ip_address'        => 'Text',
        'autonumber'        => 'Text',
        'integer_number'    => 'Number',
        'decimal_number'    => 'Number',
        'currency_amount'   => 'Currency',
        'date_picker'       => $badgeDateTime,
        'datetime_picker'   => $badgeDateTime,
        'boolean_toggle'    => 'Boolean',
        'checkbox_input'    => 'Boolean',
        'switch_toggle'     => 'Boolean',
        'single_select'     => 'Picklist',
        'multi_select'      => 'Picklist',
        'user_reference'    => 'User',
        'entity_reference'  => 'Relation',
        'company_reference' => 'Relation',
        'module_reference'  => 'Relation',
        'contact_reference' => 'Relation',
        'shared_emails'     => $badgeEmailUrl,
        'url_external'      => $badgeEmailUrl,
        'star_rating'       => 'Rating',
    ],
    'uitype_id_fallback_badges' => [
        1001 => 'Text', 1002 => 'Text', 1003 => 'Text', 1004 => 'Text', 1005 => 'Text',
        2001 => 'Number', 2002 => 'Number',
        3001 => 'Currency',
        4001 => $badgeDateTime, 4002 => $badgeDateTime,
        5001 => 'Boolean', 5002 => 'Boolean', 5003 => 'Boolean',
        6001 => 'Picklist', 6002 => 'Picklist',
        7001 => 'Relation', 7002 => 'Relation', 7003 => 'Relation', 7004 => 'User',
        7005 => 'Relation', 7009 => $badgeEmailUrl,
        8001 => $badgeEmailUrl,
        9001 => 'Rating',
    ],
];
