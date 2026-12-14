/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/tags/tags-manager-renderers.js
 * @description Pure HTML/DOM rendering and modal form synchronization helpers for `tags-manager.js`.
 * @module Modules/Tags/Renderers
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);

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
        const clean = String(color || "azure").toLowerCase().replaceAll(/[^a-z]/g, "") || "azure";
        return `bg-${clean}-lt text-${clean}`;
    }

    function isAvailableTag(item) {
        return Number(item?.special_access ?? 1) === 1;
    }

    function buildAccessBadgeHtml(available) {
        if (available) {
            return `<span class="badge bg-success-subtle text-success border border-success-subtle">`
                + `<i class="bi bi-check-circle me-1"></i>${escapeHtml(__t("Available"))}</span>`;
        }
        return `<span class="badge bg-danger-subtle text-danger border border-danger-subtle">`
            + `<i class="bi bi-slash-circle me-1"></i>${escapeHtml(__t("Hidden (Blocked)"))}</span>`;
    }

    function buildTagRowHtml(item) {
        const available = isAvailableTag(item);
        const badgeCls = resolveBadgeColorClass(item.color);
        const creator = escapeHtml(item.created_by_name || "System");
        const createdAt = escapeHtml(
            item.created_at ? String(item.created_at).slice(0, 19).replace("T", " ") : "—"
        );
        const usageCount = Number.parseInt(String(item.usage_count || 0), 10) || 0;
        const accessHtml = buildAccessBadgeHtml(available);
        const blockTitle = escapeHtml(available ? __t("Block tag usage") : __t("Unblock tag usage"));
        const blockIcon = available ? "bi-slash-circle" : "bi-check-circle";
        const blockBtnCls = available ? "btn-ghost-warning" : "btn-ghost-success";
        const editTitle = escapeHtml(__t("Edit tag"));
        const delTitle = escapeHtml(__t("Delete tag"));

        return `<td class="py-2 ps-3">
                <span class="badge ${badgeCls} border px-2 py-1 fs-6 d-inline-flex align-items-center gap-1">
                    <i class="bi bi-tag-fill small" aria-hidden="true"></i>
                    <span>${escapeHtml(item.label)}</span>
                </span>
            </td>
            <td class="py-2"><code class="text-secondary small">${escapeHtml(item.value)}</code></td>
            <td class="py-2">
                <span class="d-inline-flex align-items-center gap-1 text-body">
                    <i class="bi bi-person-circle text-secondary" aria-hidden="true"></i>
                    <span>${creator}</span>
                </span>
            </td>
            <td class="py-2 text-secondary small font-monospace">${createdAt}</td>
            <td class="text-center py-2">
                <span class="badge bg-secondary-subtle text-secondary border">${usageCount}</span>
            </td>
            <td class="text-center py-2">${accessHtml}</td>
            <td class="text-end py-2 pe-3">
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn ${blockBtnCls} btn-toggle-block-tag"
                            data-id="${escapeHtml(item.id)}" data-access="${available ? "1" : "0"}"
                            title="${blockTitle}" aria-label="${blockTitle}">
                        <i class="bi ${blockIcon}" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn-ghost-secondary btn-edit-tag-val"
                            data-id="${escapeHtml(item.id)}" title="${editTitle}" aria-label="${editTitle}">
                        <i class="bi bi-pencil" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn-ghost-danger btn-delete-tag-val"
                            data-id="${escapeHtml(item.id)}" title="${delTitle}" aria-label="${delTitle}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </div>
            </td>`;
    }

    function updateModalPreview() {
        const label = byId("tag-modal-label")?.value.trim() || "VIP";
        const color = byId("tag-modal-color")?.value || "azure";
        const badge = byId("tag-modal-preview-badge");
        const text = byId("tag-modal-preview-text");
        if (badge) {
            badge.className = `badge ${resolveBadgeColorClass(color)} border fs-5 px-3 py-2 `
                + "d-inline-flex align-items-center gap-2";
        }
        if (text) {
            text.textContent = label;
        }
    }

    function setElField(id, prop, val) {
        const el = byId(id);
        if (el) {
            el[prop] = val;
        }
    }

    function populateTagModalForm(item) {
        byId("modal-tag-error-alert")?.classList.add("d-none");
        setElField("modal-tag-val-title", "textContent", item ? __t("Edit tag") : __t("Add new tag"));
        setElField("tag-modal-label", "value", item?.label || "");
        setElField("tag-modal-color", "value", item?.color || "azure");
        setElField("tag-modal-access", "checked", item ? isAvailableTag(item) : true);
        const valIn = byId("tag-modal-value");
        if (valIn) {
            valIn.value = item?.value || "";
            valIn.dataset.autoSlug = item ? "0" : "1";
        }
        updateModalPreview();
    }

    globalThis.AmmonlyTagsRenderers = {
        escapeHtml,
        slugifyTagCode,
        resolveBadgeColorClass,
        isAvailableTag,
        buildTagRowHtml,
        updateModalPreview,
        populateTagModalForm,
    };
})();
