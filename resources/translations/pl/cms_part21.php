<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'vault_hydration_pending_title'   => 'Ładowanie bezpiecznej przestrzeni...',
    'vault_hydration_pending_desc'    =>
        'Twoje dane są pobierane wyłącznie na żądanie i automatycznie usuwane po zakończeniu sesji. '
        . 'Synchronizacja może potrwać 1–3 min.',
    'vault_hydration_denied_title'    => 'Dostęp tymczasowo niedostępny',
    'vault_hydration_denied_desc'     =>
        'Żądanie na żądanie nie mogło zostać zrealizowane lub przekroczono tymczasowy limit zapytań. Spróbuj ponownie.',
    'vault_shared_resource_title'     => 'Bezpieczny udostępniony dokument',
    'vault_password_unlock_title'     => 'Zasób chroniony hasłem',
    'vault_password_unlock_desc'      =>
        'Wprowadź hasło dostępu przekazane wraz z linkiem, aby pobrać ten dokument na żądanie.',
    'vault_password_invalid'          => 'Nieprawidłowe hasło dostępu.',
    'vault_password_label'            => 'Hasło dostępu',
    'vault_unlock_button'             => 'Odblokuj zasób',
    'vault_submission_received_title' => 'Potwierdzenie zostało zapisane',
    'vault_submission_received_desc'  =>
        'Twoja odpowiedź została bezpiecznie przekazana do realizacji, a dane tymczasowe zostały wyczyszczone.',
    'vault_download_file'             => 'Pobierz plik',
    'vault_signer_name'               => 'Imię i nazwisko osoby podpisującej',
    'vault_accept_quote'              => 'Zaakceptuj i podpisz ofertę',
    'vault_reject_quote'              => 'Odrzuć ofertę',
    'vault_submitter_name'            => 'Twoje imię i nazwisko',
    'vault_form_response'             => 'Odpowiedź',
    'vault_submit_form'               => 'Wyślij formularz',
    'vault_grant_locked'              =>
        'Dostęp do tego linku został tymczasowo zablokowany po zbyt wielu błędnych próbach wpisania hasła.',
    'vault_grant_unavailable'         =>
        'Ten udostępniony link jest nieprawidłowy, wygasł lub został już wykorzystany.',
    'vault_newsletter_confirm_desc'   => 'Potwierdź subskrypcję newslettera dla adresu:',
    'vault_newsletter_confirm_btn'    => 'Potwierdź subskrypcję',
    'vault_newsletter_manage_desc'    => 'Zarządzaj aktywnymi subskrypcjami newslettera dla adresu:',
    'vault_newsletter_save_prefs'     => 'Zapisz wybrane',
    'vault_newsletter_unsub_all'      => 'Wypisz ze wszystkich',
    'vault_inquiry_reply_label'       => 'Twoja odpowiedź',
    'vault_inquiry_reply_btn'         => 'Wyślij odpowiedź',
    'account_access_denied_title'     => 'Dostęp ograniczony',
    'account_access_denied_desc'      =>
        'Twój aktualny profil klienta nie posiada uprawnień do przeglądania tej sekcji.',
    'account_invoices_nav'            => 'Faktury',
    'account_invoices_title'          => 'Faktury i dokumenty księgowe',
    'account_invoices_subtitle'       =>
        'Pobieraj faktury VAT oraz ustrukturyzowane dokumenty KSeF wystawione do Twoich zamówień.',
    'account_invoices_empty_title'    => 'Brak wystawionych faktur',
    'account_invoices_empty_desc'     =>
        'Faktury VAT pojawią się tutaj automatycznie po zafakturowaniu zamówienia.',
    'account_invoice_no_col'          => 'Nr faktury',
    'account_invoice_date_col'        => 'Data wystawienia',
    'account_no_orders_title'         => 'Brak złożonych zamówień',
    'portal_appt_subject_placeholder' => 'Wdrożenie / Audyt techniczny',
    'b2b_matrix_hint'                 =>
        'Wpisz ilości dla wielu kodów SKU i dodaj wybrane pozycje jednym kliknięciem.',
    'b2b_bulk_add_btn'                => 'Dodaj wpisane ilości do koszyka',
    'search_box_placeholder'          => 'Szukaj produktów, kodów SKU, artykułów...',
    'attr_shipyard_package'           => 'Pakiet wyposażenia stoczniowego',
    'tickets_mobile_filters_btn'      => 'Filtruj zgłoszenia',
    'privacy_auth_status_success'     => 'Sukces',
    'privacy_auth_status_failed'      => 'Odmowa',
    'privacy_auth_reason_0'           => 'Adres IP zablokowany',
    'privacy_auth_reason_1'           => 'Nieprawidłowy login lub brak konta',
    'privacy_auth_reason_2'           => 'Nieprawidłowe hasło',
    'privacy_auth_reason_3'           => 'Nieprawidłowy kod MFA',
    'privacy_auth_reason_4'           => 'Konto zablokowane (błędne próby)',
    'privacy_auth_reason_5'           => 'Odmowa logowania SSO',
    'privacy_auth_reason_6'           => 'Wymagana konfiguracja MFA',
    'privacy_auth_reason_9'           => 'Zalogowano pomyślnie',
    'privacy_auth_reason_10'          => 'Zarejestrowano i zalogowano',
    'privacy_auth_reason_11'          => 'Wylogowano',
    'privacy_auth_reason_12'          => 'Sesja wygasła',
    'b2b_load_approved_cart_btn'      => 'Wczytaj zatwierdzony koszyk',
    'order_cancel_or_return_email_only' =>
        'Aby anulować złożone zamówienie lub zgłosić odstąpienie od umowy, skontaktuj się z nami mailowo',
    'ticket_cat_software'             => 'Oprogramowanie',
];
