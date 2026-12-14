/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-fields-row.js
 * @description Single table row rendering, inline form switches, and display mode handlers for module fields.
 * @module EngineModuleFields/Row
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function toBool(val) {
        return val === 1 || val === "1" || val === true;
    }

    function renderActionMenuItems(item, editUrl, duplicateUrl, detailUrl, isReadonly, isSystemField) {
        if (isReadonly) {
            return `
            <li>
                <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                   href="${escapeHtml(detailUrl)}">
                    <i class="bi bi-eye text-primary"></i>
                    <span>${__t("Preview")}</span>
                </a>
            </li>
            <li>
                <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                   href="${escapeHtml(duplicateUrl)}">
                    <i class="bi bi-files text-secondary"></i>
                    <span>${__t("Duplicate")}</span>
                </a>
            </li>`;
        }

        const safeId = escapeHtml(item.id);
        const deleteItemHtml = !isSystemField ? `
            <li><hr class="dropdown-divider my-1"></li>
            <li>
                <button type="button"
                        class="dropdown-item text-danger d-flex align-items-center gap-2 py-1 px-2 rounded
                               btn-delete-module-field"
                        data-field-id="${safeId}"
                        data-field-label="${escapeHtml(item.label)}">
                    <i class="bi bi-trash"></i>
                    <span>Delete</span>
                </button>
            </li>` : "";

        return `
            <li>
                <button type="button"
                        class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded
                               text-primary btn-edit-field-wizard"
                        data-field-id="${safeId}"
                        data-record-id="${safeId}">
                    <i class="bi bi-magic text-primary"></i>
                    <span>${__t("Edit in Wizard")}</span>
                </button>
            </li>
            <li>
                <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                   href="${escapeHtml(editUrl)}">
                    <i class="bi bi-pencil text-primary"></i>
                    <span>Edit</span>
                </a>
            </li>
            <li>
                <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                   href="${escapeHtml(duplicateUrl)}">
                    <i class="bi bi-files text-secondary"></i>
                    <span>${__t("Duplicate")}</span>
                </a>
            </li>
            ${deleteItemHtml}`;
    }

    function renderMandatoryBadge(isMandatory) {
        if (isMandatory) {
            return '<span class="badge bg-danger-subtle text-danger border ' +
                'border-danger-subtle fs-7">Required</span>';
        }
        return '<span class="badge bg-secondary-subtle text-secondary border ' +
            'border-secondary-subtle fs-7">Optional</span>';
    }

    function renderUniqueBadge(isUnique) {
        if (isUnique) {
            return `<span class="badge bg-purple-lt fs-7">${__t("Unique")}</span>`;
        }
        return '<span class="text-secondary opacity-50 small">-</span>';
    }

    function renderSystemBadge(isSystemField) {
        if (isSystemField) {
            return '<span class="badge bg-secondary text-white fs-7">System</span>';
        }
        return '<span class="badge bg-success-subtle text-success fs-7">Custom</span>';
    }

    function renderDisplayModeOptions(currentMode = "icon_label_value") {
        const modes = [
            { value: "icon_label_value", label: __t("Icon + Label") },
            { value: "value_only", label: __t("Value (Hero)") },
            { value: "label_value", label: __t("Label + Value") },
            { value: "stacked_card", label: __t("Card") }
        ];

        return modes.map(m => {
            const selectedAttr = currentMode === m.value ? "selected" : "";
            return `<option value="${escapeHtml(m.value)}" ${selectedAttr}>${escapeHtml(m.label)}</option>`;
        }).join("");
    }

    function createRowElement(item, moduleId, returnUrl, isReadonly = false) {
        const tr = document.createElement("tr");
        tr.dataset.id = String(item.id);
        tr.dataset.sectionId = item.section_id !== null && item.section_id !== undefined
            ? String(item.section_id) : "";
        tr.className = "align-middle";

        const encReturn = encodeURIComponent(returnUrl);
        const detailUrl = `/system/fields/${item.id}`;
        const editUrl = `/system/fields/${item.id}/edit?return_url=${encReturn}`;
        const duplicateUrl = `/system/fields/create?duplicate_from=${item.id}` +
            `&module_id=${moduleId}&return_url=${encReturn}`;
        const targetUrl = isReadonly ? detailUrl : editUrl;

        const isMandatory = toBool(item.is_mandatory);
        const isUnique = toBool(item.is_unique);
        const isGlobalSearch = toBool(item.is_global_search);
        const isQuickCreate = toBool(item.is_quick_create);
        const isSystemField = toBool(item.is_system);

        const uitypeLabel = item.uitype_label || item.uitype_name || `UiType #${item.uitype_id}`;
        const actionMenuItemsHtml = renderActionMenuItems(
            item, editUrl, duplicateUrl, detailUrl, isReadonly, isSystemField
        );

        const mandatoryBadgeHtml = renderMandatoryBadge(isMandatory);
        const uniqueBadgeHtml = renderUniqueBadge(isUnique);
        const systemBadgeHtml = renderSystemBadge(isSystemField);
        const displayModeOptionsHtml = renderDisplayModeOptions(item.form_display_mode);

        const dragHandleHtml = !isReadonly
            ? `<span class="drag-handle cursor-grab" title="${__t("Drag to change order or section")}">
                 <i class="bi bi-grip-vertical text-secondary opacity-75 fs-4" aria-hidden="true"></i>
               </span>`
            : "";

        const disabledAttr = isReadonly ? 'disabled="disabled"' : "";
        const cursorClass = isReadonly ? "" : "cursor-pointer";

        tr.innerHTML = `
            <td class="text-center py-2 px-1 engine-action-col position-relative" style="width: 70px;">
                <div class="d-inline-flex align-items-center gap-1">
                    ${dragHandleHtml}
                    <div class="dropdown d-inline-block">
                        <button type="button"
                                class="btn btn-icon btn-ghost-secondary btn-sm p-1 rounded"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                                title="Actions"
                                aria-label="${__t("Actions for field")} ${escapeHtml(item.label)}">
                            <i class="bi bi-three-dots-vertical fs-5"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-start shadow-sm border-secondary-subtle p-1">
                            ${actionMenuItemsHtml}
                        </ul>
                    </div>
                </div>
            </td>
            <td class="py-2">
                <a href="${escapeHtml(targetUrl)}"
                   class="fw-semibold text-body text-decoration-none hover-underline
                          d-inline-flex align-items-center gap-1.5"
                   title="${isReadonly ? __t("View field") : __t("Edit field")}">
                    <span>${escapeHtml(item.label)}</span>
                </a>
            </td>
            <td class="py-2 font-monospace small">
                <code class="field-key-badge text-primary">${escapeHtml(item.field_key)}</code>
            </td>
            <td class="py-2">
                <span class="badge bg-blue-lt d-inline-flex align-items-center gap-1">
                    <i class="bi bi-ui-checks" aria-hidden="true"></i>
                    <span>${escapeHtml(uitypeLabel)}</span>
                </span>
            </td>
            <td class="py-2 text-center" style="width: 90px;">
                ${mandatoryBadgeHtml}
            </td>
            <td class="py-2 text-center" style="width: 90px;">
                ${uniqueBadgeHtml}
            </td>
            <td class="py-2 text-center" style="width: 100px;">
                <label class="form-check form-switch d-inline-block m-0"
                       title="${__t("Global search")}">
                    <input type="checkbox"
                           class="form-check-input field-global-search-toggle ${cursorClass}"
                           data-field-id="${escapeHtml(item.id)}"
                           data-module-id="${escapeHtml(moduleId)}"
                           ${isGlobalSearch ? 'checked' : ''}
                           ${disabledAttr}
                           aria-label="${__t("Global search for")} ${escapeHtml(item.label)}">
                </label>
            </td>
            <td class="py-2 text-center" style="width: 100px;">
                <label class="form-check form-switch d-inline-block m-0"
                       title="${__t("Quick Create")}">
                    <input type="checkbox"
                           class="form-check-input field-quick-create-toggle ${cursorClass}"
                           data-field-id="${escapeHtml(item.id)}"
                           data-module-id="${escapeHtml(moduleId)}"
                           ${isQuickCreate ? 'checked' : ''}
                           ${disabledAttr}
                           aria-label="${__t("Quick create for")} ${escapeHtml(item.label)}">
                </label>
            </td>
            <td class="py-1 text-center" style="width: 145px;">
                <select class="form-select form-select-sm field-display-mode-select ${cursorClass} py-0 px-1 fs-7"
                        data-field-id="${escapeHtml(item.id)}"
                        data-module-id="${escapeHtml(moduleId)}"
                        ${disabledAttr}
                        aria-label="${__t("Display mode for")} ${escapeHtml(item.label)}">
                    ${displayModeOptionsHtml}
                </select>
            </td>
            <td class="py-2 text-center" style="width: 100px;">
                ${systemBadgeHtml}
            </td>
        `;

        return tr;
    }

    function bindDisplayModeSelects(container) {
        if (!container) {
            return;
        }
        const selects = container.querySelectorAll(".field-display-mode-select");
        selects.forEach(select => {
            select.addEventListener("change", async (e) => {
                const target = e.target;
                const fieldId = target.dataset.fieldId;
                const moduleId = target.dataset.moduleId;
                const previousVal = target.dataset.prevVal || target.value;

                target.disabled = true;
                try {
                    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
                    const url = `/htmx/engine/system_modules/${moduleId}/fields/${fieldId}/display-mode`;
                    const response = await globalThis.AmmonlyApiClient.raw(url, {
                        method: "POST",
                        headers: {
                            "Accept": "application/json",
                            "Content-Type": "application/json",
                            "X-CSRF-Token": token,
                            "X-Requested-With": "XMLHttpRequest"
                        },
                        body: JSON.stringify({ display_mode: target.value })
                    });
                    const json = await response.json();
                    if (json.success && json.data) {
                        target.dataset.prevVal = json.data.form_display_mode;
                    } else {
                        target.value = previousVal;
                    }
                } catch (err) {
                    console.error("Failed to update display mode:", err);
                    target.value = previousVal;
                } finally {
                    target.disabled = false;
                }
            });
        });
    }

    function bindGlobalSearchToggles(container) {
        if (!container) {
            return;
        }
        const toggles = container.querySelectorAll(".field-global-search-toggle");
        toggles.forEach(input => {
            input.addEventListener("change", async (e) => {
                const target = e.target;
                const fieldId = target.dataset.fieldId;
                const moduleId = target.dataset.moduleId;
                const previousState = !target.checked;

                target.disabled = true;
                try {
                    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
                    const url = `/htmx/engine/system_modules/${moduleId}/fields/${fieldId}/toggle-global-search`;
                    const response = await globalThis.AmmonlyApiClient.raw(url, {
                        method: "POST",
                        headers: {
                            "Accept": "application/json",
                            "X-CSRF-Token": token,
                            "X-Requested-With": "XMLHttpRequest"
                        }
                    });
                    const json = await response.json();
                    if (json.success && json.data) {
                        target.checked = json.data.is_global_search === 1;
                    } else {
                        target.checked = previousState;
                    }
                } catch (err) {
                    console.error("Failed to toggle global search:", err);
                    target.checked = previousState;
                } finally {
                    target.disabled = false;
                }
            });
        });

        const quickToggles = container.querySelectorAll(".field-quick-create-toggle");
        quickToggles.forEach(input => {
            input.addEventListener("change", async (e) => {
                const target = e.target;
                const fieldId = target.dataset.fieldId;
                const moduleId = target.dataset.moduleId;
                const previousState = !target.checked;

                target.disabled = true;
                try {
                    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
                    const url = `/htmx/engine/system_modules/${moduleId}/fields/${fieldId}/toggle-quick-create`;
                    const response = await globalThis.AmmonlyApiClient.raw(url, {
                        method: "POST",
                        headers: {
                            "Accept": "application/json",
                            "X-CSRF-Token": token,
                            "X-Requested-With": "XMLHttpRequest"
                        }
                    });
                    const json = await response.json();
                    if (json.success && json.data) {
                        target.checked = json.data.is_quick_create === 1;
                    } else {
                        target.checked = previousState;
                    }
                } catch (err) {
                    console.error("Failed to toggle quick create:", err);
                    target.checked = previousState;
                } finally {
                    target.disabled = false;
                }
            });
        });
    }

    globalThis.AmmonlyModuleFieldsRow = {
        createRowElement,
        bindDisplayModeSelects,
        bindGlobalSearchToggles,
    };
})();
