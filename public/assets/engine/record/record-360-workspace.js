/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly 360° Record Workspace Controller.
 *
 * Powers Zone 1 collapsible All-Fields drawer, Zone 2 grouped portfolio tab pills & prefilled
 * quick-create modals, Zone 3 unified timeline source filters & quick-note submission, and
 * Zone 4 1-click task completion, including idempotent re-binding after lazy HTMX swaps.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundElements = new WeakSet();

    function markBound(el) {
        if (!el || typeof el !== "object") return false;
        if (boundElements.has(el) || el.dataset?.r360Bound === "1") {
            return false;
        }
        boundElements.add(el);
        if (el.dataset) {
            el.dataset.r360Bound = "1";
        }
        return true;
    }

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

    function prefixPath(rawPath, workspaceEl) {
        if (globalThis.AmmonlyUtils?.prefixPath) {
            return globalThis.AmmonlyUtils.prefixPath(rawPath);
        }
        const base = workspaceEl?.dataset?.basePath || "";
        return base && !rawPath.startsWith(base + "/") ? `${base}${rawPath}` : rawPath;
    }

    function bindAllFieldsDrawer(workspaceEl) {
        const recordId = workspaceEl.dataset?.recordId || "";
        const toggleBtn = workspaceEl.querySelector?.('[data-r360-action="toggle-all-fields"]');
        const drawer = document.getElementById(`r360-all-fields-drawer-${recordId}`);
        if (!toggleBtn || !drawer || !markBound(toggleBtn)) return;

        toggleBtn.addEventListener("click", () => {
            const willOpen = drawer.classList.contains("d-none");
            drawer.classList.toggle("d-none", !willOpen);
            toggleBtn.classList.toggle("active", willOpen);
            toggleBtn.setAttribute("aria-expanded", willOpen ? "true" : "false");
        });
    }

    function bindPortfolioTabs(workspaceEl) {
        workspaceEl.querySelectorAll?.(".engine-r360-portfolio-card").forEach((card) => {
            if (!markBound(card)) return;
            const buttons = card.querySelectorAll?.("[data-r360-tab-target]") || [];
            const panes = card.querySelectorAll?.(".engine-r360-tab-pane") || [];
            buttons.forEach((btn) => {
                btn.addEventListener("click", () => {
                    const targetId = btn.dataset.r360TabTarget;
                    buttons.forEach((b) => {
                        const isMatch = b === btn;
                        b.classList.toggle("active", isMatch);
                        b.setAttribute("aria-selected", isMatch ? "true" : "false");
                    });
                    panes.forEach((pane) => {
                        pane.classList.toggle("d-none", pane.id !== targetId);
                    });
                });
            });
        });
    }

    function bindQuickCreateModals(workspaceEl) {
        workspaceEl.querySelectorAll?.(".js-r360-open-modal").forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", (e) => {
                e.preventDefault();
                const url = btn.dataset.modalUrl || "";
                const targetMod = btn.dataset.targetModule || "";
                const prefillField = btn.dataset.prefillField || "";
                const prefillVal = btn.dataset.prefillValue || "";
                const payload = prefillField && prefillVal ? { [prefillField]: prefillVal } : null;

                if (url && globalThis.AmmonlyGridModals?.openCreateModal) {
                    globalThis.AmmonlyGridModals.openCreateModal(
                        url,
                        targetMod,
                        () => globalThis.location?.reload?.(),
                        "create",
                        payload
                    );
                    return;
                }
                if (url) {
                    const fallbackUrl = url.replace("?modal=1&", "?").replace("?modal=1", "");
                    globalThis.AmmonlySafeRedirector?.safeRedirect?.(fallbackUrl, "/");
                }
            });
        });
    }

    function bindTimelineControls(workspaceEl) {
        const timelineCard = workspaceEl.querySelector?.('[data-r360-timeline="1"]');
        if (!timelineCard || !markBound(timelineCard)) return;
        const filterBtns = timelineCard.querySelectorAll?.("[data-r360-timeline-filter]") || [];
        const feedEl = timelineCard.querySelector?.('[data-r360-role="timeline-feed"]');
        const countBadge = timelineCard.querySelector?.('[data-r360-role="timeline-count"]');

        filterBtns.forEach((btn) => {
            btn.addEventListener("click", () => {
                const filterType = btn.dataset.r360TimelineFilter || "all";
                filterBtns.forEach((b) => {
                    const active = b === btn;
                    b.classList.toggle("active", active);
                    b.setAttribute("aria-pressed", active ? "true" : "false");
                });
                const items = feedEl?.querySelectorAll?.("[data-r360-timeline-type]") || [];
                let visible = 0;
                items.forEach((item) => {
                    const matches = filterType === "all" || item.dataset.r360TimelineType === filterType;
                    item.classList.toggle("d-none", !matches);
                    if (matches) visible += 1;
                });
                if (countBadge) countBadge.textContent = String(visible);
            });
        });

        const noteInput = timelineCard.querySelector?.('[data-r360-role="quick-note-input"]');
        const noteSubmit = timelineCard.querySelector?.('[data-r360-role="quick-note-submit"]');
        const submitQuickNote = async () => {
            const content = (noteInput?.value || "").trim();
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || "");
            if (!content || !mod || !id) return false;

            const endpoint = prefixPath(`/api/v1/engine/${mod}/${id}/quick-note`, workspaceEl);
            const res = await globalThis.AmmonlyApiClient.raw(endpoint, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ content, target_url: globalThis.location?.pathname || null }),
            });
            if (!res.ok) return false;
            noteInput.value = "";
            if (feedEl) {
                feedEl.querySelector?.('[data-r360-role="timeline-empty"]')?.remove?.();
                const row = document.createElement("div");
                row.className = "engine-r360-timeline-item d-flex align-items-start gap-2.5";
                row.dataset.r360TimelineType = "comment";
                const nowIso = new Date().toISOString().slice(0, 16).replace("T", " ");
                row.innerHTML = `<span class="avatar avatar-xs bg-primary-lt text-primary rounded-circle `
                    + `flex-shrink-0 mt-0.5"><i class="bi bi-chat-left-text"></i></span>`
                    + `<div class="flex-grow-1 min-w-0">`
                    + `<div class="d-flex justify-content-between small">`
                    + `<span class="fw-semibold text-body">${escapeHtml(__t("Note"))}</span>`
                    + `<span class="text-secondary font-monospace small">${escapeHtml(nowIso)}</span></div>`
                    + `<div class="small text-body mt-1 text-break">${escapeHtml(content)}</div></div>`;
                feedEl.prepend?.(row);
                if (countBadge) {
                    countBadge.textContent = String((Number.parseInt(countBadge.textContent || "0", 10) || 0) + 1);
                }
            }
            return true;
        };

        noteSubmit?.addEventListener("click", submitQuickNote);
        noteInput?.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                submitQuickNote();
            }
        });
    }

    function bindTaskCompletion(workspaceEl) {
        workspaceEl.querySelectorAll?.("[data-r360-complete-event]").forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", async () => {
                const eventId = btn.dataset.r360CompleteEvent;
                if (!eventId) return;
                const endpoint = prefixPath(
                    `/api/v1/engine/calendar/${encodeURIComponent(eventId)}/complete-and-followup`,
                    workspaceEl
                );
                const res = await globalThis.AmmonlyApiClient.raw(endpoint, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        "X-CSRF-Token": getCsrfToken(),
                    },
                    body: JSON.stringify({ status: "completed" }),
                });
                if (res.ok) {
                    const row = workspaceEl.querySelector?.(`[data-r360-task-row="${eventId}"]`);
                    row?.remove?.();
                }
            });
        });
    }

    function mountWorkspace(workspaceEl) {
        if (!workspaceEl) return;
        bindAllFieldsDrawer(workspaceEl);
        bindPortfolioTabs(workspaceEl);
        bindQuickCreateModals(workspaceEl);
        bindTimelineControls(workspaceEl);
        bindTaskCompletion(workspaceEl);
    }

    function init(scope = document) {
        scope?.querySelectorAll?.('[data-r360-workspace="1"]').forEach(mountWorkspace);
    }

    function handleHtmxAfterSwap(event) {
        const target = event?.detail?.elt || event?.detail?.target || event?.target;
        const enclosing = target?.closest?.('[data-r360-workspace="1"]');
        if (enclosing) {
            mountWorkspace(enclosing);
            return;
        }
        init(document);
    }

    if (document.readyState === "loading") {
        document.addEventListener?.("DOMContentLoaded", () => init(document));
    } else {
        init(document);
    }
    document.addEventListener?.("htmx:afterSwap", handleHtmxAfterSwap);

    root.AmmonlyRecord360Workspace = Object.freeze({
        init,
        mountWorkspace,
        handleHtmxAfterSwap,
    });
})(globalThis);
