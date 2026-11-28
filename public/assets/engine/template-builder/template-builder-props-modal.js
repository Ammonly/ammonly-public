/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Template Builder - Block Properties Modal Manager.
 *
 * Generates and binds dynamic property editing forms in the modal dialog
 * for each individual block type on the template canvas.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function escapeHtml(str) {
        if (str === null || str === undefined) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function renderModalHeader(block) {
        const type = block.type;
        const meta = root.AmmonlyTemplateBuilderDefaults?.blockTypeeMeta[type] || { label: type };
        return `
            <div class="d-flex align-items-center gap-2 mb-3 pb-2 border-bottom">
                <span class="badge bg-primary-lt fs-6">${escapeHtml(meta.label || type)}</span>
                <span class="text-secondary small font-monospace">ID: ${escapeHtml(block.id)}</span>
            </div>
        `;
    }

    function renderModalFieldOptions(fields, selectedKey) {
        return (fields || []).map((f) => {
            const sel = f.field_key === selectedKey ? " selected" : "";
            const key = escapeHtml(f.field_key);
            const lbl = escapeHtml(f.label);
            return `<option value="${key}"${sel}>${lbl} (${key})</option>`;
        }).join("");
    }

    function renderModalDateBinding(type, props, fields, targetModuleName) {
        const fieldOptions = renderModalFieldOptions(fields, props.field_key);
        const curSource = props.source_type || (type.startsWith("field_") ? "field" : "static");
        const isFieldHidden = curSource !== "field" ? " style='display:none;'" : "";
        const isStaticHidden = curSource !== "static" ? " style='display:none;'" : "";
        const isTemplateHidden = curSource !== "template" ? " style='display:none;'" : "";
        const modName = escapeHtml(targetModuleName);
        const staticVal = escapeHtml(props.static_value || props.text || "");
        const tplExpr = escapeHtml(props.template_expression || "");

        return `
            <div class="mb-3">
                <label class="form-label fw-bold small">${__t("Data Source")}</label>
                <select class="form-select form-select-sm" id="prop-source-type">
                    <option value="static"${curSource === "static" ? " selected" : ""}>${__t("Static text")}</option>
                    <option value="field"${curSource === "field" ? " selected" : ""}>${__t("Record field")}</option>
                    <option value="template"${curSource === "template" ? " selected" : ""}>
                        ${__t("Twig expression")}
                    </option>
                </select>
            </div>
            <div class="mb-3" id="section-source-field"${isFieldHidden}>
                <label class="form-label fw-bold small">${__t("Module field (")}${modName})</label>
                <select class="form-select form-select-sm" id="prop-field-key">
                    <option value="">${__t("-- Select field --")}</option>
                    ${fieldOptions}
                </select>
            </div>
            <div class="mb-3" id="section-source-static"${isStaticHidden}>
                <label class="form-label fw-bold small">${__t("Static value")}</label>
                <input type="text" class="form-control form-control-sm" id="prop-static-value"
                       value="${staticVal}">
            </div>
            <div class="mb-3" id="section-source-template"${isTemplateHidden}>
                <label class="form-label fw-bold small">${__t("Template expression (Twig)")}</label>
                <input type="text" class="form-control form-control-sm font-monospace" id="prop-template-expr"
                       value="${tplExpr}" placeholder="{{ record.field }}">
            </div>
        `;
    }

    function renderModalTypeSpecificFields(type, props) {
        if (type === "document_header" || type === "list_report_header") {
            const titleVal = escapeHtml(props.title || "");
            const subtitleVal = escapeHtml(props.subtitle || "");
            return `
                <div class="mb-2">
                    <label class="form-label fw-bold small">${__t("Document title")}</label>
                    <input type="text" class="form-control form-control-sm" id="prop-title"
                           value="${titleVal}">
                </div>
                <div class="mb-2">
                    <label class="form-label fw-bold small">${__t("Subtitle / number")}</label>
                    <input type="text" class="form-control form-control-sm" id="prop-subtitle"
                           value="${subtitleVal}">
                </div>
            `;
        }
        if (type === "line_items_table" || type === "data_table") {
            const isTaxChecked = props.show_tax_breakdown !== false && props.show_tax_breakdown !== "0";
            const isSumChecked = props.show_summary !== false && props.show_summary !== "0";
            const currencyVal = escapeHtml(props.currency || "PLN");
            return `
                <div class="mb-2">
                    <label class="form-label fw-bold small">${escapeHtml(__t("Document currency"))}</label>
                    <input type="text" class="form-control form-control-sm" id="prop-currency"
                           value="${currencyVal}">
                </div>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="prop-show-tax-breakdown"
                           ${isTaxChecked ? "checked" : ""}>
                    <label class="form-check-label small" for="prop-show-tax-breakdown">
                        ${escapeHtml(__t("VAT rate breakdown"))}
                    </label>
                </div>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="prop-show-summary"
                           ${isSumChecked ? "checked" : ""}>
                    <label class="form-check-label small" for="prop-show-summary">
                        ${escapeHtml(__t("Value summary row"))}
                    </label>
                </div>
            `;
        }
        if (type === "qr_barcode") {
            const codeVal = escapeHtml(props.code_value || "");
            const codeLabel = escapeHtml(__t("Code content (text / URL / token)"));
            return `
                <div class="mb-2">
                    <label class="form-label fw-bold small">${codeLabel}</label>
                    <input type="text" class="form-control form-control-sm" id="prop-code-value"
                           value="${codeVal}">
                </div>
            `;
        }
        if (type === "company_logo") {
            const imgUrl = escapeHtml(props.image_url || "");
            return `
                <div class="mb-2">
                    <label class="form-label fw-bold small">${escapeHtml(__t("Logo file URL (optional)"))}</label>
                    <input type="text" class="form-control form-control-sm" id="prop-image-url"
                           value="${imgUrl}" placeholder="https://... or /assets/...">
                </div>
            `;
        }
        return "";
    }

    function wireSourceTypeToggle() {
        const sourceSelect = /** @type {HTMLSelectElement|null} */ (document.getElementById("prop-source-type"));
        if (!sourceSelect) {
            return;
        }

        sourceSelect.addEventListener("change", () => {
            const val = sourceSelect.value;
            const secField = document.getElementById("section-source-field");
            const secStatic = document.getElementById("section-source-static");
            const secTpl = document.getElementById("section-source-template");

            if (secField) {
                secField.style.display = val === "field" ? "" : "none";
            }
            if (secStatic) {
                secStatic.style.display = val === "static" ? "" : "none";
            }
            if (secTpl) {
                secTpl.style.display = val === "template" ? "" : "none";
            }
        });
    }

    /**
     * Collects edited properties from modal input elements.
     *
     * @returns {object} Updated properties bag.
     */
    function collectPropsFromModal() {
        const props = {};
        const inputMap = [
            ["title", "prop-title"],
            ["subtitle", "prop-subtitle"],
            ["label", "prop-label"],
            ["currency", "prop-currency"],
            ["code_value", "prop-code-value"],
            ["image_url", "prop-image-url"],
            ["source_type", "prop-source-type"],
            ["field_key", "prop-field-key"],
            ["static_value", "prop-static-value"],
            ["template_expression", "prop-template-expr"],
        ];

        inputMap.forEach(([propKey, inputId]) => {
            const el = /** @type {HTMLInputElement|HTMLSelectElement|null} */ (document.getElementById(inputId));
            if (el && typeof el.value === "string") {
                props[propKey] = el.value;
            }
        });

        const showSumEl = /** @type {HTMLInputElement|null} */ (document.getElementById("prop-show-summary"));
        if (showSumEl) {
            props.show_summary = showSumEl.checked;
        }
        const showTaxEl = /** @type {HTMLInputElement|null} */ (
            document.getElementById("prop-show-tax-breakdown")
        );
        if (showTaxEl) {
            props.show_tax_breakdown = showTaxEl.checked;
        }

        return props;
    }

    /**
     * Renders full modal HTML and attaches source toggle listener.
     */
    function renderModalFields(block, props, fields, targetModuleName) {
        const isDataBinding = [
            "inline_text", "rich_text_box", "labeled_value", "field_value", "field_labeled"
        ].includes(block.type);

        const headerHtml = renderModalHeader(block);
        const bindingHtml = isDataBinding
            ? renderModalDateBinding(block.type, props, fields, targetModuleName) : "";
        const specificHtml = renderModalTypeSpecificFields(block.type, props);

        setTimeout(wireSourceTypeToggle, 50);
        return headerHtml + bindingHtml + specificHtml;
    }

    root.AmmonlyTemplateBuilderPropsModal = Object.freeze({
        renderModalFields,
        collectPropsFromModal,
    });
})(globalThis);
