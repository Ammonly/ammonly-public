<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB / unit-test fallback catalog for Shop (`s_`) transactional `#22 mail_templates`.
 *
 * @return array<string, array<string, array{subject: string, body_html: string, body_text: string}>>
 */
$entry = static fn(string $subj, string $html, string $txt): array => [
    'subject'   => $subj,
    'body_html' => $html,
    'body_text' => $txt,
];

$greetPl = '<p>{{ email_greeting|default("Dzień dobry,") }}</p>';
$greetEn = '<p>{{ email_greeting|default("Hello,") }}</p>';
$strongOrder = '<strong>{{ order_number }}</strong>';
$orderGrossHtml = $strongOrder . ' ({{ total_gross }} {{ currency }}).</p>';
$orderGrossText = '({{ total_gross }} {{ currency }}): {{ tracking_url }}';
$orderPaidTail = $strongOrder . '.</p>';
$orderShippedMid = $strongOrder . '. <a href="{{ tracking_url }}">';
$couponTail = '{% if coupon_code %}<p><strong>{{ coupon_code }}</strong></p>{% endif %}';
$rmaSubmittedTail = '<strong>{{ complaint_number }}</strong> (#{{ ticket_no }}).</p>';
$rmaSubmittedText = 'RMA {{ complaint_number }} (#{{ ticket_no }}).';
$rmaStatusTail = '<strong>{{ complaint_number }}</strong>: {{ status }}.</p>';
$quoteLinkOpen = '<strong>{{ quote_number }}</strong>: <a href="{{ quote_url }}">';
$reviewLinkOpen = $strongOrder . ': <a href="{{ review_url }}">';
$withdrawalTail = '<strong>{{ return_number }}</strong> ({{ order_number }}, {{ confirmed_at }} UTC).</p>';
$stockLinkOpen = '<strong>{{ product_name }}</strong>. <a href="{{ product_url }}">';

