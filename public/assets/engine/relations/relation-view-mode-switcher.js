/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file relation-view-mode-switcher.js
 * @description Switches any `1:M` or `M:M` Relation Tab on a Record Detail page between
 *              `Table | Kanban | Calendar`, mounting `AmmonlyKanbanEngine` or `AmmonlyCalendarEngine`
 *              scoped to `parent_module` + `parent_record_id` and restoring selection from `sessionStorage`.
 * @module Engine/Relations/ViewModeSwitcher
 */
(() => {
    const PREF_PREFIX = "ammonly_rel_view_mode_v1_";
    let bound = false;

    function escapeAttr(val) {
        return String(val || "").replaceAll(/[^a-zA-Z0-9_-]/g, "");
    }

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function resolvePrefixedEndpoint(path, surfaceRoot) {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(path);
        }
        const rawBase = surfaceRoot?.dataset?.basePath
            || document.body?.dataset?.basePath
            || "";
        let base = String(rawBase);
        while (base.endsWith("/")) base = base.slice(0, -1);
        if (!base || path.startsWith(base + "/")) {
            return path;
        }
        return base + path;
    }

    function buildKanbanOutletMarkup(targetMod, parentMod, parentId, surfaceRoot) {
        const tMod = escapeAttr(targetMod);
        const pMod = escapeAttr(parentMod);
        const pId = escapeAttr(parentId);
        const relField = escapeAttr(surfaceRoot?.dataset?.relationField || "");
        const relFieldAttr = relField ? ` data-relation-field="${relField}"` : "";
        const safeApiUrl = escapeHtml(resolvePrefixedEndpoint(`/api/v1/engine/${tMod}/kanban`, surfaceRoot));
        return `<div class="card border-secondary-subtle shadow-none" data-kanban-engine="1" `
            + `data-module="${tMod}" data-parent-module="${pMod}" data-parent-record-id="${pId}"`
            + `${relFieldAttr} data-density="tab" data-api-endpoint="${safeApiUrl}">`
            + `<div class="card-header py-1 px-2 bg-body-tertiary d-flex align-items-center justify-content-between">`
            + `<span class="badge bg-primary-subtle text-primary"><span data-kanban-role="total-count">0</span></span>`
            + `<button type="button" class="btn btn-icon btn-sm btn-ghost-secondary" data-kanban-role="refresh" `
            + `aria-label="Refresh"><i class="bi bi-arrow-clockwise"></i></button></div>`
            + `<div class="card-body p-2 overflow-x-auto" data-kanban-role="viewport">`
            + `<div class="d-none" data-kanban-role="loader"></div>`
            + `<div class="d-flex gap-2 align-items-start" data-kanban-role="columns"></div>`
            + `<div class="d-flex gap-2 flex-wrap mt-2 d-none" data-kanban-role="dock-zones"></div>`
            + `</div>`
            + `<div class="d-none border-top p-2" data-kanban-role="reason-modal"></div>`
            + `<div class="d-none border-top p-2" data-kanban-role="quick-peek"></div>`
            + `<span class="visually-hidden" data-kanban-role="live-announcer" aria-live="polite"></span>`
            + `</div>`;
    }

    function buildCalendarOutletMarkup(targetMod, parentMod, parentId, surfaceRoot) {
        const tMod = escapeAttr(targetMod);
        const pMod = escapeAttr(parentMod);
        const pId = escapeAttr(parentId);
        const relField = escapeAttr(surfaceRoot?.dataset?.relationField || "");
        const relFieldAttr = relField ? ` data-relation-field="${relField}"` : "";
        return `<div class="card border-secondary-subtle shadow-none" data-calendar-engine="1" `
            + `data-target-module="${tMod}" data-parent-module="${pMod}" data-parent-record-id="${pId}"`
            + `${relFieldAttr} data-density="tab">`
            + `<div class="card-header py-1 px-2 bg-body-tertiary d-flex align-items-center justify-content-between">`
            + `<span class="small fw-semibold" data-calendar-role="period-label"></span>`
            + `<div class="btn-group btn-group-sm">`
            + `<button type="button" class="btn btn-outline-secondary btn-icon" data-calendar-role="prev" `
            + `aria-label="Previous"><i class="bi bi-chevron-left"></i></button>`
            + `<button type="button" class="btn btn-outline-secondary" data-calendar-role="today">Today</button>`
            + `<button type="button" class="btn btn-outline-secondary btn-icon" data-calendar-role="next" `
            + `aria-label="Next"><i class="bi bi-chevron-right"></i></button>`
            + `</div></div>`
            + `<div class="card-body p-2" data-calendar-role="body"></div></div>`;
    }

    function mountDynamicOutlet(surfaceRoot, validMode, targetMod, parentMod, parentId) {
        if (validMode === "kanban") {
            const kbOutlet = surfaceRoot.querySelector?.('[data-rel-view-outlet="kanban"]');
            if (kbOutlet && !kbOutlet.querySelector?.('[data-kanban-engine="1"]')) {
                kbOutlet.innerHTML = buildKanbanOutletMarkup(targetMod, parentMod, parentId, surfaceRoot);
            }
            const kbRoot = kbOutlet?.querySelector?.('[data-kanban-engine="1"]');
            if (kbRoot) { globalThis.AmmonlyKanbanEngine?.mount?.(kbRoot); }
            return;
        }
        if (validMode === "calendar") {
            const calOutlet = surfaceRoot.querySelector?.('[data-rel-view-outlet="calendar"]');
            if (calOutlet && !calOutlet.querySelector?.('[data-calendar-engine="1"]')) {
                calOutlet.innerHTML = buildCalendarOutletMarkup(targetMod, parentMod, parentId, surfaceRoot);
            }
            const calRoot = calOutlet?.querySelector?.('[data-calendar-engine="1"]');
            if (calRoot) { globalThis.AmmonlyCalendarEngine?.mount?.(calRoot); }
        }
    }

    function switchRelationMode(surfaceRoot, mode) {
        if (!surfaceRoot) { return; }
        const validMode = ["table", "kanban", "calendar"].includes(mode) ? mode : "table";
        const targetMod = surfaceRoot.dataset?.targetModule || "";
        const parentMod = surfaceRoot.dataset?.parentModule || "";
        const parentId = surfaceRoot.dataset?.parentRecordId || "";

        surfaceRoot.querySelectorAll?.(".js-rel-view-mode-btn").forEach((btn) => {
            btn.classList.toggle("active", btn.dataset?.relMode === validMode);
        });
        surfaceRoot.querySelectorAll?.("[data-rel-view-outlet]").forEach((outlet) => {
            outlet.classList.toggle("d-none", outlet.dataset?.relViewOutlet !== validMode);
        });

        try {
            globalThis.sessionStorage?.setItem(`${PREF_PREFIX}${parentMod}_${targetMod}`, validMode);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        mountDynamicOutlet(surfaceRoot, validMode, targetMod, parentMod, parentId);
    }

    function restoreSavedModes(scopeRoot = document) {
        const roots = scopeRoot?.querySelectorAll?.(".js-relation-surface-root") || [];
        roots.forEach((root) => {
            const parentMod = root.dataset?.parentModule || "";
            const targetMod = root.dataset?.targetModule || "";
            if (!parentMod || !targetMod) { return; }
            let saved = null;
            try {
                saved = globalThis.sessionStorage?.getItem(`${PREF_PREFIX}${parentMod}_${targetMod}`) || null;
            } catch {
                saved = null;
            }
            if (saved !== "kanban" && saved !== "calendar") { return; }
            const hasModeBtn = Boolean(root.querySelector?.(`.js-rel-view-mode-btn[data-rel-mode="${saved}"]`));
            if (hasModeBtn) {
                switchRelationMode(root, saved);
            }
        });
    }

    function bindEvents() {
        if (bound) { return; }
        bound = true;
        document.addEventListener("click", (evt) => {
            const btn = evt.target?.closest?.(".js-rel-view-mode-btn");
            if (!btn) { return; }
            evt.preventDefault();
            const root = btn.closest?.(".js-relation-surface-root");
            switchRelationMode(root, btn.dataset?.relMode || "table");
        });
        document.addEventListener("DOMContentLoaded", () => restoreSavedModes(document));
        document.addEventListener("htmx:afterSwap", (evt) => restoreSavedModes(evt?.detail?.elt || document));
    }

    bindEvents();
    if (document.readyState !== "loading") {
        restoreSavedModes(document);
    }
    globalThis.AmmonlyRelationViewSwitcher = { switchRelationMode, restoreSavedModes };
})();
