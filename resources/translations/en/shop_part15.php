<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    // Customer Account & Auth v2 (F7)
    'account_nav_aria'                 => 'Customer account sections',
    'account_pending_payment_title'    => 'You have {count} order(s) awaiting payment',
    'account_pending_payment_cta'      => 'Review order',
    'account_default_address_title'    => 'Default shipping address',
    'account_default_address_empty'    => 'No saved shipping address yet. '
        . 'It will be saved automatically during your next checkout.',
    'account_manage_profile_btn'       => 'Manage profile',
    'account_buy_again_btn'            => 'Buy again',
    'account_more_actions_btn'         => 'More actions',
    'account_card_actions_aria'        => 'Record actions',

    // Auth & Registration v2 (F7)
    'auth_cart_item_one'               => 'item',
    'auth_cart_item_few'               => 'items',
    'auth_cart_item_many'              => 'items',
    'auth_cart_waiting_suffix'         => 'waiting in your cart',
    'auth_register_step_essentials'    => 'Account credentials',
    'auth_register_optional_details'   => 'Add name, phone or company details (optional)',
    'auth_register_quick_hint'         => 'You can complete your delivery address during your first checkout.',
    'auth_register_b2b_toggle'         => 'Register as a business (VAT invoice / B2B)',
];
