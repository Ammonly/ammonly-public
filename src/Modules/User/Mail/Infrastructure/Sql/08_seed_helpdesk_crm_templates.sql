-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Helpdesk & CRM Dedicated Email Template Suites (PL & EN)
-- ============================================================================

-- 1. Helpdesk Portal Customer Templates (`h_mod_mail_template_records` - PL & EN)
INSERT INTO `h_mod_mail_template_records`
(`id`, `code`, `name`, `category`, `subject`, `body_html`, `body_text`, `blocks_json`,
 `language_code`, `available_variables`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(101, 'HD_TICKET_CREATED', 'Potwierdzenie utworzenia zgloszenia (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Potwierdzenie rejestracji zgloszenia: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#0d6efd;margin:0 0 12px;">Zgloszenie #{{ ticket_no }}</h2>',
  '<p>Dzien dobry <strong>{{ contact_name }}</strong>,</p>',
  '<p>Twoje zgloszenie zostalo zarejestrowane pod numerem <strong>{{ ticket_no }}</strong>.</p>',
  '<p><strong>Temat:</strong> {{ subject }}<br><strong>Termin SLA:</strong> {{ sla.resolution_due }}</p>',
  '<p><a href="{{ portal_ticket_url }}" style="display:inline-block;padding:10px 20px;background:#0d6efd;',
  'color:#fff;text-decoration:none;border-radius:6px;">Otworz zgloszenie w portalu Helpdesk</a></p></div>'
 ),
 CONCAT(
  'Dzien dobry {{ contact_name }},\nZgloszenie #{{ ticket_no }} ({{ subject }}) zostalo zarejestrowane.\n',
  'Portal: {{ portal_ticket_url }}'
 ),
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(102, 'HD_TICKET_CREATED', 'Ticket Registration Confirmation (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Ticket registered: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#0d6efd;margin:0 0 12px;">Ticket #{{ ticket_no }}</h2>',
  '<p>Hello <strong>{{ contact_name }}</strong>,</p>',
  '<p>Your support ticket has been registered under number <strong>{{ ticket_no }}</strong>.</p>',
  '<p><strong>Subject:</strong> {{ subject }}<br><strong>SLA Target:</strong> {{ sla.resolution_due }}</p>',
  '<p><a href="{{ portal_ticket_url }}" style="display:inline-block;padding:10px 20px;background:#0d6efd;',
  'color:#fff;text-decoration:none;border-radius:6px;">View Ticket in Helpdesk Portal</a></p></div>'
 ),
 CONCAT(
  'Hello {{ contact_name }},\nTicket #{{ ticket_no }} ({{ subject }}) has been registered.\n',
  'Portal: {{ portal_ticket_url }}'
 ),
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(103, 'HD_TICKET_STATUS_CHANGED', 'Zmiana statusu zgloszenia (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Aktualizacja statusu zgloszenia: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#0d6efd;margin:0 0 12px;">Aktualizacja #{{ ticket_no }}</h2>',
  '<p>Dzien dobry <strong>{{ contact_name }}</strong>,</p>',
  '<p>Status zgloszenia <strong>{{ ticket_no }}</strong> zmienil sie na: <strong>{{ ticket_status }}</strong>.</p>',
  '<p><a href="{{ portal_ticket_url }}">Sprawdz szczegoly w portalu Helpdesk</a></p></div>'
 ),
 'Status zgloszenia #{{ ticket_no }} zmienil sie na: {{ ticket_status }}.\nPortal: {{ portal_ticket_url }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","ticket_status":"Status","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(104, 'HD_TICKET_STATUS_CHANGED', 'Ticket Status Updated (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Ticket status updated: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#0d6efd;margin:0 0 12px;">Update #{{ ticket_no }}</h2>',
  '<p>Hello <strong>{{ contact_name }}</strong>,</p>',
  '<p>The status of ticket <strong>{{ ticket_no }}</strong> changed to: <strong>{{ ticket_status }}</strong>.</p>',
  '<p><a href="{{ portal_ticket_url }}">View details in Helpdesk Portal</a></p></div>'
 ),
 'Ticket #{{ ticket_no }} status changed to: {{ ticket_status }}.\nPortal: {{ portal_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","ticket_status":"Status","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(105, 'HD_TICKET_AGENT_REPLY', 'Nowa odpowiedz specjalisty w zgloszeniu (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Nowa odpowiedz w zgloszeniu: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#0d6efd;margin:0 0 12px;">Nowa odpowiedz #{{ ticket_no }}</h2>',
  '<p>Dzien dobry <strong>{{ contact_name }}</strong>,</p>',
  '<p>Specjalista dodal nowa odpowiedz w zgloszeniu <strong>{{ ticket_no }}</strong> ({{ subject }}).</p>',
  '<p><a href="{{ portal_ticket_url }}">Przeczytaj i odpowiedz w portalu Helpdesk</a></p></div>'
 ),
 'Nowa odpowiedz w zgloszeniu #{{ ticket_no }} ({{ subject }}).\nPortal: {{ portal_ticket_url }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(106, 'HD_TICKET_AGENT_REPLY', 'New Support Agent Reply (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] New reply on ticket: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#0d6efd;margin:0 0 12px;">New Reply #{{ ticket_no }}</h2>',
  '<p>Hello <strong>{{ contact_name }}</strong>,</p>',
  '<p>A support specialist posted a new reply on ticket <strong>{{ ticket_no }}</strong> ({{ subject }}).</p>',
  '<p><a href="{{ portal_ticket_url }}">Read and reply in Helpdesk Portal</a></p></div>'
 ),
 'New reply on ticket #{{ ticket_no }} ({{ subject }}).\nPortal: {{ portal_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(107, 'HD_TICKET_AWAITING_CUSTOMER', 'Oczekujemy na Twoja odpowiedz (Wstrzymanie zegara SLA)', 'helpdesk',
 '[#{{ ticket_no }}] Oczekujemy na dodatkowe informacje: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#d97706;margin:0 0 12px;">Oczekiwanie na odpowiedz</h2>',
  '<p>Dzien dobry <strong>{{ contact_name }}</strong>,</p>',
  '<p>Zgloszenie <strong>{{ ticket_no }}</strong> oczekuje na Twoje doprecyzowanie. Zegar SLA zostal wstrzymany ',
  'do momentu otrzymania odpowiedzi.</p>',
  '<p><a href="{{ portal_ticket_url }}">Uzupelnij informacje w portalu</a></p></div>'
 ),
 CONCAT(
  'Zgloszenie #{{ ticket_no }} oczekuje na odpowiedz klienta. Zegar SLA zostal wstrzymany.\n',
  'Portal: {{ portal_ticket_url }}'
 ),
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(108, 'HD_TICKET_AWAITING_CUSTOMER', 'Awaiting Your Response (SLA Clock Paused)', 'helpdesk',
 '[#{{ ticket_no }}] Action required on your ticket: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#d97706;margin:0 0 12px;">Awaiting Your Response</h2>',
  '<p>Hello <strong>{{ contact_name }}</strong>,</p>',
  '<p>Ticket <strong>{{ ticket_no }}</strong> is awaiting additional details from you. The SLA timer is paused ',
  'until you reply.</p><p><a href="{{ portal_ticket_url }}">Provide details in Helpdesk Portal</a></p></div>'
 ),
 'Ticket #{{ ticket_no }} is awaiting your response. SLA timer is paused.\nPortal: {{ portal_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(109, 'HD_TICKET_RESOLVED_CSAT', 'Rozwiazanie zgloszenia i ocena satysfakcji CSAT (1-5)', 'helpdesk',
 '[#{{ ticket_no }}] Zgloszenie rozwiazane — ocen jakosc wsparcia: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#16a34a;margin:0 0 12px;">',
  'Zgloszenie #{{ ticket_no }} rozwiazane</h2>',
  '<p>Dzien dobry <strong>{{ contact_name }}</strong>, Twoje zgloszenie zostalo oznaczone jako rozwiazane.</p>',
  '<p><strong>Jak oceniasz jakosc naszej pomocy? Kliknij wybrana ocene (1-5 gwiazdek):</strong></p>',
  '<p style="font-size:18px;letter-spacing:4px;">',
  '<a href="{{ csat.links.1 }}" style="padding:8px 12px;background:#fee2e2;color:#991b1b;">1 ★</a> ',
  '<a href="{{ csat.links.2 }}" style="padding:8px 12px;background:#ffedd5;color:#9a3412;">2 ★</a> ',
  '<a href="{{ csat.links.3 }}" style="padding:8px 12px;background:#fef9c3;color:#854d0e;">3 ★</a> ',
  '<a href="{{ csat.links.4 }}" style="padding:8px 12px;background:#dcfce7;color:#166534;">4 ★</a> ',
  '<a href="{{ csat.links.5 }}" style="padding:8px 12px;background:#16a34a;color:#ffffff;">5 ★</a>',
  '</p></div>'
 ),
 'Zgloszenie #{{ ticket_no }} zostalo rozwiazane. Ocen wsparcie (1-5): {{ csat.links.5 }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","csat.links.1":"1 Star","csat.links.5":"5 Stars"}',
 'active', 1, 1, 1),
