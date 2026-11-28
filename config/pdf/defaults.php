<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative PDF rendering, filename pattern, and Chromium defaults.
 *
 * Runtime source of truth is `#60 pdf_templates` (`*_mod_pdf_template_records`),
 * `#10 system_fields` (`is_title`), and `#8 settings_parameters` (`*_core_settings_records`).
 *
 * @return array<string, mixed>
 */
return [
    'default_page_format'              => 'A4',
    'default_page_orientation'         => 'portrait',
    'default_margin_mm'                => 15,
    'default_lang'                     => 'en',
    'default_app_name'                 => 'Ammonly',
    'chromium_virtual_time_budget_ms'  => 4000,
    'queue_batch_size'                 => 3,
    'default_filename_pattern'         => '{{ date }} - {{ counterparty }} - {{ subject }}.pdf',
    'legacy_placeholder_patterns'      => [
        'document_{{ record.id }}.pdf',
        'document_{{record.id}}.pdf',
    ],
    'date_fields' => [
        'date',
        'issue_date',
        'valid_until',
    ],
    'counterparty_fields' => [
        'counterparty_short_name',
        'company_short_name',
        'partner_short_name',
        'counterparty_name',
        'company_name',
        'partner_name',
        'contact_name',
    ],
    'subject_fields' => [
        'subject',
        'quote_number',
        'order_number',
        'invoice_number',
        'contract_number',
        'contract_no',
        'ticket_no',
        'name',
        'title',
    ],
    'module_document_labels' => [
        'quotes'    => ['label' => 'Quote', 'number_field' => 'quote_number'],
        'orders'    => ['label' => 'Order', 'number_field' => 'order_number'],
        'invoices'  => ['label' => 'Invoice', 'number_field' => 'invoice_number'],
        'contracts' => ['label' => 'Contract', 'number_field' => 'contract_number'],
        'tickets'   => ['label' => 'Ticket', 'number_field' => 'ticket_no'],
    ],
];
