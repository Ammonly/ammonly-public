<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB / unit-test fallback catalog for `#22 mail_templates`
 * (`*_mod_mail_template_records` across Panel, CRM, Helpdesk, and Shop).
 *
 * Runtime source of truth is always the database; this file provides deterministic defaults
 * before DB hydration or in minimal unit-test schemas without `mod_mail_template_records`.
 *
 * @return array<string, array<string, array{subject: string, body_html: string, body_text: string}>>
 */
$calendarTemplates = require __DIR__ . '/calendar_templates.php';
$shopTemplates = require __DIR__ . '/shop_templates.php';
$docShareSubject = '{{ doc_label }}{% if company_name %} - {{ company_name }}{% endif %}';
$docShareSuffix = '{% if company_name %}: <strong>{{ doc_label }}</strong>{% endif %}.<br><br>';

return array_merge($calendarTemplates, $shopTemplates, [
    'PASSWORD_RESET' => [
        'en' => [
            'subject'   => 'Password Reset Request for {{ app_name }}',
            'body_html' => '<p>Hello {{ user_name }},</p>'
                . '<p>We received a request to reset your password for {{ app_name }}.</p>'
                . '<p><a href="{{ reset_url }}">Reset your password</a></p>'
                . '<p>This link expires in {{ token_lifetime_minutes }} minutes ({{ expires_at }} UTC).</p>',
            'body_text' => "Hello {{ user_name }},\n\nPassword reset link for {{ app_name }}:\n{{ reset_url }}\n\n"
                . 'Expires in {{ token_lifetime_minutes }} minutes.',
        ],
        'pl' => [
            'subject'   => 'Prośba o reset hasła w {{ app_name }}',
            'body_html' => '<p>Witaj {{ user_name }},</p>'
                . '<p>Otrzymaliśmy prośbę o zresetowanie hasła do konta w {{ app_name }}.</p>'
                . '<p><a href="{{ reset_url }}">Zresetuj hasło</a></p>'
                . '<p>Link wygasa za {{ token_lifetime_minutes }} min ({{ expires_at }} UTC).</p>',
            'body_text' => "Witaj {{ user_name }},\n\nLink do resetu hasła w {{ app_name }}:\n{{ reset_url }}\n\n"
                . 'Ważny przez {{ token_lifetime_minutes }} min.',
        ],
    ],
    'PASSWORD_CHANGED' => [
        'en' => [
            'subject'   => 'Security Notice: Your {{ app_name }} password was changed',
            'body_html' => '<p>Hello {{ user_name }},</p>'
                . '<p>Your password for <strong>{{ app_name }}</strong> has been updated.</p>',
            'body_text' => "Hello {{ user_name }},\n\nYour password for {{ app_name }} has been updated.",
        ],
        'pl' => [
            'subject'   => 'Powiadomienie bezpieczeństwa: Zmieniono hasło w {{ app_name }}',
            'body_html' => '<p>Witaj {{ user_name }},</p>'
                . '<p>Twoje hasło do konta <strong>{{ app_name }}</strong> zostało zaktualizowane.</p>',
            'body_text' => "Witaj {{ user_name }},\n\nTwoje hasło w {{ app_name }} zostało zmienione.",
        ],
    ],
    'ACCOUNT_UNLOCK' => [
        'en' => [
            'subject'   => 'Security Alert: Unlock your {{ app_name }} account',
            'body_html' => '<p>A temporary security lockout was placed on your account after failed logins.</p>'
                . '<p>To unlock your account now, visit: <a href="{{ unlock_url }}">{{ unlock_url }}</a></p>'
                . '<p>This link expires in {{ ttl_minutes }} minutes.</p>',
            'body_text' => "A temporary security lockout was placed on your account.\n\n"
                . "Unlock link: {{ unlock_url }}\nExpires in {{ ttl_minutes }} minutes.",
        ],
        'pl' => [
            'subject'   => 'Alert bezpieczeństwa: Odblokuj konto w {{ app_name }}',
            'body_html' => '<p>Na Twoje konto nałożono tymczasową blokadę po nieudanych próbach logowania.</p>'
                . '<p>Aby odblokować konto, kliknij: <a href="{{ unlock_url }}">{{ unlock_url }}</a></p>'
                . '<p>Link wygasa za {{ ttl_minutes }} min.</p>',
            'body_text' => "Na Twoje konto nałożono tymczasową blokadę bezpieczeństwa.\n\n"
                . "Link odblokowujący: {{ unlock_url }}\nWygasa za {{ ttl_minutes }} min.",
        ],
    ],
    'SECURITY_ALERT' => [
        'en' => [
            'subject'   => 'Security Alert: {{ alert_title }}',
            'body_html' => '<p>Hello {{ user_name }},</p><p>{{ alert_details }}</p>',
            'body_text' => "Hello {{ user_name }},\n\n{{ alert_details }}",
        ],
        'pl' => [
            'subject'   => 'Alert bezpieczeństwa: {{ alert_title }}',
            'body_html' => '<p>Witaj {{ user_name }},</p><p>{{ alert_details }}</p>',
            'body_text' => "Witaj {{ user_name }},\n\n{{ alert_details }}",
        ],
    ],
    'WORKFLOW_PDF_DELIVERY' => [
        'en' => [
            'subject'   => 'Document attached: {{ pdf_filename }}',
            'body_html' => '<p>Hello {{ contact_name }},</p><p>Please find the generated PDF document attached.</p>',
            'body_text' => "Hello {{ contact_name }},\n\nPlease find the generated PDF document attached.",
        ],
        'pl' => [
            'subject'   => 'Załączony dokument: {{ pdf_filename }}',
            'body_html' => '<p>Dzień dobry {{ contact_name }},</p>'
                . '<p>W załączeniu przesyłamy wygenerowany dokument PDF.</p>',
            'body_text' => "Dzień dobry {{ contact_name }},\n\nW załączeniu przesyłamy wygenerowany dokument PDF.",
        ],
    ],
    'DOCUMENT_EMAIL_SHARE' => [
        'en' => [
            'subject'   => $docShareSubject,
            'body_html' => 'Hello,<br><br>Please find the attached PDF document' . $docShareSuffix,
            'body_text' => "Hello,\n\nPlease find the attached PDF document: {{ doc_label }}.\n",
        ],
        'pl' => [
            'subject'   => $docShareSubject,
            'body_html' => 'Dzień dobry,<br><br>W załączeniu przesyłamy dokument PDF' . $docShareSuffix,
            'body_text' => "Dzień dobry,\n\nW załączeniu przesyłamy dokument PDF: {{ doc_label }}.\n",
        ],
    ],
]);
