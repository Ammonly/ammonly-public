/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-datetime-picker.js
 * @description Modern Framer-style Date & Time Picker Card with Monday-first month grid,
 *              touch scroll-snap Hour/Minute wheels, quick presets, and shortcut parsing.
 * @module Engine/DateTimePicker
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ITEM_HEIGHT = 40;
    const pad2 = (n) => String(n).padStart(2, "0");
    const formatIsoDate = (y, m0, d) => `${String(y).padStart(4, "0")}-${pad2(m0 + 1)}-${pad2(d)}`;

    function mkEl(tag, cls = "", text = "") {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== "") el.textContent = String(text);
        return el;
    }

    function mkIcon(iconCls) {
        const icon = mkEl("i", `bi ${iconCls}`);
        icon.setAttribute("aria-hidden", "true");
        return icon;
    }

    let activeInput = null;
    let activeBounds = {};
    let includeTime = false;
    let popoverEl = null;
    let viewYear = 2026;
    let viewMonth = 0;
    let selYear = 2026;
    let selMonth = 0;
    let selDay = 1;
    let selHour = 9;
    let selMinute = 0;

    function formatValue(state, withTime) {
        const datePart = formatIsoDate(state.year, state.month, state.day);
        return withTime ? `${datePart}T${pad2(state.hour ?? 9)}:${pad2(state.minute ?? 0)}` : datePart;
    }

    function parseValue(raw, fallbackNow = new Date()) {
        const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2}))?/.exec(String(raw || "").trim());
        if (m) {
            const year = Number.parseInt(m[1], 10);
            const month = Math.max(0, Math.min(11, Number.parseInt(m[2], 10) - 1));
            const day = Math.max(1, Math.min(new Date(year, month + 1, 0).getDate(), Number.parseInt(m[3], 10)));
            const hour = m[4] !== undefined ? Math.max(0, Math.min(23, Number.parseInt(m[4], 10))) : 9;
            const minute = m[5] !== undefined ? Math.max(0, Math.min(59, Number.parseInt(m[5], 10))) : 0;
            return { year, month, day, hour, minute };
        }
        return {
            year: fallbackNow.getFullYear(),
            month: fallbackNow.getMonth(),
            day: fallbackNow.getDate(),
            hour: fallbackNow.getHours(),
            minute: Math.floor(fallbackNow.getMinutes() / 5) * 5,
        };
    }

    function parseDmyShortcut(s, withTime) {
        const dmy = /^(\d{1,2})[./-](\d{1,2})[./-](\d{4})(?:\s+(\d{1,2}):(\d{2}))?$/.exec(s)
            || /^(\d{2})(\d{2})(\d{4})$/.exec(s);
        if (!dmy) return null;
        const [d, m0, y] = [Number(dmy[1]), Number(dmy[2]) - 1, Number(dmy[3])];
        if (m0 < 0 || m0 > 11 || d < 1 || d > new Date(y, m0 + 1, 0).getDate()) return null;
        const h = dmy[4] !== undefined ? Math.min(23, Number(dmy[4])) : 9;
        const min = dmy[5] !== undefined ? Math.min(59, Number(dmy[5])) : 0;
        return formatValue({ year: y, month: m0, day: d, hour: h, minute: min }, withTime);
    }

    /** Parses human shortcuts (`+7d`, `25.12.2026`, `25122026`, `today`, `tomorrow`) into ISO value. */
    function parseShortcutDate(raw, withTime = false, refDate = new Date()) {
        const s = String(raw || "").trim().toLowerCase();
        if (!s) return null;
        let offsetDays = null;
        if (s === "today" || s === "dzis" || s === "dzisiaj") offsetDays = 0;
        else if (s === "tomorrow" || s === "jutro") offsetDays = 1;
        else {
            const rel = /^([+-]\d{1,3})\s*d$/.exec(s);
            if (rel) offsetDays = Number(rel[1]);
        }
        if (offsetDays === null) return parseDmyShortcut(s, withTime);
        const target = new Date(refDate.getTime());
        target.setDate(target.getDate() + offsetDays);
        return formatValue({
            year: target.getFullYear(), month: target.getMonth(), day: target.getDate(),
            hour: target.getHours(), minute: 0,
        }, withTime);
    }

    /** Builds a 42-cell Monday-first calendar matrix for `{year, month0}`. */
    function buildMonthMatrix(year, month0) {
        const startOffset = (new Date(year, month0, 1).getDay() + 6) % 7;
        const cursor = new Date(year, month0, 1 - startOffset);
        const cells = [];
        for (let i = 0; i < 42; i++) {
            cells.push({
                year: cursor.getFullYear(), month: cursor.getMonth(), day: cursor.getDate(),
                iso: formatIsoDate(cursor.getFullYear(), cursor.getMonth(), cursor.getDate()),
                outside: cursor.getMonth() !== month0,
            });
            cursor.setDate(cursor.getDate() + 1);
        }
        return cells;
    }

    function isDateDisabled(isoDate, bounds = {}, todayIso = formatIsoDate(
        new Date().getFullYear(), new Date().getMonth(), new Date().getDate()
    )) {
        if (bounds.block_past_dates && isoDate < todayIso) return true;
        if (typeof bounds.min === "string" && bounds.min.length >= 10 && isoDate < bounds.min.slice(0, 10)) return true;
        return typeof bounds.max === "string" && bounds.max.length >= 10 && isoDate > bounds.max.slice(0, 10);
    }

    function populateWheelItems(wheelEl, max) {
        for (let i = 0; i < max; i++) {
            const item = mkEl("div", "engine-time-wheel__item", pad2(i));
            item.dataset.val = String(i);
            wheelEl.appendChild(item);
        }
    }

    function buildCalendarPaneDom() {
        const calPane = mkEl("div", "engine-dt-cal-pane");
        const nav = mkEl("div", "engine-dt-nav");
        const prevBtn = mkEl("button", "btn btn-sm btn-icon btn-ghost-secondary js-dt-prev");
        prevBtn.type = "button";
        prevBtn.setAttribute("aria-label", __t("Previous month"));
        prevBtn.appendChild(mkIcon("bi-chevron-left"));
        const nextBtn = mkEl("button", "btn btn-sm btn-icon btn-ghost-secondary js-dt-next");
        nextBtn.type = "button";
        nextBtn.setAttribute("aria-label", __t("Next month"));
        nextBtn.appendChild(mkIcon("bi-chevron-right"));
        [prevBtn, mkEl("span", "fw-semibold small js-dt-month-label"), nextBtn].forEach((n) => nav.appendChild(n));

        const wdRow = mkEl("div", "engine-dt-weekdays");
        ["Mo", "Tu", "We", "Th", "Fr", "Sa", "Su"].forEach((d) => wdRow.appendChild(mkEl("span", "", __t(d))));
        [nav, wdRow, mkEl("div", "engine-dt-grid js-dt-grid")].forEach((n) => calPane.appendChild(n));
        return calPane;
    }

    function buildTimePaneDom() {
        const timePane = mkEl("div", "engine-dt-time-pane js-dt-time-pane d-none");
        const wheels = mkEl("div", "engine-time-picker__wheels");
        const wheelH = mkEl("div", "engine-time-wheel js-dt-wheel-h");
        wheelH.dataset.wheel = "hour";
        const wheelM = mkEl("div", "engine-time-wheel js-dt-wheel-m");
        wheelM.dataset.wheel = "minute";
        populateWheelItems(wheelH, 24);
        populateWheelItems(wheelM, 60);
        [mkEl("div", "engine-time-picker__lens"), wheelH, wheelM].forEach((n) => wheels.appendChild(n));
        [mkEl("div", "text-center small fw-semibold font-monospace mb-1 js-dt-time-label", "09:00"), wheels]
            .forEach((n) => timePane.appendChild(n));
        return timePane;
    }

    function ensurePopover() {
        if (popoverEl) return popoverEl;
        popoverEl = mkEl("div", "engine-dt-popover d-none");
        popoverEl.id = "engine-dt-picker-popover";
        popoverEl.setAttribute("role", "dialog");
        popoverEl.setAttribute("aria-label", __t("Select date and time"));

        const body = mkEl("div", "engine-dt-body");
        [buildCalendarPaneDom(), buildTimePaneDom()].forEach((n) => body.appendChild(n));

        const presets = mkEl("div", "engine-time-picker__presets js-dt-presets");
        [["today", "Today"], ["tomorrow", "Tomorrow"], ["+7", "+7 days"], ["+14", "+14 days"], ["eom", "End of month"]]
            .forEach(([k, l]) => {
                const chip = mkEl("button", "engine-time-picker__chip", __t(l));
                chip.type = "button";
                chip.dataset.preset = k;
                presets.appendChild(chip);
            });

        const footer = mkEl("div", "engine-time-picker__footer");
        const clearBtn = mkEl("button", "btn btn-sm btn-ghost-secondary js-dt-clear", __t("Clear"));
        clearBtn.type = "button";
        const applyBtn = mkEl("button", "btn btn-sm btn-primary px-3 js-dt-apply", __t("Apply"));
        applyBtn.type = "button";
        [clearBtn, applyBtn].forEach((n) => footer.appendChild(n));

        [body, presets, footer].forEach((n) => popoverEl.appendChild(n));
        document.body.appendChild(popoverEl);
        bindPopoverEvents();
        return popoverEl;
    }

    function syncTimePane(smooth = false) {
        if (!popoverEl || !includeTime) return;
        const lbl = popoverEl.querySelector(".js-dt-time-label");
        if (lbl) lbl.textContent = `${pad2(selHour)}:${pad2(selMinute)}`;
        [[popoverEl.querySelector(".js-dt-wheel-h"), selHour], [popoverEl.querySelector(".js-dt-wheel-m"), selMinute]]
            .forEach(([wheel, active]) => {
                if (!wheel) return;
                wheel.scrollTo?.({ top: active * ITEM_HEIGHT, behavior: smooth ? "smooth" : "auto" });
                wheel.querySelectorAll(".engine-time-wheel__item").forEach((it) => {
                    it.classList.toggle("is-selected", Number(it.dataset.val || 0) === active);
                });
            });
    }

    function renderPopoverState(scrollSmooth = false) {
        if (!popoverEl) return;
        popoverEl.classList.toggle("has-time-pane", includeTime);
        popoverEl.querySelector(".js-dt-time-pane")?.classList.toggle("d-none", !includeTime);
        const lbl = popoverEl.querySelector(".js-dt-month-label");
        if (lbl) {
            lbl.textContent = new Date(viewYear, viewMonth, 1).toLocaleDateString(
                document.documentElement?.lang || "en", { month: "long", year: "numeric" }
            );
        }
        const now = new Date();
        const todayIso = formatIsoDate(now.getFullYear(), now.getMonth(), now.getDate());
        const selectedIso = formatIsoDate(selYear, selMonth, selDay);
        const grid = popoverEl.querySelector(".js-dt-grid");
        if (grid) {
            grid.textContent = "";
            buildMonthMatrix(viewYear, viewMonth).forEach((c) => {
                const cls = ["engine-dt-day", c.outside ? "is-outside" : "",
                    c.iso === todayIso ? "is-today" : "", c.iso === selectedIso ? "is-selected" : ""]
                    .filter(Boolean).join(" ");
                const dayBtn = mkEl("button", cls, String(c.day));
                dayBtn.type = "button";
                dayBtn.dataset.iso = c.iso;
                dayBtn.disabled = isDateDisabled(c.iso, activeBounds, todayIso);
                grid.appendChild(dayBtn);
            });
        }
        syncTimePane(scrollSmooth);
    }

    function commitToActiveInput() {
        if (!activeInput) return;
        activeInput.value = formatValue(
            { year: selYear, month: selMonth, day: selDay, hour: selHour, minute: selMinute }, includeTime
        );
        activeInput.dispatchEvent(new Event("input", { bubbles: true }));
        activeInput.dispatchEvent(new Event("change", { bubbles: true }));
    }

    function bindPopoverEvents() {
        popoverEl.querySelector(".js-dt-prev")?.addEventListener("click", () => {
            viewMonth -= 1; if (viewMonth < 0) { viewMonth = 11; viewYear -= 1; } renderPopoverState(false);
        });
        popoverEl.querySelector(".js-dt-next")?.addEventListener("click", () => {
            viewMonth += 1; if (viewMonth > 11) { viewMonth = 0; viewYear += 1; } renderPopoverState(false);
        });
        popoverEl.addEventListener("click", (e) => {
            const dayBtn = e.target.closest?.(".engine-dt-day");
            if (dayBtn && !dayBtn.disabled) {
                const p = parseValue(dayBtn.dataset.iso);
                selYear = viewYear = p.year; selMonth = viewMonth = p.month; selDay = p.day;
                renderPopoverState(false);
                if (!includeTime) { commitToActiveInput(); closePopover(); }
                return;
            }
            const wheelItem = e.target.closest?.(".engine-time-wheel__item");
            if (wheelItem) {
                const v = Number(wheelItem.dataset.val || 0);
                if (wheelItem.closest(".engine-time-wheel")?.dataset?.wheel === "hour") selHour = v; else selMinute = v;
                syncTimePane(true);
                return;
            }
            const chip = e.target.closest?.("[data-preset]");
            if (chip) {
                const b = new Date();
                const k = chip.dataset.preset;
                if (k === "tomorrow") b.setDate(b.getDate() + 1);
                else if (k === "+7") b.setDate(b.getDate() + 7);
                else if (k === "+14") b.setDate(b.getDate() + 14);
                else if (k === "eom") b.setMonth(b.getMonth() + 1, 0);
                selYear = viewYear = b.getFullYear(); selMonth = viewMonth = b.getMonth(); selDay = b.getDate();
                renderPopoverState(true);
            }
        });
        [[".js-dt-wheel-h", true], [".js-dt-wheel-m", false]].forEach(([sel, isH]) => {
            const w = popoverEl.querySelector(sel);
            let timer = null;
            w?.addEventListener("scroll", () => {
                if (timer) clearTimeout(timer);
                timer = setTimeout(() => {
                    const idx = Math.max(0, Math.min(isH ? 23 : 59, Math.round(w.scrollTop / ITEM_HEIGHT)));
                    if (isH) selHour = idx; else selMinute = idx;
                    syncTimePane(false);
                }, 45);
            });
        });
        popoverEl.querySelector(".js-dt-clear")?.addEventListener("click", () => {
            if (activeInput) {
                activeInput.value = "";
                activeInput.dispatchEvent(new Event("input", { bubbles: true }));
                activeInput.dispatchEvent(new Event("change", { bubbles: true }));
            }
            closePopover();
        });
        popoverEl.querySelector(".js-dt-apply")?.addEventListener("click", () => {
            commitToActiveInput(); closePopover();
        });
    }

    function openPopover(inputEl, bounds = {}, anchorEl = null) {
        if (!inputEl || inputEl.disabled || inputEl.readOnly) return;
        ensurePopover();
        activeInput = inputEl;
        activeBounds = bounds || {};
        includeTime = inputEl.type === "datetime-local" || inputEl.dataset?.dtMode === "datetime";
        const p = parseValue(inputEl.value);
        selYear = viewYear = p.year; selMonth = viewMonth = p.month; selDay = p.day;
        selHour = p.hour; selMinute = p.minute;
        popoverEl.classList.remove("d-none");
        renderPopoverState(false);
        const rect = (anchorEl || inputEl)?.getBoundingClientRect?.();
        if (rect) {
            const w = includeTime ? 428 : 316;
            const left = Math.max(12, Math.min(rect.left, (globalThis.innerWidth || 1024) - w - 12));
            popoverEl.style.left = `${left + (globalThis.scrollX || 0)}px`;
            popoverEl.style.top = `${rect.bottom + 6 + (globalThis.scrollY || 0)}px`;
        }
    }

    function closePopover() {
        if (!popoverEl) return;
        popoverEl.classList.add("d-none");
        activeInput = null;
    }

    function enhanceDateInput(inputEl, bounds = {}) {
        if (!inputEl || inputEl.dataset?.dtEnhanced === "1" || inputEl.disabled || inputEl.readOnly) return;
        if (inputEl.dataset) inputEl.dataset.dtEnhanced = "1";
        const parent = inputEl.parentElement;
        if (!parent || parent.querySelector?.(".js-trigger-dt-picker")) return;
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn btn-sm btn-outline-secondary js-trigger-dt-picker";
        const isDt = inputEl.type === "datetime-local";
        const label = __t(isDt ? "Select date and time" : "Select date");
        btn.title = label;
        btn.setAttribute("aria-label", label);
        btn.appendChild(mkIcon(isDt ? "bi-calendar2-week" : "bi-calendar-event"));
        btn.addEventListener("click", (e) => {
            e.preventDefault();
            if (popoverEl && !popoverEl.classList.contains("d-none") && activeInput === inputEl) closePopover();
            else openPopover(inputEl, bounds, parent);
        });
        const nextBtn = parent.querySelector?.(".engine-detail-quick-edit-btn, .engine-field-pointer-hint");
        if (nextBtn) parent.insertBefore(btn, nextBtn); else parent.appendChild(btn);
    }

    function init(root = document) {
        (root || document).querySelectorAll?.(
            '.engine-form-field-group input[type="date"], .engine-form-field-group input[type="datetime-local"]'
        )?.forEach((inp) => {
            const row = inp.closest?.("[data-am-mechanism]");
            let bounds = {};
            if (row?.dataset?.amMechanism) {
                try { bounds = JSON.parse(row.dataset.amMechanism)?.bounds || {}; } catch { bounds = {}; }
            }
            enhanceDateInput(inp, bounds);
        });
    }

    if (typeof document !== "undefined") {
        document.addEventListener?.("click", (e) => {
            if (popoverEl && !popoverEl.classList.contains("d-none")
                && !popoverEl.contains(e.target) && !e.target.closest?.(".js-trigger-dt-picker")) closePopover();
        });
        const onKey = (e) => { if (e.key === "Escape") closePopover(); };
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped("engine_dt_picker", onKey);
        } else {
            globalThis.document?.addEventListener?.("keydown", onKey);
        }
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
    }

    globalThis.AmmonlyDateTimePicker = {
        init, open: openPopover, close: closePopover, enhanceDateInput,
        parseValue, formatValue, parseShortcutDate, buildMonthMatrix, isDateDisabled,
    };
})();
