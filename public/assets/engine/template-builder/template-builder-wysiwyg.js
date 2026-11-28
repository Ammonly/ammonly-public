/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Template Builder - WYSIWYG Block Renderers.
 *
 * Renders realistic visual representations of document blocks on the A4 GridStack sheet:
 * headers, party details, data tables, line items, QR codes, KPI cards, and text primitives.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SAFE_ALIGN = new Set(["start", "center", "end", "justify"]);
    const SAFE_WEIGHT = new Set(["light", "normal", "medium", "semibold", "bold"]);

    function escapeHtml(val) {
        if (globalThis.AmmonlyUtils?.escapeHtml) {
            return globalThis.AmmonlyUtils.escapeHtml(val);
        }
        return String(val ?? "")
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function sanitizeSafeColor(rawColor) {
        const trimmed = typeof rawColor === "string" ? rawColor.trim() : "";
        if (/^#[0-9a-fA-F]{3,8}$/.test(trimmed)) {
            return { isHex: true, value: escapeHtml(trimmed) };
        }
        if (/^[a-z0-9-]+$/i.test(trimmed)) {
            return { isHex: false, value: escapeHtml(trimmed) };
        }
        return { isHex: false, value: "primary" };
    }

    function sanitizeSafeMediaUrl(rawUrl) {
        if (typeof rawUrl !== "string") {
            return "";
        }
        const trimmed = rawUrl.trim();
        if (trimmed === "" || /[\u0000-\u001F\u007F"'<>]/.test(trimmed)) {
            return "";
        }
        if (trimmed.startsWith("/") && !trimmed.startsWith("//") && !trimmed.startsWith("/\\")) {
            return trimmed;
        }
        if (/^https?:\/\/[^\s"'<>]+$/i.test(trimmed)) {
            return trimmed;
        }
        if (/^data:image\/(?:png|jpeg|jpg|webp|gif);base64,[a-z0-9+/=]+$/i.test(trimmed)) {
            return trimmed;
        }
        return "";
    }

    function resolveWysiwygBoundValue(props, defaultVal, defaultTpl) {
        const src = props.source_type || "static";
        if (src === "field") {
            return escapeHtml(props.field_key ? `[${props.field_key}]` : defaultVal);
        }
        if (src === "template") {
            return escapeHtml(props.template_expression || defaultTpl);
        }
        return escapeHtml(props.static_value || props.text || defaultVal);
    }

    function renderWysiwygInlineText(props) {
        const align = SAFE_ALIGN.has(props.align) ? props.align : "start";
        const weight = SAFE_WEIGHT.has(props.font_weight) ? props.font_weight : "normal";
        const val = resolveWysiwygBoundValue(props, "FV/2026/09/001", "{{ record.prefix_number }}");
        return `<div class="text-${align} fw-${weight} fs-5">${val}</div>`;
    }

    function renderWysiwygTextBlock(props) {
        const defaultText = __t("Text block content. Place any notes or clauses here.");
        const val = resolveWysiwygBoundValue(props, defaultText, "{{ record.description }}");
        return `<div class="text-secondary small lh-sm p-1">${val}</div>`;
    }

    function renderWysiwygLabeledText(props) {
        const label = escapeHtml(props.label || __t("Document number"));
        const val = resolveWysiwygBoundValue(props, "FV/2026/09/001", "{{ record.prefix_number }}");
        return `<div class="p-1"><div class="text-secondary text-uppercase fw-semibold" style="font-size:0.65rem;">` +
            `${label}</div><div class="fw-bold fs-6">${val}</div></div>`;
    }

    function renderWysiwygTextPrimitives(type, props) {
        if (type === "inline_text") {
            return renderWysiwygInlineText(props);
        }
        if (type === "rich_text_box") {
            return renderWysiwygTextBlock(props);
        }
        if (type === "labeled_value") {
            return renderWysiwygLabeledText(props);
        }
        return null;
    }

    function renderWysiwygFieldValues(type, props) {
        if (type === "field_value") {
            const label = escapeHtml(props.label || props.field_key || __t("Document number"));
            const val = escapeHtml(props.field_key ? `[${props.field_key}]` : "{{ record.field }}");
            return `<div class="p-1"><span class="badge bg-primary-lt me-1">${label}</span>` +
                `<span class="fw-semibold">${val}</span></div>`;
        }
        if (type === "field_labeled") {
            const label = escapeHtml(props.label || props.field_key || __t("Document number"));
            const val = escapeHtml(props.field_key ? `[${props.field_key}]` : "{{ record.field }}");
            return `<div class="p-1"><div class="text-secondary small fw-medium">${label}:</div>` +
                `<div class="fw-bold">${val}</div></div>`;
        }
        return null;
    }

    function renderWysiwygTables(type, props) {
        if (type === "data_table") {
            const title = escapeHtml(props.title || __t("Data Table"));
            const cur = escapeHtml(props.currency || "PLN");
            return `<div class="p-2"><div class="fw-bold small mb-1.5">${title}</div>` +
                `<table class="table table-sm table-bordered mb-0" style="font-size:0.75rem;">` +
                `<thead class="table-light"><tr><th>#</th><th>${escapeHtml(__t("Item"))}</th>` +
                `<th>${escapeHtml(__t("Qty"))}</th><th class="text-end">${escapeHtml(__t("Net price"))}</th>` +
                `<th class="text-end">${escapeHtml(__t("Value"))}</th></tr></thead>` +
                `<tbody><tr><td>1</td><td>${escapeHtml(__t("Implementation service"))}</td>` +
                `<td>1</td><td class="text-end">1 500,00</td>` +
                `<td class="text-end">1 500,00 ${cur}</td></tr>` +
                `<tr><td>2</td><td>${escapeHtml(__t("Technical support"))}</td>` +
                `<td>5</td><td class="text-end">200,00</td><td class="text-end">1 000,00 ${cur}</td></tr>` +
                `</tbody></table></div>`;
        }
        if (type === "line_items_table") {
            return renderLineItemsTable(props);
        }
        if (type === "table_summary") {
            return renderTableSummary(props);
        }
        return null;
    }

    function renderLineItemsTable(props) {
        const cur = escapeHtml(props.currency || "PLN");
        const showTax = props.show_tax_breakdown !== false && props.show_tax_breakdown !== "0";
        const taxTh = showTax
            ? `<th class="text-end">VAT</th><th class="text-end">${escapeHtml(__t("Gross amount"))}</th>`
            : "";
        const taxTd1 = showTax ? `<td class="text-end">23%</td><td class="text-end">2 460,00</td>` : "";
        const taxTd2 = showTax ? `<td class="text-end">23%</td><td class="text-end">1 845,00</td>` : "";

        return `<div class="p-2"><div class="fw-bold small mb-1.5">` +
            `${escapeHtml(__t("Invoice / order line items"))}</div>` +
            `<table class="table table-sm table-striped table-bordered mb-0" style="font-size:0.75rem;">` +
            `<thead class="table-dark"><tr><th>${escapeHtml(__t("No."))}</th>` +
            `<th>${escapeHtml(__t("Item / Service name"))}</th><th>${escapeHtml(__t("Qty"))}</th>` +
            `<th class="text-end">${escapeHtml(__t("Net price"))}</th><th class="text-end">` +
            `${escapeHtml(__t("Net amount"))}</th>${taxTh}</tr></thead>` +
            `<tbody><tr><td>1</td><td>${escapeHtml(__t("Software license"))}</td>` +
            `<td>${escapeHtml(__t("1 pc."))}</td><td class="text-end">2 000,00</td>` +
            `<td class="text-end">2 000,00</td>${taxTd1}</tr>` +
            `<tr><td>2</td><td>${escapeHtml(__t("Team training"))}</td><td>${escapeHtml(__t("1 srv."))}</td>` +
            `<td class="text-end">1 500,00</td><td class="text-end">1 500,00</td>${taxTd2}</tr>` +
            `</tbody></table><div class="d-flex justify-content-end mt-1 text-end small fw-bold">` +
            `${escapeHtml(__t("Gross total: 4,305.00"))} ${cur}</div></div>`;
    }

    function renderTableSummary(props) {
        const cur = escapeHtml(props.currency || "PLN");
        return `<div class="p-2 border rounded bg-light" style="font-size:0.75rem;">` +
            `<div class="fw-bold mb-1">${escapeHtml(__t("Value summary"))}</div>` +
            `<div class="d-flex justify-content-between"><span>` +
            `${escapeHtml(__t("Net total:"))}</span><span>3 500,00 ${cur}</span></div>` +
            `<div class="d-flex justify-content-between"><span>${escapeHtml(__t("VAT tax:"))}</span>` +
            `<span>805,00 ${cur}</span></div>` +
            `<div class="d-flex justify-content-between border-top pt-1 fw-bold fs-7">` +
            `<span>${escapeHtml(__t("Gross total due:"))}</span>` +
            `<span class="text-primary">4 305,00 ${cur}</span></div></div>`;
    }

    function renderWysiwygMedia(type, props) {
        if (type === "company_logo") {
            const safeUrl = sanitizeSafeMediaUrl(props.image_url || "");
            if (safeUrl) {
                return `<div class="p-2 text-center"><img src="${escapeHtml(safeUrl)}" ` +
                    `class="img-fluid rounded" alt="Logo" style="max-height:80px;"></div>`;
            }
            return `<div class="p-3 text-center border border-dashed rounded text-secondary small">` +
                `<i class="bi bi-image fs-2 d-block text-muted mb-1"></i>` +
                `${escapeHtml(__t("Company Logo (Dynamic)"))}</div>`;
        }
        if (type === "qr_barcode") {
            const codeVal = escapeHtml(props.code_value || "AMMONLY-DOC-00001");
            return `<div class="p-2 text-center border rounded bg-white">` +
                `<i class="bi bi-qr-code fs-1 text-dark d-block"></i>` +
                `<div class="font-monospace text-secondary" style="font-size:0.65rem;">${codeVal}</div></div>`;
        }
        if (type === "kpi_metric_card") {
            const label = escapeHtml(props.label || __t("Performance Indicator"));
            const val = escapeHtml(props.value || "99.8%");
            const trend = escapeHtml(props.trend || "+2.4%");
            const colorInfo = sanitizeSafeColor(props.color);
            const valSpan = colorInfo.isHex
                ? `<span class="fs-4 fw-bold" style="color:${colorInfo.value};">${val}</span>`
                : `<span class="fs-4 fw-bold text-${colorInfo.value}">${val}</span>`;
            return `<div class="card h-100 shadow-none border m-0"><div class="card-body p-2">` +
                `<div class="text-secondary small fw-semibold">${label}</div>` +
                `<div class="d-flex align-items-baseline gap-2 mt-1">` +
                `${valSpan}` +
                `<span class="text-success small"><i class="bi bi-arrow-up-right me-0.5"></i>${trend}</span>` +
                `</div></div></div>`;
        }
        return null;
    }

    function renderWysiwygHeaders(type, props) {
        if (type === "document_header") {
            const title = escapeHtml(props.title || __t("VAT INVOICE"));
            const sub = escapeHtml(props.subtitle || "FV/2026/09/001");
            return `<div class="p-2 border-bottom"><div class="fw-bold fs-4 text-primary">${title}</div>` +
                `<div class="text-secondary small">${sub}</div></div>`;
        }
        if (type === "list_report_header") {
            const title = escapeHtml(props.title || __t("RECORD SUMMARY"));
            const sub = escapeHtml(props.subtitle || __t("Report generated by the system"));
            return `<div class="p-2 border-bottom"><div class="fw-bold fs-4">${title}</div>` +
                `<div class="text-secondary small">${sub}</div></div>`;
        }
        if (type === "two_column_parties") {
            const sellerTitle = escapeHtml(props.seller_title || __t("SELLER"));
            const sellerName = escapeHtml(props.seller_name || __t("Seller Company"));
            const sellerDetails = escapeHtml(props.seller_details || __t("1 Sample St"));
            const buyerTitle = escapeHtml(props.buyer_title || __t("BUYER"));
            const buyerName = escapeHtml(props.buyer_name || __t("Target Client"));
            const buyerDetails = escapeHtml(props.buyer_details || __t("5 Client St"));
            return `<div class="row g-2 p-2">` +
                `<div class="col-6 border-end pe-2"><div class="text-secondary text-uppercase fw-bold" ` +
                `style="font-size:0.65rem;">${sellerTitle}</div>` +
                `<div class="fw-bold small">${sellerName}</div>` +
                `<div class="text-secondary" style="font-size:0.7rem; white-space:pre-line;">` +
                `${sellerDetails}</div></div>` +
                `<div class="col-6 ps-2"><div class="text-secondary text-uppercase fw-bold" ` +
                `style="font-size:0.65rem;">${buyerTitle}</div>` +
                `<div class="fw-bold small">${buyerName}</div>` +
                `<div class="text-secondary" style="font-size:0.7rem; white-space:pre-line;">` +
                `${buyerDetails}</div></div></div>`;
        }
        return null;
    }

    function renderWysiwygContainers(type, props) {
        if (type === "signature_block") {
            const issuer = escapeHtml(props.issuer_label || __t("Document issuer signature"));
            const recipient = escapeHtml(props.recipient_label || __t("Authorized signature"));
            return `<div class="row g-3 p-2 pt-3 text-center" style="font-size:0.75rem;">` +
                `<div class="col-6"><div class="border-bottom pb-4 mb-1"></div>` +
                `<div class="text-secondary">${issuer}</div></div>` +
                `<div class="col-6"><div class="border-bottom pb-4 mb-1"></div>` +
                `<div class="text-secondary">${recipient}</div></div></div>`;
        }
        if (type === "card_box") {
            const title = escapeHtml(props.title || __t("Card Title"));
            const cnt = escapeHtml(props.content || __t("Highlighted callout block content on the page."));
            return `<div class="card h-100 shadow-none border m-0">` +
                `<div class="card-header py-1 px-2 fw-bold small bg-light">${title}</div>` +
                `<div class="card-body p-2 small text-secondary">${cnt}</div></div>`;
        }
        if (type === "divider") {
            return `<div class="p-2"><hr class="my-1 border-secondary opacity-50"></div>`;
        }
        return null;
    }

    /**
     * Renders WYSIWYG inner HTML for a given block descriptor.
     *
     * @param {object} block Block object with type and props.
     * @returns {string} Inner HTML content.
     */
    function renderBlockWysiwyg(block) {
        const type = String(block?.type || "");
        const props = block?.props || {};

        return renderWysiwygTextPrimitives(type, props)
            || renderWysiwygFieldValues(type, props)
            || renderWysiwygTables(type, props)
            || renderWysiwygMedia(type, props)
            || renderWysiwygHeaders(type, props)
            || renderWysiwygContainers(type, props)
            || `<div class="p-2 text-secondary small">${escapeHtml(__t("Block:"))} ${escapeHtml(type)}</div>`;
    }

    root.AmmonlyTemplateBuilderWysiwyg = Object.freeze({
        renderBlockWysiwyg,
        sanitizeSafeMediaUrl,
    });
})(globalThis);
