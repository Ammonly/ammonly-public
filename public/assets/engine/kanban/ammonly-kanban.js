/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ammonly-kanban.js
 * @description Multi-instance Composable Kanban Engine (`AmmonlyKanbanEngine.mount(rootEl, scope)`).
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const dom = globalThis.AmmonlyDom;
    const STORAGE_KEY_PREFIX = "ammonly_kanban_collapsed_";
    const instances = new WeakMap();
    let instanceSeq = 0;

    const escapeHtml = (val) => {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        const box = { innerHTML: "" };
        dom.setChildren(box, [String(val ?? "")]);
        return box.innerHTML;
    };
    const prefixPath = (rawPath) => {
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(rawPath);
        let base = String(document.body?.dataset?.basePath || "");
        while (base.endsWith("/")) base = base.slice(0, -1);
        return (rawPath.startsWith("/") && base && !rawPath.startsWith(`${base}/`)) ? `${base}${rawPath}` : rawPath;
    };
    const getCsrfToken = () => (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "")
        || document.querySelector('input[name="_csrf"]')?.value || "";
    const getCollapsedSet = (storageKey) => {
        try {
            const raw = globalThis.localStorage?.getItem(storageKey);
            return raw ? new Set(JSON.parse(raw)) : new Set();
        } catch { return new Set(); }
    };
    const saveCollapsedSet = (storageKey, set) => {
        try { globalThis.localStorage?.setItem(storageKey, JSON.stringify([...set])); }
        catch (err) { globalThis.AmmonlyDebug?.(err); }
    };
    const resolveKanbanRoot = (el) => {
        if (!el) { return null; }
        if (el.matches?.("[data-kanban-engine]")) { return el; }
        return el.closest?.("[data-kanban-engine]") || el;
    };

    function formatColumnSumPill(col) {
        const sum = Number(col.sum_amount || 0);
        if (sum <= 0) { return ""; }
        const curr = col.currency ? ` ${escapeHtml(col.currency)}` : "";
        const weighted = Number(col.sum_weighted_amount || 0);
        const wLabel = weighted > 0 && weighted !== sum ? ` (${escapeHtml(weighted.toLocaleString("en-US"))} w.)` : "";
        return `<div class="small text-secondary px-2 pt-1 text-truncate" data-kanban-role="col-sum">`
            + `${escapeHtml(sum.toLocaleString("en-US"))}${curr}${wLabel}</div>`;
    }

    function buildScopeUrl(baseUrl, state) {
        const params = new URLSearchParams();
        if (state.parentModule && state.parentRecordId) {
            params.set("parent_module", state.parentModule);
            params.set("parent_record_id", String(state.parentRecordId));
        }
        for (const [k, v] of [
            ["relation_field", state.relationField], ["group_by", state.groupBy], ["density", state.density],
            ["pipeline_type", state.pipelineType], ["currency", state.currency], ["column_key", state.columnKey],
        ]) { if (v) { params.set(k, String(v)); } }
        if (state.columnOffset !== undefined && state.columnOffset !== null) {
            params.set("column_offset", String(state.columnOffset));
        }
        const qs = params.toString();
        if (!qs) { return baseUrl; }
        const sep = baseUrl.includes("?") ? "&" : "?";
        return `${baseUrl}${sep}${qs}`;
    }

    function announce(state, message) {
        const liveEl = state.root.querySelector?.('[data-kanban-role="live-announcer"]');
        if (liveEl) { liveEl.textContent = message; }
    }

    function appendItemsToColumnBody(state, bodyEl, items) {
        if (!bodyEl || !Array.isArray(items)) { return; }
        items.forEach((it) => {
            const recId = String(it?.id ?? "");
            const escId = globalThis.CSS?.escape ? globalThis.CSS.escape(recId) : recId;
            if (recId && bodyEl.querySelector?.(`.ammonly-kanban-card[data-id="${escId}"]`)) { return; }
            const card = globalThis.AmmonlyKanbanCard?.createCardElement(state.module, it);
            if (card) { bodyEl.appendChild(card); }
        });
    }

    function createColumnElement(state, col) {
        const isCollapsed = state.collapsed.has(col.key);
        const colEl = document.createElement("div");
        colEl.className = `ammonly-kanban-column ${isCollapsed ? "ammonly-kanban-column--collapsed" : ""}`;
        colEl.dataset.statusKey = col.key;
        colEl.dataset.module = state.module;
        const color = escapeHtml(col.badge_color || "secondary");
        const icon = escapeHtml(col.icon_class || "bi bi-kanban");
        const loadMoreHtml = col.has_more
            ? `<button type="button" class="btn btn-sm btn-ghost-secondary w-100 mt-1 js-kanban-load-more" `
                + `data-col-key="${escapeHtml(col.key)}" data-next-offset="${Number(col.next_offset || 25)}">`
                + `${escapeHtml(__t("Load more"))}</button>`
            : "";
        const hint = escapeHtml(col.stage_hint || col.label);
        dom.setSanitizedHtml(colEl, `<div class="ammonly-kanban-column__header" title="${hint}">`
            + `<div class="ammonly-kanban-column__header-expanded align-items-center justify-content-between">`
            + `<div class="d-flex align-items-center gap-2 min-w-0"><i class="${icon} text-${color} flex-shrink-0"></i>`
            + `<span class="fw-semibold small text-truncate">${escapeHtml(col.label)}</span></div>`
            + `<div class="d-flex align-items-center gap-1 flex-shrink-0 ms-2">`
            + `<span class="badge bg-${color}-subtle text-${color} rounded-pill" `
            + `data-kanban-col-count="${escapeHtml(col.key)}">${Number(col.count || 0)}</span>`
            + `<button type="button" class="btn btn-sm btn-icon btn-ghost-secondary ammonly-kanban-col-collapse-btn" `
            + `aria-label="${escapeHtml(__t("Collapse column"))}" title="${escapeHtml(__t("Collapse column"))}">`
            + `<i class="bi bi-chevron-bar-left"></i></button></div></div>${formatColumnSumPill(col)}`
            + `<div class="ammonly-kanban-column__header-collapsed"><i class="${icon} text-${color} fs-4 my-1"></i>`
            + `<span class="badge bg-${color}-subtle text-${color} rounded-pill">${Number(col.count || 0)}</span>`
            + `<div class="ammonly-kanban-column__vertical-label text-${color}">${escapeHtml(col.label)}</div>`
            + `</div></div><div class="ammonly-kanban-column__body" data-module="${escapeHtml(state.module)}" `
            + `data-status-key="${escapeHtml(col.key)}"></div>${loadMoreHtml}`);

        const bodyEl = colEl.querySelector(".ammonly-kanban-column__body");
        const items = Array.isArray(col.items) ? col.items : [];
        if (items.length > 0) { appendItemsToColumnBody(state, bodyEl, items); }
        else if (globalThis.AmmonlyKanbanCard?.createEmptyPlaceholder) {
            bodyEl?.appendChild(globalThis.AmmonlyKanbanCard.createEmptyPlaceholder());
        }

        colEl.addEventListener("click", (evt) => {
            if (evt.target?.closest?.(".js-kanban-load-more")) { return; }
            if (colEl.classList.contains("ammonly-kanban-column--collapsed")) {
                colEl.classList.remove("ammonly-kanban-column--collapsed"); state.collapsed.delete(col.key);
                saveCollapsedSet(state.storageKey, state.collapsed);
            } else if (evt.target?.closest?.(".ammonly-kanban-col-collapse-btn")) {
                evt.stopPropagation(); colEl.classList.add("ammonly-kanban-column--collapsed");
                state.collapsed.add(col.key); saveCollapsedSet(state.storageKey, state.collapsed);
            }
        });
        attachSortable(state, bodyEl);
        return colEl;
    }

    function renderDockZones(state, dockColumns) {
        const dockRoot = state.root.querySelector?.('[data-kanban-role="dock-zones"]');
        if (!dockRoot) { return; }
        dom.clear(dockRoot);
        if (!Array.isArray(dockColumns) || dockColumns.length === 0) { dockRoot.classList.add("d-none"); return; }
        dockRoot.classList.remove("d-none");
        dockColumns.forEach((dock) => {
            const color = escapeHtml(dock.badge_color || "secondary");
            const icon = escapeHtml(dock.icon_class || "bi bi-flag");
            const key = escapeHtml(dock.key);
            const zone = document.createElement("div");
            zone.className = `card border-${color} bg-${color}-lt flex-fill p-2 ammonly-kanban-dock-zone`;
            dom.setSanitizedHtml(zone, `<div class="d-flex align-items-center justify-content-between small `
                + `fw-semibold text-${color} mb-1"><span><i class="${icon} me-1"></i>${escapeHtml(dock.label)}</span>`
                + `<span class="badge bg-${color} text-white" data-kanban-col-count="${key}">`
                + `${Number(dock.count || 0)}</span></div>`
                + `<div class="ammonly-kanban-dock-dropzone min-h-32" data-status-key="${key}"></div>`);
            attachSortable(state, zone.querySelector(".ammonly-kanban-dock-dropzone"));
            dockRoot.appendChild(zone);
        });
    }

    function attachSortable(state, dropEl) {
        if (!dropEl || globalThis.Sortable === undefined) { return; }
        dropEl._ammonlySortable = new globalThis.Sortable(dropEl, {
            group: state.sortableGroup, animation: 180, ghostClass: "sortable-ghost",
            chosenClass: "sortable-chosen", emptyInsertThreshold: 12,
            onEnd: (evt) => executeCardMove(state, evt.item, evt.from, evt.to),
        });
    }
    function openReasonPrompt(state, gateData, retryFn, cancelFn) {
        const modalEl = state.root.querySelector?.('[data-kanban-role="reason-modal"]');
        if (!modalEl) { cancelFn(); return; }
        const opts = (gateData.reason_options || [])
            .map((o) => `<option value="${escapeHtml(o.value)}">${escapeHtml(o.label)}</option>`).join("");
        const p = gateData.stage?.followup_preset;
        const presetHtml = p?.subject
            ? `<div class="small text-secondary mt-2"><i class="bi bi-calendar-plus me-1"></i>`
                + `${escapeHtml(__t("Suggested follow-up"))}: <strong>${escapeHtml(p.subject)}</strong> `
                + `(+${Number(p.offset_days || 1)}d)</div>` : "";
        modalEl.classList.remove("d-none");
        dom.setSanitizedHtml(modalEl, `<div class="d-flex align-items-center justify-content-between flex-wrap gap-2">`
            + `<div class="fw-semibold small text-body">${escapeHtml(gateData.message || "Reason required")}</div>`
            + `<div class="d-flex align-items-center gap-2">`
            + `<select class="form-select form-select-sm js-kanban-reason-select">${opts}</select>`
            + `<button type="button" class="btn btn-sm btn-primary js-kanban-reason-confirm">`
            + `${escapeHtml(__t("Confirm"))}</button>`
            + `<button type="button" class="btn btn-sm btn-ghost-secondary js-kanban-reason-cancel">`
            + `${escapeHtml(__t("Cancel"))}</button></div></div>${presetHtml}`);
        modalEl.querySelector(".js-kanban-reason-confirm")?.addEventListener("click", () => {
            modalEl.classList.add("d-none"); retryFn(modalEl.querySelector(".js-kanban-reason-select")?.value || "");
        });
        modalEl.querySelector(".js-kanban-reason-cancel")?.addEventListener("click", () => {
            modalEl.classList.add("d-none"); cancelFn();
        });
    }
    async function executeCardMove(state, cardEl, fromBody, toBody, transitionReason = null) {
        const newStatus = toBody?.dataset?.statusKey || "";
        const oldStatus = fromBody?.dataset?.statusKey || cardEl?.dataset?.status || "";
        const recordId = cardEl?.dataset?.id || "";
        if (!newStatus || !recordId || newStatus === oldStatus) { return; }
        const url = prefixPath(
            `/api/v1/engine/${encodeURIComponent(state.module)}/${encodeURIComponent(recordId)}/kanban-move`
        );
        const payload = transitionReason
            ? { status: newStatus, transition_reason: transitionReason } : { status: newStatus };
        const headers = {
            "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": getCsrfToken(),
        };
        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method: "PATCH", headers, body: JSON.stringify(payload),
        });
        const json = await res.json().catch(() => ({}));
        if (res.status === 422 && json?.data?.requires_reason && !transitionReason) {
            openReasonPrompt(state, json.data, (r) => executeCardMove(state, cardEl, fromBody, toBody, r), () => {
                fromBody?.appendChild?.(cardEl);
            });
            return;
        }
        if (!res.ok) {
            fromBody?.appendChild?.(cardEl);
            const msg = globalThis.AmmonlyApiClient.extractError(json, __t("Stage transition blocked."));
            globalThis.showToast?.("danger", msg);
            return;
        }
        cardEl.dataset.status = newStatus;
        announce(state, `${__t("Moved record")} #${recordId} -> ${newStatus}`);
        await refreshBoard(state);
    }

    async function loadMoreForColumn(state, btnEl) {
        const colKey = btnEl.dataset?.colKey || "";
        const nextOffset = Number.parseInt(btnEl.dataset?.nextOffset || "25", 10) || 25;
        if (!colKey) { return; }
        btnEl.disabled = true;
        try {
            const url = buildScopeUrl(state.apiEndpoint, { ...state, columnKey: colKey, columnOffset: nextOffset });
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { "Accept": "application/json", "X-CSRF-Token": getCsrfToken() },
            });
            const json = res.ok ? await res.json() : null;
            const col = (json?.data?.columns || []).find((c) => c.key === colKey);
            const bodyEl = btnEl.closest?.(".ammonly-kanban-column")?.querySelector?.(".ammonly-kanban-column__body");
            if (col && bodyEl) {
                appendItemsToColumnBody(state, bodyEl, col.items || []);
                if (col.has_more) { btnEl.dataset.nextOffset = String(Number(col.next_offset || nextOffset + 25)); }
                else { btnEl.remove?.(); }
            }
        } finally { btnEl.disabled = false; }
    }

    function toggleCollapseAllColumns(state) {
        const colEls = [...(state.root.querySelectorAll?.(".ammonly-kanban-column") || [])];
        if (colEls.length === 0) { return; }
        const allCollapsed = colEls.every((el) => el.classList.contains("ammonly-kanban-column--collapsed"));
        colEls.forEach((el) => {
            const key = el.dataset?.statusKey || "";
            el.classList.toggle("ammonly-kanban-column--collapsed", !allCollapsed);
            if (key) { if (allCollapsed) { state.collapsed.delete(key); } else { state.collapsed.add(key); } }
        });
        saveCollapsedSet(state.storageKey, state.collapsed);
    }

    function openQuickPeek(state, recordId, detailUrl) {
        const peekEl = state.root.querySelector?.('[data-kanban-role="quick-peek"]');
        if (!peekEl) { return; }
        peekEl.classList.remove("d-none");
        dom.setSanitizedHtml(peekEl, `<div class="d-flex align-items-center justify-content-between">`
            + `<span class="fw-semibold small">#${escapeHtml(recordId)} · ${escapeHtml(state.module)}</span>`
            + `<div class="d-flex align-items-center gap-2">`
            + `<a href="${escapeHtml(detailUrl)}" class="btn btn-sm btn-outline-primary">`
            + `${escapeHtml(__t("Open Record"))}</a>`
            + `<button type="button" class="btn btn-sm btn-icon btn-ghost-secondary js-close-peek" aria-label="Close">`
            + `<i class="bi bi-x-lg"></i></button></div></div>`);
        peekEl.querySelector(".js-close-peek")?.addEventListener("click", () => peekEl.classList.add("d-none"));
    }

    function stepGrabbedCard(state, card, key) {
        const bodies = [...(state.root.querySelectorAll?.(".ammonly-kanban-column__body") || [])];
        const nextIdx = bodies.indexOf(card.parentElement) + (key === "ArrowRight" ? 1 : -1);
        if (bodies[nextIdx]) {
            state.pendingFrom = state.pendingFrom || card.parentElement;
            bodies[nextIdx].appendChild(card); card.focus?.();
        }
    }
    function commitGrabbedCard(state, card) {
        const fromBody = state.pendingFrom || card.parentElement;
        state.grabbedCard = null; state.pendingFrom = null;
        card.setAttribute?.("aria-grabbed", "false"); executeCardMove(state, card, fromBody, card.parentElement);
    }
    function handleKeyboardNavigation(state, evt) {
        const card = evt.target?.closest?.(".ammonly-kanban-card");
        if (!card) { return; }
        if (evt.key === " " && state.grabbedCard !== card) {
            evt.preventDefault(); state.grabbedCard = card; card.setAttribute?.("aria-grabbed", "true");
            announce(state, `${__t("Grabbed card")} #${card.dataset.id}`); return;
        }
        if (state.grabbedCard !== card) { return; }
        if (evt.key === "Escape") {
            state.grabbedCard = null; card.setAttribute?.("aria-grabbed", "false");
            announce(state, __t("Cancelled move"));
        } else if (evt.key === "ArrowRight" || evt.key === "ArrowLeft") {
            evt.preventDefault(); stepGrabbedCard(state, card, evt.key);
        } else if (evt.key === "Enter" || evt.key === " ") {
            evt.preventDefault(); commitGrabbedCard(state, card);
        }
    }

    async function refreshBoard(state) {
        const loader = state.root.querySelector?.('[data-kanban-role="loader"]');
        const colsEl = state.root.querySelector?.('[data-kanban-role="columns"]');
        if (!colsEl) { return; }
        loader?.classList.remove("d-none");
        try {
            const res = await globalThis.AmmonlyApiClient.raw(buildScopeUrl(state.apiEndpoint, state), {
                headers: { "Accept": "application/json", "X-CSRF-Token": getCsrfToken() },
            });
            if (!res.ok) { throw new Error(res.statusText || `HTTP ${res.status}`); }
            const data = (await res.json()).data || {};
            const totalEl = state.root.querySelector?.('[data-kanban-role="total-count"]');
            if (totalEl) { totalEl.textContent = String(data.total_cards || 0); }
            dom.clear(colsEl);
            (data.columns || []).forEach((col) => colsEl.appendChild(createColumnElement(state, col)));
            renderDockZones(state, data.dock_columns || []);
        } catch (err) {
            dom.emptyState(colsEl, { variant: "danger", message: err.message || "Error", className: "w-100 m-2" });
        } finally { loader?.classList.add("d-none"); }
    }

    function bindInstanceToolbar(state) {
        const root = state.root;
        const on = (role, fn) => root.querySelector?.(`[data-kanban-role="${role}"]`)?.addEventListener("click", fn);
        root.querySelector?.('[data-kanban-role="search"]')?.addEventListener("input", (e) => {
            globalThis.AmmonlyKanbanCard?.filterCardsByQuery(root, e.target.value);
        });
        on("refresh", () => refreshBoard(state)); on("collapse-all", () => toggleCollapseAllColumns(state));
        on("scroll-left", () => root.querySelector?.('[data-kanban-role="viewport"]')?.scrollBy?.({ left: -320 }));
        on("scroll-right", () => root.querySelector?.('[data-kanban-role="viewport"]')?.scrollBy?.({ left: 320 }));
        root.addEventListener?.("click", (evt) => {
            const loadBtn = evt.target?.closest?.(".js-kanban-load-more");
            if (loadBtn) { evt.preventDefault(); loadMoreForColumn(state, loadBtn); return; }
            const peekBtn = evt.target?.closest?.(".js-kanban-quick-peek");
            if (peekBtn) {
                evt.preventDefault();
                openQuickPeek(state, peekBtn.dataset.recordId || "", peekBtn.dataset.detailUrl || "#");
            }
        });
        root.addEventListener?.("keydown", (evt) => handleKeyboardNavigation(state, evt));
    }

    function buildKanbanState(rootEl, mod, scopeOverrides) {
        instanceSeq += 1;
        const ds = rootEl.dataset || {};
        const rawApi = scopeOverrides.apiEndpoint || ds.apiEndpoint || `/api/v1/engine/${mod}/kanban`;
        const apiEndpoint = prefixPath(rawApi);
        const density = scopeOverrides.density || ds.density || "full";
        const storageKey = `${STORAGE_KEY_PREFIX}${mod}_${density}`;
        return {
            id: instanceSeq, root: rootEl, module: mod, density, apiEndpoint, storageKey,
            parentModule: scopeOverrides.parentModule ?? (ds.parentModule || null),
            parentRecordId: scopeOverrides.parentRecordId ?? (ds.parentRecordId || null),
            relationField: scopeOverrides.relationField ?? (ds.relationField || null),
            groupBy: scopeOverrides.groupBy ?? (ds.groupBy || null),
            pipelineType: scopeOverrides.pipelineType || null, currency: scopeOverrides.currency || null,
            sortableGroup: `ammonly-kb-${mod}-${instanceSeq}`,
            collapsed: getCollapsedSet(storageKey), grabbedCard: null, pendingFrom: null,
        };
    }

    async function mount(el, scopeOverrides = {}) {
        const rootEl = resolveKanbanRoot(el);
        const existing = rootEl ? instances.get(rootEl) : null;
        if (existing) { Object.assign(existing, scopeOverrides); await refreshBoard(existing); return existing; }
        const mod = scopeOverrides.targetModule || rootEl?.dataset?.module || rootEl?.dataset?.targetModule || "";
        if (!rootEl || !mod) { return null; }
        const state = buildKanbanState(rootEl, mod, scopeOverrides);
        instances.set(rootEl, state);
        bindInstanceToolbar(state);
        await refreshBoard(state);
        return state;
    }

    function mountAll(scopeRoot = document) {
        scopeRoot.querySelectorAll?.('[data-kanban-engine="1"]').forEach((el) => {
            if (!el.classList?.contains("d-none")) { mount(el); }
        });
    }
    if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", () => mountAll(document)); }
    else { mountAll(document); }
    document.addEventListener?.("htmx:afterSwap", (e) => mountAll(e?.detail?.target || e?.target || document));
    document.addEventListener?.("amm:surfaceSwapped", () => mountAll(document));
    const refreshInstance = (el) => {
        const rootEl = resolveKanbanRoot(el);
        return rootEl && instances.get(rootEl) && refreshBoard(instances.get(rootEl));
    };
    globalThis.AmmonlyKanbanEngine = { mount, mountAll, refresh: refreshInstance };
    globalThis.AmmonlyKanban = { initBoard: mount, mountAll };
})();
