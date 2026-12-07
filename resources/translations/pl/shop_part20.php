<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'reg_email_verify_cta'             => 'Potwierdzam adres e-mail',
    'reg_email_verify_intro'           =>
        'Dziękujemy za rejestrację w sklepie {shop}. Potwierdź, że ten adres e-mail należy do Ciebie. Do tego czasu '
        . 'zamówienia i zgłoszenia powiązane z tym adresem nie są widoczne na koncie.',
    'reg_email_verify_security_note'   =>
        'Link jest ważny przez {hours} h i działa tylko po zalogowaniu na nowe konto. Jeśli to nie Ty zakładałeś '
        . 'konto, nie potwierdzaj adresu: użyj opcji „Nie pamiętam hasła” w sklepie, aby przejąć konto, albo '
        . 'zignoruj tę wiadomość.',
    'reg_email_verify_subject'         => '[{shop}] Potwierdź swój adres e-mail',
    'verify_email_back_to_account'     => 'Wróć do mojego konta',
    'verify_email_banner_body'         =>
        'Wysłaliśmy link potwierdzający na adres {email}. Do czasu potwierdzenia zamówienia złożone bez logowania '
        . 'oraz zgłoszenia powiązane z tym adresem nie są tutaj widoczne.',
    'verify_email_banner_title'        => 'Potwierdź swój adres e-mail',
    'verify_email_cta'                 => 'Potwierdź adres e-mail',
    'verify_email_eyebrow'             => 'Bezpieczeństwo konta',
    'verify_email_heading'             => 'Potwierdzenie adresu e-mail',
    'verify_email_login_cta'           => 'Zaloguj się',
    'verify_email_resend_cta'          => 'Wyślij link ponownie',
    'verify_email_state_confirm'       => 'Potwierdź, że adres e-mail tego konta należy do Ciebie.',
    'verify_email_state_done'          => 'Adres e-mail tego konta jest potwierdzony.',
    'verify_email_state_invalid'       =>
        'Ten link potwierdzający jest nieprawidłowy, wygasł albo został wystawiony dla innego konta.',
    'verify_email_state_login_required' =>
        'Zaloguj się na zarejestrowane konto i otwórz link ponownie, aby dokończyć potwierdzenie. Jeśli to nie Ty '
        . 'zakładałeś to konto, zresetuj jego hasło, aby je przejąć.',
    'verify_email_state_resend_wait'   =>
        'Link został wysłany przed chwilą. Sprawdź skrzynkę i spróbuj ponownie za kilka minut.',
    'verify_email_state_resent'        => 'Nowy link potwierdzający został wysłany na Twój adres e-mail.',
    'verify_email_takeover_cta'        => 'To nie ja zakładałem to konto',
    'published_at'                     => 'Opublikowano:',
    'shop_price_net_plus_vat'          => 'netto + VAT',
];