(110, 'HD_TICKET_RESOLVED_CSAT', 'Ticket Resolved & CSAT Satisfaction Survey (1-5)', 'helpdesk',
 '[#{{ ticket_no }}] Ticket resolved — please rate our support: {{ subject }}',
 CONCAT(
  '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;',
  'border-radius:8px;background:#fff;"><h2 style="color:#16a34a;margin:0 0 12px;">',
  'Ticket #{{ ticket_no }} Resolved</h2>',
  '<p>Hello <strong>{{ contact_name }}</strong>, your support ticket has been resolved.</p>',
  '<p><strong>How would you rate our support? Click a star rating below (1-5):</strong></p>',
  '<p style="font-size:18px;letter-spacing:4px;">',
  '<a href="{{ csat.links.1 }}" style="padding:8px 12px;background:#fee2e2;color:#991b1b;">1 ★</a> ',
  '<a href="{{ csat.links.2 }}" style="padding:8px 12px;background:#ffedd5;color:#9a3412;">2 ★</a> ',
  '<a href="{{ csat.links.3 }}" style="padding:8px 12px;background:#fef9c3;color:#854d0e;">3 ★</a> ',
  '<a href="{{ csat.links.4 }}" style="padding:8px 12px;background:#dcfce7;color:#166534;">4 ★</a> ',
  '<a href="{{ csat.links.5 }}" style="padding:8px 12px;background:#16a34a;color:#ffffff;">5 ★</a>',
  '</p></div>'
 ),
 'Ticket #{{ ticket_no }} resolved. Rate our support (1-5): {{ csat.links.5 }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","csat.links.1":"1 Star","csat.links.5":"5 Stars"}',
 'active', 1, 1, 1),
