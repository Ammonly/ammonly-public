/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cell-inline-edit.js
 * @description Coordinates DataGrid in-line cell editing (text, date, number, boolean) directly in table cells.
 * @module EngineGrid/CellInlineEdit
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    /**
     * Resolves in-memory record by ID from table state or current DOM row.
     *
     * @param {string} moduleName Active module name.
     * @param {number|string} recordId Target record ID.
     * @returns {Object|null} Record data object or null.
     */
    function findRecordData(moduleName, recordId) {
        const idNum = Number.parseInt(recordId, 10);
        const lastRecords = globalThis.AmmonlyGridCore?.getCurrentState?.()?.lastRecords;
        if (Array.isArray(lastRecords)) {
            const found = lastRecords.find((r) => Number.parseInt(r.id, 10) === idNum);
            if (found) {
                return found;
            }
        }
        return null;
    }

    /**
     * Dispatches notification toast.
     *
     * @param {string} type Notification type.
     * @param {string} message Message text.
     * @returns {void}
     */
    function notify(type, message) {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        } else if (typeof globalThis.AmmonlyToast?.show === "function") {
            globalThis.AmmonlyToast.show(message, type);
        }
    }

    /**
     * Creates appropriate input element based on uitype.
     *
     * @param {string} uitype UiType name.
     * @param {any} rawVal Raw record value.
     * @returns {HTMLInputElement} Configured input element.
     */
    function createInlineInputElement(uitype, rawVal) {
        let inputEl;
        if (uitype === "boolean" || uitype === "toggle" || uitype === "boolean_toggle") {
            const isChecked = rawVal === true || rawVal === 1 || rawVal === "1" || rawVal === "true";
            inputEl = document.createElement("input");
            inputEl.type = "checkbox";
            inputEl.className = "form-check-input engine-inline-input m-0";
            inputEl.checked = isChecked;
        } else if (uitype.includes("number") || uitype === "integer" || uitype === "decimal"
                   || uitype === "currency_amount") {
            inputEl = document.createElement("input");
            inputEl.type = "number";
            inputEl.step = uitype.includes("decimal") || uitype.includes("currency") ? "0.01" : "1";
            inputEl.className = "form-control form-control-sm engine-inline-input";
            inputEl.value = rawVal ?? "";
        } else if (uitype === "date" || uitype === "date_picker") {
            inputEl = document.createElement("input");
            inputEl.type = "date";
            inputEl.className = "form-control form-control-sm engine-inline-input";
            inputEl.value = typeof rawVal === "string" ? rawVal.slice(0, 10) : "";
        } else {
            inputEl = document.createElement("input");
            inputEl.type = "text";
            inputEl.className = "form-control form-control-sm engine-inline-input";
            inputEl.value = rawVal ?? "";
        }
        return inputEl;
    }

    /**
     * Sends partial update request to server.
     *
     * @param {string} moduleName Module name.
     * @param {string|number} recordId Record ID.
     * @param {string} fieldKey Field identifier.
     * @param {any} parsedVal Updated value.
     * @returns {Promise<Object>} API response json.
     */
    async function saveInlineFieldValue(moduleName, recordId, fieldKey, parsedVal) {
        const payload = { [fieldKey]: parsedVal };
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const stateLevel = globalThis.AmmonlyGridCore?.getCurrentState?.()?.level || "";
        const rawUrl = `/htmx/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}`;
        const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;

        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method: "PUT",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": csrfToken,
                "X-Requested-With": "XMLHttpRequest",
                ...(stateLevel ? { "X-Admin-Tier": stateLevel } : {}),
            },
            body: JSON.stringify(payload)
        });

        const json = await res.json();
        if (!res.ok || json.success === false) {
            const msg = json?.error || json?.message || "Failed to update field.";
            throw new Error(msg);
        }
        return json;
    }

    function readInlineInputValue(inputEl) {
        if (inputEl.type === "checkbox") {
            return inputEl.checked ? 1 : 0;
        }
        if (inputEl.type === "number") {
            return inputEl.value !== "" ? Number(inputEl.value) : null;
        }
        return inputEl.value;
    }

    function syncInlineRecordMemory(recordData, recordId, fieldKey, parsedVal) {
        if (Array.isArray(recordData)) {
            recordData[fieldKey] = parsedVal;
        }
        const lastRecords = globalThis.AmmonlyGridCore?.getCurrentState?.()?.lastRecords;
        if (!Array.isArray(lastRecords)) {
            return;
        }
        const targetId = Number.parseInt(recordId, 10);
        const rec = lastRecords.find((r) => Number.parseInt(r.id, 10) === targetId);
        if (rec) {
            rec[fieldKey] = parsedVal;
        }
    }

    function finalizeCellInlineSuccess(cell, parsedVal) {
        cell.classList.remove("engine-cell-inline-editing");
        cell.innerHTML = cell.dataset.originalHtml || "";
        delete cell.dataset.originalHtml;

        const valBox = cell.querySelector(".engine-cell-value-container");
        if (valBox) {
            valBox.textContent = parsedVal !== null && parsedVal !== undefined ? String(parsedVal) : "-";
        }

        cell.classList.remove("engine-cell-flash-success");
        cell.getBoundingClientRect?.();
        cell.classList.add("engine-cell-flash-success");
    }

    /**
     * Activates in-line editing inside the grid cell for simple scalar fields.
     *
     * @param {HTMLTableCellElement} cell Target cell.
     * @param {string} moduleName Module name.
     * @param {string|number} recordId Record primary key.
     * @param {string} fieldKey Field identifier.
     * @param {string} uitype Field UiType name.
     * @returns {void}
     */
    function startCellInlineEdit(cell, moduleName, recordId, fieldKey, uitype) {
        if (cell.classList.contains("engine-cell-inline-editing")) {
            return;
        }

        const recordData = findRecordData(moduleName, recordId) || {};
        const rawVal = recordData[fieldKey] !== undefined ? recordData[fieldKey] : "";

        cell.classList.add("engine-cell-inline-editing");
        cell.dataset.originalHtml = cell.innerHTML;

        const wrapper = document.createElement("div");
        wrapper.className = "engine-inline-edit-wrapper";

        const inputEl = createInlineInputElement(uitype, rawVal);

        const saveBtn = document.createElement("button");
        saveBtn.type = "button";
        saveBtn.className = "btn btn-sm btn-icon btn-success engine-inline-save-btn";
        saveBtn.title = "Save (Enter)";
        saveBtn.setAttribute("aria-label", "Save");
        saveBtn.innerHTML = '<i class="bi bi-check2 fs-5" aria-hidden="true"></i>';

        const cancelBtn = document.createElement("button");
        cancelBtn.type = "button";
        cancelBtn.className = "btn btn-sm btn-icon btn-ghost-secondary engine-inline-cancel-btn";
        cancelBtn.title = "Cancel (Esc)";
        cancelBtn.setAttribute("aria-label", "Cancel");
        cancelBtn.innerHTML = '<i class="bi bi-x-lg fs-6" aria-hidden="true"></i>';

        wrapper.appendChild(inputEl);
        wrapper.appendChild(saveBtn);
        wrapper.appendChild(cancelBtn);

        clearDomNode(cell);
        cell.appendChild(wrapper);

        inputEl.focus();
        if (inputEl.type === "text" || inputEl.type === "number") {
            inputEl.select();
        }

        const cancelEdit = () => {
            cell.classList.remove("engine-cell-inline-editing");
            cell.innerHTML = cell.dataset.originalHtml || "";
            delete cell.dataset.originalHtml;
        };

        const saveEdit = async () => {
            const parsedVal = readInlineInputValue(inputEl);
            saveBtn.disabled = true;
            saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status"></span>';

            try {
                await saveInlineFieldValue(moduleName, recordId, fieldKey, parsedVal);
                notify("success", "Field updated successfully.");
                syncInlineRecordMemory(recordData, recordId, fieldKey, parsedVal);
                finalizeCellInlineSuccess(cell, parsedVal);
                if (fieldKey === "is_default" || uitype === "boolean" || uitype === "boolean_toggle") {
                    globalThis.AmmonlyGridCore?.refreshCurrentGrid?.();
                }
            } catch (err) {
                notify("danger", err instanceof Error ? err.message : "Network error.");
                saveBtn.disabled = false;
                saveBtn.innerHTML = '<i class="bi bi-check2 fs-5"></i>';
            }
        };

        saveBtn.addEventListener("click", (e) => {
            e.stopPropagation();
            saveEdit();
        });

        cancelBtn.addEventListener("click", (e) => {
            e.stopPropagation();
            cancelEdit();
        });

        inputEl.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                saveEdit();
            } else if (e.key === "Escape") {
                e.preventDefault();
                cancelEdit();
            }
        });
    }

    globalThis.AmmonlyGridCellInlineEdit = {
        startCellInlineEdit
    };
})();
