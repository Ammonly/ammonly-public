-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Pdf - Statutory Physical Inventory Count Sheets (List Scope)
-- Covers products (#90), services (#91), and digitals (#99) in Blind & Reconciliation modes
-- ============================================================================

INSERT INTO `t2_mod_pdf_template_records` (
    `code`, `name`, `target_module`, `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
) VALUES
-- 10a. Products - Blind Physical Inventory Count Sheet (hides book stock_quantity)
(
    'INVENTORY_COUNT_BLIND_PL', 'Physical Inventory Count Sheet - Blind (PL)', 'products', 'inventory', 'list',
    'A4', 'portrait', 14, 14, 12, 12,
    CONCAT(
        '<div style="font-family:Arial,sans-serif;font-size:8pt;color:#475569;',
        'border-bottom:1px solid #cbd5e1;padding-bottom:4px;display:flex;justify-content:space-between;">',
        '<span><strong>{{ issuer.name|default("Ammonly") }}</strong> | {{ "pdf.inv_blind_title"|t("pl") }}</span>',
        '<span>{{ "pdf.inv_sheet_no"|t("pl") }}: {{ context.today }}</span></div>'
    ),
    CONCAT(
        '<div style="font-family:Arial,sans-serif;font-size:7.5pt;color:#64748b;',
        'border-top:1px solid #cbd5e1;padding-top:4px;display:flex;justify-content:space-between;">',
        '<span>{{ "pdf.inv_no_corrections_note"|t("pl") }}</span>',
        '<span>{{ "pdf.page"|t("pl") }} <span class="pdf-counter-page"></span> ',
        '{{ "pdf.of"|t("pl") }} <span class="pdf-counter-pages"></span></span></div>'
    ),
    CONCAT(
        '<div class="inv-doc"><div class="inv-head"><div>',
        '<div class="inv-org">{{ issuer.name|default("Ammonly") }}</div>',
        '<div class="inv-org-sub">{{ issuer.address }}',
        '{% if issuer.tax_identifier %} | {{ "pdf.tax_id"|t("pl") }}: {{ issuer.tax_identifier }}{% endif %}</div>',
        '</div><div class="inv-title-box"><h1 class="inv-title">{{ "pdf.inv_blind_title"|t("pl") }}</h1>',
        '<div class="inv-sub">{{ "pdf.inv_blind_subtitle"|t("pl") }}</div>',
        '<div class="inv-method">{{ "pdf.inv_method"|t("pl") }}</div></div></div>',
        '<div class="inv-meta-grid">',
        '<div class="inv-field"><span>{{ "pdf.inv_warehouse_field"|t("pl") }}:</span><div class="line"></div></div>',
        '<div class="inv-field"><span>{{ "pdf.inv_person_responsible"|t("pl") }}:</span><div class="line"></div></div>',
        '<div class="inv-field"><span>{{ "pdf.inv_committee"|t("pl") }}:</span><div class="line"></div></div>',
        '<div class="inv-field-pair"><div><span>{{ "pdf.inv_start_dt"|t("pl") }}:</span><div class="line"></div></div>',
        '<div><span>{{ "pdf.inv_end_dt"|t("pl") }}:</span><div class="line"></div></div></div></div>',
        '<table class="inv-table"><thead><tr>',
        '<th style="width:6%;text-align:center;">{{ "pdf.col_lp"|t("pl") }}</th>',
        '<th style="width:18%;">{{ "pdf.col_sku"|t("pl") }}</th>',
        '<th style="width:42%;">{{ "pdf.col_item_name"|t("pl") }}</th>',
        '<th style="width:8%;text-align:center;">{{ "pdf.col_unit"|t("pl") }}</th>',
        '<th style="width:14%;text-align:center;">{{ "pdf.col_counted_stock"|t("pl") }}</th>',
        '<th style="width:12%;">{{ "pdf.col_remarks"|t("pl") }}</th></tr></thead><tbody>',
        '{% for row in records %}<tr><td style="text-align:center;">{{ loop.index }}</td>',
        '<td class="mono">{{ row.sku|default(row.ean_code|default("-")) }}</td>',
        '<td><strong>{{ row.name|default(row.service_name|default(row.digital_name|default("-"))) }}</strong></td>',
        '<td style="text-align:center;">{{ row.unit|default("pcs") }}</td>',
        '<td><div class="count-box"></div></td><td><div class="count-box"></div></td></tr>',
        '{% else %}<tr><td colspan="6" class="empty">{{ "pdf.no_items"|t("pl") }}</td></tr>',
        '{% endfor %}</tbody></table>',
        '<div class="inv-close">{{ "pdf.inv_closing_clause"|t("pl") }} ',
        '<strong>1 - {{ total_count|default(records|length) }}</strong>.</div>',
        '<div class="inv-signs"><div class="inv-sign"><div>{{ "pdf.inv_sign_committee"|t("pl") }}</div>',
        '<div class="sline"></div></div><div class="inv-sign"><div>{{ "pdf.inv_sign_responsible"|t("pl") }}</div>',
        '<div class="sline"></div></div></div></div>'
    ),
    CONCAT(
        '@page{size:A4 portrait;margin:12mm;} ',
        'body{font-family:-apple-system,"Segoe UI",Arial,sans-serif;font-size:8pt;color:#0f172a;line-height:1.35;} ',
        '.inv-head{display:flex;justify-content:space-between;border-bottom:2px solid #0f172a;',
        'padding-bottom:8px;margin-bottom:10px;} ',
        '.inv-org{font-size:11pt;font-weight:800;} .inv-org-sub{font-size:7.5pt;color:#475569;} ',
        '.inv-title-box{text-align:right;} .inv-title{margin:0;font-size:11.5pt;font-weight:800;} ',
        '.inv-sub{font-size:7.5pt;color:#475569;} .inv-method{font-size:7pt;font-weight:700;} ',
        '.inv-meta-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px 14px;background:#f8fafc;',
        'border:1px solid #cbd5e1;border-radius:5px;padding:8px 10px;margin-bottom:10px;} ',
        '.inv-field span,.inv-field-pair span{font-size:7pt;font-weight:700;color:#334155;} ',
        '.inv-field-pair{display:flex;gap:10px;} .inv-field-pair>div{flex:1;} ',
        '.line{border-bottom:1px dotted #64748b;height:14px;} ',
        '.inv-table{width:100%;border-collapse:collapse;margin-bottom:10px;table-layout:fixed;} ',
        '.inv-table thead{display:table-header-group;} ',
        '.inv-table th{background:#0f172a;color:#fff;padding:5px 6px;font-size:7pt;text-align:left;} ',
        '.inv-table tr{page-break-inside:avoid;} ',
        '.inv-table td{padding:6px;border:1px solid #cbd5e1;vertical-align:middle;} ',
        '.mono{font-family:"Courier New",monospace;font-size:7.5pt;} ',
        '.count-box{height:15px;border-bottom:1px dotted #94a3b8;} ',
        '.empty{text-align:center;padding:12px;color:#64748b;} ',
        '.inv-close{background:#f1f5f9;border-left:3px solid #0f172a;padding:6px 10px;',
        'font-size:8.5pt;margin-bottom:16px;page-break-inside:avoid;} ',
        '.inv-signs{display:flex;justify-content:space-between;gap:24px;margin-top:22px;page-break-inside:avoid;} ',
        '.inv-sign{width:47%;text-align:center;font-size:7.5pt;font-weight:700;} ',
        '.sline{border-bottom:1px dashed #64748b;margin:28px 12px 4px;}'
    ),
    'Inventory_Count_Blind_{{ context.today }}.pdf',
    'pl', 'Statutory blind physical inventory count sheet hiding book stock quantities', 'active', 1, 1, 1
),
-- 11a. Products - Comparative Reconciliation Inventory Sheet (shows book stock, variance & cost)
(
    'INVENTORY_COUNT_RECONCILE_PL', 'Physical Inventory Reconciliation Sheet (PL)', 'products', 'inventory', 'list',
    'A4', 'landscape', 12, 12, 10, 10,
    CONCAT(
        '<div style="font-family:Arial,sans-serif;font-size:8pt;color:#475569;',
        'border-bottom:1px solid #cbd5e1;padding-bottom:4px;display:flex;justify-content:space-between;">',
        '<span><strong>{{ issuer.name|default("Ammonly") }}</strong> | {{ "pdf.inv_reconcile_title"|t("pl") }}</span>',
        '<span>{{ "pdf.inv_sheet_no"|t("pl") }}: {{ context.today }}</span></div>'
    ),
    CONCAT(
        '<div style="font-family:Arial,sans-serif;font-size:7.5pt;color:#64748b;',
        'border-top:1px solid #cbd5e1;padding-top:4px;display:flex;justify-content:space-between;">',
        '<span>{{ "pdf.inv_no_corrections_note"|t("pl") }}</span>',
        '<span>{{ "pdf.page"|t("pl") }} <span class="pdf-counter-page"></span> ',
        '{{ "pdf.of"|t("pl") }} <span class="pdf-counter-pages"></span></span></div>'
    ),
    CONCAT(
        '<div class="inv-doc"><div class="inv-head"><div>',
        '<div class="inv-org">{{ issuer.name|default("Ammonly") }}</div>',
        '<div class="inv-org-sub">{{ issuer.address }}',
        '{% if issuer.tax_identifier %} | {{ "pdf.tax_id"|t("pl") }}: {{ issuer.tax_identifier }}{% endif %}</div>',
        '</div><div class="inv-title-box"><h1 class="inv-title">{{ "pdf.inv_reconcile_title"|t("pl") }}</h1>',
        '<div class="inv-sub">{{ "pdf.inv_reconcile_subtitle"|t("pl") }}</div></div></div>',
        '<div class="inv-meta-grid">',
        '<div class="inv-field"><span>{{ "pdf.inv_warehouse_field"|t("pl") }}:</span><div class="line"></div></div>',
        '<div class="inv-field"><span>{{ "pdf.inv_person_responsible"|t("pl") }}:</span><div class="line"></div></div>',
        '<div class="inv-field"><span>{{ "pdf.inv_committee"|t("pl") }}:</span><div class="line"></div></div>',
        '<div class="inv-field-pair"><div><span>{{ "pdf.inv_start_dt"|t("pl") }}:</span><div class="line"></div></div>',
        '<div><span>{{ "pdf.inv_end_dt"|t("pl") }}:</span><div class="line"></div></div></div></div>',
        '<table class="inv-table"><thead><tr>',
        '<th style="width:4%;text-align:center;">{{ "pdf.col_lp"|t("pl") }}</th>',
        '<th style="width:14%;">{{ "pdf.col_sku"|t("pl") }}</th>',
        '<th style="width:30%;">{{ "pdf.col_item_name"|t("pl") }}</th>',
        '<th style="width:6%;text-align:center;">{{ "pdf.col_unit"|t("pl") }}</th>',
        '<th style="width:11%;text-align:right;">{{ "pdf.col_book_stock"|t("pl") }}</th>',
        '<th style="width:11%;text-align:center;">{{ "pdf.col_counted_stock"|t("pl") }}</th>',
        '<th style="width:10%;text-align:center;">{{ "pdf.col_variance"|t("pl") }}</th>',
        '<th style="width:14%;text-align:right;">{{ "pdf.col_purchase_price"|t("pl") }}</th></tr></thead><tbody>',
        '{% for row in records %}<tr><td style="text-align:center;">{{ loop.index }}</td>',
        '<td class="mono">{{ row.sku|default(row.ean_code|default("-")) }}</td>',
        '<td><strong>{{ row.name|default(row.service_name|default(row.digital_name|default("-"))) }}</strong></td>',
        '<td style="text-align:center;">{{ row.unit|default("pcs") }}</td>',
        '<td style="text-align:right;font-weight:700;">',
        '{{ (row.stock_quantity|default(0))|number_format(2, ",", " ") }}</td>',
        '<td><div class="count-box"></div></td><td><div class="count-box"></div></td>',
        '<td style="text-align:right;">{{ (row.purchase_price|default(0))|number_format(2, ",", " ") }}</td></tr>',
        '{% else %}<tr><td colspan="8" class="empty">{{ "pdf.no_items"|t("pl") }}</td></tr>',
        '{% endfor %}</tbody></table>',
        '<div class="inv-close">{{ "pdf.inv_closing_clause"|t("pl") }} ',
        '<strong>1 - {{ total_count|default(records|length) }}</strong>.</div>',
        '<div class="inv-signs"><div class="inv-sign"><div>{{ "pdf.inv_sign_committee"|t("pl") }}</div>',
        '<div class="sline"></div></div><div class="inv-sign"><div>{{ "pdf.inv_sign_responsible"|t("pl") }}</div>',
        '<div class="sline"></div></div><div class="inv-sign"><div>{{ "pdf.inv_sign_valuator"|t("pl") }}</div>',
        '<div class="sline"></div></div></div></div>'
    ),
    CONCAT(
        '@page{size:A4 landscape;margin:10mm;} ',
        'body{font-family:-apple-system,"Segoe UI",Arial,sans-serif;font-size:8pt;color:#0f172a;line-height:1.35;} ',
        '.inv-head{display:flex;justify-content:space-between;border-bottom:2px solid #0f172a;',
        'padding-bottom:6px;margin-bottom:8px;} ',
        '.inv-org{font-size:11pt;font-weight:800;} .inv-org-sub{font-size:7.5pt;color:#475569;} ',
        '.inv-title-box{text-align:right;} .inv-title{margin:0;font-size:11pt;font-weight:800;} ',
        '.inv-sub{font-size:7.5pt;color:#475569;} ',
        '.inv-meta-grid{display:grid;grid-template-columns:1fr 1fr;gap:6px 14px;background:#f8fafc;',
        'border:1px solid #cbd5e1;border-radius:5px;padding:7px 10px;margin-bottom:8px;} ',
        '.inv-field span,.inv-field-pair span{font-size:7pt;font-weight:700;color:#334155;} ',
        '.inv-field-pair{display:flex;gap:10px;} .inv-field-pair>div{flex:1;} ',
        '.line{border-bottom:1px dotted #64748b;height:13px;} ',
        '.inv-table{width:100%;border-collapse:collapse;margin-bottom:8px;table-layout:fixed;} ',
        '.inv-table thead{display:table-header-group;} ',
        '.inv-table th{background:#0f172a;color:#fff;padding:5px 6px;font-size:7pt;text-align:left;} ',
        '.inv-table tr{page-break-inside:avoid;} ',
        '.inv-table td{padding:5px 6px;border:1px solid #cbd5e1;vertical-align:middle;} ',
        '.mono{font-family:"Courier New",monospace;font-size:7.5pt;} ',
        '.count-box{height:14px;border-bottom:1px dotted #94a3b8;} ',
        '.empty{text-align:center;padding:12px;color:#64748b;} ',
        '.inv-close{background:#f1f5f9;border-left:3px solid #0f172a;padding:5px 10px;',
        'font-size:8.5pt;margin-bottom:12px;page-break-inside:avoid;} ',
        '.inv-signs{display:flex;justify-content:space-between;gap:18px;margin-top:18px;page-break-inside:avoid;} ',
        '.inv-sign{width:31%;text-align:center;font-size:7.5pt;font-weight:700;} ',
        '.sline{border-bottom:1px dashed #64748b;margin:24px 10px 4px;}'
    ),
    'Inventory_Reconciliation_{{ context.today }}.pdf',
    'pl', 'Statutory comparative inventory reconciliation sheet with book stock and cost', 'active', 1, 1, 1
)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `target_module` = VALUES(`target_module`),
    `category` = VALUES(`category`),
    `template_scope` = VALUES(`template_scope`),
    `page_orientation` = VALUES(`page_orientation`),
    `header_html` = VALUES(`header_html`),
    `footer_html` = VALUES(`footer_html`),
    `body_html` = VALUES(`body_html`),
    `css_styles` = VALUES(`css_styles`),
    `filename_pattern` = VALUES(`filename_pattern`),
    `description` = VALUES(`description`),
    `status` = VALUES(`status`),
    `special_access` = VALUES(`special_access`);

-- Clone both statutory inventory count templates for services (#91) and digitals (#99)
INSERT INTO `t2_mod_pdf_template_records` (
    `code`, `name`, `target_module`, `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
)
SELECT
    'INVENTORY_COUNT_SERVICES_BLIND_PL', `name`, 'services', `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
FROM `t2_mod_pdf_template_records`
WHERE `code` = 'INVENTORY_COUNT_BLIND_PL' AND `language_code` = 'pl'
ON DUPLICATE KEY UPDATE
    `target_module` = VALUES(`target_module`),
    `body_html` = VALUES(`body_html`),
    `css_styles` = VALUES(`css_styles`);

INSERT INTO `t2_mod_pdf_template_records` (
    `code`, `name`, `target_module`, `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
)
SELECT
    'INVENTORY_COUNT_SERVICES_RECONCILE_PL', `name`, 'services', `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
FROM `t2_mod_pdf_template_records`
WHERE `code` = 'INVENTORY_COUNT_RECONCILE_PL' AND `language_code` = 'pl'
ON DUPLICATE KEY UPDATE
    `target_module` = VALUES(`target_module`),
    `body_html` = VALUES(`body_html`),
    `css_styles` = VALUES(`css_styles`);

INSERT INTO `t2_mod_pdf_template_records` (
    `code`, `name`, `target_module`, `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
)
SELECT
    'INVENTORY_COUNT_DIGITALS_BLIND_PL', `name`, 'digitals', `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
FROM `t2_mod_pdf_template_records`
WHERE `code` = 'INVENTORY_COUNT_BLIND_PL' AND `language_code` = 'pl'
ON DUPLICATE KEY UPDATE
    `target_module` = VALUES(`target_module`),
    `body_html` = VALUES(`body_html`),
    `css_styles` = VALUES(`css_styles`);

INSERT INTO `t2_mod_pdf_template_records` (
    `code`, `name`, `target_module`, `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
)
SELECT
    'INVENTORY_COUNT_DIGITALS_RECONCILE_PL', `name`, 'digitals', `category`, `template_scope`,
    `page_format`, `page_orientation`, `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
    `header_html`, `footer_html`, `body_html`, `css_styles`, `filename_pattern`,
    `language_code`, `description`, `status`, `special_access`, `created_by`, `owner`
FROM `t2_mod_pdf_template_records`
WHERE `code` = 'INVENTORY_COUNT_RECONCILE_PL' AND `language_code` = 'pl'
ON DUPLICATE KEY UPDATE
    `target_module` = VALUES(`target_module`),
    `body_html` = VALUES(`body_html`),
    `css_styles` = VALUES(`css_styles`);
