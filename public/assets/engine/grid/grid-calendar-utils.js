/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Calendar Utilities & State Storage.
 *
 * Provides status maps, date formatting helpers, CSRF retrieval, route resolvers,
 * and localStorage days mode (5 vs 7 days) persistence for EventCalendar.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const STORAGE_KEY_DAYS_MODE = "ammonly_calendar_days_mode";

    /**
     * Map of status codes to presentation labels, badge colors, and icons.
     */
    const STATUS_MAP = Object.freeze({
        planned: Object.freeze({ get label() { return __t("Planned"); }, color: "info", icon: "bi-calendar-event" }),
        in_progress: Object.freeze({
            get label() { return __t("In progress"); }, color: "warning", icon: "bi-play-circle",
        }),
        overdue: Object.freeze({
            get label() { return __t("Overdue"); }, color: "danger", icon: "bi-exclamation-triangle",
        }),
        completed: Object.freeze({
            get label() { return __t("Completed"); }, color: "success", icon: "bi-check2-circle",
        }),
        cancelled: Object.freeze({
            get label() { return __t("Cancelled"); }, color: "secondary", icon: "bi-x-circle",
        }),
        postponed: Object.freeze({ get label() { return __t("Postponed"); }, color: "dark", icon: "bi-arrow-repeat" }),
    });

    /**
     * Gets saved calendar days mode ("5" for working days or "7" for full week).
     *
     * @param {string} moduleName Module name.
     * @returns {string} Mode string "5" or "7".
     */
    function getSavedDaysMode(moduleName) {
        try {
            if (typeof globalThis.localStorage !== "undefined") {
                return globalThis.localStorage.getItem(`${STORAGE_KEY_DAYS_MODE}_${moduleName}`) ||
                    globalThis.localStorage.getItem(STORAGE_KEY_DAYS_MODE) ||
                    "7";
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return "7";
    }

    /**
     * Saves calendar days mode ("5" or "7") into localStorage.
     *
     * @param {string} moduleName Module name.
     * @param {string} mode Mode string ("5" or "7").
     */
    function saveDaysMode(moduleName, mode) {
        try {
            if (typeof globalThis.localStorage !== "undefined") {
                globalThis.localStorage.setItem(`${STORAGE_KEY_DAYS_MODE}_${moduleName}`, mode);
                globalThis.localStorage.setItem(STORAGE_KEY_DAYS_MODE, mode);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    /**
     * Returns hiddenDays array for EventCalendar based on mode.
     * Mode "5" hides Sunday (0) and Saturday (6).
     *
     * @param {string} mode Mode string ("5" or "7").
     * @returns {number[]} Array of hidden day indices.
     */
    function getHiddenDaysForMode(mode) {
        return mode === "5" ? [0, 6] : [];
    }

    /**
     * Formats a JS Date object to SQL 'Y-m-d H:i:s' string.
     *
     * @param {Date|string} date Date object or string.
     * @returns {string} Formatted SQL datetime.
     */
    function formatToSql(date) {
        if (!date) {
            return "";
        }
        const d = date instanceof Date ? date : new Date(date);
        if (Number.isNaN(d.getTime())) {
            return "";
        }
        const pad = (n) => String(n).padStart(2, "0");
        const y = d.getFullYear();
        const m = pad(d.getMonth() + 1);
        const day = pad(d.getDate());
        const h = pad(d.getHours());
        const min = pad(d.getMinutes());
        const s = pad(d.getSeconds());
        return `${y}-${m}-${day} ${h}:${min}:${s}`;
    }

    /**
     * Escapes HTML string.
     *
     * @param {string} str Raw string.
     * @returns {string} Escaped string.
     */
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    /**
     * Retrieves CSRF token from document meta tag or form input.
     *
     * @returns {string} CSRF token.
     */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Resolves the base route URL for the calendar module.
     *
     * @param {string} moduleName Module name.
     * @returns {string} Base route URL.
     */
    function getModuleRouteUrl(moduleName) {
        const workspace = document.getElementById(`calendar-workspace-${moduleName}`);
        if (workspace?.dataset.route) {
            return workspace.dataset.route;
        }
        const script = document.querySelector(`script[data-module="${moduleName}"]`);
        if (script?.dataset.route) {
            return script.dataset.route;
        }
        const hyphenated = (moduleName || "calendar").replaceAll("_", "-");
        return `/${hyphenated}`;
    }

    /**
     * Resolves the currently active filter ID for the module.
     *
     * @param {string} moduleName Module name.
     * @returns {string} Active filter ID or empty string.
     */
    function getActiveFilterId(moduleName) {
        const activeTab = document.querySelector(
            `.engine-filter-tab.active[data-module="${moduleName}"]`
        );
        return activeTab ? activeTab.dataset.filterId : "";
    }

    /**
     * Displays a toast or alert notification.
     *
     * @param {string} type Notification type.
     * @param {string} message Message body.
     */
    function showNotification(type, message) {
        if (typeof root.AmmonlyNotify !== "undefined" && typeof root.AmmonlyNotify[type] === "function") {
            root.AmmonlyNotify[type](message);
        } else if (type === "error") {
            console.error("[AmmonlyCalendar]", message);
        } else {
            console.info("[AmmonlyCalendar]", message);
        }
    }

    /**
     * Formats a Date object into human-readable Polish format.
     *
     * @param {Date|string} date Date object or string.
     * @returns {string} Formatted string.
     */
    function formatEventDateTimePolish(date) {
        if (!date) {
            return "—";
        }
        const d = date instanceof Date ? date : new Date(date);
        if (Number.isNaN(d.getTime())) {
            return "—";
        }
        const pad = (n) => String(n).padStart(2, "0");
        const days = [
            __t("Sunday"), __t("Monday"), __t("Tuesday"), __t("Wednesday"),
            __t("Thursday"), __t("Friday"), __t("Saturday")
        ];
        const y = d.getFullYear();
        const m = pad(d.getMonth() + 1);
        const day = pad(d.getDate());
        const h = pad(d.getHours());
        const min = pad(d.getMinutes());
        const dayName = days[d.getDay()];
        return `${dayName}, ${day}.${m}.${y} ${__t("at")} ${h}:${min}`;
    }

    /**
     * Resolves a validated IANA timezone string for EventCalendar 5.22+.
     *
     * @param {HTMLElement|null} workspace Optional calendar workspace element.
     * @returns {string} Validated IANA timezone name.
     */
    function resolveCalendarTimeZone(workspace) {
        const candidates = [
            workspace?.dataset?.timezone,
            globalThis.document?.documentElement?.dataset?.timezone,
            globalThis.document?.body?.dataset?.timezone,
            globalThis.Intl?.DateTimeFormat?.()?.resolvedOptions?.()?.timeZone,
            "Europe/Warsaw",
        ];
        for (const raw of candidates) {
            const tz = typeof raw === "string" ? raw.trim() : "";
            if (!tz) continue;
            try {
                Intl.DateTimeFormat(undefined, { timeZone: tz });
                return tz;
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        return "Europe/Warsaw";
    }

    /**
     * Resolves user working hours scroll target from body dataset (HH:MM:SS).
     *
     * @returns {string} Scroll time string in HH:MM:SS format.
     */
    function resolveUserScrollTime() {
        const raw = globalThis.document?.body?.dataset?.userWorkingHoursStart || "";
        if (/^\d{2}:\d{2}$/.test(raw)) {
            return `${raw}:00`;
        }
        if (/^\d{2}:\d{2}:\d{2}$/.test(raw)) {
            return raw;
        }
        return "08:00:00";
    }

    /**
     * Applies multiple EventCalendar options atomically via EventCalendar 5.22+ `setOptions()`,
     * falling back cleanly to `setOption()` for legacy or mock calendar instances.
     *
     * @param {object|null} ec EventCalendar instance.
     * @param {Record<string, unknown>} optionsBag Key-value map of options.
     */
    function applyCalendarOptions(ec, optionsBag) {
        if (!ec || !optionsBag || typeof optionsBag !== "object") {
            return;
        }
        if (typeof ec.setOptions === "function") {
            ec.setOptions(optionsBag);
            return;
        }
        if (typeof ec.setOption === "function") {
            for (const [key, val] of Object.entries(optionsBag)) {
                ec.setOption(key, val);
            }
        }
    }

    /**
     * Builds EventCalendar 5.22+ event card content via safe `domNodes` (`textContent`, zero `innerHTML`).
     */
    function buildEventDomContent(info, docRef = globalThis.document) {
        const props = info?.event?.extendedProps || {};
        const title = info?.event?.title || "Event";
        const loc = props.location ? ` • ${props.location}` : "";
        if (typeof docRef?.createElement === "function") {
            const wrap = docRef.createElement("div");
            wrap.className = "ec-event-title-wrap";
            const titleEl = docRef.createElement("span");
            titleEl.className = "ec-event-title fw-bold";
            titleEl.textContent = String(title);
            wrap.appendChild(titleEl);
            if (loc) {
                const locEl = docRef.createElement("span");
                locEl.className = "ec-event-loc opacity-75";
                locEl.textContent = loc;
                wrap.appendChild(locEl);
            }
            return { domNodes: [wrap] };
        }
        const locHtml = loc ? `<span class="ec-event-loc opacity-75">${escapeHtml(loc)}</span>` : "";
        return {
            html: `<div class="ec-event-title-wrap"><span class="ec-event-title fw-bold">`
                + `${escapeHtml(title)}</span>${locHtml}</div>`,
        };
    }

    root.AmmonlyCalendarUtils = Object.freeze({
        STATUS_MAP,
        getSavedDaysMode,
        saveDaysMode,
        getHiddenDaysForMode,
        formatToSql,
        escapeHtml,
        getCsrfToken,
        getModuleRouteUrl,
        getActiveFilterId,
        showNotification,
        formatEventDateTimePolish,
        resolveCalendarTimeZone,
        resolveUserScrollTime,
        applyCalendarOptions,
        buildEventDomContent,
    });
})(globalThis);
