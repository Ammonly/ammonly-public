<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'vault_hydration_pending_title'   => 'Ładowanie bezpiecznej przestrzeni...',
    'vault_hydration_pending_desc'    =>
        'Twoje dane są pobierane wyłącznie na żądanie i automatycznie usuwane po zakończeniu sesji.',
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
];
