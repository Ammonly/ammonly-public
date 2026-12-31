/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-quick-edit.js
 * @description Coordinates DataGrid in-line cell editing for simple fields and modal edit for complex uitypes.
 * @module EngineGrid/QuickEdit
 */

(function () {
    const NON_EDITABLE_KEYS = new Set([
        "id", "created_at", "created_by", "updated_at", "updated_by",
        "is_system", "special_access", "system_status"
    ]);

    const NON_EDITABLE_UITYPES = new Set([
        "password", "password_creator", "display_only", "label_only"
    ]);

    const SIMPLE_INLINE_UITYPES = new Set([
        "string_input", "text", "email", "phone", "url", "integer_number",
        "bigint_number", "decimal_number", "currency_amount", "date", "date_picker",
        "boolean", "toggle", "boolean_toggle"
    ]);

    /**
     * Determines if a grid cell field is eligible for quick editing.
     *
     * @param {string} key Field identifier.
     * @param {string} uitype Field UiType name.
     * @param {Object} ctx Cell formatting context.
     * @returns {boolean} True if editable.
     */
    function isFieldEditable(key, uitype, ctx) {
        if (!ctx.state?.isWritable) {
            return false;
        }
        if (!ctx.record?.id) {
            return false;
        }
        if (Boolean(ctx.record.is_system)) {
            return false;
        }
        const rawAccess = ctx.record.special_access ?? ctx.record.record_status;
        const rowStatus = Number.parseInt(rawAccess, 10);
        if (rowStatus === 0) {
            return false;
        }
        if (ctx.columnReadonly?.[key]) {
            return false;
        }
        if (NON_EDITABLE_KEYS.has(key)) {
            return false;
        }
        if (NON_EDITABLE_UITYPES.has(uitype)) {
            return false;
        }
        return true;
    }

    /**
     * Enhances a table data cell with quick edit markup and hover action button.
     *
     * @param {HTMLTableCellElement} td Table cell element.
     * @param {Object} ctx Rendering context.
     * @param {Node} contentElement Rendered value element.
     * @returns {HTMLTableCellElement} Enhanced cell.
     */
    function enhanceCell(td, ctx, contentElement) {
        const uitype = ctx.columnUiTypees?.[ctx.key] || "default";
        const editable = isFieldEditable(ctx.key, uitype, ctx);

        if (!editable) {
            td.appendChild(contentElement);
            return td;
        }

        td.classList.add("engine-cell-editable");
        td.dataset.recordId = String(ctx.record.id);
        td.dataset.fieldKey = ctx.key;
        td.dataset.uitype = uitype;
        td.dataset.module = ctx.moduleName || "";
        td.dataset.routeBase = ctx.routeBase || `/system/${ctx.moduleName || ""}`;
        td.dataset.editable = "true";

        const wrapper = document.createElement("div");
        wrapper.className = "engine-cell-content-wrapper";

        const valBox = document.createElement("span");
        valBox.className = "engine-cell-value-container";
        valBox.appendChild(contentElement);

        const editBtn = document.createElement("button");
        editBtn.type = "button";
        editBtn.className = "btn btn-icon engine-cell-quick-edit-btn";
        editBtn.dataset.recordId = String(ctx.record.id);
        editBtn.dataset.fieldKey = ctx.key;
        editBtn.dataset.uitype = uitype;
        editBtn.dataset.module = ctx.moduleName || "";

        const fieldLabel = ctx.columnLabels?.[ctx.key] || ctx.key;
        editBtn.title = `Edit ${fieldLabel}`;
        editBtn.setAttribute("aria-label", `Edit ${fieldLabel} for record #${ctx.record.id}`);
        globalThis.AmmonlyDom.setChildren(editBtn, [globalThis.AmmonlyDom.icon("bi bi-pencil-fill")]);

        wrapper.appendChild(valBox);
        wrapper.appendChild(editBtn);
        td.appendChild(wrapper);

        return td;
    }

    /**
     * Formats composite address or generic subfield payload into display string.
     *
     * @param {Record<string, unknown>} payload Submitted form payload.
     * @returns {string} Formatted composite text.
     */
    function formatCompositePayload(payload) {
        if (!payload || typeof payload !== "object") {
            return "";
        }
        if ("address_street" in payload || "address_city" in payload || "address_postal_code" in payload) {
            const street = String(payload.address_street ?? "").trim();
            const building = String(payload.address_building_number ?? "").trim();
            const apartment = String(payload.address_apartment_number ?? "").trim();
            const postal = String(payload.address_postal_code ?? "").trim();
            const city = String(payload.address_city ?? "").trim();
            const rawCountry = String(payload.address_country ?? "").trim();
            const country = (rawCountry && globalThis.AmmonlyCountryCatalog?.getDisplayName)
                ? globalThis.AmmonlyCountryCatalog.getDisplayName(rawCountry) : rawCountry;
            const numPart = building !== "" && apartment !== "" ? `${building}/${apartment}` : (building || apartment);
            const line1 = [street, numPart].filter(Boolean).join(" ");
            const line2 = [postal, city].filter(Boolean).join(" ");
            return [line1, line2, country].filter(Boolean).join(", ");
        }
        return Object.entries(payload)
            .filter(([k, v]) => !k.startsWith("_") && k !== "tier" && String(v ?? "").trim() !== "")
            .map(([, v]) => String(v).trim())
            .join(" ");
    }

    function applyComplexFieldSaveResult(cell, fieldKey, json, payload) {
        const notify = globalThis.showToast || globalThis.AmmonlyToast?.show;
        notify?.("success", "Field updated successfully.");
        const valBox = cell.querySelector(".engine-cell-value-container");
        if (valBox) {
            const rawNext = json?.data?.[fieldKey] ?? payload?.[fieldKey];
            const specRenderer = globalThis.AmmonlyGridSpecializedRenderers?.renderers?.[cell.dataset.uitype];
            const canRenderCountry = cell.dataset.uitype === "country_picker"
                && typeof specRenderer === "function" && rawNext !== undefined;
            if (canRenderCountry) {
                valBox.replaceChildren(specRenderer(rawNext, fieldKey, { [fieldKey]: rawNext }));
            } else if (json?.data?.[fieldKey] !== undefined) {
                valBox.textContent = String(json.data[fieldKey]);
            } else if (cell.dataset.uitype === "virtual_composite" && payload) {
                const formatted = formatCompositePayload(payload);
                valBox.textContent = formatted !== "" ? formatted : "-";
            }
        }
        cell.classList.remove("engine-cell-flash-success");
        cell.getBoundingClientRect?.();
        cell.classList.add("engine-cell-flash-success");
    }

    /**
     * Opens modal dialog for complex uitypes using server-rendered field partial.
     *
     * @param {HTMLTableCellElement} cell Target cell.
     * @param {string} moduleName Module name.
     * @param {string|number} recordId Record ID.
     * @param {string} fieldKey Field identifier.
     * @param {string} routeBase Base route.
     * @returns {void}
     */
    function openComplexFieldModal(cell, moduleName, recordId, fieldKey, routeBase) {
        const base = routeBase || `/system/${moduleName}`;
        const editUrl = `${base}/${recordId}/edit?modal=1&field=${encodeURIComponent(fieldKey)}`;

        if (globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                editUrl,
                moduleName,
                (json, payload) => applyComplexFieldSaveResult(cell, fieldKey, json, payload),
                "edit"
            );
        }
    }

    /**
     * Handles quick edit action triggered from button click or double-click.
     *
     * @param {HTMLElement} triggerEl Trigger button or editable cell.
     * @returns {void}
     */
    function triggerQuickEdit(triggerEl) {
        const cell = triggerEl.closest(".engine-cell-editable");
        if (!cell || cell.classList.contains("engine-cell-inline-editing")) {
            return;
        }

        const recordId = cell.dataset.recordId;
        const fieldKey = cell.dataset.fieldKey;
        const uitype = cell.dataset.uitype || "default";
        const moduleName = cell.dataset.module || "";
        const routeBase = cell.dataset.routeBase || "";

        if (!recordId || !fieldKey || !moduleName) {
            return;
        }

        if (SIMPLE_INLINE_UITYPES.has(uitype)) {
            if (globalThis.AmmonlyGridCellInlineEdit?.startCellInlineEdit) {
                globalThis.AmmonlyGridCellInlineEdit.startCellInlineEdit(
                    cell, moduleName, recordId, fieldKey, uitype
                );
            }
        } else {
            openComplexFieldModal(cell, moduleName, recordId, fieldKey, routeBase);
        }
    }

    /**
     * Attaches document-level event delegation for quick edit buttons and double clicks.
     *
     * @returns {void}
     */
    function initEventListeners() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(".engine-cell-quick-edit-btn");
            if (btn) {
                e.preventDefault();
                e.stopPropagation();
                triggerQuickEdit(btn);
            }
        });

        document.addEventListener("dblclick", (e) => {
            const cell = e.target.closest(".engine-cell-editable");
            if (cell && !e.target.closest("a, button, input, select")) {
                e.preventDefault();
                triggerQuickEdit(cell);
            }
        });
    }

    initEventListeners();

    globalThis.AmmonlyGridQuickEdit = {
        isFieldEditable,
        enhanceCell,
        triggerQuickEdit,
        openComplexFieldModal
    };
})();
