/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/picklists/picklists-manager.js
 * @description Full-width Configuration (`tree`) controller for module `system_picklists` (`#19`).
 *              Coordinates picklist switching, deep-linking (`?record_id=`), system-dictionary
 *              protection, SortableJS drag-and-drop reordering, and value modal CRUD.
 * @module Modules/Picklists/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);

    let currentPicklistId = 0;
    let isSystemPicklist = false;
    let cachedPicklists = [];
    let valuesCache = [];
    let isInitialized = false;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function resolveInitialPicklistId() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const id = Number.parseInt(params.get("record_id") || params.get("picklist_id") || "0", 10);
        return Number.isNaN(id) || id <= 0 ? 0 : id;
    }

    function extractRecords(json) {
        if (Array.isArray(json?.data?.records)) {
            return json.data.records;
        }
        return Array.isArray(json?.data) ? json.data : [];
    }

    function updateHeaderState(record) {
        const typeBadge = byId("picklists-manager-type-badge");
        const addBtn = byId("btn-add-picklist-val");
        const openBtn = byId("btn-picklists-open-record");
        const container = byId("view-tree-container-system_picklists");

        isSystemPicklist = Number(record?.is_system ?? 0) === 1;
        if (typeBadge) {
            typeBadge.className = isSystemPicklist
                ? "badge bg-warning-subtle text-warning border border-warning-subtle"
                : "badge bg-primary-subtle text-primary border border-primary-subtle";
            typeBadge.textContent = isSystemPicklist ? __t("System (Protected)") : __t("Custom");
            typeBadge.classList.toggle("d-none", !record);
        }
        if (addBtn) {
            addBtn.classList.toggle("d-none", isSystemPicklist || !record);
            addBtn.classList.toggle("d-inline-flex", !isSystemPicklist && Boolean(record));
        }
        if (openBtn && container) {
            const routeUrl = container.dataset.routeUrl || "/system/picklists";
            const hasId = Boolean(record?.id);
            if (hasId) {
                openBtn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(record.id))}`);
            }
            openBtn.classList.toggle("d-none", !hasId);
            openBtn.classList.toggle("d-inline-flex", hasId);
        }
    }

    function syncUrlRecordId() {
        try {
            const url = new URL(globalThis.location.href);
            if (currentPicklistId > 0) {
                url.searchParams.set("record_id", String(currentPicklistId));
            }
            globalThis.history?.replaceState?.(null, "", url.toString());
        } catch (err) {
            globalThis.console?.debug?.("Picklists URL sync skipped:", err);
        }
    }

    async function loadPicklistValues() {
        const tbody = byId("picklist-values-tbody");
        if (!tbody || currentPicklistId <= 0) {
            return;
        }
        tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-secondary">`
            + `<span class="spinner-border spinner-border-sm me-2"></span>`
            + `${__t("Loading values...")}</td></tr>`;

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/engine/system_picklists/${currentPicklistId}/values`, {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
            });
            const json = await resp.json();
            if (!resp.ok || !json?.success || !Array.isArray(json.data)) {
                const tr = document.createElement("tr");
                const td = document.createElement("td");
                td.colSpan = 7;
                td.className = "text-center py-4 text-danger";
                td.textContent = json?.error || __t("Failed to load picklist values.");
                tr.appendChild(td);
                tbody.replaceChildren(tr);
                return;
            }
            valuesCache = json.data;
            if (globalThis.AmmonlyPicklistTable) {
                globalThis.AmmonlyPicklistTable.applyColumnFilters(valuesCache, isSystemPicklist);
                if (!isSystemPicklist) {
                    globalThis.AmmonlyPicklistTable.initSortable(tbody, currentPicklistId, getCsrfToken());
                }
            }
        } catch (err) {
            globalThis.console?.warn?.("[PicklistsManager] Values load error:", err);
        }
    }

    async function selectPicklist(picklistId) {
        const id = Number.parseInt(String(picklistId || "0"), 10);
        if (Number.isNaN(id) || id <= 0) {
            updateHeaderState(null);
            return;
        }
        currentPicklistId = id;
        const select = byId("picklists-manager-select");
        if (select && select.value !== String(id)) {
            select.value = String(id);
        }
        const matched = cachedPicklists.find((item) => Number(item.id) === id) || { id };
        updateHeaderState(matched);
        syncUrlRecordId();
        await loadPicklistValues();
    }

    async function loadPicklistsCatalog(preferredId = 0) {
        const select = byId("picklists-manager-select");
        if (!select) {
            return;
        }
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/engine/system_picklists?limit=200", {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const json = await res.json();
            cachedPicklists = extractRecords(json);
            select.replaceChildren();
            if (cachedPicklists.length === 0) {
                const emptyOpt = document.createElement("option");
                emptyOpt.value = "";
                emptyOpt.textContent = __t("No picklists available");
                select.appendChild(emptyOpt);
                updateHeaderState(null);
                return;
            }
            cachedPicklists.forEach((p) => {
                const opt = document.createElement("option");
                opt.value = String(p.id);
                const title = p.label || p.name || `Picklist #${p.id}`;
                const code = p.name ? ` (${p.name})` : "";
                opt.textContent = `#${p.id} ${title}${code}`;
                select.appendChild(opt);
            });
            const hasPref = preferredId > 0 && cachedPicklists.some((p) => Number(p.id) === preferredId);
            const chosenId = hasPref ? preferredId : Number(cachedPicklists[0].id);
            await selectPicklist(chosenId);
        } catch (err) {
            globalThis.console?.warn?.("[PicklistsManager] Catalog load error:", err);
        }
    }

    function bindModalAndPickerEvents() {
        const modal = globalThis.AmmonlyPicklistModal;
        const picker = globalThis.AmmonlyPicklistIconPicker;
        if (picker) {
            picker.renderColorSwatches(modal?.updateLivePreview);
            byId("btn-pick-val-icon")?.addEventListener("click", () => {
                picker.openIconPickerModal(modal?.updateLivePreview);
            });
            byId("btn-clear-val-icon")?.addEventListener("click", () => {
                picker.clearSelectedIcon(modal?.updateLivePreview);
            });
            byId("icon-picker-search")?.addEventListener("input", (e) => {
                picker.renderIconGrid(e.target.value, modal?.updateLivePreview);
            });
        }
        if (modal) {
            byId("val-modal-label")?.addEventListener("input", modal.handleLabelInput);
            byId("val-modal-value")?.addEventListener("input", modal.updateLivePreview);
            byId("val-modal-default")?.addEventListener("change", modal.updateLivePreview);
            byId("val-modal-active")?.addEventListener("change", modal.updateLivePreview);
            byId("val-modal-editable")?.addEventListener("change", modal.updateLivePreview);
        }
        byId("btn-add-picklist-val")?.addEventListener("click", () => {
            modal?.openValueModal(null, valuesCache);
        });
        byId("btn-save-picklist-val")?.addEventListener("click", () => {
            modal?.handleSaveValue(currentPicklistId, getCsrfToken(), loadPicklistValues);
        });
        byId("btn-confirm-delete-picklist-val")?.addEventListener("click", () => {
            modal?.handleConfirmDelete(currentPicklistId, getCsrfToken(), loadPicklistValues);
        });
    }

    function bindEvents() {
        byId("picklists-manager-select")?.addEventListener("change", (e) => {
            selectPicklist(e.target.value);
        });
        byId("btn-picklists-refresh")?.addEventListener("click", loadPicklistValues);
        globalThis.AmmonlyPicklistTable?.bindColumnFilters(() => {
            globalThis.AmmonlyPicklistTable.applyColumnFilters(valuesCache, isSystemPicklist);
        });
        bindModalAndPickerEvents();
    }

    async function init() {
        if (!byId("view-tree-container-system_picklists")) {
            return;
        }
        const preferredId = resolveInitialPicklistId();
        if (!isInitialized) {
            isInitialized = true;
            bindEvents();
            await loadPicklistsCatalog(preferredId);
            return;
        }
        if (preferredId > 0 && preferredId !== currentPicklistId) {
            await selectPicklist(preferredId);
        }
    }

    globalThis.AmmonlyPicklistsManager = { init, selectPicklist, reload: loadPicklistValues };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            const c = byId("view-tree-container-system_picklists");
            if (c && !c.classList.contains("d-none")) { init(); }
        });
    } else {
        const c = byId("view-tree-container-system_picklists");
        if (c && !c.classList.contains("d-none")) { init(); }
    }
})();
