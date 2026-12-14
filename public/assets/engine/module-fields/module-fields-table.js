/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-fields-table.js
 * @description Module Fields table rendering, column filtering, section grouping, and SortableJS drag & drop.
 * @module EngineModuleFields/Table
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let sortableInstance = null;

    const activeFilters = {
        label: "",
        field_key: "",
        uitype: "",
        is_mandatory: "",
        is_unique: "",
        is_global_search: "",
        is_quick_create: "",
        form_display_mode: "",
        is_system: ""
    };

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function bindColumnFilters(onFilterApply) {
        const filterInputs = document.querySelectorAll(".module-field-col-filter");
        filterInputs.forEach(input => {
            input.addEventListener("input", (e) => handleColumnFilterChange(e, onFilterApply));
            input.addEventListener("change", (e) => handleColumnFilterChange(e, onFilterApply));
        });

        const btnClear = document.getElementById("btn-clear-module-fields-filters");
        if (btnClear) {
            btnClear.addEventListener("click", () => clearAllColumnFilters(onFilterApply));
        }
    }

    function handleColumnFilterChange(e, onFilterApply) {
        const filterKey = e.target.dataset.filter;
        if (filterKey && Object.hasOwn(activeFilters, filterKey)) {
            activeFilters[filterKey] = e.target.value.trim().toLowerCase();
        }
        if (typeof onFilterApply === "function") {
            onFilterApply();
        }
    }

    function clearAllColumnFilters(onFilterApply) {
        Object.keys(activeFilters).forEach(k => {
            activeFilters[k] = "";
        });
        document.querySelectorAll(".module-field-col-filter").forEach(input => {
            input.value = "";
        });
        if (typeof onFilterApply === "function") {
            onFilterApply();
        }
    }

    function matchesStringFilter(val, query) {
        return !query || (String(val || "").toLowerCase().includes(query));
    }

    function matchesBooleanFilter(fieldVal, filterVal) {
        if (filterVal === "") {
            return true;
        }
        const isTrue = fieldVal === 1 || fieldVal === "1" || fieldVal === true;
        return (isTrue ? "1" : "0") === filterVal;
    }

    function matchesItem(item) {
        if (!matchesStringFilter(item.label, activeFilters.label)) {
            return false;
        }
        if (!matchesStringFilter(item.field_key, activeFilters.field_key)) {
            return false;
        }
        if (activeFilters.uitype) {
            const uitypeSearch = `${item.uitype_name || ""} ${item.uitype_label || ""}`;
            if (!matchesStringFilter(uitypeSearch, activeFilters.uitype)) {
                return false;
            }
        }
        if (!matchesBooleanFilter(item.is_mandatory, activeFilters.is_mandatory)) {
            return false;
        }
        if (!matchesBooleanFilter(item.is_unique, activeFilters.is_unique)) {
            return false;
        }
        if (!matchesBooleanFilter(item.is_global_search, activeFilters.is_global_search)) {
            return false;
        }
        if (!matchesBooleanFilter(item.is_quick_create, activeFilters.is_quick_create)) {
            return false;
        }
        if (activeFilters.form_display_mode) {
            const itemMode = item.form_display_mode || "icon_label_value";
            if (itemMode !== activeFilters.form_display_mode) {
                return false;
            }
        }
        return matchesBooleanFilter(item.is_system, activeFilters.is_system);
    }

    function applyColumnFilters(fieldsCache, moduleId, returnUrl, sectionsCache = [], isReadonly = false) {
        const hasActive = Object.values(activeFilters).some(v => v !== "");
        const btnClear = document.getElementById("btn-clear-module-fields-filters");
        if (btnClear) {
            btnClear.classList.toggle("d-none", !hasActive);
        }

        const filtered = fieldsCache.filter(matchesItem);
        renderRows(filtered, moduleId, returnUrl, sectionsCache, isReadonly);

        if (sortableInstance) {
            sortableInstance.option("disabled", hasActive || isReadonly);
        }
    }

    function formatFieldsCount(count) {
        if (count === 1) {
            return "1 field";
        }
        return `${count} fields`;
    }

    function appendFieldRows(fragment, list, createRow, moduleId, returnUrl, isReadonly) {
        if (!createRow) {
            return;
        }
        list.forEach((item) => {
            fragment.appendChild(createRow(item, moduleId, returnUrl, isReadonly));
        });
    }

    function createSectionHeaderRow(sectionId, iconHtml, labelText, count, rightHtml) {
        const headerTr = document.createElement("tr");
        headerTr.className = "table-section-group-header bg-body-tertiary fw-semibold text-secondary";
        headerTr.dataset.sectionId = sectionId;
        headerTr.innerHTML = `
            <td colspan="10" class="py-2 px-3 border-top border-bottom">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center gap-2">
                        ${iconHtml}
                        <span class="fs-5 text-body fw-bold">${escapeHtml(labelText)}</span>
                        <span class="badge bg-secondary-subtle text-secondary rounded-pill ms-1">
                            ${escapeHtml(formatFieldsCount(count))}
                        </span>
                    </div>
                    <span class="small text-secondary fw-normal">${rightHtml}</span>
                </div>
            </td>
        `;
        return headerTr;
    }

    function renderGroupedSectionRows(fragment, items, sections, createRow, moduleId, returnUrl, isReadonly) {
        const assignedIds = new Set();

        sections.forEach((sec) => {
            const secFields = items.filter((f) => f.section_id === sec.id);
            secFields.forEach((f) => assignedIds.add(f.id));
            const iconCls = escapeHtml(sec.icon_class || "bi bi-folder2-open");
            const rightHtml = `<i class="bi bi-tag opacity-75"></i> ${escapeHtml(sec.name)}`;
            fragment.appendChild(createSectionHeaderRow(
                String(sec.id), `<i class="${iconCls} text-primary fs-4"></i>`,
                sec.label, secFields.length, rightHtml
            ));
            appendFieldRows(fragment, secFields, createRow, moduleId, returnUrl, isReadonly);
        });

        const unassigned = items.filter((f) => !assignedIds.has(f.id));
        if (unassigned.length > 0) {
            fragment.appendChild(createSectionHeaderRow(
                "", '<i class="bi bi-folder text-secondary fs-4"></i>',
                __t("Other / Unassigned"), unassigned.length, escapeHtml(__t("No assigned section"))
            ));
            appendFieldRows(fragment, unassigned, createRow, moduleId, returnUrl, isReadonly);
        }
    }

    function renderRows(items, moduleId, returnUrl, sections = [], isReadonly = false) {
        const tbody = document.getElementById("module-fields-tbody");
        const emptyState = document.getElementById("module-fields-empty");
        const countText = document.getElementById("module-fields-count-text");

        if (!tbody) { return; }
        if (countText) { countText.textContent = formatFieldsCount(items.length); }

        if (items.length === 0) {
            clearDomNode(tbody);
            emptyState?.classList.remove("d-none");
            return;
        }
        emptyState?.classList.add("d-none");

        const fragment = document.createDocumentFragment();
        const createRow = globalThis.AmmonlyModuleFieldsRow?.createRowElement;

        if (Array.isArray(sections) && sections.length > 0) {
            renderGroupedSectionRows(fragment, items, sections, createRow, moduleId, returnUrl, isReadonly);
        } else {
            appendFieldRows(fragment, items, createRow, moduleId, returnUrl, isReadonly);
        }

        clearDomNode(tbody);
        tbody.appendChild(fragment);

        if (!isReadonly) {
            globalThis.AmmonlyModuleFieldsRow?.bindGlobalSearchToggles(tbody);
            globalThis.AmmonlyModuleFieldsRow?.bindDisplayModeSelects(tbody);
            globalThis.AmmonlyModuleFieldsModal?.bindDeleteButtons?.(tbody);
        }
    }

    function initSortable(tbody, moduleId, getCsrfTokenFn, onReorderSuccess, isReadonly = false) {
        if (!tbody || sortableInstance || !globalThis.Sortable || isReadonly) {
            return;
        }

        sortableInstance = new globalThis.Sortable(tbody, {
            handle: ".drag-handle",
            draggable: "tr.align-middle[data-id]",
            filter: ".table-section-group-header",
            animation: 150,
            ghostClass: "table-active",
            chosenClass: "bg-body-secondary",
            onEnd: async function () {
                let currentSectionId = null;
                const items = [];
                let sortOrder = 10;

                Array.from(tbody.children).forEach(row => {
                    if (row.classList.contains("table-section-group-header")) {
                        const rawSec = row.dataset.sectionId;
                        currentSectionId = rawSec && rawSec !== "" ? Number.parseInt(rawSec, 10) : null;
                        sortOrder = 10;
                    } else if (row.dataset.id) {
                        const fieldId = Number.parseInt(row.dataset.id, 10);
                        if (!Number.isNaN(fieldId) && fieldId > 0) {
                            items.push({
                                id: fieldId,
                                section_id: currentSectionId,
                                sort_order: sortOrder
                            });
                            row.dataset.sectionId = currentSectionId !== null ? String(currentSectionId) : "";
                            sortOrder += 10;
                        }
                    }
                });

                if (items.length === 0) {
                    return;
                }

                try {
                    const csrfToken = getCsrfTokenFn ? getCsrfTokenFn() : "";
                    const headers = {
                        "Content-Type": "application/json",
                        "Accept": "application/json",
                        "X-Requested-With": "XMLHttpRequest"
                    };
                    if (csrfToken) {
                        headers["X-CSRF-Token"] = csrfToken;
                    }

                    const response = await globalThis.AmmonlyApiClient.raw(
                        `/htmx/engine/system_modules/${moduleId}/fields/reorder`, {
                        method: "POST",
                        headers: headers,
                        body: JSON.stringify({ items: items })
                    });

                    const json = await response.json();
                    if (json.success && typeof onReorderSuccess === "function") {
                        onReorderSuccess(items);
                    }
                } catch (err) {
                    console.error("Reorder network error:", err);
                }
            }
        });
    }

    globalThis.AmmonlyModuleFieldsTable = {
        bindColumnFilters,
        applyColumnFilters,
        renderRows,
        initSortable,
        escapeHtml,
    };
})();
