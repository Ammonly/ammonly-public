/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/tags/tags-manager.js
 * @description Full-width Configuration (`tree`) controller for module `system_tags` (`#25`).
 *              Manages tag catalog switching, deep-linking (`?record_id=`), tag filtering,
 *              inline `special_access` blocking/unblocking, and tag value CRUD modals.
 * @module Modules/Tags/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);
    const rend = () => globalThis.AmmonlyTagsRenderers;

    let currentGroupId = 0;
    let cachedGroups = [];
    let valuesCache = [];
    let editingValueId = null;
    let deletingValueId = null;
    let isInitialized = false;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function notify(type, message) {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(message, type);
        } else if (typeof globalThis.AmmonlyToast?.show === "function") {
            globalThis.AmmonlyToast.show(message, type);
        }
    }

    const jsonHeaders = () => ({
        "Content-Type": "application/json",
        Accept: "application/json",
        "X-CSRF-Token": getCsrfToken(),
    });

    function resolveInitialGroupId() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const id = Number.parseInt(params.get("record_id") || params.get("tag_group_id") || "0", 10);
        return Number.isNaN(id) || id <= 0 ? 0 : id;
    }

    function extractRecords(json) {
        if (Array.isArray(json?.data?.records)) {
            return json.data.records;
        }
        return Array.isArray(json?.data) ? json.data : [];
    }

    function updateHeaderState(group) {
        const badge = byId("tags-manager-badge");
        const openBtn = byId("btn-tags-open-record");
        const container = byId("view-tree-container-system_tags");

        if (badge) {
            const code = group?.name || "";
            badge.textContent = code;
            badge.classList.toggle("d-none", !code);
        }
        if (openBtn && container) {
            const routeUrl = container.dataset.routeUrl || "/system/tags";
            const hasId = Boolean(group?.id);
            if (hasId) {
                openBtn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(group.id))}`);
            }
            openBtn.classList.toggle("d-none", !hasId);
            openBtn.classList.toggle("d-inline-flex", hasId);
        }
    }

    function syncUrlRecordId() {
        try {
            const url = new URL(globalThis.location.href);
            if (currentGroupId > 0) {
                url.searchParams.set("record_id", String(currentGroupId));
            }
            globalThis.history?.replaceState?.(null, "", url.toString());
        } catch (err) {
            globalThis.console?.debug?.("Tags URL sync skipped:", err);
        }
    }

    function filterTagItems(query, accessFilter) {
        return valuesCache.filter((item) => {
            const matchesQuery = query === ""
                || String(item.label || "").toLowerCase().includes(query)
                || String(item.value || "").toLowerCase().includes(query);
            const accessFlag = rend()?.isAvailableTag(item) ? "1" : "0";
            return matchesQuery && (accessFilter === "" || accessFlag === accessFilter);
        });
    }

    function applyFiltersAndRender() {
        const tbody = byId("tag-values-tbody");
        const r = rend();
        if (!tbody || !r) {
            return;
        }
        const query = String(byId("tags-manager-search")?.value || "").trim().toLowerCase();
        const accessFilter = String(byId("tags-manager-access-filter")?.value ?? "");
        const filtered = filterTagItems(query, accessFilter);

        const countEl = byId("tag-val-count-text");
        if (countEl) {
            const isFiltered = query !== "" || accessFilter !== "";
            countEl.textContent = isFiltered
                ? `${filtered.length} / ${valuesCache.length} ${__t("tags")}`
                : `${valuesCache.length} ${__t("tags")}`;
        }

        if (filtered.length === 0) {
            tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-secondary">`
                + `<i class="bi bi-tags fs-2 d-block mb-1 opacity-50"></i>`
                + `${r.escapeHtml(__t("No tags defined."))}</td></tr>`;
            return;
        }
        tbody.replaceChildren();
        filtered.forEach((item) => {
            const tr = document.createElement("tr");
            tr.dataset.id = String(item.id);
            tr.className = r.isAvailableTag(item) ? "" : "opacity-75 bg-body-tertiary";
            tr.innerHTML = r.buildTagRowHtml(item);
            tbody.appendChild(tr);
        });
    }

    async function loadTagValues() {
        const tbody = byId("tag-values-tbody");
        if (!tbody || currentGroupId <= 0) {
            return;
        }
        const esc = rend()?.escapeHtml || String;
        tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-secondary">`
            + `<span class="spinner-border spinner-border-sm me-2"></span>`
            + `${esc(__t("Loading tags..."))}</td></tr>`;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/system_tags/${currentGroupId}/values`, {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
            });
            const json = await resp.json();
            if (!resp.ok || !json?.success || !Array.isArray(json.data)) {
                tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">`
                    + `${esc(json?.error || __t("Failed to load tag values."))}</td></tr>`;
                return;
            }
            valuesCache = json.data;
            applyFiltersAndRender();
        } catch (err) {
            globalThis.console?.warn?.("[TagsManager] Load error:", err);
            tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">`
                + `${esc(__t("Failed to load tag values."))}</td></tr>`;
        }
    }

    async function selectTagGroup(groupId) {
        const id = Number.parseInt(String(groupId || "0"), 10);
        if (Number.isNaN(id) || id <= 0) {
            updateHeaderState(null);
            return;
        }
        currentGroupId = id;
        const select = byId("tags-manager-select");
        if (select && select.value !== String(id)) {
            select.value = String(id);
        }
        const matched = cachedGroups.find((g) => Number(g.id) === id) || { id };
        updateHeaderState(matched);
        syncUrlRecordId();
        await loadTagValues();
    }

    async function loadTagGroupsCatalog(preferredId = 0) {
        const select = byId("tags-manager-select");
        if (!select) {
            return;
        }
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/engine/system_tags?limit=200", {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const json = await res.json();
            cachedGroups = extractRecords(json);
            select.replaceChildren();
            if (cachedGroups.length === 0) {
                const emptyOpt = document.createElement("option");
                emptyOpt.value = "";
                emptyOpt.textContent = __t("No tag catalogs available");
                select.appendChild(emptyOpt);
                updateHeaderState(null);
                return;
            }
            cachedGroups.forEach((grp) => {
                const opt = document.createElement("option");
                opt.value = String(grp.id);
                opt.textContent = `#${grp.id} ${grp.label || grp.name || "Catalog"}`;
                select.appendChild(opt);
            });
            const hasPref = preferredId > 0 && cachedGroups.some((g) => Number(g.id) === preferredId);
            await selectTagGroup(hasPref ? preferredId : Number(cachedGroups[0].id));
        } catch (err) {
            globalThis.console?.warn?.("[TagsManager] Catalog error:", err);
        }
    }

    function showModalById(modalId) {
        const modalEl = byId(modalId);
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function openEditModal(valueId = null) {
        editingValueId = valueId;
        const item = valueId ? valuesCache.find((v) => Number(v.id) === Number(valueId)) : null;
        rend()?.populateTagModalForm(item);
        showModalById("modal-tag-val-edit");
    }

    function openDeleteModal(valueId) {
        deletingValueId = valueId;
        const item = valuesCache.find((v) => Number(v.id) === Number(valueId));
        if (!item) { return; }
        const nameEl = byId("delete-tag-val-name");
        const countEl = byId("delete-tag-usage-count");
        if (nameEl) { nameEl.textContent = item.label || item.value; }
        if (countEl) { countEl.textContent = String(item.usage_count || 0); }
        showModalById("modal-tag-val-delete");
    }

    async function handleToggleBlock(valueId, nextAvailable) {
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_tags/${currentGroupId}/values/${valueId}/toggle-block`,
                {
                    method: "POST",
                    headers: jsonHeaders(),
                    body: JSON.stringify({ special_access: nextAvailable ? 1 : 0 }),
                }
            );
            const json = await resp.json();
            if (resp.ok && json?.success) {
                notify("success", nextAvailable ? __t("Tag unblocked.") : __t("Tag blocked."));
                await loadTagValues();
            } else {
                notify("danger", json?.error || __t("Failed to update tag access."));
            }
        } catch (err) {
            globalThis.console?.warn?.("[TagsManager] Toggle block error:", err);
        }
    }

    async function handleSaveModal() {
        const label = byId("tag-modal-label")?.value.trim() || "";
        const errAlert = byId("modal-tag-error-alert");
        if (!label) {
            if (errAlert) {
                errAlert.textContent = __t("Tag label is required.");
                errAlert.classList.remove("d-none");
            }
            return;
        }
        const slugFn = rend()?.slugifyTagCode || ((v) => v);
        const value = byId("tag-modal-value")?.value.trim() || slugFn(label);
        const color = byId("tag-modal-color")?.value || "azure";
        const specialAccess = byId("tag-modal-access")?.checked ? 1 : 0;
        const url = editingValueId
            ? `/htmx/engine/system_tags/${currentGroupId}/values/${editingValueId}`
            : `/htmx/engine/system_tags/${currentGroupId}/values`;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: editingValueId ? "PUT" : "POST",
                headers: jsonHeaders(),
                body: JSON.stringify({ label, value, color, special_access: specialAccess }),
            });
            const json = await resp.json();
            if (resp.ok && json?.success) {
                globalThis.bootstrap?.Modal?.getInstance(byId("modal-tag-val-edit"))?.hide();
                await loadTagValues();
            } else if (errAlert) {
                errAlert.textContent = json?.error || __t("Failed to save tag.");
                errAlert.classList.remove("d-none");
            }
        } catch (err) {
            globalThis.console?.warn?.("[TagsManager] Save error:", err);
        }
    }

    async function handleConfirmDelete() {
        if (!deletingValueId) { return; }
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_tags/${currentGroupId}/values/${deletingValueId}/delete`,
                { method: "POST", headers: jsonHeaders(), body: JSON.stringify({}) }
            );
            const json = await resp.json();
            if (resp.ok && json?.success) {
                globalThis.bootstrap?.Modal?.getInstance(byId("modal-tag-val-delete"))?.hide();
                await loadTagValues();
            } else {
                notify("danger", json?.error || __t("Failed to delete tag."));
            }
        } catch (err) {
            globalThis.console?.warn?.("[TagsManager] Delete error:", err);
        }
    }

    function handleTableRowClick(e) {
        const blockBtn = e.target.closest(".btn-toggle-block-tag");
        if (blockBtn) {
            handleToggleBlock(Number.parseInt(blockBtn.dataset.id, 10), blockBtn.dataset.access !== "1");
            return;
        }
        const editBtn = e.target.closest(".btn-edit-tag-val");
        if (editBtn) {
            openEditModal(Number.parseInt(editBtn.dataset.id, 10));
            return;
        }
        const delBtn = e.target.closest(".btn-delete-tag-val");
        if (delBtn) {
            openDeleteModal(Number.parseInt(delBtn.dataset.id, 10));
        }
    }

    function bindEvents() {
        byId("tags-manager-select")?.addEventListener("change", (e) => selectTagGroup(e.target.value));
        byId("tags-manager-search")?.addEventListener("input", applyFiltersAndRender);
        byId("tags-manager-access-filter")?.addEventListener("change", applyFiltersAndRender);
        byId("btn-tags-refresh")?.addEventListener("click", loadTagValues);
        byId("btn-add-tag-val")?.addEventListener("click", () => openEditModal(null));
        byId("btn-save-tag-val")?.addEventListener("click", handleSaveModal);
        byId("btn-confirm-delete-tag-val")?.addEventListener("click", handleConfirmDelete);
        byId("tag-values-tbody")?.addEventListener("click", handleTableRowClick);

        const labelIn = byId("tag-modal-label");
        const valIn = byId("tag-modal-value");
        labelIn?.addEventListener("input", () => {
            if (valIn?.dataset.autoSlug === "1") {
                valIn.value = (rend()?.slugifyTagCode || String)(labelIn.value);
            }
            rend()?.updateModalPreview();
        });
        valIn?.addEventListener("input", () => { valIn.dataset.autoSlug = "0"; });
        byId("tag-modal-color")?.addEventListener("change", () => rend()?.updateModalPreview());
    }

    async function init() {
        if (!byId("view-tree-container-system_tags")) {
            return;
        }
        const preferredId = resolveInitialGroupId();
        if (!isInitialized) {
            isInitialized = true;
            bindEvents();
            await loadTagGroupsCatalog(preferredId);
            return;
        }
        if (preferredId > 0 && preferredId !== currentGroupId) {
            await selectTagGroup(preferredId);
        }
    }

    globalThis.AmmonlyTagsManager = { init, selectTagGroup, reload: loadTagValues };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            const c = byId("view-tree-container-system_tags");
            if (c && !c.classList.contains("d-none")) { init(); }
        });
    } else {
        const c = byId("view-tree-container-system_tags");
        if (c && !c.classList.contains("d-none")) { init(); }
    }
})();
