-- For full copyright and license information, please see the LICENSE.md file.

-- 2. CRM Internal Agent & Escalation Templates (`t2_mod_mail_template_records` - PL & EN)
INSERT INTO `t2_mod_mail_template_records`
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
