/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/tags/tag-values-manager.js
 * @description Tag Values Manager controller for /system/tags/{id}.
 *              Manages tag listing, creator/timestamp inspection, access blocking/unblocking
 *              (`special_access`), adding/editing tags, and deleting tags with automatic record unlinking.
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let tagGroupId = null;
    let valuesCache = [];
    let editingValueId = null;
    let deletingValueId = null;

    const activeFilters = { label: "", value: "", creator: "", special_access: "" };

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function notify(type, message) {
        if (typeof root.showToast === "function") {
            root.showToast(type, message);
        } else if (typeof root.AmmonlyToast?.show === "function") {
            root.AmmonlyToast.show(message, type);
        } else if (typeof root.showToastNotification === "function") {
            root.showToastNotification(type, message, __t("Tags"));
        }
    }

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function slugifyTagCode(label) {
        let s = String(label || "").trim().toLowerCase().replaceAll(/[^a-z0-9_-]+/g, "_");
        while (s.startsWith("_")) s = s.slice(1);
        while (s.endsWith("_")) s = s.slice(0, -1);
        return s;
    }

    function resolveBadgeColorClass(color) {
        const clean = String(color || "azure").toLowerCase().replace(/[^a-z]/g, "") || "azure";
        return `bg-${clean}-lt text-${clean}`;
    }

    const isAvailableTag = (item) => Number(item?.special_access ?? 1) === 1;
    const jsonHeaders = () => ({
        "Content-Type": "application/json",
        "Accept": "application/json",
        "X-CSRF-Token": getCsrfToken(),
    });

    async function loadTagValues() {
        const tbody = document.getElementById("tag-values-tbody");
        if (!tbody || !tagGroupId) {
            return;
        }
        const loadingText = escapeHtml(__t("Loading tags..."));
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-secondary">' +
            `<div class="spinner-border spinner-border-sm me-2"></div>${loadingText}</td></tr>`;

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/system_tags/${tagGroupId}/values`, {
                headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
            });
            const json = await resp.json();
            if (!resp.ok || !json?.success || !Array.isArray(json.data)) {
                const safeMsg = escapeHtml(json?.error || __t("Failed to load tag values."));
                tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">${safeMsg}</td></tr>`;
                return;
            }
            valuesCache = json.data;
            applyColumnFilters();
        } catch (err) {
            console.error("[TagValuesManager] Failed to load tag values:", err);
            const safeErrMsg = escapeHtml(__t("Connection error while loading tags."));
            tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">${safeErrMsg}</td></tr>`;
        }
    }

    function applyColumnFilters() {
        const hasFilters = Object.values(activeFilters).some((v) => v !== "");
        document.getElementById("btn-clear-tag-filters")?.classList.toggle("d-none", !hasFilters);

        const filtered = valuesCache.filter((item) => {
            const lbl = String(item.label || "").toLowerCase();
            const val = String(item.value || "").toLowerCase();
            const creator = String(item.created_by_name || "").toLowerCase();
            const accessFlag = isAvailableTag(item) ? "1" : "0";
            return (!activeFilters.label || lbl.includes(activeFilters.label)) &&
                (!activeFilters.value || val.includes(activeFilters.value)) &&
                (!activeFilters.creator || creator.includes(activeFilters.creator)) &&
                (activeFilters.special_access === "" || accessFlag === activeFilters.special_access);
        });

        renderTable(filtered);
        const countEl = document.getElementById("tag-val-count-text");
        if (countEl) {
            countEl.textContent = hasFilters
                ? `${__t("Showing")}: ${filtered.length} / ${valuesCache.length} ${__t("tags")}`
                : `${valuesCache.length} ${__t("tags")}`;
        }
    }

    function renderTable(items) {
        const tbody = document.getElementById("tag-values-tbody");
        if (!tbody) {
            return;
        }
        clearDomNode(tbody);
        if (items.length === 0) {
            const safeEmptyMsg = escapeHtml(__t("No tags defined."));
            tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-secondary">' +
                `<i class="bi bi-tags fs-2 d-block mb-1 opacity-50"></i>${safeEmptyMsg}</td></tr>`;
            return;
        }

        items.forEach((item) => {
            const available = isAvailableTag(item);
            const tr = document.createElement("tr");
            tr.dataset.id = String(item.id);
            tr.className = available ? "" : "opacity-75 bg-body-tertiary";

            const badgeCls = resolveBadgeColorClass(item.color);
            const safeCreatorName = escapeHtml(item.created_by_name || "System");
            const safeCreatedAt = escapeHtml(
                item.created_at ? String(item.created_at).slice(0, 19).replace("T", " ") : "—"
            );
            const usageCount = Number.parseInt(String(item.usage_count || 0), 10) || 0;
            const availLabel = escapeHtml(__t("Available"));
            const blockedLabel = escapeHtml(__t("Hidden (Blocked)"));
            const accessHtml = available
                ? '<span class="badge bg-success-subtle text-success border border-success-subtle">' +
                    `<i class="bi bi-check-circle me-1"></i>${availLabel}</span>`
                : '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">' +
                    `<i class="bi bi-slash-circle me-1"></i>${blockedLabel}</span>`;

            const safeBlockBtnTitle = escapeHtml(available ? __t("Block tag usage") : __t("Unblock tag usage"));
            const blockBtnIconCls = available ? "bi-slash-circle" : "bi-check-circle";
            const blockBtnCls = available ? "btn-ghost-warning" : "btn-ghost-success";
            const safeEditTitle = escapeHtml(__t("Edit tag"));
            const safeDeleteTitle = escapeHtml(__t("Delete tag"));

            tr.innerHTML = `
                <td class="py-2 ps-3">
                    <span class="badge ${badgeCls} border px-2 py-1 fs-6 d-inline-flex align-items-center gap-1">
                        <i class="bi bi-tag-fill small" aria-hidden="true"></i>
                        <span>${escapeHtml(item.label)}</span>
                    </span>
                </td>
                <td class="py-2"><code class="text-secondary small">${escapeHtml(item.value)}</code></td>
                <td class="py-2">
                    <span class="d-inline-flex align-items-center gap-1 text-body">
                        <i class="bi bi-person-circle text-secondary" aria-hidden="true"></i>
                        <span>${safeCreatorName}</span>
                    </span>
                </td>
                <td class="py-2 text-secondary small font-monospace">${safeCreatedAt}</td>
                <td class="text-center py-2">
                    <span class="badge bg-secondary-subtle text-secondary border">${Number(usageCount)}</span>
                </td>
                <td class="text-center py-2">${accessHtml}</td>
                <td class="text-end py-2 pe-3">
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn ${blockBtnCls} btn-toggle-block-tag"
                                data-id="${escapeHtml(item.id)}" data-access="${available ? "1" : "0"}"
                                title="${safeBlockBtnTitle}" aria-label="${safeBlockBtnTitle}">
                            <i class="bi ${blockBtnIconCls}" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn-ghost-secondary btn-edit-tag-val"
                                data-id="${escapeHtml(item.id)}" title="${safeEditTitle}" aria-label="${safeEditTitle}">
                            <i class="bi bi-pencil" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn-ghost-danger btn-delete-tag-val"
                                data-id="${escapeHtml(item.id)}"
                                title="${safeDeleteTitle}" aria-label="${safeDeleteTitle}">
                            <i class="bi bi-trash" aria-hidden="true"></i>
                        </button>
                    </div>
                </td>`;
            tbody.appendChild(tr);
        });
        bindRowActions(tbody);
    }

    function bindRowActions(tbody) {
        tbody.querySelectorAll(".btn-toggle-block-tag").forEach((btn) => {
            btn.addEventListener("click", () => {
                handleToggleBlock(Number.parseInt(btn.dataset.id, 10), btn.dataset.access !== "1");
            });
        });
        tbody.querySelectorAll(".btn-edit-tag-val").forEach((btn) => {
            btn.addEventListener("click", () => openEditModal(Number.parseInt(btn.dataset.id, 10)));
        });
        tbody.querySelectorAll(".btn-delete-tag-val").forEach((btn) => {
            btn.addEventListener("click", () => openDeleteModal(Number.parseInt(btn.dataset.id, 10)));
        });
    }

    async function handleToggleBlock(valueId, nextAvailable) {
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_tags/${tagGroupId}/values/${valueId}/toggle-block`, {
                method: "POST",
                headers: jsonHeaders(),
                body: JSON.stringify({ special_access: nextAvailable ? 1 : 0 }),
            });
            const json = await resp.json();
            if (!resp.ok || !json?.success) {
                notify("danger", json?.error || __t("Failed to update tag access."));
                return;
            }
            notify("success", nextAvailable ? __t("Tag has been unblocked.") : __t("Tag has been blocked."));
            await loadTagValues();
        } catch (err) {
            console.error("[TagValuesManager] Toggle block failed:", err);
            notify("danger", __t("Server communication error."));
        }
    }

    function updateModalPreview() {
        const label = document.getElementById("tag-modal-label")?.value.trim() || "VIP";
        const color = document.getElementById("tag-modal-color")?.value || "azure";
        const badge = document.getElementById("tag-modal-preview-badge");
        const text = document.getElementById("tag-modal-preview-text");
        if (badge) {
            badge.className = `badge ${resolveBadgeColorClass(color)} border fs-5 px-3 py-2 ` +
                "d-inline-flex align-items-center gap-2";
        }
        if (text) text.textContent = label;
    }

    function setFieldTextOrValue(id, prop, val) {
        const el = document.getElementById(id);
        if (el) el[prop] = val;
    }

    function showTagModalError(errAlert, message) {
        if (!errAlert) return;
        errAlert.textContent = message;
        errAlert.classList.remove("d-none");
    }

    function openEditModal(valueId = null) {
        editingValueId = valueId;
        const item = valueId ? valuesCache.find((v) => Number(v.id) === Number(valueId)) : null;
        document.getElementById("modal-tag-error-alert")?.classList.add("d-none");
        setFieldTextOrValue("modal-tag-val-title", "textContent", item ? __t("Edit tag") : __t("Add new tag"));
        setFieldTextOrValue("tag-modal-label", "value", item?.label || "");
        const valInput = document.getElementById("tag-modal-value");
        if (valInput) {
            valInput.value = item?.value || "";
            valInput.dataset.autoSlug = item ? "0" : "1";
        }
        setFieldTextOrValue("tag-modal-color", "value", item?.color || "azure");
        setFieldTextOrValue("tag-modal-access", "checked", item ? isAvailableTag(item) : true);
        updateModalPreview();

        const modalEl = document.getElementById("modal-tag-val-edit");
        if (modalEl && root.bootstrap?.Modal) root.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    async function handleSaveModal() {
        const label = document.getElementById("tag-modal-label")?.value.trim() || "";
        const errAlert = document.getElementById("modal-tag-error-alert");
        if (!label) {
            showTagModalError(errAlert, __t("Tag label is required."));
            return;
        }
        const value = document.getElementById("tag-modal-value")?.value.trim() || slugifyTagCode(label);
        const color = document.getElementById("tag-modal-color")?.value || "azure";
        const specialAccess = document.getElementById("tag-modal-access")?.checked ? 1 : 0;
        const url = editingValueId
            ? `/htmx/engine/system_tags/${tagGroupId}/values/${editingValueId}`
            : `/htmx/engine/system_tags/${tagGroupId}/values`;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: editingValueId ? "PUT" : "POST",
                headers: jsonHeaders(),
                body: JSON.stringify({ label, value, color, special_access: specialAccess }),
            });
            const json = await resp.json();
            if (!resp.ok || !json?.success) {
                showTagModalError(errAlert, json?.error || __t("Failed to save tag."));
                return;
            }
            root.bootstrap?.Modal?.getInstance(document.getElementById("modal-tag-val-edit"))?.hide();
            notify("success", editingValueId ? __t("Tag updated.") : __t("Tag added."));
            await loadTagValues();
        } catch (err) {
            console.error("[TagValuesManager] Save tag failed:", err);
        }
    }

    function openDeleteModal(valueId) {
        deletingValueId = valueId;
        const item = valuesCache.find((v) => Number(v.id) === Number(valueId));
        if (!item) return;
        const nameEl = document.getElementById("delete-tag-val-name");
        const countEl = document.getElementById("delete-tag-usage-count");
        if (nameEl) nameEl.textContent = item.label || item.value;
        if (countEl) countEl.textContent = String(item.usage_count || 0);
        const modalEl = document.getElementById("modal-tag-val-delete");
        if (modalEl && root.bootstrap?.Modal) root.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    async function handleConfirmDelete() {
        if (!deletingValueId) {
            return;
        }
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_tags/${tagGroupId}/values/${deletingValueId}/delete`, {
                method: "POST",
                headers: jsonHeaders(),
                body: JSON.stringify({}),
            });
            const json = await resp.json();
            if (!resp.ok || !json?.success) {
                notify("danger", json?.error || __t("Failed to delete tag."));
                return;
            }
            root.bootstrap?.Modal?.getInstance(document.getElementById("modal-tag-val-delete"))?.hide();
            notify("success", __t("Tag and its record links have been deleted."));
            await loadTagValues();
        } catch (err) {
            console.error("[TagValuesManager] Delete tag failed:", err);
        }
    }

    function initTagValuesManager() {
        const card = document.getElementById("tag-values-card");
        tagGroupId = Number.parseInt(card?.dataset.tagGroupId || "0", 10);
        if (!card || !tagGroupId || Number.isNaN(tagGroupId)) {
            return;
        }

        document.getElementById("btn-add-tag-val")?.addEventListener("click", () => openEditModal(null));
        document.getElementById("btn-save-tag-val")?.addEventListener("click", handleSaveModal);
        document.getElementById("btn-confirm-delete-tag-val")?.addEventListener("click", handleConfirmDelete);

        const labelInput = document.getElementById("tag-modal-label");
        const valInput = document.getElementById("tag-modal-value");
        labelInput?.addEventListener("input", () => {
            if (valInput?.dataset.autoSlug === "1") {
                valInput.value = slugifyTagCode(labelInput.value);
            }
            updateModalPreview();
        });
        valInput?.addEventListener("input", () => { valInput.dataset.autoSlug = "0"; });
        document.getElementById("tag-modal-color")?.addEventListener("change", updateModalPreview);

        document.querySelectorAll(".tag-col-filter").forEach((inp) => {
            const handler = (e) => {
                const key = e.target.dataset.filter;
                if (key && Object.hasOwn(activeFilters, key)) {
                    activeFilters[key] = String(e.target.value || "").trim().toLowerCase();
                    applyColumnFilters();
                }
            };
            inp.addEventListener("input", handler);
            inp.addEventListener("change", handler);
        });

        document.getElementById("btn-clear-tag-filters")?.addEventListener("click", () => {
            Object.keys(activeFilters).forEach((k) => { activeFilters[k] = ""; });
            document.querySelectorAll(".tag-col-filter").forEach((inp) => { inp.value = ""; });
            applyColumnFilters();
        });

        loadTagValues();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initTagValuesManager);
    } else {
        initTagValuesManager();
    }
})(globalThis);
