/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Calendar Integration Coordinator.
 *
 * EventCalendar integration wrapper for Ammonly Engine. Manages calendar instance lifecycles,
 * event fetching, drag & drop rescheduling, view switching, and integration with side panels.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const instances = new Map();

    function populateUserQueryAndCheckEmpty(moduleName, q) {
        const plugin = root.AmmonlyCalendarFilterPlugin;
        if (plugin?.hasPlugin?.(moduleName)) {
            plugin.buildEventQueryParams(moduleName, q);
            return false;
        }
        const userIds = root.AmmonlyCalendarOffcanvas?.getSelectedUserIds(moduleName);
        if (userIds && userIds.length > 0) {
            q.set("user_ids", userIds.join(","));
            return false;
        }
        return Boolean(userIds && userIds.length === 0);
    }

    function setEventsOnInstance(ec, events) {
        const utils = root.AmmonlyCalendarUtils;
        if (utils?.applyCalendarOptions) {
            utils.applyCalendarOptions(ec, { events });
        } else {
            ec.setOption("events", events);
        }
    }

    /** Fetches events for the current view date range and active filter/user selection. */
    async function loadCalendarEvents(moduleName, ec, start, end, workspace = null) {
        const utils = root.AmmonlyCalendarUtils;
        const q = new URLSearchParams({
            start: utils?.formatToSql(start) || "",
            end: utils?.formatToSql(end) || "",
        });
        const tz = utils?.resolveCalendarTimeZone?.(workspace);
        if (tz) q.set("timezone", tz);
        const filterId = utils?.getActiveFilterId(moduleName) || "";
        if (filterId) q.set("filter_id", filterId);
        if (populateUserQueryAndCheckEmpty(moduleName, q)) {
            setEventsOnInstance(ec, []);
            return;
        }
        const statuses = root.AmmonlyCalendarFilterSidebar?.getSelectedStatuses(moduleName);
        if (statuses === "__none__") {
            setEventsOnInstance(ec, []);
            return;
        }
        if (statuses) q.set("statuses", statuses);

        try {
            const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/calendar-events?${q.toString()}`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { Accept: "application/json" } });
            if (!res.ok) return;
            const json = await res.json();
            if (json.success && Array.isArray(json.data)) setEventsOnInstance(ec, json.data);
        } catch (e) {
            console.error("[AmmonlyCalendar] Failed to load events:", e);
        }
    }

    /**
     * Handles dropping an event after moving or resizing it in the calendar.
     */
    async function handleEventDrop(moduleName, info) {
        const utils = root.AmmonlyCalendarUtils;
        const startDate = utils?.formatToSql(info.event.start);
        const endDate = utils?.formatToSql(info.event.end || info.event.start);
        const isAllDay = info.event.allDay ? 1 : 0;

        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/engine/${moduleName}/${info.event.id}`, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": utils?.getCsrfToken() || "",
                },
                body: JSON.stringify({
                    start_date: startDate,
                    end_date: endDate,
                    is_all_day: isAllDay,
                }),
            });

            if (!res.ok) {
                info.revert();
                utils?.showNotification("error", __t("Error while rescheduling event."));
            } else {
                utils?.showNotification("success", __t("Event schedule has been updated."));
            }
        } catch (e) {
            console.error("[AmmonlyCalendar] Drag/drop update error:", e);
            info.revert();
            utils?.showNotification("error", __t("Server connection error."));
        }
    }

    function renderEventContent(info) {
        const utils = root.AmmonlyCalendarUtils;
        if (typeof utils?.buildEventDomContent === "function") {
            return utils.buildEventDomContent(info, document);
        }
        return { domNodes: [] };
    }

    /**
     * Safely destroys an existing calendar instance and clears internal references.
     */
    function destroyCalendar(moduleName) {
        const existing = instances.get(moduleName);
        if (existing) {
            try {
                if (typeof existing.destroy === "function") {
                    existing.destroy();
                } else if (typeof root.EventCalendar?.destroy === "function") {
                    root.EventCalendar.destroy(existing);
                }
            } catch (err) {
                console.warn("[AmmonlyCalendar] Error destroying existing calendar instance:", err);
            }
            instances.delete(moduleName);
        }
    }

    /**
     * Initializes EventCalendar instance on the target module workspace container.
     */
    function initCalendar(moduleName) {
        const workspace = document.getElementById(`calendar-workspace-${moduleName}`);
        if (!workspace || typeof root.EventCalendar === "undefined") {
            return;
        }

        const existing = instances.get(moduleName);
        if (existing) {
            if (workspace.firstElementChild && typeof existing.refetchEvents === "function") {
                existing.refetchEvents();
                return;
            }
            destroyCalendar(moduleName);
        }

        const utils = root.AmmonlyCalendarUtils;
        const isMobile = (globalThis.innerWidth || root.innerWidth || 1024) < 768;
        const initialView = isMobile ? "timeGridDay" : "timeGridWeek";
        const savedDaysMode = utils?.getSavedDaysMode(moduleName) || "7";

        const ec = root.EventCalendar.create(workspace, {
            view: initialView,
            headerToolbar: {
                start: "prev,next today",
                center: "title",
                end: "dayGridMonth,timeGridWeek,timeGridDay,listWeek",
            },
            hiddenDays: utils?.getHiddenDaysForMode(savedDaysMode) || [],
            firstDay: 1,
            timeZone: utils?.resolveCalendarTimeZone?.(workspace) || "Europe/Warsaw",
            slotMinTime: "07:00:00",
            slotMaxTime: "21:00:00",
            scrollTime: utils?.resolveUserScrollTime?.() || "08:00:00",
            allDaySlot: true,
            dayMaxEvents: true,
            eventMaxStack: 3,
            slotEventOverlap: false,
            editable: true,
            selectable: true,
            nowIndicator: true,
            locale: (document.documentElement?.lang || "pl").slice(0, 2).toLowerCase(),
            buttonText: {
                today: __t("Today"),
                month: __t("Month"),
                week: __t("Week"),
                day: __t("Day"),
                list: "Plan",
                dayGridMonth: __t("Month"),
                timeGridWeek: __t("Week"),
                timeGridDay: __t("Day"),
                listWeek: "Plan",
                close: __t("Close"),
            },
            datesSet: (info) => loadCalendarEvents(moduleName, ec, info.start, info.end, workspace),
            eventClick: (info) => root.AmmonlyCalendarStatusModal?.openEventStatusModal(moduleName, info.event),
            eventDrop: (info) => handleEventDrop(moduleName, info),
            eventResize: (info) => handleEventDrop(moduleName, info),
            eventContent: renderEventContent,
            select: (info) => handleCalendarSelect(moduleName, workspace, info),
            dateClick: (info) => handleCalendarDateClick(moduleName, workspace, info),
        });

        instances.set(moduleName, ec);
        if (root.AmmonlyCalendarFilterPlugin?.hasPlugin?.(moduleName)) {
            root.AmmonlyCalendarFilterPlugin.initPlugin(moduleName, workspace);
        } else {
            root.AmmonlyCalendarOffcanvas?.injectCalendarSettingsButton(workspace, moduleName);
            root.AmmonlyCalendarOffcanvas?.initCalendarSettingsOffcanvas(moduleName);
        }
    }

    function handleCalendarSelect(moduleName, workspace, info) {
        const utils = root.AmmonlyCalendarUtils;
        const isEmbedded = workspace.dataset.embedded === "true" ||
            Boolean(workspace.closest("#record-form, .engine-embedded-calendar"));
        if (isEmbedded) {
            root.AmmonlyCalendarSidePanel?.updateFormDateFields(info.start, info.end, info.allDay);
        } else {
            const startVal = utils?.formatToSql(info.start);
            const endVal = utils?.formatToSql(info.end);
            root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(
                moduleName, null, startVal, endVal, Boolean(info.allDay)
            );
        }
    }

    function handleCalendarDateClick(moduleName, workspace, info) {
        const utils = root.AmmonlyCalendarUtils;
        const isEmbedded = workspace.dataset.embedded === "true" ||
            Boolean(workspace.closest("#record-form, .engine-embedded-calendar"));
        const isAllDay = Boolean(info.allDay);
        const endDt = new Date(info.date.getTime() + (isAllDay ? 86400000 : 3600000));
        if (isEmbedded) {
            root.AmmonlyCalendarSidePanel?.updateFormDateFields(info.date, endDt, isAllDay);
        } else {
            const startVal = utils?.formatToSql(info.date);
            const endVal = utils?.formatToSql(endDt);
            root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(
                moduleName, null, startVal, endVal, isAllDay
            );
        }
    }

    /**
     * Refetches events from server for the active view date range.
     */
    function refetchEvents(moduleName) {
        const ec = instances.get(moduleName);
        if (!ec || typeof ec.getView !== "function") {
            return;
        }
        const view = ec.getView();
        if (view && view.activeStart && view.activeEnd) {
            loadCalendarEvents(moduleName, ec, view.activeStart, view.activeEnd);
        }
    }

    /**
     * Initializes all visible calendar workspaces on the current page.
     */
    function initAllVisibleWorkspaces() {
        const workspaces = document.querySelectorAll(".engine-calendar-workspace");
        workspaces.forEach((ws) => {
            const mod = ws.dataset.module;
            const isEmbedded = ws.dataset.embedded === "true" ||
                Boolean(ws.closest("#record-form, .engine-embedded-calendar"));
            const container = document.getElementById(`view-calendar-container-${mod}`);
            const isVisible = isEmbedded || (container && !container.classList.contains("d-none"));
            if (mod && isVisible) {
                initCalendar(mod);
            }
        });
    }

    /**
     * Checks URL search params to auto-open record form if requested.
     */
    function checkUrlEditEventParam() {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const rescheduleEventId = urlParams.get("reschedule_event");
        const rawEditEventId = rescheduleEventId || urlParams.get("edit_event") || urlParams.get("record_id");
        const editEventId = rawEditEventId && /^\d+$/.test(rawEditEventId.trim())
            ? rawEditEventId.trim()
            : null;
        const workspace = document.querySelector(".engine-calendar-workspace");
        const mod = workspace?.dataset.module || "calendar";

        if (editEventId) {
            setTimeout(() => {
                root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(
                    mod, null, null, null, false, editEventId, null,
                    rescheduleEventId ? "postponed" : null
                );
            }, 300);
        }
    }

    /**
     * Main entry point registering DOM and tab switch events.
     */
    function init() {
        initAllVisibleWorkspaces();
        checkUrlEditEventParam();

        document.addEventListener("shown.bs.tab", (e) => {
            const targetSelector = e.target.getAttribute("data-bs-target") || e.target.getAttribute("href");
            if (!targetSelector) {
                return;
            }
            const pane = document.querySelector(targetSelector);
            if (!pane) {
                return;
            }
            const workspaces = pane.querySelectorAll(".engine-calendar-workspace");
            workspaces.forEach((ws) => {
                const mod = ws.dataset.module;
                if (mod) {
                    initCalendar(mod);
                }
            });
        });

        globalThis.addEventListener("message", (evt) => {
            if (evt.origin !== globalThis.location.origin) {
                return;
            }
            if (evt.data && evt.data.type === "ammonly:record-saved") {
                const mod = String(evt.data.module || "calendar");
                const safeMod = globalThis.CSS?.escape
                    ? globalThis.CSS.escape(mod)
                    : mod.replaceAll(/["\\]/g, "\\$&");
                if (instances.has(mod)
                    || document.querySelector(`.engine-calendar-workspace[data-module="${safeMod}"]`)) {
                    refetchEvents(mod);
                }
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
    document.addEventListener?.("amm:surfaceSwapped", () => initAllVisibleWorkspaces());
    document.addEventListener?.("htmx:afterSwap", (e) => {
        if ((e?.detail?.target || e?.target)?.querySelector?.(".engine-calendar-workspace")) initAllVisibleWorkspaces();
    });

    function updateOptions(moduleName, optionsBag) {
        const ec = instances.get(moduleName);
        if (!ec) return;
        const utils = root.AmmonlyCalendarUtils;
        if (utils?.applyCalendarOptions) {
            utils.applyCalendarOptions(ec, optionsBag);
        } else if (typeof ec.setOptions === "function") {
            ec.setOptions(optionsBag);
        }
    }

    root.AmmonlyCalendar = Object.freeze({
        init,
        initCalendar,
        destroyCalendar,
        refetchEvents,
        updateOptions,
        renderEventContent,
        getInstance: (mod) => instances.get(mod),
        closeSidePanel: (mod) => root.AmmonlyCalendarSidePanel?.closeCalendarSidePanel(mod),
        openSidePanel: (mod, ...args) => root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(mod, ...args),
        openCalendarSidePanel: (mod, ...args) => root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(mod, ...args),
        openRecordDrawer: (mod, recordId = null, mode = "create", parentId = null) => {
            return root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(
                mod, null, null, null, false, recordId, parentId
            );
        },
    });
    root.AmmonlyCalendarManager = root.AmmonlyCalendar;
})(globalThis);
