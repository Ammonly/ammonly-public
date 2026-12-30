/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file field-wizard-picklist.js
 * @description Interactive picklist values editor (add, edit, colors, bulk paste, API sync) for Field Builder Wizard.
 * @module EngineModuleFields/WizardPicklist
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const COLOR_OPTIONS = [
        { value: "", label: "Default (No color)" },
        { value: "primary", label: "Blue (Primary)" },
        { value: "success", label: "Green (Success)" },
        { value: "warning", label: "Orange (Warning)" },
        { value: "danger", label: "Red (Danger)" },
        { value: "info", label: "Cyan (Info)" },
        { value: "purple", label: "Purple" },
        { value: "teal", label: "Teal" },
        { value: "secondary", label: "Gray (Secondary)" },
        { value: "dark", label: "Dark" }
    ];

    let rowsState = [];
    let deletedIds = [];

    function createEmptyRow(label = "", color = "", isDefault = false, id = null, value = "") {
        return {
            id: id,
            label: String(label || ""),
            value: String(value || ""),
            color: String(color || ""),
            is_default: Boolean(isDefault),
            isDirty: id === null
        };
    }

    function resetForNewPicklist() {
        deletedIds = [];
        rowsState = [
            createEmptyRow(__t("New"), "primary", true),
            createEmptyRow(__t("In progress"), "warning", false),
            createEmptyRow(__t("Completed"), "success", false)
        ];
        renderRows();
    }

    function prefixPath(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    function setRowsFromApi(apiItems) {
        deletedIds = [];
        if (!Array.isArray(apiItems) || apiItems.length === 0) {
            rowsState = [createEmptyRow("", "", true)];
            renderRows();
            return;
        }
        const hasExplicitDefault = apiItems.some(
            (it) => it.is_default === 1 || it.is_default === "1" || it.is_default === true
        );
        rowsState = apiItems.map((it, idx) => ({
            id: it.id ? Number.parseInt(String(it.id), 10) : null,
            label: String(it.label || it.value || ""),
            value: String(it.value || ""),
            color: String(it.color || ""),
            is_default: hasExplicitDefault
                ? (it.is_default === 1 || it.is_default === "1" || it.is_default === true)
                : idx === 0,
            isDirty: false
        }));
        renderRows();
    }

    async function loadExistingPicklistValues(picklistId) {
        const pid = Number.parseInt(String(picklistId || "0"), 10);
        if (!pid || pid <= 0) {
            rowsState = [];
            renderRows();
            return;
        }
        try {
            const res = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/htmx/engine/system_picklists/${pid}/values`), {
                headers: { "Accept": "application/json" }
            });
            const json = await res.json();
            if (json.success && Array.isArray(json.data)) {
                setRowsFromApi(json.data);
            } else {
                rowsState = [];
                renderRows();
            }
        } catch (err) {
            console.error("Failed to load picklist values:", err);
            rowsState = [];
            renderRows();
        }
    }

    function addRow(label = "", color = "") {
        const isFirst = rowsState.length === 0;
        rowsState.push(createEmptyRow(label, color, isFirst));
        renderRows();
        const tbody = document.getElementById("fw-picklist-rows-tbody");
        const inputs = tbody ? tbody.querySelectorAll(".fw-pl-row-label") : [];
        if (inputs.length > 0) {
            inputs[inputs.length - 1].focus();
        }
    }

    function removeRow(index) {
        if (index < 0 || index >= rowsState.length) {
            return;
        }
        const removed = rowsState[index];
        if (removed.id !== null) {
            deletedIds.push(removed.id);
        }
        const wasDefault = removed.is_default;
        rowsState.splice(index, 1);
        if (wasDefault && rowsState.length > 0) {
            rowsState[0].is_default = true;
            rowsState[0].isDirty = true;
        }
        renderRows();
    }

    function applyBulkPaste(rawText) {
        const lines = String(rawText || "").split(/[\r\n,;]+/);
        const existingLabels = new Set(
            rowsState.map(r => r.label.trim().toLowerCase()).filter(Boolean)
        );
        rowsState = rowsState.filter(r => r.label.trim() !== "");

        lines.forEach(line => {
            const clean = line.trim();
            if (clean && !existingLabels.has(clean.toLowerCase())) {
                existingLabels.add(clean.toLowerCase());
                rowsState.push(createEmptyRow(clean, "", rowsState.length === 0));
            }
        });

        if (rowsState.length === 0) {
            rowsState.push(createEmptyRow("", "", true));
        }
        renderRows();
    }

    function renderRows() {
        const tbody = document.getElementById("fw-picklist-rows-tbody");
        const countBadge = document.getElementById("fw-picklist-values-count");
        if (!tbody) {
            return;
        }

        const nonEmptyCount = rowsState.filter(r => r.label.trim() !== "").length;
        if (countBadge) {
            countBadge.textContent = String(nonEmptyCount);
        }

        tbody.replaceChildren();

        if (rowsState.length === 0) {
            const tr = document.createElement("tr");
            const td = document.createElement("td");
            td.colSpan = 4;
            td.className = "text-center text-secondary small py-2";
            td.textContent = __t("Select a picklist or click '+ Add value' to add options.");
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }

        rowsState.forEach((row, idx) => {
            const tr = document.createElement("tr");

            const tdLabel = document.createElement("td");
            const inputLabel = document.createElement("input");
            inputLabel.type = "text";
            inputLabel.className = "form-control form-control-sm fw-pl-row-label";
            inputLabel.value = row.label;
            inputLabel.placeholder = `${__t("Option")} #${idx + 1}`;
            inputLabel.addEventListener("input", () => {
                row.label = inputLabel.value;
                row.isDirty = true;
                if (countBadge) {
                    countBadge.textContent = String(
                        rowsState.filter(r => r.label.trim() !== "").length
                    );
                }
            });
            inputLabel.addEventListener("keydown", (e) => {
                if (e.key === "Enter") {
                    e.preventDefault();
                    addRow();
                }
            });
            tdLabel.appendChild(inputLabel);

            const tdColor = document.createElement("td");
            const selectColor = document.createElement("select");
            selectColor.className = "form-select form-select-sm";
            COLOR_OPTIONS.forEach(opt => {
                const optionEl = document.createElement("option");
                optionEl.value = opt.value;
                optionEl.textContent = __t(opt.label);
                if (row.color === opt.value) {
                    optionEl.selected = true;
                }
                selectColor.appendChild(optionEl);
            });
            selectColor.addEventListener("change", () => {
                row.color = selectColor.value;
                row.isDirty = true;
            });
            tdColor.appendChild(selectColor);

            const tdDefault = document.createElement("td");
            tdDefault.className = "text-center";
            const radioDef = document.createElement("input");
            radioDef.type = "radio";
            radioDef.name = "fw_picklist_default_row";
            radioDef.className = "form-check-input cursor-pointer";
            radioDef.checked = Boolean(row.is_default);
            radioDef.setAttribute("aria-label", `${__t("Default value")} #${idx + 1}`);
            radioDef.addEventListener("change", () => {
                rowsState.forEach((r, i) => {
                    const newDef = i === idx;
                    if (r.is_default !== newDef) {
                        r.is_default = newDef;
                        r.isDirty = true;
                    }
                });
            });
            tdDefault.appendChild(radioDef);

            const tdAction = document.createElement("td");
            tdAction.className = "text-end text-nowrap";
            if (row.id !== null) {
                const badgeSaved = document.createElement("span");
                badgeSaved.className = "badge bg-secondary-subtle text-secondary fs-7 me-1";
                badgeSaved.textContent = `#${row.id}`;
                tdAction.appendChild(badgeSaved);
            }
            const btnDel = document.createElement("button");
            btnDel.type = "button";
            btnDel.className = "btn btn-icon btn-sm btn-ghost-danger";
            btnDel.title = __t("Remove option");
            btnDel.setAttribute("aria-label", __t("Remove option"));
            const iconDel = document.createElement("i");
            iconDel.className = "bi bi-x-lg";
            iconDel.setAttribute("aria-hidden", "true");
            btnDel.appendChild(iconDel);
            btnDel.addEventListener("click", () => removeRow(idx));
            tdAction.appendChild(btnDel);

            tr.appendChild(tdLabel);
            tr.appendChild(tdColor);
            tr.appendChild(tdDefault);
            tr.appendChild(tdAction);
            tbody.appendChild(tr);
        });
    }

    function getStructuredValues() {
        return rowsState
            .filter(r => r.label.trim() !== "")
            .map(r => ({
                id: r.id,
                label: r.label.trim(),
                value: r.value || null,
                color: r.color || null,
                is_default: r.is_default ? 1 : 0,
                isDirty: r.isDirty
            }));
    }

    async function deleteRemovedPicklistValues(pid, token) {
        const remaining = [];
        const errors = [];
        for (const delId of deletedIds) {
            try {
                const res = await globalThis.AmmonlyApiClient.raw(
                    prefixPath(`/htmx/engine/system_picklists/${pid}/values/${delId}`), {
                    method: "DELETE",
                    headers: { "Accept": "application/json", "X-CSRF-Token": token }
                });
                const json = await res.json().catch(() => null);
                if (!res.ok || json?.success === false) {
                    remaining.push(delId);
                    errors.push(globalThis.AmmonlyApiClient.extractError(json, `HTTP ${res.status}`));
                }
            } catch (err) {
                remaining.push(delId);
                errors.push(err instanceof Error ? err.message : "Network error");
            }
        }
        deletedIds = remaining;
        if (errors.length > 0) {
            throw new Error(errors[0]);
        }
    }

    async function upsertDirtyPicklistValue(pid, item, token) {
        const url = prefixPath(
            item.id
                ? `/htmx/engine/system_picklists/${pid}/values/${item.id}`
                : `/htmx/engine/system_picklists/${pid}/values`
        );
        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method: item.id ? "PUT" : "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": token
            },
            body: JSON.stringify({
                label: item.label,
                value: item.value || "",
                color: item.color || "",
                is_default: item.is_default
            })
        });
        const json = await res.json().catch(() => null);
        if (!res.ok || json?.success === false) {
            throw new Error(globalThis.AmmonlyApiClient.extractError(json, `HTTP ${res.status}`));
        }
    }

    async function syncChangesToExistingPicklist(picklistId) {
        const pid = Number.parseInt(String(picklistId || "0"), 10);
        if (!pid || pid <= 0) {
            return;
        }
        const token = (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || "";
        await deleteRemovedPicklistValues(pid, token);
        const items = getStructuredValues().filter((r) => r.isDirty);
        for (const item of items) {
            await upsertDirtyPicklistValue(pid, item, token);
        }
    }

    globalThis.AmmonlyFieldWizardPicklist = {
        resetForNewPicklist,
        loadExistingPicklistValues,
        addRow,
        removeRow,
        applyBulkPaste,
        getStructuredValues,
        syncChangesToExistingPicklist
    };
})();
