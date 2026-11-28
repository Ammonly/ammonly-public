/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-uitype-duration.js
 * @description Working hours, date parsing, duration calculations, and time validation for calendar and forms.
 * @module Form/UiTypeDuration
 */

(function (root) {
    const DEFAULT_WORKING_HOURS = { start: "08:00", end: "16:00" };

    function getUserWorkingHours() {
        if (root.ammonlyUserWorkingHours) {
            return root.ammonlyUserWorkingHours;
        }
        const b = typeof document !== "undefined" ? document.body : null;
        if (b && b.dataset.userWorkingHoursStart && b.dataset.userWorkingHoursEnd) {
            return {
                start: b.dataset.userWorkingHoursStart.slice(0, 5),
                end: b.dataset.userWorkingHoursEnd.slice(0, 5)
            };
        }
        return DEFAULT_WORKING_HOURS;
    }

    function getUserMeetingDuration() {
        if (root.ammonlyUserMeetingDuration) {
            return Number.parseInt(root.ammonlyUserMeetingDuration, 10) || 30;
        }
        const b = typeof document !== "undefined" ? document.body : null;
        if (b && b.dataset.userMeetingDuration) {
            return Number.parseInt(b.dataset.userMeetingDuration, 10) || 30;
        }
        return 30;
    }

    function getUserAllDayHours() {
        if (root.ammonlyUserAllDayHours) {
            return Number.parseInt(root.ammonlyUserAllDayHours, 10) || 8;
        }
        const b = typeof document !== "undefined" ? document.body : null;
        if (b && b.dataset.userAllDayHours) {
            return Number.parseInt(b.dataset.userAllDayHours, 10) || 8;
        }
        return 8;
    }

    function buildDateFromMatch(match, yearIdx, monthIdx, dayIdx) {
        const y = Number.parseInt(match[yearIdx], 10);
        const m = Number.parseInt(match[monthIdx], 10) - 1;
        const d = Number.parseInt(match[dayIdx], 10);
        const hh = match[4] !== undefined ? Number.parseInt(match[4], 10) : 0;
        const mm = match[5] !== undefined ? Number.parseInt(match[5], 10) : 0;
        const ss = match[6] !== undefined ? Number.parseInt(match[6], 10) : 0;
        const parsed = new Date(y, m, d, hh, mm, ss);
        return Number.isNaN(parsed.getTime()) ? null : parsed;
    }

    function parseDateTime(val) {
        if (!val || typeof val !== "string") return null;
        const trimmed = val.trim();
        if (!trimmed) return null;

        const isoMatch = trimmed.match(
            /^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2})(?::(\d{2}))?)?/
        );
        if (isoMatch) {
            return buildDateFromMatch(isoMatch, 1, 2, 3);
        }

        const euMatch = trimmed.match(
            /^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:[T\s](\d{2}):(\d{2})(?::(\d{2}))?)?/
        );
        if (euMatch) {
            return buildDateFromMatch(euMatch, 3, 2, 1);
        }

        const fallback = new Date(trimmed.replace(" ", "T"));
        return Number.isNaN(fallback.getTime()) ? null : fallback;
    }

    function formatDateTimeLocal(date, separator) {
        const sep = separator || "T";
        const pad = (n) => String(n).padStart(2, "0");
        const y = date.getFullYear();
        const m = pad(date.getMonth() + 1);
        const d = pad(date.getDate());
        const hh = pad(date.getHours());
        const mm = pad(date.getMinutes());
        const ss = pad(date.getSeconds());
        return `${y}-${m}-${d}${sep}${hh}:${mm}:${ss}`;
    }

    function computeDurationHoursString(d1, d2, isAllDay) {
        if (isAllDay) {
            const allDayHours = getUserAllDayHours();
            const diffDays = Math.max(1, Math.round((d2.getTime() - d1.getTime()) / 86400000));
            return (diffDays * allDayHours).toFixed(2);
        }
        if (d2.getTime() >= d1.getTime()) {
            return ((d2.getTime() - d1.getTime()) / 3600000).toFixed(2);
        }
        return "0.00";
    }

    function syncBillableTotalField(form, durValue) {
        const rateInp = form.querySelector('[name="hourly_rate"], #field-hourly_rate');
        const totalInp = form.querySelector('[name="total_amount"], #field-total_amount');
        if (!totalInp || !rateInp || !rateInp.value) return;

        const billableInp = form.querySelector('[name="is_billable"], #field-is_billable');
        const isBillable = !billableInp || billableInp.checked || billableInp.value === "1";
        const rate = Number.parseFloat(rateInp.value) || 0;
        const hours = Number.parseFloat(durValue) || 0;
        totalInp.value = (isBillable && rate > 0) ? (hours * rate).toFixed(2) : "0.00";
    }

    function updateDurationHours(form) {
        if (!form) return;
        const durInput = form.querySelector('[name="duration_hours"], #field-duration_hours');
        if (!durInput) return;

        durInput.readOnly = true;
        durInput.classList.add("bg-body-tertiary");

        const startInp = form.querySelector('[name="start_date"], #field-start_date');
        const endInp = form.querySelector('[name="end_date"], #field-end_date');
        if (!startInp?.value || !endInp?.value) return;

        const d1 = parseDateTime(startInp.value);
        const d2 = parseDateTime(endInp.value);
        if (!d1 || !d2) return;

        const allDayCheck = form.querySelector('[name="is_all_day"], #field-is_all_day');
        durInput.value = computeDurationHoursString(d1, d2, Boolean(allDayCheck?.checked));
        syncBillableTotalField(form, durInput.value);
    }

    function initAllDurationFields(rootEl) {
        const container = rootEl || document;
        const forms = container.querySelectorAll
            ? container.querySelectorAll("form, .offcanvas, .modal, .card")
            : [];
        if (forms.length > 0) {
            forms.forEach((f) => updateDurationHours(f));
        } else if (container.querySelector &&
            container.querySelector('[name="duration_hours"], #field-duration_hours')
        ) {
            updateDurationHours(container);
        }
    }

    function initDurationListeners() {
        document.addEventListener("input", function (e) {
            const target = e.target;
            if (!target) return;
            const isDate = target.name === "start_date" || target.name === "end_date"
                || target.id === "field-start_date" || target.id === "field-end_date";
            if (!isDate) return;
            const form = target.closest("form, .offcanvas, .modal, .card") || document;
            updateDurationHours(form);
        });

        document.addEventListener("change", function (e) {
            const target = e.target;
            if (!target) return;
            const isStart = target.name === "start_date" || target.id === "field-start_date";
            if (!isStart || !target.value) return;

            const form = target.closest("form, .offcanvas, .modal, .card") || document;
            const endInp = form.querySelector('[name="end_date"]') || form.querySelector("#field-end_date");
            if (!endInp) return;

            endInp.min = target.value;
            const allDayCheck = form.querySelector('[name="is_all_day"], #field-is_all_day');
            if (allDayCheck?.checked) return;

            const startDate = parseDateTime(target.value);
            if (!startDate) return;

            const durationMins = getUserMeetingDuration();
            const newEndDate = new Date(startDate.getTime() + durationMins * 60000);
            endInp.value = formatDateTimeLocal(newEndDate, "T");
            updateDurationHours(form);
        });

        document.addEventListener("change", function (e) {
            const target = e.target;
            if (!target) return;
            const isEnd = target.name === "end_date" || target.id === "field-end_date";
            if (!isEnd || !target.value) return;

            const form = target.closest("form, .offcanvas, .modal, .card") || document;
            const startInp = form.querySelector('[name="start_date"]') || form.querySelector("#field-start_date");
            if (!startInp || !startInp.value) return;

            const startDate = parseDateTime(startInp.value);
            const endDate = parseDateTime(target.value);
            if (!startDate || !endDate) return;

            if (endDate < startDate) {
                const durationMins = getUserMeetingDuration();
                const corrected = new Date(startDate.getTime() + durationMins * 60000);
                target.value = formatDateTimeLocal(corrected, "T");
                target.classList.add("is-invalid");
                setTimeout(() => target.classList.remove("is-invalid"), 2000);
            }
            updateDurationHours(form);
        });

        document.addEventListener("change", function (e) {
            const target = e.target;
            if (!target) return;
            const isRelevant = target.name === "is_all_day"
                || target.id === "field-is_all_day"
                || target.name === "hourly_rate"
                || target.id === "field-hourly_rate"
                || target.name === "is_billable"
                || target.id === "field-is_billable"
                || target.name === "duration_hours"
                || target.id === "field-duration_hours";
            if (!isRelevant) return;

            const form = target.closest("form, .offcanvas, .modal, .card") || document;
            updateDurationHours(form);
        });

        document.addEventListener("change", function (e) {
            const target = e.target;
            if (!target) return;
            const isEventType = target.name === "event_type" || target.id === "field-event_type";
            if (!isEventType) return;

            const form = target.closest("form, .offcanvas, .modal, .card") || document;
            const allDayCheck = form.querySelector('[name="is_all_day"], #field-is_all_day');
            if (!allDayCheck) return;

            if (target.value === "task" && !allDayCheck.checked) {
                allDayCheck.checked = true;
                allDayCheck.dispatchEvent(new Event("change", { bubbles: true }));
            }
        });

        document.addEventListener("shown.bs.modal", function (e) {
            initAllDurationFields(e.target);
        });
        document.addEventListener("shown.bs.offcanvas", function (e) {
            initAllDurationFields(e.target);
        });
        document.addEventListener("htmx:afterSwap", function (e) {
            initAllDurationFields(e.target);
        });
        document.addEventListener("htmx:load", function (e) {
            initAllDurationFields(e.target);
        });

        initAllDurationFields(document);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initDurationListeners);
    } else {
        initDurationListeners();
    }

    root.AmmonlyDurationUiType = {
        DEFAULT_WORKING_HOURS,
        getUserWorkingHours,
        getUserMeetingDuration,
        getUserAllDayHours,
        parseDateTime,
        formatDateTimeLocal,
        updateDurationHours,
        initAllDurationFields
    };
})(globalThis);
