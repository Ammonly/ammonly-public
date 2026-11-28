<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB / unit-test fallback catalog for `#22 mail_templates` (Calendar iTIP invitations & RSVP).
 *
 * Runtime source of truth is `{prefix}mod_mail_template_records` (`p_`, `c_`, `h_`).
 *
 * @return array<string, array<string, array{subject: string, body_html: string, body_text: string}>>
 */
$labels = [
    'en' => [
        'when'      => 'When',
        'where'     => 'Where',
        'join'      => 'Join online meeting',
        'link'      => 'Meeting Link',
        'organizer' => 'Organizer',
        'yes'       => 'Yes',
        'maybe'     => 'Maybe',
        'no'        => 'No',
    ],
    'pl' => [
        'when'      => 'Termin',
        'where'     => 'Miejsce',
        'join'      => 'Dołącz do spotkania online',
        'link'      => 'Link do spotkania',
        'organizer' => 'Organizator',
        'yes'       => 'Tak',
        'maybe'     => 'Może',
        'no'        => 'Nie',
    ],
];

$pStrong = '<p><strong>';
$rsvpPrefix = 'RSVP ';
$rsvpSubject = 'RSVP: {{ status_text }} - {{ subject }} ({{ attendee_email }})';

$buildEventHtml = static function (
    string $lang,
    string $bannerText,
    bool $includeRsvp
) use ($labels, $pStrong): string {
    $l = $labels[$lang];

    return '<section>'
        . $pStrong . $bannerText . '{% if update_notice %} - {{ update_notice }}{% endif %}</strong></p>'
        . '<h2>{{ subject }}</h2>'
        . $pStrong . $l['when'] . ':</strong> {{ formatted_date }}'
        . '{% if old_formatted_date %} <s>{{ old_formatted_date }}</s>{% endif %}</p>'
        . '{% if location %}' . $pStrong . $l['where'] . ':</strong> {{ location }}</p>{% endif %}'
        . '{% if meeting_url %}<p><a href="{{ meeting_url }}">' . $l['join'] . '</a></p>{% endif %}'
        . $pStrong . $l['organizer'] . ':</strong> '
        . '{{ organizer.name|default(organizer.email) }} ({{ organizer.email }})</p>'
        . '{% if description %}<p>{{ description }}</p>{% endif %}'
        . ($includeRsvp
            ? '<p><a href="{{ rsvp_yes_url }}">' . $l['yes'] . '</a> | '
                . '<a href="{{ rsvp_maybe_url }}">' . $l['maybe'] . '</a> | '
                . '<a href="{{ rsvp_no_url }}">' . $l['no'] . '</a></p>'
            : '')
        . '</section>';
};

$buildEventText = static function (
    string $lang,
    string $header,
    bool $includeRsvp
) use ($labels, $rsvpPrefix): string {
    $l = $labels[$lang];

    return $header . "\n"
        . "{{ subject }}\n"
        . $l['when'] . ": {{ formatted_date }}\n"
        . '{% if location %}' . $l['where'] . ": {{ location }}\n{% endif %}"
        . '{% if meeting_url %}' . $l['link'] . ": {{ meeting_url }}\n{% endif %}"
        . $l['organizer'] . ": {{ organizer.name|default(organizer.email) }} <{{ organizer.email }}>\n"
        . ($includeRsvp
            ? $rsvpPrefix . $l['yes'] . ": {{ rsvp_yes_url }}\n"
                . $rsvpPrefix . $l['maybe'] . ": {{ rsvp_maybe_url }}\n"
                . $rsvpPrefix . $l['no'] . ": {{ rsvp_no_url }}\n"
            : '');
};

return [
    'CALENDAR_INVITE' => [
        'en' => [
            'subject'   => 'Invitation: {{ subject }}',
            'body_html' => $buildEventHtml('en', 'Meeting invitation', true),
            'body_text' => $buildEventText('en', '*** EVENT INVITATION ***', true),
        ],
        'pl' => [
            'subject'   => 'Zaproszenie: {{ subject }}',
            'body_html' => $buildEventHtml('pl', 'Zaproszenie na spotkanie', true),
            'body_text' => $buildEventText('pl', '*** ZAPROSZENIE NA WYDARZENIE ***', true),
        ],
    ],
    'CALENDAR_UPDATE' => [
        'en' => [
            'subject'   => '[Updated] {{ subject }}',
            'body_html' => $buildEventHtml('en', 'This event has been updated', true),
            'body_text' => $buildEventText('en', '*** UPDATED EVENT ***', true),
        ],
        'pl' => [
            'subject'   => '[Aktualizacja] {{ subject }}',
            'body_html' => $buildEventHtml('pl', 'Wydarzenie zostało zaktualizowane', true),
            'body_text' => $buildEventText('pl', '*** AKTUALIZACJA WYDARZENIA ***', true),
        ],
    ],
    'CALENDAR_CANCEL' => [
        'en' => [
            'subject'   => '[Cancelled] {{ subject }}',
            'body_html' => $buildEventHtml('en', 'This event has been cancelled', false),
            'body_text' => $buildEventText('en', '*** THIS EVENT HAS BEEN CANCELLED ***', false),
        ],
        'pl' => [
            'subject'   => '[Odwołane] {{ subject }}',
            'body_html' => $buildEventHtml('pl', 'Wydarzenie zostało odwołane', false),
            'body_text' => $buildEventText('pl', '*** WYDARZENIE ZOSTAŁO ODWOŁANE ***', false),
        ],
    ],
    'CALENDAR_RSVP_NOTICE' => [
        'en' => [
            'subject'   => $rsvpSubject,
            'body_html' => '<p>Attendee <strong>{{ attendee_name }}</strong> ({{ attendee_email }}) responded '
                . 'to the event invitation: <strong>{{ subject }}</strong>.</p>'
                . '<p>Response status: <strong>{{ status_text }}</strong>.</p>',
            'body_text' => "RSVP Response: {{ status_text }}\nEvent: {{ subject }}\n"
                . "Attendee: {{ attendee_name }} <{{ attendee_email }}>\n",
        ],
        'pl' => [
            'subject'   => $rsvpSubject,
            'body_html' => '<p>Uczestnik <strong>{{ attendee_name }}</strong> ({{ attendee_email }}) odpowiedział '
                . 'na zaproszenie: <strong>{{ subject }}</strong>.</p>'
                . '<p>Status odpowiedzi: <strong>{{ status_text }}</strong>.</p>',
            'body_text' => "Odpowiedź RSVP: {{ status_text }}\nWydarzenie: {{ subject }}\n"
                . "Uczestnik: {{ attendee_name }} <{{ attendee_email }}>\n",
        ],
    ],
];
