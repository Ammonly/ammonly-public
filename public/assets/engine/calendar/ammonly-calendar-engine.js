/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ammonly-calendar-engine.js
 * @description Composable multi-instance Calendar Engine (`AmmonlyCalendarEngine.mount(rootEl, scope)`):
 *              - Zero global DOM IDs (all selectors scoped to `rootEl` via `[data-calendar-role="..."]`)
 *              - Renders any module possessing date/datetime columns (`calendar`, `opportunities`, `orders`,
 *                `contracts`, `projects`, `project_tasks`, `tickets`) via `/api/v1/engine/{module}/calendar-events`
 *              - Supports `parent_module` + `parent_record_id` scoping for Relation Tabs, Record Views, and Widgets
 * @module Engine/CalendarEngine
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const instances = new WeakMap();

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function sanitizeHref(url) {
        const raw = typeof url === "string" ? url.trim() : "";
        if (raw.startsWith("/") && !raw.startsWith("//")) {
            const prefix = globalThis.AmmonlyUtils?.resolveBasePath?.() || document.body?.dataset?.basePath || "";
            return prefix && !raw.startsWith(prefix + "/") ? `${prefix}${raw}` : raw;
        }
        return "#";
    }

    function formatMonthBounds(year, monthZeroBased) {
        const pad = (n) => String(n).padStart(2, "0");
        const lastDay = new Date(year, monthZeroBased + 1, 0).getDate();
        const m = pad(monthZeroBased + 1);
        return {
            start: `${year}-${m}-01 00:00:00`,
            end: `${year}-${m}-${pad(lastDay)} 23:59:59`,
            label: `${year}-${m}`,
        };
    }

    function buildEventsEndpoint(state, bounds) {
        const prefix = globalThis.AmmonlyUtils?.resolveBasePath?.() || document.body?.dataset?.basePath || "";
        const base = `${prefix}/api/v1/engine/${encodeURIComponent(state.targetModule)}/calendar-events`;
        const params = new URLSearchParams({ start: bounds.start, end: bounds.end });
        if (state.parentModule && state.parentRecordId) {
            params.set("parent_module", state.parentModule);
            params.set("parent_record_id", String(state.parentRecordId));
        }
        if (state.dateStartField) { params.set("date_start_field", state.dateStartField); }
        if (state.dateEndField) { params.set("date_end_field", state.dateEndField); }
        return `${base}?${params.toString()}`;
    }

    function renderEventsAgenda(bodyEl, events) {
        if (!Array.isArray(events) || events.length === 0) {
            bodyEl.innerHTML = `<div class="text-center text-secondary py-4 small">`
                + `<i class="bi bi-calendar-x fs-2 d-block mb-1 opacity-50"></i>`
                + `${escapeHtml(__t("No scheduled items in this period"))}</div>`;
            return;
        }
        const grouped = new Map();
        events.forEach((ev) => {
            const day = String(ev.start || ev.start_date || "").substring(0, 10) || "Unscheduled";
            if (!grouped.has(day)) { grouped.set(day, []); }
            grouped.get(day).push(ev);
        });

        const sections = [];
        for (const [day, items] of grouped.entries()) {
            const rows = items.map((ev) => {
                const title = ev.title || ev.subject || `#${ev.id || ""}`;
                const modSlug = encodeURIComponent(ev.module || bodyEl.dataset?.targetModule || "item");
                const fallbackPath = `/${modSlug}/${encodeURIComponent(ev.id || "")}`;
                const href = sanitizeHref(ev.url || fallbackPath);
                const timePart = String(ev.start || "").substring(11, 16);
                const rowCls = "list-group-item list-group-item-action py-2 px-3 "
                    + "d-flex align-items-center justify-content-between gap-2";
                return `<a href="${escapeHtml(href)}" class="${rowCls}">`
                    + `<span class="fw-medium text-truncate">${escapeHtml(title)}</span>`
                    + `<span class="badge bg-primary-subtle text-primary">${escapeHtml(timePart || day)}</span>`
                    + `</a>`;
            }).join("");
            sections.push(
                `<div class="mb-2">`
                + `<div class="small fw-semibold text-secondary px-1 mb-1">${escapeHtml(day)}</div>`
                + `<div class="list-group list-group-flush border rounded">${rows}</div>`
                + `</div>`
            );
        }
        bodyEl.innerHTML = sections.join("");
    }

    async function refreshCalendar(state) {
        const bodyEl = state.root.querySelector?.('[data-calendar-role="body"]');
        const labelEl = state.root.querySelector?.('[data-calendar-role="period-label"]');
        const countEl = state.root.querySelector?.('[data-calendar-role="event-count"]');
        if (!bodyEl) { return; }

        const bounds = formatMonthBounds(state.year, state.month);
        if (labelEl) { labelEl.textContent = bounds.label; }

        try {
            const res = await globalThis.AmmonlyApiClient.raw(buildEventsEndpoint(state, bounds), {
                headers: { "Accept": "application/json" },
            });
            const json = await res.json().catch(() => ({}));
            let rawList = [];
            if (Array.isArray(json?.data)) {
                rawList = json.data;
            } else if (Array.isArray(json)) {
                rawList = json;
            }
            if (countEl) { countEl.textContent = String(rawList.length); }
            renderEventsAgenda(bodyEl, rawList);
        } catch (err) {
            bodyEl.innerHTML = `<div class="alert alert-danger m-2 small">${escapeHtml(err.message || "Error")}</div>`;
        }
    }

    function bindToolbar(state) {
        const root = state.root;
        root.querySelector?.('[data-calendar-role="prev"]')?.addEventListener("click", () => {
            state.month -= 1;
            if (state.month < 0) { state.month = 11; state.year -= 1; }
            refreshCalendar(state);
        });
        root.querySelector?.('[data-calendar-role="next"]')?.addEventListener("click", () => {
            state.month += 1;
            if (state.month > 11) { state.month = 0; state.year += 1; }
            refreshCalendar(state);
        });
        root.querySelector?.('[data-calendar-role="today"]')?.addEventListener("click", () => {
            const now = new Date();
            state.year = now.getFullYear();
            state.month = now.getMonth();
            refreshCalendar(state);
        });
        root.querySelector?.('[data-calendar-role="refresh"]')?.addEventListener("click", () => refreshCalendar(state));
    }

    async function mount(rootEl, scopeOverrides = {}) {
        if (!rootEl) { return null; }
        const existing = instances.get(rootEl);
        if (existing) {
            Object.assign(existing, scopeOverrides);
            await refreshCalendar(existing);
            return existing;
        }
        const targetMod = scopeOverrides.targetModule || rootEl.dataset?.targetModule || rootEl.dataset?.module || "";
        if (!targetMod) { return null; }
        const now = new Date();
        const state = {
            root: rootEl,
            targetModule: targetMod,
            parentModule: scopeOverrides.parentModule ?? (rootEl.dataset?.parentModule || null),
            parentRecordId: scopeOverrides.parentRecordId ?? (rootEl.dataset?.parentRecordId || null),
            dateStartField: scopeOverrides.dateStartField || rootEl.dataset?.dateStartField || null,
            dateEndField: scopeOverrides.dateEndField || rootEl.dataset?.dateEndField || null,
            density: scopeOverrides.density || rootEl.dataset?.density || "full",
            year: scopeOverrides.year ?? now.getFullYear(),
            month: scopeOverrides.month ?? now.getMonth(),
        };
        instances.set(rootEl, state);
        bindToolbar(state);
        await refreshCalendar(state);
        return state;
    }

    function mountAll(scopeRoot = document) {
        scopeRoot.querySelectorAll?.('[data-calendar-engine="1"]').forEach((el) => {
            if (!el.classList?.contains("d-none")) { mount(el); }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => mountAll(document));
    } else {
        mountAll(document);
    }
    document.addEventListener?.("htmx:afterSwap", (e) => mountAll(e?.detail?.target || e?.target || document));
    document.addEventListener?.("amm:surfaceSwapped", () => mountAll(document));

    globalThis.AmmonlyCalendarEngine = {
        mount,
        mountAll,
        refresh: (el) => instances.get(el) && refreshCalendar(instances.get(el)),
    };
})();
