<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    // Customer Account & Auth v2 (F7)
    'account_nav_aria'                 => 'Sekcje konta klienta',
    'account_pending_payment_title'    => 'Masz zamówienia oczekujące na płatność ({count})',
    'account_pending_payment_cta'      => 'Przejdź do zamówienia',
    'account_default_address_title'    => 'Domyślny adres dostawy',
    'account_default_address_empty'    => 'Nie zapisano jeszcze domyślnego adresu. '
        . 'Zostanie zapisany automatycznie przy kolejnym zamówieniu.',
    'account_manage_profile_btn'       => 'Zarządzaj profilem',
    'account_buy_again_btn'            => 'Kup ponownie',
    'account_more_actions_btn'         => 'Więcej akcji',
    'account_card_actions_aria'        => 'Akcje rekordu',

    // Auth & Registration v2 (F7)
    'auth_cart_item_one'               => 'pozycja',
    'auth_cart_item_few'               => 'pozycje',
    'auth_cart_item_many'              => 'pozycji',
    'auth_cart_waiting_suffix'         => 'czeka w koszyku',
    'auth_register_step_essentials'    => 'Dane logowania',
    'auth_register_optional_details'   => 'Dodaj imię, telefon lub dane firmy (opcjonalnie)',
    'auth_register_quick_hint'         => 'Dane adresowe uzupełnisz wygodnie przy pierwszym zamówieniu.',
    'auth_register_b2b_toggle'         => 'Rejestracja firmowa (faktura VAT / B2B)',
];