(111, 'HD_TICKET_PENDING_AUTO_CLOSED', 'Automatyczne zamkniecie zgloszenia po uplywie czasu oczekiwania', 'helpdesk',
 '[#{{ ticket_no }}] Zgloszenie zostalo automatycznie zamkniete: {{ subject }}',
 CONCAT(
  '<p>Dzien dobry {{ contact_name }}, zgloszenie <strong>#{{ ticket_no }}</strong> ',
  'zostalo automatycznie zamkniete po uplywie terminu oczekiwania.</p>'
 ),
 'Zgloszenie #{{ ticket_no }} zostalo automatycznie zamkniete.',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject"}',
 'active', 1, 1, 1),
(112, 'HD_TICKET_PENDING_AUTO_CLOSED', 'Ticket Automatically Closed After Pending Timeout', 'helpdesk',
 '[#{{ ticket_no }}] Ticket automatically closed: {{ subject }}',
 CONCAT(
  '<p>Hello {{ contact_name }}, ticket <strong>#{{ ticket_no }}</strong> ',
  'was automatically closed after the pending timer expired.</p>'
 ),
 'Ticket #{{ ticket_no }} was automatically closed.',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject"}',
 'active', 1, 1, 1),
(113, 'HD_TICKET_MERGED', 'Informacja o polaczeniu zgloszenia z rekordem glownym (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Twoje zgloszenie zostalo polaczone: {{ subject }}',
 CONCAT(
  '<p>Dzien dobry {{ contact_name }}, Twoje zgloszenie zostalo polaczone ze zgloszeniem glownym ',
  '<strong>#{{ ticket_no }}</strong> ({{ subject }}). <a href="{{ portal_ticket_url }}">Otworz w portalu</a></p>'
 ),
 'Zgloszenie zostalo polaczone z #{{ ticket_no }}. Portal: {{ portal_ticket_url }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1),
(114, 'HD_TICKET_MERGED', 'Ticket Merged into Master Ticket Notice (Helpdesk)', 'helpdesk',
 '[#{{ ticket_no }}] Your ticket has been merged: {{ subject }}',
 CONCAT(
  '<p>Hello {{ contact_name }}, your ticket has been merged into master ticket ',
  '<strong>#{{ ticket_no }}</strong> ({{ subject }}). <a href="{{ portal_ticket_url }}">View in Portal</a></p>'
 ),
 'Your ticket was merged into #{{ ticket_no }}. Portal: {{ portal_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","portal_ticket_url":"Portal URL"}',
 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `name` = VALUES(`name`),
 `subject` = VALUES(`subject`),
 `body_html` = VALUES(`body_html`),
 `body_text` = VALUES(`body_text`),
 `available_variables` = VALUES(`available_variables`),
 `special_access` = VALUES(`special_access`);

-- 2. CRM Internal Agent & Escalation Templates (`c_mod_mail_template_records` - PL & EN)
INSERT INTO `c_mod_mail_template_records`
(`id`, `code`, `name`, `category`, `subject`, `body_html`, `body_text`, `blocks_json`,
 `language_code`, `available_variables`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(201, 'CRM_TICKET_ASSIGNED', 'Powiadomienie o przypisaniu zgloszenia (CRM)', 'crm_tickets',
 '[CRM #{{ ticket_no }}] Przypisano do Ciebie zgloszenie: {{ subject }}',
 CONCAT(
  '<p>Zgloszenie <strong>#{{ ticket_no }}</strong> ({{ subject }}) zostalo przypisane do Ciebie. ',
  'Termin SLA: {{ sla.resolution_due }}. <a href="{{ crm_ticket_url }}">Otworz w CRM</a></p>'
 ),
 CONCAT(
  'Przypisano zgloszenie #{{ ticket_no }} ({{ subject }}). Termin SLA: {{ sla.resolution_due }}. ',
  'URL: {{ crm_ticket_url }}'
 ),
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(202, 'CRM_TICKET_ASSIGNED', 'Ticket Assigned Notification (CRM)', 'crm_tickets',
 '[CRM #{{ ticket_no }}] Ticket assigned to you: {{ subject }}',
 CONCAT(
  '<p>Ticket <strong>#{{ ticket_no }}</strong> ({{ subject }}) has been assigned to you. ',
  'SLA Due: {{ sla.resolution_due }}. <a href="{{ crm_ticket_url }}">Open in CRM</a></p>'
 ),
 CONCAT(
  'Ticket #{{ ticket_no }} ({{ subject }}) assigned to you. SLA Due: {{ sla.resolution_due }}. ',
  'URL: {{ crm_ticket_url }}'
 ),
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(203, 'CRM_TICKET_CUSTOMER_REPLY', 'Nowa odpowiedz klienta w zgloszeniu (CRM)', 'crm_tickets',
 '[CRM #{{ ticket_no }}] Klient odpowiedzial w zgloszeniu: {{ subject }}',
 CONCAT(
  '<p>Klient dodal odpowiedz w zgloszeniu <strong>#{{ ticket_no }}</strong> ({{ subject }}). ',
  'Zegar SLA zostal wznowiony. <a href="{{ crm_ticket_url }}">Otworz w CRM</a></p>'
 ),
 'Klient odpowiedzial w zgloszeniu #{{ ticket_no }}. Zegar SLA wznowiony. URL: {{ crm_ticket_url }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(204, 'CRM_TICKET_CUSTOMER_REPLY', 'New Customer Reply on Ticket (CRM)', 'crm_tickets',
 '[CRM #{{ ticket_no }}] Customer replied on ticket: {{ subject }}',
 CONCAT(
  '<p>Customer replied on ticket <strong>#{{ ticket_no }}</strong> ({{ subject }}). ',
  'SLA timer resumed. <a href="{{ crm_ticket_url }}">Open in CRM</a></p>'
 ),
 'Customer replied on ticket #{{ ticket_no }}. SLA timer resumed. URL: {{ crm_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(205, 'CRM_TICKET_SLA_WARNING', 'Ostrzezenie SLA (75% czasu) dla zgloszenia (CRM)', 'crm_tickets',
 '[SLA WARNING #{{ ticket_no }}] Zbliza sie termin SLA zgloszenia: {{ subject }}',
 CONCAT(
  '<p style="color:#d97706;"><strong>Ostrzezenie SLA:</strong> Zgloszenie <strong>#{{ ticket_no }}</strong> ',
  'przekroczylo 75% czasu SLA (termin: {{ sla.resolution_due }}).</p>'
 ),
 'Ostrzezenie SLA: Zgloszenie #{{ ticket_no }} zbliza sie do terminu {{ sla.resolution_due }}.',
 NULL, 'pl', '{"ticket_no":"Ticket Number","sla.resolution_due":"SLA Resolution Due"}',
 'active', 1, 1, 1),
(206, 'CRM_TICKET_SLA_WARNING', 'SLA Warning (75% Threshold) for Ticket (CRM)', 'crm_tickets',
 '[SLA WARNING #{{ ticket_no }}] SLA deadline approaching: {{ subject }}',
 CONCAT(
  '<p style="color:#d97706;"><strong>SLA Warning:</strong> Ticket <strong>#{{ ticket_no }}</strong> ',
  'passed 75% of SLA window (due: {{ sla.resolution_due }}).</p>'
 ),
 'SLA Warning: Ticket #{{ ticket_no }} approaching deadline {{ sla.resolution_due }}.',
 NULL, 'en', '{"ticket_no":"Ticket Number","sla.resolution_due":"SLA Resolution Due"}',
 'active', 1, 1, 1),
(207, 'CRM_TICKET_SLA_BREACHED', 'Naruszenie SLA (Breach) dla zgloszenia (CRM)', 'crm_tickets',
 '[SLA BREACH #{{ ticket_no }}] Przekroczono termin SLA zgloszenia: {{ subject }}',
 CONCAT(
  '<p style="color:#dc2626;"><strong>Alarm SLA:</strong> Zgloszenie <strong>#{{ ticket_no }}</strong> ',
  'przekroczylo dopuszczalny czas SLA ({{ sla.resolution_due }}).</p>'
 ),
 'ALARM SLA: Zgloszenie #{{ ticket_no }} przekroczylo termin SLA ({{ sla.resolution_due }}).',
 NULL, 'pl', '{"ticket_no":"Ticket Number","sla.resolution_due":"SLA Resolution Due"}',
 'active', 1, 1, 1),
(208, 'CRM_TICKET_SLA_BREACHED', 'SLA Breached Alert for Ticket (CRM)', 'crm_tickets',
 '[SLA BREACH #{{ ticket_no }}] SLA deadline exceeded: {{ subject }}',
 CONCAT(
  '<p style="color:#dc2626;"><strong>SLA Breach Alert:</strong> Ticket <strong>#{{ ticket_no }}</strong> ',
  'exceeded its SLA deadline ({{ sla.resolution_due }}).</p>'
 ),
 'SLA BREACH: Ticket #{{ ticket_no }} exceeded SLA deadline ({{ sla.resolution_due }}).',
 NULL, 'en', '{"ticket_no":"Ticket Number","sla.resolution_due":"SLA Resolution Due"}',
 'active', 1, 1, 1),
(209, 'CRM_TICKET_PENDING_REMINDER', 'Budzik przypomnienia (Pending Reminder) dla zgloszenia (CRM)', 'crm_tickets',
 '[BUDZIK #{{ ticket_no }}] Uplynal czas przypomnienia dla zgloszenia: {{ subject }}',
 CONCAT(
  '<p>Uplynal zaplanowany czas przypomnienia (Pending Reminder) dla zgloszenia ',
  '<strong>#{{ ticket_no }}</strong> ({{ subject }}). <a href="{{ crm_ticket_url }}">Otworz w CRM</a></p>'
 ),
 'Uplynal czas przypomnienia (Pending Reminder) dla zgloszenia #{{ ticket_no }}. URL: {{ crm_ticket_url }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(210, 'CRM_TICKET_PENDING_REMINDER', 'Pending Reminder Alarm Triggered for Ticket (CRM)', 'crm_tickets',
 '[REMINDER #{{ ticket_no }}] Pending reminder timer reached: {{ subject }}',
 CONCAT(
  '<p>The scheduled pending reminder timer has been reached for ticket ',
  '<strong>#{{ ticket_no }}</strong> ({{ subject }}). <a href="{{ crm_ticket_url }}">Open in CRM</a></p>'
 ),
 'Pending reminder timer reached for ticket #{{ ticket_no }}. URL: {{ crm_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(211, 'CRM_TICKET_LOCKED_NOTICE', 'Powiadomienie o zablokowaniu zgloszenia na wylacznosc (CRM)', 'crm_tickets',
 '[LOCK #{{ ticket_no }}] Zgloszenie zostalo zablokowane do obslugi: {{ subject }}',
 CONCAT(
  '<p>Zgloszenie <strong>#{{ ticket_no }}</strong> ({{ subject }}) zostalo oznaczone jako ',
  'zablokowane na wylacznosc przez przypisanego operatora.</p>'
 ),
 'Zgloszenie #{{ ticket_no }} zostalo zablokowane na wylacznosc.',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject"}',
 'active', 1, 1, 1),
(212, 'CRM_TICKET_LOCKED_NOTICE', 'Ticket Locked for Exclusive Handling Notice (CRM)', 'crm_tickets',
 '[LOCK #{{ ticket_no }}] Ticket locked for exclusive handling: {{ subject }}',
 CONCAT(
  '<p>Ticket <strong>#{{ ticket_no }}</strong> ({{ subject }}) has been locked for exclusive ',
  'handling by the assigned agent.</p>'
 ),
 'Ticket #{{ ticket_no }} has been locked for exclusive handling.',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject"}',
 'active', 1, 1, 1),
(213, 'CRM_TICKET_CREATED_INTERNAL', 'Nowe zgloszenie w kolejce wsparcia (CRM)', 'crm_tickets',
 '[CRM #{{ ticket_no }}] Nowe zgloszenie w kolejce: {{ subject }}',
 CONCAT(
  '<p>Zarejestrowano nowe zgloszenie <strong>#{{ ticket_no }}</strong> ({{ subject }}). ',
  'Priorytet: {{ priority }}. <a href="{{ crm_ticket_url }}">Otworz w CRM</a></p>'
 ),
 'Nowe zgloszenie #{{ ticket_no }} ({{ subject }}). URL: {{ crm_ticket_url }}',
 NULL, 'pl', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(214, 'CRM_TICKET_CREATED_INTERNAL', 'New Support Ticket in Queue (CRM)', 'crm_tickets',
 '[CRM #{{ ticket_no }}] New ticket in queue: {{ subject }}',
 CONCAT(
  '<p>A new support ticket <strong>#{{ ticket_no }}</strong> ({{ subject }}) was created. ',
  'Priority: {{ priority }}. <a href="{{ crm_ticket_url }}">Open in CRM</a></p>'
 ),
 'New ticket #{{ ticket_no }} ({{ subject }}). URL: {{ crm_ticket_url }}',
 NULL, 'en', '{"ticket_no":"Ticket Number","subject":"Subject","crm_ticket_url":"CRM URL"}',
 'active', 1, 1, 1),
(215, 'CRM_TICKET_LOW_CSAT_ALERT', 'Alarm niskiej oceny satysfakcji CSAT (1-2 gwiazdki)', 'crm_tickets',
 '[CSAT ALERT #{{ ticket_no }}] Niska ocena klienta ({{ csat_rating }}/5): {{ subject }}',
 CONCAT(
  '<p style="color:#dc2626;"><strong>Alarm CSAT:</strong> Klient ocenil obsluge zgloszenia ',
  '<strong>#{{ ticket_no }}</strong> na <strong>{{ csat_rating }}/5</strong>. Komentarz: {{ csat_comment }}</p>'
 ),
 'Alarm CSAT: Zgloszenie #{{ ticket_no }} ocenione na {{ csat_rating }}/5.',
 NULL, 'pl', '{"ticket_no":"Ticket Number","csat_rating":"CSAT Rating","csat_comment":"CSAT Comment"}',
 'active', 1, 1, 1),
(216, 'CRM_TICKET_LOW_CSAT_ALERT', 'Low Customer Satisfaction CSAT Alert (1-2 Stars)', 'crm_tickets',
 '[CSAT ALERT #{{ ticket_no }}] Low customer rating ({{ csat_rating }}/5): {{ subject }}',
 CONCAT(
  '<p style="color:#dc2626;"><strong>CSAT Alert:</strong> Customer rated ticket ',
  '<strong>#{{ ticket_no }}</strong> at <strong>{{ csat_rating }}/5</strong>. Comment: {{ csat_comment }}</p>'
 ),
 'CSAT Alert: Ticket #{{ ticket_no }} rated {{ csat_rating }}/5.',
 NULL, 'en', '{"ticket_no":"Ticket Number","csat_rating":"CSAT Rating","csat_comment":"CSAT Comment"}',
 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `name` = VALUES(`name`),
 `subject` = VALUES(`subject`),
 `body_html` = VALUES(`body_html`),
 `body_text` = VALUES(`body_text`),
 `available_variables` = VALUES(`available_variables`),
 `special_access` = VALUES(`special_access`);
