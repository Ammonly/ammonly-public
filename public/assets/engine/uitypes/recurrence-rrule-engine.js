/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file recurrence-rrule-engine.js
 * @description RFC 5545 iCalendar RRULE builder, parser, human-readable summary generator,
 *              and deterministic next-occurrences preview engine for UIType 6008 (`event_recurrence`).
 * @module EngineUiTypes/RecurrenceRruleEngine
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const DAY_ORDER = ["MO", "TU", "WE", "TH", "FR", "SA", "SU"];
    const JS_DAY_TO_CODE = ["SU", "MO", "TU", "WE", "TH", "FR", "SA"];
    const pad2 = (n) => String(n).padStart(2, "0");

    function parseRrule(raw) {
        const str = String(raw || "").trim().toUpperCase();
        if (!str || str === "NONE") return { freq: "", interval: 1, byday: [], count: 0, until: "" };
        const map = {};
        str.split(";").forEach((seg) => {
            const idx = seg.indexOf("=");
            if (idx > 0) map[seg.slice(0, idx).trim()] = seg.slice(idx + 1).trim();
        });
        const freq = ["DAILY", "WEEKLY", "MONTHLY", "YEARLY"].includes(map.FREQ) ? map.FREQ : "";
        const interval = Math.max(1, Math.min(999, Number.parseInt(map.INTERVAL || "1", 10) || 1));
        const byday = (map.BYDAY || "").split(",").filter((c) => DAY_ORDER.includes(c));
        const count = map.COUNT ? Math.max(1, Math.min(9999, Number.parseInt(map.COUNT, 10) || 0)) : 0;
        let until = "";
        if (map.UNTIL && /^\d{8}/.test(map.UNTIL)) {
            until = `${map.UNTIL.slice(0, 4)}-${map.UNTIL.slice(4, 6)}-${map.UNTIL.slice(6, 8)}`;
        }
        return { freq, interval, byday, count, until };
    }

    function buildRrule(spec) {
        if (!spec || !spec.freq || spec.freq === "NONE") return "";
        const parts = [`FREQ=${spec.freq.toUpperCase()}`];
        const interval = Math.max(1, Math.min(999, Number.parseInt(String(spec.interval || 1), 10) || 1));
        if (interval > 1) parts.push(`INTERVAL=${interval}`);
        if (spec.freq === "WEEKLY" && Array.isArray(spec.byday) && spec.byday.length > 0) {
            const sorted = DAY_ORDER.filter((d) => spec.byday.includes(d));
            if (sorted.length > 0) parts.push(`BYDAY=${sorted.join(",")}`);
        }
        if (spec.endMode === "COUNT" && Number(spec.count) > 0) {
            parts.push(`COUNT=${Math.max(1, Math.min(9999, Math.round(Number(spec.count))))}`);
        } else if (spec.endMode === "UNTIL" && /^\d{4}-\d{2}-\d{2}/.test(String(spec.until || ""))) {
            parts.push(`UNTIL=${String(spec.until).slice(0, 10).replace(/-/g, "")}`);
        }
        return parts.join(";");
    }

    function matchesWeekly(cursor, anchor, daysDiff, parsed) {
        const anchorMonOffset = (anchor.getDay() + 6) % 7;
        const weekIndex = Math.floor((daysDiff + anchorMonOffset) / 7);
        if ((weekIndex % parsed.interval) !== 0) return false;
        const allowed = parsed.byday.length > 0 ? parsed.byday : [JS_DAY_TO_CODE[anchor.getDay()]];
        return allowed.includes(JS_DAY_TO_CODE[cursor.getDay()]);
    }

    function matchesMonthlyOrYearly(cursor, anchor, parsed, isYearly) {
        const diff = isYearly
            ? (cursor.getFullYear() - anchor.getFullYear())
            : ((cursor.getFullYear() - anchor.getFullYear()) * 12 + (cursor.getMonth() - anchor.getMonth()));
        if (diff < 0 || (diff % parsed.interval) !== 0) return false;
        if (isYearly && cursor.getMonth() !== anchor.getMonth()) return false;
        const maxDay = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0).getDate();
        return cursor.getDate() === Math.min(anchor.getDate(), maxDay);
    }

    function matchesCandidateDate(cursor, anchor, parsed) {
        const daysDiff = Math.round((cursor.getTime() - anchor.getTime()) / 86400000);
        if (daysDiff < 0) return false;
        if (parsed.freq === "DAILY") return (daysDiff % parsed.interval) === 0;
        if (parsed.freq === "WEEKLY") return matchesWeekly(cursor, anchor, daysDiff, parsed);
        if (parsed.freq === "MONTHLY" || parsed.freq === "YEARLY") {
            return matchesMonthlyOrYearly(cursor, anchor, parsed, parsed.freq === "YEARLY");
        }
        return false;
    }

    /** Computes the next N occurrence ISO dates (`YYYY-MM-DD`) for an RFC 5545 RRULE. */
    function computeNextOccurrences(rruleStr, startDateInput = new Date(), limit = 5) {
        const parsed = parseRrule(rruleStr);
        if (!parsed.freq) return [];
        const rawAnchor = startDateInput instanceof Date ? startDateInput : new Date(String(startDateInput));
        const anchor = Number.isNaN(rawAnchor.getTime()) ? new Date() : rawAnchor;
        const cleanAnchor = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate());
        const maxResults = Math.min(Math.max(1, limit), parsed.count > 0 ? parsed.count : limit);
        const out = [];

        // Fast jump for YEARLY / MONTHLY when interval is large, bounded scan for DAILY/WEEKLY
        const cursor = new Date(cleanAnchor.getTime());
        const maxIterations = parsed.freq === "YEARLY" ? 366 * 12 * Math.max(1, parsed.interval) : 366 * 4;
        for (let step = 0; step < maxIterations && out.length < maxResults; step++) {
            const iso = `${cursor.getFullYear()}-${pad2(cursor.getMonth() + 1)}-${pad2(cursor.getDate())}`;
            if (parsed.until && iso > parsed.until) break;
            if (matchesCandidateDate(cursor, cleanAnchor, parsed)) out.push(iso);
            cursor.setDate(cursor.getDate() + 1);
        }
        return out;
    }

    function describeRrule(rruleStr) {
        const p = parseRrule(rruleStr);
        if (!p.freq) return __t("Does not repeat");
        const freqNames = {
            DAILY: p.interval > 1 ? `${__t("Every")} ${p.interval} ${__t("days")}` : __t("Daily"),
            WEEKLY: p.interval > 1 ? `${__t("Every")} ${p.interval} ${__t("weeks")}` : __t("Weekly"),
            MONTHLY: p.interval > 1 ? `${__t("Every")} ${p.interval} ${__t("months")}` : __t("Monthly"),
            YEARLY: p.interval > 1 ? `${__t("Every")} ${p.interval} ${__t("years")}` : __t("Yearly"),
        };
        const chunks = [freqNames[p.freq] || p.freq];
        if (p.freq === "WEEKLY" && p.byday.length > 0) chunks.push(`(${p.byday.join(", ")})`);
        if (p.count > 0) chunks.push(`· ${p.count}×`);
        else if (p.until) chunks.push(`· → ${p.until}`);
        return chunks.join(" ");
    }

    function resolveFormAnchorDate(widget) {
        const form = widget.closest?.("form, .modal-body, .offcanvas-body, .card-body");
        const startInp = form?.querySelector?.('[name="start_date"], #field-start_date, [name="date_from"]');
        const raw = String(startInp?.value || "").slice(0, 10);
        if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
            const [y, m, d] = raw.split("-").map(Number);
            return new Date(y, m - 1, d);
        }
        return new Date();
    }

    function renderOccurrenceBadges(widget, rruleStr) {
        const previewWrap = widget.querySelector?.(".js-recurrence-occurrences");
        if (!previewWrap) return;
        previewWrap.textContent = "";
        const dates = computeNextOccurrences(rruleStr, resolveFormAnchorDate(widget), 5);
        previewWrap.classList.toggle("d-none", dates.length === 0);
        if (dates.length === 0) return;

        const lang = globalThis.document?.documentElement?.lang || "en";
        const labelSpan = document.createElement("span");
        labelSpan.className = "extra-small text-body-secondary fw-semibold me-1";
        labelSpan.textContent = `${__t("Next dates")}:`;
        previewWrap.appendChild(labelSpan);

        dates.forEach((iso) => {
            const [y, m, d] = iso.split("-").map(Number);
            const dt = new Date(y, m - 1, d);
            const fmtOpts = { weekday: "short", day: "2-digit", month: "2-digit", year: "numeric" };
            const formatted = dt.toLocaleDateString(lang, fmtOpts);
            const chip = document.createElement("span");
            chip.className = "badge bg-primary-subtle text-primary-emphasis border border-primary-subtle "
                + "font-monospace extra-small";
            chip.textContent = formatted;
            previewWrap.appendChild(chip);
        });
    }

    function collectCheckedWeekdays(widget, isWorkdaysPreset) {
        if (isWorkdaysPreset) return ["MO", "TU", "WE", "TH", "FR"];
        const boxes = widget.querySelectorAll?.(".engine-recurrence-day-check:checked") || [];
        return Array.from(boxes).map((c) => c.value);
    }

    function syncWidget(widget) {
        const hiddenInp = widget?.querySelector?.(".engine-recurrence-rrule-input");
        if (!hiddenInp) return;

        const presetVal = widget.querySelector?.(".engine-recurrence-preset-select")?.value || "NONE";
        const summaryEl = widget.querySelector?.(".engine-recurrence-summary-text");
        const isWorkdays = presetVal === "FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR";
        const freq = parseRrule(presetVal).freq;

        const hideWeekdays = freq !== "WEEKLY" || isWorkdays;
        widget.querySelector?.(".engine-recurrence-weekdays-block")?.classList.toggle("d-none", hideWeekdays);
        widget.querySelector?.(".engine-recurrence-end-block")?.classList.toggle("d-none", !freq);
        widget.querySelector?.(".js-recurrence-interval-wrap")?.classList.toggle("d-none", !freq || isWorkdays);
        widget.querySelectorAll?.(".engine-recurrence-day-check").forEach((cb) => {
            cb.closest?.(".engine-recurrence-day-label")?.classList.toggle("active", Boolean(cb.checked));
        });

        if (!freq) {
            hiddenInp.value = "";
            if (summaryEl) summaryEl.textContent = __t("Does not repeat");
            renderOccurrenceBadges(widget, "");
            return;
        }

        const rrule = buildRrule({
            freq,
            interval: isWorkdays ? 1 : (widget.querySelector?.(".js-recurrence-interval-input")?.value || 1),
            byday: collectCheckedWeekdays(widget, isWorkdays),
            endMode: widget.querySelector?.(".engine-recurrence-end-radio:checked")?.value || "NEVER",
            count: widget.querySelector?.(".engine-recurrence-count-input")?.value || "10",
            until: widget.querySelector?.(".engine-recurrence-until-input")?.value || "",
        });
        hiddenInp.value = rrule;
        if (summaryEl) summaryEl.textContent = `${describeRrule(rrule)} (${rrule})`;
        renderOccurrenceBadges(widget, rrule);
    }

    function hydrateExistingWidgets(root = document) {
        (root || document).querySelectorAll?.(".engine-recurrence-widget")?.forEach((widget) => {
            const hiddenInp = widget.querySelector?.(".engine-recurrence-rrule-input");
            if (!hiddenInp) return;
            const parsed = parseRrule(hiddenInp.value);
            const intervalInp = widget.querySelector?.(".js-recurrence-interval-input");
            if (intervalInp && parsed.interval > 1) intervalInp.value = String(parsed.interval);
            const countInp = widget.querySelector?.(".engine-recurrence-count-input");
            if (countInp && parsed.count > 0) countInp.value = String(parsed.count);
            const untilInp = widget.querySelector?.(".engine-recurrence-until-input");
            if (untilInp && parsed.until) untilInp.value = parsed.until;
            syncWidget(widget);
        });
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => hydrateExistingWidgets(document));
        } else {
            hydrateExistingWidgets(document);
        }
        document.addEventListener?.("htmx:afterSwap", (e) => hydrateExistingWidgets(e?.detail?.target || document));
    }

    globalThis.AmmonlyRecurrenceRruleEngine = Object.freeze({
        parseRrule,
        buildRrule,
        computeNextOccurrences,
        describeRrule,
        syncWidget,
        hydrateExistingWidgets,
    });
})();