return [
    'SHOP_WELCOME_REGISTRATION' => [
        'pl' => $entry(
            '{{ email_subject|default("Witamy w sklepie " ~ app_name) }}',
            '<h1>{{ email_heading|default("Twoje konto zostało utworzone") }}</h1>' . $greetPl
            . '<p>{{ email_intro|default("Dziękujemy za rejestrację w naszym sklepie.") }}</p>'
            . '<p><a href="{{ account_url }}">{{ email_cta_label|default("Przejdź do konta") }}</a></p>'
            . '<p><small>{{ email_security_note }}</small></p>',
            "{{ app_name }} - {{ email_heading|default(\"Twoje konto zostało utworzone\") }}\n\n"
            . "{{ email_greeting|default(\"Dzień dobry,\") }}\n\n"
            . "{{ email_intro|default(\"Dziękujemy za rejestrację.\") }}\n\n"
            . "{{ email_cta_label|default(\"Przejdź do konta\") }}: {{ account_url }}\n\n{{ email_security_note }}"
        ),
        'en' => $entry(
            '{{ email_subject|default("Welcome to " ~ app_name) }}',
            '<h1>{{ email_heading|default("Your account is ready") }}</h1>' . $greetEn
            . '<p>{{ email_intro|default("Thank you for registering an account with us.") }}</p>'
            . '<p><a href="{{ account_url }}">{{ email_cta_label|default("Open my account") }}</a></p>'
            . '<p><small>{{ email_security_note }}</small></p>',
            "{{ app_name }} - {{ email_heading|default(\"Your account is ready\") }}\n\n"
            . "{{ email_greeting|default(\"Hello,\") }}\n\n"
            . "{{ email_intro|default(\"Thank you for registering.\") }}\n\n"
            . "{{ email_cta_label|default(\"Open my account\") }}: {{ account_url }}\n\n{{ email_security_note }}"
        ),
    ],
    'SHOP_REGISTRATION_EXISTING_ACCOUNT' => [
        'pl' => $entry(
            '{{ email_subject|default("Próba rejestracji istniejącego adresu w " ~ app_name) }}',
            $greetPl
            . '<p>{{ email_intro|default("Ktoś próbował zarejestrować konto dla Twojego adresu e-mail.") }}</p>'
            . '<p><a href="{{ reset_url }}">{{ email_cta_label|default("Zresetuj hasło") }}</a></p>'
            . '<p>{{ email_ttl_notice }}</p><p>{{ email_ignore_notice }}</p>',
            "{{ app_name }} - {{ email_heading|default(\"Odzyskiwanie dostępu\") }}\n\n"
            . "{{ email_greeting|default(\"Dzień dobry,\") }}\n\n"
            . "{{ email_cta_label|default(\"Zresetuj hasło\") }}:\n{{ reset_url }}"
        ),
        'en' => $entry(
            '{{ email_subject|default("Account access notice for " ~ app_name) }}',
            $greetEn
            . '<p>{{ email_intro|default("A registration attempt was made for an email that already '
            . 'has an account.") }}</p>'
            . '<p><a href="{{ reset_url }}">{{ email_cta_label|default("Reset password") }}</a></p>'
            . '<p>{{ email_ttl_notice }}</p><p>{{ email_ignore_notice }}</p>',
            "{{ app_name }} - {{ email_heading|default(\"Account access\") }}\n\n"
            . "{{ email_greeting|default(\"Hello,\") }}\n\n"
            . "{{ email_cta_label|default(\"Reset password\") }}:\n{{ reset_url }}"
        ),
    ],
    'SHOP_ORDER_CONFIRMATION' => [
        'pl' => $entry(
            '{{ email_subject|default("Potwierdzenie zamówienia #" ~ order_number) }}',
            $greetPl . '<p>{{ email_intro|default("Dziękujemy za złożenie zamówienia") }} ' . $orderGrossHtml
            . '<p><a href="{{ tracking_url }}">{{ email_cta_label|default("Śledź zamówienie") }}</a></p>',
            "{{ email_greeting|default(\"Dzień dobry,\") }}\n\nZamówienie {{ order_number }} " . $orderGrossText
        ),
        'en' => $entry(
            '{{ email_subject|default("Order Confirmation #" ~ order_number) }}',
            $greetEn . '<p>{{ email_intro|default("Thank you for placing your order") }} ' . $orderGrossHtml
            . '<p><a href="{{ tracking_url }}">{{ email_cta_label|default("Track your order") }}</a></p>',
            "{{ email_greeting|default(\"Hello,\") }}\n\nOrder {{ order_number }} " . $orderGrossText
        ),
    ],
    'SHOP_ORDER_PAID' => [
        'pl' => $entry(
            '{{ email_subject|default("Płatność przyjęta dla zamówienia #" ~ order_number) }}',
            $greetPl . '<p>{{ email_intro|default("Zaksięgowaliśmy płatność za zamówienie") }} ' . $orderPaidTail,
            "{{ email_greeting|default(\"Dzień dobry,\") }}\n\nOpłacono zamówienie {{ order_number }}."
        ),
        'en' => $entry(
            '{{ email_subject|default("Payment Received for Order #" ~ order_number) }}',
            $greetEn . '<p>{{ email_intro|default("Payment received for order") }} ' . $orderPaidTail,
            "{{ email_greeting|default(\"Hello,\") }}\n\nPayment received for {{ order_number }}."
        ),
    ],
    'SHOP_ORDER_SHIPPED' => [
        'pl' => $entry(
            '{{ email_subject|default("Wysłano zamówienie #" ~ order_number) }}',
            $greetPl . '<p>{{ email_intro|default("Przesyłka zamówienia") }} ' . $orderShippedMid
            . '{{ email_cta_label|default("Śledź przesyłkę") }}</a></p>',
            "{{ email_greeting|default(\"Dzień dobry,\") }}\n\nWysłano {{ order_number }}: {{ tracking_url }}"
        ),
        'en' => $entry(
            '{{ email_subject|default("Order #" ~ order_number ~ " Dispatched") }}',
            $greetEn . '<p>{{ email_intro|default("Shipment dispatched for order") }} ' . $orderShippedMid
            . '{{ email_cta_label|default("Track shipment") }}</a></p>',
            "{{ email_greeting|default(\"Hello,\") }}\n\nDispatched {{ order_number }}: {{ tracking_url }}"
        ),
    ],
    'SHOP_ABANDONED_CART' => [
        'pl' => $entry(
            '{{ email_subject|default("Twój koszyk czeka na dokończenie zamówienia") }}',
            $greetPl . '<p>{{ email_intro|default("Zapisaliśmy produkty w Twoim koszyku.") }} '
            . '<a href="{{ recovery_url }}">{{ email_cta_label|default("Wróć do koszyka") }}</a></p>' . $couponTail,
            "{{ email_greeting|default(\"Dzień dobry,\") }}\n\nKoszyk: {{ recovery_url }}"
        ),
        'en' => $entry(
            '{{ email_subject|default("Complete your saved shopping cart") }}',
            $greetEn . '<p>{{ email_intro|default("Your cart items are waiting.") }} '
            . '<a href="{{ recovery_url }}">{{ email_cta_label|default("Resume checkout") }}</a></p>' . $couponTail,
            "{{ email_greeting|default(\"Hello,\") }}\n\nCart: {{ recovery_url }}"
        ),
    ],
    'SHOP_RMA_SUBMITTED' => [
        'pl' => $entry(
            '{{ email_subject|default("Zgłoszenie reklamacyjne " ~ complaint_number) }}',
            $greetPl . '<p>{{ email_intro|default("Przyjęto zgłoszenie") }} ' . $rmaSubmittedTail,
            $rmaSubmittedText
        ),
        'en' => $entry(
            '{{ email_subject|default("RMA Claim " ~ complaint_number) }}',
            $greetEn . '<p>{{ email_intro|default("Registered claim") }} ' . $rmaSubmittedTail,
            $rmaSubmittedText
        ),
    ],
    'SHOP_RMA_STATUS_UPDATED' => [
        'pl' => $entry(
            '{{ email_subject|default("Status reklamacji " ~ complaint_number) }}',
            $greetPl . '<p>{{ email_intro|default("Status reklamacji") }} ' . $rmaStatusTail,
            'Status RMA {{ complaint_number }}: {{ status }}.'
        ),
        'en' => $entry(
            '{{ email_subject|default("RMA Status " ~ complaint_number) }}',
            $greetEn . '<p>{{ email_intro|default("RMA status") }} ' . $rmaStatusTail,
            'RMA {{ complaint_number }}: {{ status }}.'
        ),
    ],
    'SHOP_QUOTE_READY' => [
        'pl' => $entry(
            '{{ email_subject|default("Oferta B2B #" ~ quote_number) }}',
            $greetPl . '<p>{{ email_intro|default("Oferta gotowa") }} ' . $quoteLinkOpen
            . '{{ email_cta_label|default("Zobacz ofertę") }}</a></p>',
            'Oferta B2B {{ quote_number }}: {{ quote_url }}'
        ),
        'en' => $entry(
            '{{ email_subject|default("B2B Quote #" ~ quote_number) }}',
            $greetEn . '<p>{{ email_intro|default("Quote ready") }} ' . $quoteLinkOpen
            . '{{ email_cta_label|default("View quote") }}</a></p>',
            'B2B Quote {{ quote_number }}: {{ quote_url }}'
        ),
    ],
    'SHOP_REVIEW_INVITATION' => [
        'pl' => $entry(
            '{{ email_subject|default("Oceń zamówienie #" ~ order_number) }}',
            $greetPl . '<p>{{ email_intro|default("Oceń zamówienie") }} ' . $reviewLinkOpen
            . '{{ email_cta_label|default("Dodaj opinię") }}</a></p>',
            'Oceń zamówienie {{ order_number }}: {{ review_url }}'
        ),
        'en' => $entry(
            '{{ email_subject|default("Review Order #" ~ order_number) }}',
            $greetEn . '<p>{{ email_intro|default("Review your order") }} ' . $reviewLinkOpen
            . '{{ email_cta_label|default("Write a review") }}</a></p>',
            'Review order {{ order_number }}: {{ review_url }}'
        ),
    ],
    'SHOP_WITHDRAWAL_CONFIRMED' => [
        'pl' => $entry(
            '{{ email_subject|default("Potwierdzenie zwrotu " ~ return_number) }}',
            $greetPl . '<p>{{ email_intro|default("Przyjęto odstąpienie") }}: ' . $withdrawalTail,
            'Zwrot {{ return_number }} ({{ order_number }}, {{ confirmed_at }} UTC).'
        ),
        'en' => $entry(
            '{{ email_subject|default("Withdrawal Confirmation " ~ return_number) }}',
            $greetEn . '<p>{{ email_intro|default("Withdrawal recorded") }}: ' . $withdrawalTail,
            'Withdrawal {{ return_number }} ({{ order_number }}, {{ confirmed_at }} UTC).'
        ),
    ],
    'SHOP_STOCK_ALERT' => [
        'pl' => $entry(
            '{{ email_subject|default("Produkt ponownie dostępny: " ~ product_name) }}',
            $greetPl . '<p>{{ email_intro|default("Ponownie w sprzedaży:") }} ' . $stockLinkOpen
            . '{{ email_cta_label|default("Zobacz produkt") }}</a></p>',
            'Dostępny produkt {{ product_name }}: {{ product_url }}'
        ),
        'en' => $entry(
            '{{ email_subject|default("Back in Stock: " ~ product_name) }}',
            $greetEn . '<p>{{ email_intro|default("Back in stock:") }} ' . $stockLinkOpen
            . '{{ email_cta_label|default("View product") }}</a></p>',
            'Back in stock {{ product_name }}: {{ product_url }}'
        ),
    ],
    'SHOP_STOCK_ALERT_CONFIRM' => [
        'pl' => $entry(
            '{{ email_subject|default("Potwierdź powiadomienie o dostępności: " ~ product_name) }}',
            $greetPl . '<p>{{ email_intro|default("Potwierdź zapis na powiadomienie dla:") }} '
            . '<strong>{{ product_name }}</strong>. <a href="{{ confirm_url }}">'
            . '{{ email_cta_label|default("Potwierdź subskrypcję") }}</a></p>',
            'Potwierdź powiadomienie dla {{ product_name }}: {{ confirm_url }}'
        ),
        'en' => $entry(
            '{{ email_subject|default("Confirm back-in-stock alert: " ~ product_name) }}',
            $greetEn . '<p>{{ email_intro|default("Please confirm your alert subscription for:") }} '
            . '<strong>{{ product_name }}</strong>. <a href="{{ confirm_url }}">'
            . '{{ email_cta_label|default("Confirm subscription") }}</a></p>',
            'Confirm back-in-stock alert for {{ product_name }}: {{ confirm_url }}'
        ),
    ],
    'SHOP_NEWSLETTER_DOI' => [
        'pl' => $entry(
            '{{ email_subject }}',
            '<p>{{ email_greeting }}</p><p>{{ email_intro }}: <strong>{{ category_labels }}</strong></p>'
            . '<p><a href="{{ confirm_url }}">{{ email_cta_label }}</a></p>'
            . '<p><small>{{ email_footer_unsub_prefix }} <a href="{{ unsubscribe_url }}">'
            . '{{ email_footer_unsub_label }}</a>.</small></p>',
            "{{ email_greeting }}\n\n{{ email_intro }} ({{ category_labels }})\n{{ confirm_url }}\n\n---\n"
            . '{{ email_footer_unsub_prefix }} {{ unsubscribe_url }}'
        ),
        'en' => $entry(
            '{{ email_subject }}',
            '<p>{{ email_greeting }}</p><p>{{ email_intro }}: <strong>{{ category_labels }}</strong></p>'
            . '<p><a href="{{ confirm_url }}">{{ email_cta_label }}</a></p>'
            . '<p><small>{{ email_footer_unsub_prefix }} <a href="{{ unsubscribe_url }}">'
            . '{{ email_footer_unsub_label }}</a>.</small></p>',
            "{{ email_greeting }}\n\n{{ email_intro }} ({{ category_labels }})\n{{ confirm_url }}\n\n---\n"
            . '{{ email_footer_unsub_prefix }} {{ unsubscribe_url }}'
        ),
    ],
    'SHOP_NEWSLETTER_SUBSCRIBED_WELCOME' => [
        'pl' => $entry(
            'Subskrypcja newslettera potwierdzona - {{ app_name }}',
            '<p>Cześć {{ first_name }},</p><p>Twój zapis do newslettera <strong>{{ app_name }}</strong> '
            . 'jest aktywny.</p><p><small>Wypisz się: <a href="{{ unsubscribe_confirm_url }}">Zarządzaj '
            . 'subskrypcją</a>.</small></p>',
            "Cześć {{ first_name }},\n\nTwój zapis do newslettera {{ app_name }} jest aktywny.\n"
            . 'Wypisz się: {{ unsubscribe_confirm_url }}'
        ),
        'en' => $entry(
            'Newsletter subscription confirmed - {{ app_name }}',
            '<p>Hello {{ first_name }},</p><p>Your <strong>{{ app_name }}</strong> newsletter subscription '
            . 'is now active.</p><p><small>Opt out: <a href="{{ unsubscribe_confirm_url }}">Manage '
            . 'preferences or unsubscribe</a>.</small></p>',
            "Hello {{ first_name }},\n\nYour {{ app_name }} newsletter subscription is active.\n"
            . 'Unsubscribe: {{ unsubscribe_confirm_url }}'
        ),
    ],
    'SHOP_NEWSLETTER_UNSUBSCRIBE_CONFIRM' => [
        'pl' => $entry(
            '{{ email_subject }}',
            '<p>{{ email_greeting }}</p><p>{{ email_intro }} ({{ category_labels }})</p>'
            . '<p><a href="{{ confirm_url }}">{{ email_cta_label }}</a></p>',
            "{{ email_greeting }}\n\n{{ email_intro }}\n{{ confirm_url }}"
        ),
        'en' => $entry(
            '{{ email_subject }}',
            '<p>{{ email_greeting }}</p><p>{{ email_intro }} ({{ category_labels }})</p>'
            . '<p><a href="{{ confirm_url }}">{{ email_cta_label }}</a></p>',
            "{{ email_greeting }}\n\n{{ email_intro }}\n{{ confirm_url }}"
        ),
    ],
    'SHOP_NEWSLETTER_UNSUBSCRIBED_NOTICE' => [
        'pl' => $entry(
            'Potwierdzenie wypisania z newslettera - {{ app_name }}',
            '<p>Cześć {{ first_name }},</p><p>Potwierdzamy wypisanie adresu <strong>{{ email }}</strong> '
            . 'z newslettera {{ app_name }}.</p>',
            'Potwierdzamy wypisanie adresu {{ email }} z newslettera {{ app_name }}.'
        ),
        'en' => $entry(
            'Newsletter unsubscribe confirmation - {{ app_name }}',
            '<p>Hello {{ first_name }},</p><p>We confirm that <strong>{{ email }}</strong> has been '
            . 'unsubscribed from the {{ app_name }} newsletter.</p>',
            'We confirm that {{ email }} has been unsubscribed from the {{ app_name }} newsletter.'
        ),
    ],
];
