---
name: customize-pdf-and-email-templates
description: >-
  Build custom PDF document printouts (invoices, quotes, orders, protocols) and transactional HTML email templates.
---

# Customize PDF Printouts & Email Templates (`customize-pdf-and-email-templates`)

Use this playbook when the user asks for custom branded PDF documents (VAT invoices, proforma quotes, service reports,
handover protocols, shipping labels) or custom automated email notifications.

---

## 1. Ammonly Document & Template Architecture

1. **PDF Templates (`<prefix>mod_pdf_template_records`)**:
   Compiled safely by `TemplateCompilerService` (`src/Core/Template/Application/Service/`) and rendered to PDF via the
   isolated headless Chromium / Gotenberg driver (`src/Modules/Panel/System/Pdf/`).
2. **Email Templates (`<prefix>mod_mail_template_records`)**:
   Compiled by `EmailTemplateCompilerService` with inline CSS (`CssInlinerService`) for cross-client compatibility in
   Outlook, Gmail, Apple Mail, and Webmail.
3. **XSS & SSRF Safety**:
   All dynamic record tokens are HTML-escaped automatically during compilation, and remote image URLs inside PDFs are
   screened against internal network SSRF targets. Embed company logos via `/public/uploads/` or data-safe relative
   asset paths.

---

## 2. Dynamic Placeholders & Document `LineItems` Blocks

Templates bind to a specific `module_id` (e.g., `invoices`, `proforma_invoices`, `cost_invoices`, `quotes`, `orders`,
`tickets`, or any custom `crud` module) and resolve placeholders from the active record and its related entities:

- **Direct Record Fields**: `{{ record.name }}`, `{{ record.document_number }}`, `{{ record.created_at }}`,
  `{{ record.net_total }}`, `{{ record.gross_total }}`, `{{ record.currency_code }}`.
- **Related Parent / Customer Fields**: `{{ company.name }}`, `{{ company.tax_id }}`, `{{ company.billing_street }}`,
  `{{ company.billing_postal_code }}`, `{{ company.billing_city }}`, `{{ owner.full_name }}`, `{{ owner.email }}`.
- **Document `LineItems` Table Block (`has_line_items = 1`, `*_line_items` tables)**:
  For commercial document modules (`quotes`, `orders`, `invoices`, `proforma_invoices`, `cost_invoices`), include the
  structured `line_items` table block or iterate line items (`item.ordinal`, `item.product_name`, `item.quantity`,
  `item.unit`, `item.unit_price_net`, `item.tax_rate`, `item.total_net`, `item.total_gross`) plus the tax rate summary
  breakdown table.

---

## 3. Creating a Custom PDF Template (`<prefix>mod_pdf_template_records`)

Insert into `<prefix>mod_pdf_template_records` (e.g., `t2_mod_pdf_template_records` for Workspace):

1. Use standard `AUTO_INCREMENT` `id` and set `module_id` (target module), `name`, `filename_pattern`
   (e.g., `'Quote_{{record.number}}.pdf'`), `page_format = 'A4'`, `orientation = 'portrait'` (`'landscape'` for wide
   schedules), `margin_top`, `margin_bottom`, `margin_left`, `margin_right` (in `mm`), `header_html`, `body_html`,
   `footer_html` (supports page counters), `is_default = 1` (if it should be pre-selected), and `special_access = 1`.
2. Use clean print CSS inside `<style>` blocks of the PDF template (`table { width: 100%; border-collapse: collapse; }`,
   `tr { page-break-inside: avoid; }`).

---

## 4. Creating a Transactional Email Template (`<prefix>mod_mail_template_records`)

Insert into `<prefix>mod_mail_template_records`:
1. Use standard `AUTO_INCREMENT` `id` and set `module_id`, `code` (unique slug, e.g., `'custom_quote_followup'`),
   `subject` (supports `{{ record.document_number }}`), `body_html`, `language_code` (`'en'`, `'pl'`), and
   `special_access = 1`.
2. Reference the template in Workflow Email Actions (`build-workflow-automation`) or manual composer quick-templates.
3. Run `php bin/clear-cache` so updated templates take effect immediately.
