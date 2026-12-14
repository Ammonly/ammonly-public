/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-timeline-and-cadence.js
 * @description Powers Live Record Timeline (`[data-timeline-widget="1"]`) with `@mention`
 *              autocomplete, quick note submission, client/server stream filtering, and
 *              the GTD Task Cadence "Complete & Schedule Next Step (+1d/+3d/+7d/+30d)" flow.
 * @module Engine/Record/TimelineAndCadence
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const mountedWidgets = new WeakSet();

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function prefixUrl(path) {
        const prefix = globalThis.AmmonlyUtils?.resolveBasePath?.() || document.body?.dataset?.basePath || "";
        return prefix && !path.startsWith(prefix + "/") ? `${prefix}${path}` : path;
    }

    function renderEntryHtml(item) {
        const color = escapeHtml(item.badge_color || "secondary");
        const icon = escapeHtml(item.icon || "bi-dot");
        const type = escapeHtml(item.type || "note");
        const title = escapeHtml(item.title || "Activity");
        const author = escapeHtml(item.author_name || "System");
        const when = escapeHtml(item.occurred_at || "");
        const summary = escapeHtml(item.summary || "");
        return `<div class="d-flex align-items-start gap-2 mb-2 pb-2 border-bottom" data-timeline-item-type="${type}">`
            + `<span class="avatar avatar-xs bg-${color}-lt text-${color} rounded-circle flex-shrink-0">`
            + `<i class="bi ${icon}" aria-hidden="true"></i></span>`
            + `<div class="flex-grow-1 min-w-0">`
            + `<div class="d-flex align-items-center justify-content-between small text-secondary">`
            + `<span class="fw-semibold text-body text-truncate">${title} · ${author}</span>`
            + `<span class="ms-2 flex-shrink-0">${when}</span></div>`
            + `<div class="small text-body mt-1 text-break">${summary}</div>`
            + `</div></div>`;
    }

    async function reloadTimelineStream(widgetEl, typeFilter = "all") {
        const mod = encodeURIComponent(widgetEl.dataset?.module || "");
        const id = encodeURIComponent(widgetEl.dataset?.recordId || "");
        const feedEl = widgetEl.querySelector?.('[data-timeline-role="feed"]');
        if (!mod || !id || !feedEl) { return; }
        const url = prefixUrl(`/api/v1/engine/${mod}/${id}/activity-stream?type=${encodeURIComponent(typeFilter)}`);
        const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
        const json = await res.json().catch(() => ({}));
        const entries = Array.isArray(json?.data?.entries) ? json.data.entries : [];
        feedEl.innerHTML = entries.length > 0
            ? entries.map(renderEntryHtml).join("")
            : `<div class="text-secondary small text-center py-3">${escapeHtml(__t("No activity logged yet."))}</div>`;
    }

    async function postQuickNote(widgetEl) {
        const inputEl = widgetEl.querySelector?.('[data-timeline-role="note-input"]');
        const content = (inputEl?.value || "").trim();
        const mod = encodeURIComponent(widgetEl.dataset?.module || "");
        const id = encodeURIComponent(widgetEl.dataset?.recordId || "");
        if (!content || !mod || !id) { return false; }

        const res = await globalThis.AmmonlyApiClient.raw(prefixUrl(`/api/v1/engine/${mod}/${id}/quick-note`), {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: JSON.stringify({ content, target_url: globalThis.location?.pathname || null }),
        });
        if (!res.ok) { return false; }
        inputEl.value = "";
        widgetEl.querySelector?.('[data-timeline-role="mention-dropdown"]')?.classList.add("d-none");
        await reloadTimelineStream(widgetEl, "all");
        return true;
    }

    async function handleMentionAutocomplete(widgetEl, inputEl) {
        const dropdown = widgetEl.querySelector?.('[data-timeline-role="mention-dropdown"]');
        if (!dropdown) { return; }
        const match = /(?:^|\s)@([\w.-]{1,32})$/.exec(String(inputEl.value || ""));
        if (!match) {
            dropdown.classList.add("d-none");
            return;
        }
        const mod = encodeURIComponent(widgetEl.dataset?.module || "");
        const id = encodeURIComponent(widgetEl.dataset?.recordId || "1");
        const url = prefixUrl(
            `/api/v1/engine/${mod}/${id}/activity-stream?autocomplete_mention=${encodeURIComponent(match[1])}`
        );
        const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
        const json = await res.json().catch(() => ({}));
        const users = Array.isArray(json?.data?.users) ? json.data.users : [];
        if (users.length === 0) {
            dropdown.classList.add("d-none");
            return;
        }
        dropdown.classList.remove("d-none");
        dropdown.innerHTML = users.map((u) =>
            `<button type="button" class="list-group-item list-group-item-action py-1 px-2 small js-mention-pick" `
            + `data-username="${escapeHtml(u.username)}">`
            + `<strong>@${escapeHtml(u.username)}</strong> · ${escapeHtml(u.display_name)}</button>`
        ).join("");
        dropdown.querySelectorAll?.(".js-mention-pick").forEach((btn) => {
            btn.addEventListener("click", () => {
                inputEl.value = String(inputEl.value).replace(/@([a-zA-Z0-9._-]{1,32})$/, `@${btn.dataset.username} `);
                dropdown.classList.add("d-none");
                inputEl.focus?.();
            });
        });
    }

    async function completeCalendarAndScheduleFollowup(eventId, options = {}) {
        const url = prefixUrl(`/api/v1/engine/calendar/${encodeURIComponent(eventId)}/complete-and-followup`);
        const res = await globalThis.AmmonlyApiClient.raw(url, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: JSON.stringify(options),
        });
        return res.json().catch(() => ({ success: false }));
    }

    function mountTimelineWidget(widgetEl) {
        if (!widgetEl || mountedWidgets.has(widgetEl)) { return; }
        mountedWidgets.add(widgetEl);
        const inputEl = widgetEl.querySelector?.('[data-timeline-role="note-input"]');
        widgetEl.querySelector?.('[data-timeline-role="note-submit"]')?.addEventListener("click", () => {
            postQuickNote(widgetEl);
        });
        inputEl?.addEventListener("input", () => handleMentionAutocomplete(widgetEl, inputEl));
        inputEl?.addEventListener("keydown", (e) => {
            if (e.key === "Enter") { e.preventDefault(); postQuickNote(widgetEl); }
        });
        widgetEl.querySelectorAll?.("[data-timeline-filter]").forEach((btn) => {
            btn.addEventListener("click", () => {
                widgetEl.querySelectorAll?.("[data-timeline-filter]").forEach((b) => {
                    b.classList.toggle("active", b === btn);
                });
                reloadTimelineStream(widgetEl, btn.dataset?.timelineFilter || "all");
            });
        });
    }

    function mountAll(root = document) {
        root.querySelectorAll?.('[data-timeline-widget="1"]').forEach(mountTimelineWidget);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => mountAll(document));
    } else {
        mountAll(document);
    }

    globalThis.AmmonlyRecordTimeline = {
        mountTimelineWidget,
        mountAll,
        postQuickNote,
        completeCalendarAndScheduleFollowup,
    };
})();
