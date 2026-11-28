/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Related Calendar Tab Handler.
 *
 * Handles fetching, rendering, and dialog integration for related calendar events
 * in record detail views across business modules.
 *
 * @package public/assets/engine/calendar
 */

(function () {
    const activeCardLoaders = new Set();
    let messageListenerBound = false;

    function prefixInternalPath(rawPath) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    }

    function ensureMessageListenerBound() {
        if (messageListenerBound) {
            return;
        }
        messageListenerBound = true;
        globalThis.addEventListener("message", function (e) {
            if (e.origin !== globalThis.location.origin) {
                return;
            }
            if (e.data?.type === "ammonly:record_saved" && e.data?.module === "calendar") {
                for (const entry of Array.from(activeCardLoaders)) {
                    if (entry.card.isConnected === false) {
                        activeCardLoaders.delete(entry);
                        continue;
                    }
                    entry.reload();
                }
            }
        });
    }

    function escapeHtml(val) {
        if (globalThis.AmmonlyUtils?.escapeHtml) {
            return globalThis.AmmonlyUtils.escapeHtml(val);
        }
        return String(val ?? "")
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function sanitizeCalendarColor(rawColor) {
        const trimmed = typeof rawColor === "string" ? rawColor.trim() : "";
        if (/^#[0-9a-fA-F]{3,8}$/.test(trimmed)) {
            return { isHex: true, value: escapeHtml(trimmed) };
        }
        if (/^[a-z0-9-]+$/i.test(trimmed)) {
            return { isHex: false, value: escapeHtml(trimmed) };
        }
        return { isHex: false, value: "primary" };
    }

    function setVisibility(el, visible) {
        if (el) {
            el.classList.toggle("d-none", !visible);
        }
    }

    function initRelatedCalendar(card) {
        if (!card || card.dataset.calInitialized === "1") {
            return;
        }
        card.dataset.calInitialized = "1";

        const recordId = card.dataset.recordId || "";
        const moduleName = card.dataset.module || "";
        if (!recordId || !moduleName) {
            return;
        }

        const loader = card.querySelector("#related-cal-loader-" + recordId);
        const listEl = card.querySelector("#related-cal-list-" + recordId);
        const emptyEl = card.querySelector("#related-cal-empty-" + recordId);
        const countBadge = card.querySelector("#related-cal-count-" + recordId);
        const refreshBtn = card.querySelector("#btn-refresh-cal-" + recordId);
        const addBtn = card.querySelector("#btn-add-cal-event-" + recordId);

        function setDisplayState(isLoading, isEmpty, count = 0) {
            setVisibility(loader, isLoading);
            setVisibility(emptyEl, !isLoading && isEmpty);
            setVisibility(listEl, !isLoading && !isEmpty);
            if (countBadge) {
                countBadge.textContent = count;
            }
        }

        async function loadEvents() {
            if (!recordId) {
                return;
            }
            setDisplayState(true, false);

            try {
                const apiUrl = prefixInternalPath(
                    `/api/v1/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}/calendar-events`
                );
                const res = await fetch(apiUrl, {
                    headers: {
                        "Accept": "application/json",
                        "X-Requested-With": "XMLHttpRequest"
                    }
                });
                const json = await res.json();
                const items = json?.data ?? [];
                const isEmpty = items.length === 0;

                setDisplayState(false, isEmpty, items.length);
                if (!isEmpty && listEl) {
                    renderEventItems(items);
                }
            } catch (e) {
                console.error("Failed to load related calendar events", e);
                setDisplayState(false, true);
            }
        }

        function renderEventItems(items) {
            let html = '<div class="list-group list-group-flush">';
            items.forEach((evt) => {
                const safeId = encodeURIComponent(String(evt.id ?? ""));
                const detailHref = escapeHtml(prefixInternalPath(`/calendar/${safeId}`));
                const colorInfo = sanitizeCalendarColor(evt.color);
                const statusLabel = escapeHtml(evt.status || "confirmed");
                const dateStr = evt.start_date ? escapeHtml(String(evt.start_date).substring(0, 16)) : "";
                const subjectLabel = escapeHtml(evt.subject || "#" + String(evt.id ?? ""));
                const locationStr = evt.location
                    ? ` &bull; <i class="bi bi-geo-alt"></i> ${escapeHtml(evt.location)}`
                    : "";
                const badgeHtml = colorInfo.isHex
                    ? `<span class="badge border rounded-circle p-1" `
                        + `style="background-color:${colorInfo.value}20;color:${colorInfo.value};">`
                        + `<i class="bi bi-calendar-event"></i></span>`
                    : `<span class="badge bg-${colorInfo.value}-subtle text-${colorInfo.value} `
                        + `border rounded-circle p-1"><i class="bi bi-calendar-event"></i></span>`;
                html += `
                    <div class="list-group-item py-2 px-1 border-bottom d-flex align-items-center
                                justify-content-between">
                        <div class="d-flex align-items-center gap-2">
                            ${badgeHtml}
                            <div>
                                <a href="${detailHref}" class="fw-semibold text-decoration-none text-body">
                                    ${subjectLabel}
                                </a>
                                <div class="small text-secondary">
                                    <i class="bi bi-clock"></i> ${dateStr}${locationStr}
                                </div>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-secondary-lt text-uppercase fs-7">${statusLabel}</span>
                            <a href="${detailHref}"
                               class="btn btn-sm btn-icon btn-ghost-secondary"
                               title="Details"
                               aria-label="Details">
                                <i class="bi bi-chevron-right"></i>
                            </a>
                        </div>
                    </div>`;
            });
            html += "</div>";
            listEl.innerHTML = html;
        }

        if (refreshBtn) {
            refreshBtn.addEventListener("click", loadEvents);
        }

        if (addBtn) {
            addBtn.addEventListener("click", function () {
                const prefill = addBtn.dataset.prefill || "";
                const queryTail = `&source_module=${encodeURIComponent(moduleName)}`
                    + `&source_id=${encodeURIComponent(recordId)}`;
                const modalUrl = prefixInternalPath(`/calendar/create?modal=1&${prefill}${queryTail}`);

                if (globalThis.AmmonlyGridModals?.openCreateModal) {
                    globalThis.AmmonlyGridModals.openCreateModal(modalUrl, "calendar", function () {
                        loadEvents();
                    });
                    return;
                }

                const popupUrl = prefixInternalPath(`/calendar/create?popup=1&${prefill}${queryTail}`);
                const w = 750;
                const h = 700;
                const left = (globalThis.screen.width - w) / 2;
                const top = (globalThis.screen.height - h) / 2;
                globalThis.open(
                    popupUrl,
                    "AddCalendarEvent",
                    `width=${w},height=${h},top=${top},left=${left},resizable=yes,noopener,noreferrer`
                );
            });
        }

        card._loadRelatedCalendar = loadEvents;
        ensureMessageListenerBound();
        activeCardLoaders.add({ card, reload: loadEvents });

        const tabPane = card.closest(".tab-pane");
        const isTabActive = !tabPane || tabPane.classList.contains("active");
        if (isTabActive) {
            card.dataset.eventsLoaded = "1";
            loadEvents();
        }
    }

    function scanAndInit() {
        document.querySelectorAll(".related-calendar-tab-card").forEach(initRelatedCalendar);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", scanAndInit);
    } else {
        scanAndInit();
    }

    document.addEventListener("htmx:afterOnLoad", scanAndInit);
    document.addEventListener("shown.bs.tab", function (e) {
        const target = e.target?.dataset.bsTarget;
        if (target) {
            const pane = document.querySelector(target);
            pane?.querySelectorAll(".related-calendar-tab-card").forEach(function (card) {
                if (card.dataset.calInitialized !== "1") {
                    initRelatedCalendar(card);
                }
                if (card.dataset.eventsLoaded !== "1") {
                    card.dataset.eventsLoaded = "1";
                    card._loadRelatedCalendar?.();
                }
            });
        }
    });

    globalThis.AmmonlyRelatedCalendarTab = {
        initRelatedCalendar,
        scanAndInit,
        sanitizeCalendarColor,
    };
})();
