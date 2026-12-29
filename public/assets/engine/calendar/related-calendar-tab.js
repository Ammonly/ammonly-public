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

    function sanitizeCalendarColor(rawColor) {
        const trimmed = typeof rawColor === "string" ? rawColor.trim() : "";
        if (/^#[0-9a-fA-F]{3,8}$/.test(trimmed)) {
            return { isHex: true, value: trimmed };
        }
        if (/^[a-z0-9-]+$/i.test(trimmed)) {
            return { isHex: false, value: trimmed };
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
                const res = await globalThis.AmmonlyApiClient.raw(apiUrl, {
                    headers: {
                        "Accept": "application/json"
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
            const dom = globalThis.AmmonlyDom;
            const rows = items.map((evt) => {
                const safeId = encodeURIComponent(String(evt.id ?? ""));
                const detailHref = prefixInternalPath(`/calendar/${safeId}`);
                const colorInfo = sanitizeCalendarColor(evt.color);
                const statusLabel = String(evt.status || "confirmed");
                const dateStr = evt.start_date ? String(evt.start_date).substring(0, 16) : "";
                const subjectLabel = String(evt.subject || "#" + String(evt.id ?? ""));
                const badgeProps = colorInfo.isHex
                    ? {
                        className: "badge border rounded-circle p-1",
                        style: `background-color:${colorInfo.value}20;color:${colorInfo.value};`,
                    }
                    : {
                        className: `badge bg-${colorInfo.value}-subtle text-${colorInfo.value} `
                            + "border rounded-circle p-1",
                    };
                const metaParts = [dom.icon("bi bi-clock"), ` ${dateStr}`];
                if (evt.location) {
                    metaParts.push(" • ", dom.icon("bi bi-geo-alt"), ` ${String(evt.location)}`);
                }
                const rowCls = "list-group-item py-2 px-1 border-bottom d-flex align-items-center "
                    + "justify-content-between";
                return dom.el("div", rowCls, [
                    dom.el("div", "d-flex align-items-center gap-2", [
                        dom.el("span", badgeProps, [dom.icon("bi bi-calendar-event")]),
                        dom.el("div", "", [
                            dom.el("a", {
                                href: detailHref,
                                className: "fw-semibold text-decoration-none text-body",
                            }, [subjectLabel]),
                            dom.el("div", "small text-secondary", metaParts),
                        ]),
                    ]),
                    dom.el("div", "d-flex align-items-center gap-2", [
                        dom.el("span", "badge bg-secondary-lt text-uppercase fs-7", [statusLabel]),
                        dom.el("a", {
                            href: detailHref,
                            className: "btn btn-sm btn-icon btn-ghost-secondary",
                            title: "Details",
                            "aria-label": "Details",
                        }, [dom.icon("bi bi-chevron-right")]),
                    ]),
                ]);
            });
            dom.setChildren(listEl, [dom.el("div", "list-group list-group-flush", rows)]);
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
