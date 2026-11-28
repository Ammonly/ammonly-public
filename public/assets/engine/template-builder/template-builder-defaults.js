/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Template Builder - Block Metadata & Default Layouts.
 *
 * Defines default GridStack A4 layout blocks for single-record and multi-record
 * templates, along with metadata, dimensions, and categories for all block types.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const metaItem = (labelKey, defaultW, defaultH, icon) => Object.freeze({
        get label() {
            return __t(labelKey);
        },
        defaultW,
        defaultH,
        icon,
    });

    const defaultRecordBlocks = [
        {
            id: "blk_rec_header",
            type: "document_header",
            w: 12,
            h: 2,
            x: 0,
            y: 0,
            props: {
                get title() { return __t("VAT INVOICE"); },
                subtitle: "{{ record.prefix_number|default('FV/2026/09/001') }}",
            },
        },
        {
            id: "blk_rec_parties",
            type: "two_column_parties",
            w: 12,
            h: 3,
            x: 0,
            y: 2,
            props: {
                get seller_title() { return __t("SELLER"); },
                seller_name: "{{ company.name|default('Ammonly Sp. z o.o.') }}",
                get seller_details() { return __t("1 Main St, 00-001 Warsaw\\nTax ID: 123-456-78-90"); },
                get buyer_title() { return __t("BUYER"); },
                get buyer_name() { return __t("{{ record.account_name|default('Sample Client') }}"); },
                get buyer_details() { return __t("5 Client St, 00-002 Krakow\\nTax ID: 987-654-32-10"); },
            },
        },
        {
            id: "blk_rec_items",
            type: "line_items_table",
            w: 12,
            h: 5,
            x: 0,
            y: 5,
            props: {
                currency: "PLN",
                show_tax_breakdown: true,
                show_summary: true,
            },
        },
        {
            id: "blk_rec_signatures",
            type: "signature_block",
            w: 12,
            h: 2,
            x: 0,
            y: 10,
            props: {
                get issuer_label() { return __t("Document issuer signature"); },
                get recipient_label() { return __t("Authorized recipient signature"); },
            },
        },
    ];

    const defaultListBlocks = [
        {
            id: "blk_list_header",
            type: "list_report_header",
            w: 12,
            h: 2,
            x: 0,
            y: 0,
            props: {
                get title() { return __t("RECORD SUMMARY"); },
                get subtitle() { return __t("Summary report generated from Ammonly"); },
            },
        },
        {
            id: "blk_list_table",
            type: "data_table",
            w: 12,
            h: 8,
            x: 0,
            y: 2,
            props: {
                get title() { return __t("Data Table"); },
                show_summary: true,
                currency: "PLN",
            },
        },
    ];

    const blockTypeMeta = Object.freeze({
        document_header: metaItem("Document Header", 12, 2, "bi-card-heading"),
        two_column_parties: metaItem("Seller and Buyer", 12, 3, "bi-people"),
        line_items_table: metaItem("Line Items Table (Invoice)", 12, 5, "bi-table"),
        data_table: metaItem("Data Table", 12, 8, "bi-grid-3x3"),
        table_summary: metaItem("Table Summary", 6, 3, "bi-calculator"),
        signature_block: metaItem("Signature Block", 12, 2, "bi-pen"),
        qr_barcode: metaItem("QR / Barcode", 3, 2, "bi-qr-code"),
        kpi_metric_card: metaItem("KPI Metric Card", 4, 2, "bi-speedometer2"),
        rich_text_box: metaItem("Rich Text Box", 12, 2, "bi-textarea-t"),
        inline_text: metaItem("Inline Text", 4, 1, "bi-type"),
        labeled_value: metaItem("Label and Value", 6, 1, "bi-tag"),
        card_box: metaItem("Info Card", 6, 3, "bi-card-text"),
        divider: metaItem("Divider Line", 12, 1, "bi-dash-lg"),
        company_logo: metaItem("Company Logo", 4, 2, "bi-image"),
        field_value: metaItem("Field Value", 4, 1, "bi-input-cursor-text"),
        field_labeled: metaItem("Labeled Field", 6, 1, "bi-card-list"),
        list_report_header: metaItem("Report Header", 12, 2, "bi-card-heading"),
    });

    root.AmmonlyTemplateBuilderDefaults = Object.freeze({
        defaultRecordBlocks,
        defaultListBlocks,
        blockTypeMeta,
        blockTypeeMeta: blockTypeMeta,
    });
})(globalThis);
