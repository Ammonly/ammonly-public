-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Canonical Invoice Visualization Templates (#60)
-- ============================================================================

INSERT INTO `c_mod_pdf_template_records`
(`code`, `name`, `target_module`, `category`, `template_scope`, `page_format`,
 `page_orientation`, `body_html`, `filename_pattern`, `language_code`,
 `description`, `status`, `special_access`, `created_by`, `owner`)
VALUES
('INVOICE_VISUALIZATION_FA3', 'Invoice Visualization FA(3) (PL)', 'invoices', 'document', 'record', 'A4',
 'portrait',
 CONCAT('<div class="fa3-visualization">',
   '<h1>{{ "Invoice Visualization"|t("pl") }} — {{ record.invoice_number }}</h1>',
   '<p>{{ "invoice_visualization_subtitle"|t("pl") }} | {{ record.invoice_kind }} | {{ record.issue_date }}</p>',
   '{{ related_table("items", ["item_name","quantity","unit","net_amount","tax_code","gross_amount"]) }}',
   '{{ ksef_qr_block(record) }}',
   '</div>'),
 'invoice_visualization_{{ record.invoice_number }}.pdf', 'pl',
 'Statutory KSeF FA(3) and named consumer Invoice Visualization template with QR verification block',
 'active', 1, 1, 1),
('INVOICE_VISUALIZATION_FA3', 'Invoice Visualization FA(3) (EN)', 'invoices', 'document', 'record', 'A4',
 'portrait',
 CONCAT('<div class="fa3-visualization">',
   '<h1>{{ "Invoice Visualization"|t("en") }} — {{ record.invoice_number }}</h1>',
   '<p>{{ "invoice_visualization_subtitle"|t("en") }} | {{ record.invoice_kind }} | {{ record.issue_date }}</p>',
   '{{ related_table("items", ["item_name","quantity","unit","net_amount","tax_code","gross_amount"]) }}',
   '{{ ksef_qr_block(record) }}',
   '</div>'),
 'invoice_visualization_{{ record.invoice_number }}.pdf', 'en',
 'Statutory KSeF FA(3) and named consumer Invoice Visualization template (EN)',
 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `body_html` = VALUES(`body_html`),
    `description` = VALUES(`description`);
