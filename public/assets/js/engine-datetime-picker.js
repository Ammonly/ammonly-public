/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/** @file engine-datetime-picker.js - Monday-first ISO-week Date/Time Picker with Floating UI & range preview. */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ITEM_HEIGHT = 40;
    const pad2 = (n) => String(n).padStart(2, "0");
    const formatIsoDate = (y, m0, d) => `${String(y).padStart(4, "0")}-${pad2(m0 + 1)}-${pad2(d)}`;
    const RANGE_PAIRS = [
        ["start_date", "end_date"], ["date_from", "date_to"], ["valid_from", "valid_to"],
        ["published_from", "published_to"], ["from_date", "to_date"], ["starts_at", "ends_at"],
    ];
    const OFFSETS = { today: 0, dzis: 0, dzisiaj: 0, tomorrow: 1, jutro: 1, yesterday: -1, wczoraj: -1 };
    const mkEl = (t, c = "", x = "") => Object.assign(document.createElement(t), c ? { className: c } : {},
        x !== "" ? { textContent: String(x) } : {});
    const mkBtn = (c, x = "", title = "") => {
        const b = Object.assign(mkEl("button", c, x), { type: "button" });
        if (title) { b.title = title; b.setAttribute("aria-label", title); }
        return b;
    };
    const mkIcon = (cls) => { const i = mkEl("i", `bi ${cls}`); i.setAttribute("aria-hidden", "true"); return i; };
    const st = { input: null, disp: null, bounds: {}, peerIso: "", isEnd: false, hoverIso: "",
        withTime: false, pop: null, vy: 2026, vm: 0, sy: 2026, sm: 0, sd: 1, sh: 9, smin: 0 };
    const computeIsoWeek = (y, m0, day) => {
        const d = new Date(Date.UTC(y, m0, day)); d.setUTCDate(d.getUTCDate() + 4 - (d.getUTCDay() || 7));
        return Math.ceil((((d - new Date(Date.UTC(d.getUTCFullYear(), 0, 1))) / 86400000) + 1) / 7);
    };
    const formatValue = (s, wt) => (wt
        ? `${formatIsoDate(s.year, s.month, s.day)}T${pad2(s.hour ?? 9)}:${pad2(s.minute ?? 0)}`
        : formatIsoDate(s.year, s.month, s.day));

    function parseValue(raw, fb = new Date()) {
        const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2}))?/.exec(String(raw || "").trim());
        if (!m) return { year: fb.getFullYear(), month: fb.getMonth(), day: fb.getDate(),
            hour: fb.getHours(), minute: Math.floor(fb.getMinutes() / 5) * 5 };
        const [year, month] = [Number.parseInt(m[1], 10), Math.max(0, Math.min(11, Number.parseInt(m[2], 10) - 1))];
        return { year, month, day: Math.max(1, Math.min(new Date(year, month + 1, 0).getDate(), Number(m[3]))),
            hour: m[4] !== undefined ? Math.max(0, Math.min(23, Number(m[4]))) : 9,
            minute: m[5] !== undefined ? Math.max(0, Math.min(59, Number(m[5]))) : 0 };
    }

    function parseDmyShortcut(s, withTime) {
        const iso = /^(\d{4})-(\d{1,2})-(\d{1,2})(?:[t\s]+(\d{1,2}):(\d{2}))?$/.exec(s);
        const dmy = iso ? [iso[0], iso[3], iso[2], iso[1], iso[4], iso[5]]
            : (/^(\d{1,2})[./-](\d{1,2})[./-](\d{2}|\d{4})(?:\s+(\d{1,2}):(\d{2}))?$/.exec(s)
                || /^(\d{2})(\d{2})(\d{4})$/.exec(s));
        if (!dmy) return null;
        const [d, m0, rawY] = [Number(dmy[1]), Number(dmy[2]) - 1, Number(dmy[3])];
        const y = rawY < 100 ? (2000 + rawY) : rawY;
        if (m0 < 0 || m0 > 11 || d < 1 || d > new Date(y, m0 + 1, 0).getDate()) return null;
        const [h, min] = [dmy[4] !== undefined ? Number(dmy[4]) : 9, dmy[5] !== undefined ? Number(dmy[5]) : 0];
        return (h <= 23 && min <= 59) ? formatValue({ year: y, month: m0, day: d, hour: h, minute: min }, withTime)
            : null;
    }

    function parseShortcutDate(raw, withTime = false, refDate = new Date()) {
        const s = String(raw || "").trim().toLowerCase();
        if (!s) return null;
        const ext = globalThis.AmmonlyDateTimeFastInput?.parseExtendedShortcut?.(s, withTime, refDate);
        if (ext) return ext;
        if (s === "eom") {
            const e = new Date(refDate.getFullYear(), refDate.getMonth() + 1, 0);
            return formatValue({ year: e.getFullYear(), month: e.getMonth(), day: e.getDate(), hour: 9, minute: 0 },
                withTime);
        }
        const rel = /^([+-]\d{1,3})\s*d$/.exec(s);
        let off = OFFSETS[s];
        if (off === undefined && rel) off = Number(rel[1]);
        if (off === undefined) return parseDmyShortcut(s, withTime);
        const t = new Date(refDate.getTime()); t.setDate(t.getDate() + off);
        return formatValue({ year: t.getFullYear(), month: t.getMonth(), day: t.getDate(),
            hour: t.getHours(), minute: 0 }, withTime);
    }

    function buildMonthMatrix(year, month0) {
        const cursor = new Date(year, month0, 1 - ((new Date(year, month0, 1).getDay() + 6) % 7));
        return Array.from({ length: 42 }, () => {
            const [cy, cm, cd] = [cursor.getFullYear(), cursor.getMonth(), cursor.getDate()];
            const cell = { year: cy, month: cm, day: cd, iso: formatIsoDate(cy, cm, cd),
                isoWeek: computeIsoWeek(cy, cm, cd), outside: cm !== month0 };
            cursor.setDate(cd + 1); return cell;
        });
    }

    function isDateDisabled(iso, bounds = {}, today = formatIsoDate(
        new Date().getFullYear(), new Date().getMonth(), new Date().getDate()
    )) {
        if (bounds.block_past_dates && iso < today) return true;
        if (typeof bounds.min === "string" && bounds.min.length >= 10 && iso < bounds.min.slice(0, 10)) return true;
        return typeof bounds.max === "string" && bounds.max.length >= 10 && iso > bounds.max.slice(0, 10);
    }
    function resolvePairedRangeContext(inputEl) {
        const name = inputEl?.name || inputEl?.dataset?.fieldKey || "";
        const form = inputEl?.closest?.("form, .modal-body, .offcanvas-body, .card-body");
        const pair = (name && form) ? RANGE_PAIRS.find(([a, b]) => name === a || name === b) : null;
        if (!pair) return { peerIso: "", isEnd: false, peerInput: null };
        const isEnd = name === pair[1];
        const key = isEnd ? pair[0] : pair[1];
        const peer = form.querySelector?.(`[name="${key}"], #field-${key}`);
        const pv = String(peer?.value || "").slice(0, 10);
        return { peerIso: /^\d{4}-\d{2}-\d{2}$/.test(pv) ? pv : "", isEnd, peerInput: peer };
    }

    function mkWheel(cls, unit, max) {
        const w = mkEl("div", `engine-time-wheel ${cls}`); w.dataset.wheel = unit;
        for (let i = 0; i < max; i++) {
            const it = mkEl("div", "engine-time-wheel__item", pad2(i)); it.dataset.val = String(i); w.appendChild(it);
        }
        return w;
    }

    function buildPopoverDom() {
        const pop = Object.assign(mkEl("div", "engine-dt-popover d-none"), { id: "engine-dt-picker-popover" });
        pop.setAttribute("role", "dialog"); pop.setAttribute("aria-label", __t("Select date and time"));
        const prevB = mkBtn("btn btn-sm btn-icon btn-ghost-secondary js-dt-prev", "", __t("Previous month"));
        prevB.appendChild(mkIcon("bi-chevron-left"));
        const nextB = mkBtn("btn btn-sm btn-icon btn-ghost-secondary js-dt-next", "", __t("Next month"));
        nextB.appendChild(mkIcon("bi-chevron-right"));
        const yearInp = Object.assign(mkEl("input", "form-control form-control-sm js-dt-year-jump"),
            { type: "number", min: "1900", max: "2100" });
        yearInp.setAttribute("aria-label", __t("Year"));
        const titleWrap = mkEl("div", "d-flex align-items-center gap-1");
        titleWrap.append(mkEl("span", "fw-semibold small js-dt-month-label"), yearInp);
        const nav = mkEl("div", "engine-dt-nav"); nav.append(prevB, titleWrap, nextB);
        const wdRow = mkEl("div", "engine-dt-weekdays engine-dt-weekdays--with-kw");
        wdRow.appendChild(mkEl("span", "engine-dt-kw-head", __t("Wk")));
        ["Mo", "Tu", "We", "Th", "Fr", "Sa", "Su"].forEach((d) => wdRow.appendChild(mkEl("span", "", __t(d))));
        const calPane = mkEl("div", "engine-dt-cal-pane");
        calPane.append(nav, wdRow, mkEl("div", "engine-dt-grid engine-dt-grid--with-kw js-dt-grid"));
        const wheels = mkEl("div", "engine-time-picker__wheels");
        wheels.append(mkEl("div", "engine-time-picker__lens"),
            mkWheel("js-dt-wheel-h", "hour", 24), mkWheel("js-dt-wheel-m", "minute", 60));
        const timePane = mkEl("div", "engine-dt-time-pane js-dt-time-pane d-none");
        timePane.append(mkEl("div", "text-center small fw-semibold font-monospace mb-1 js-dt-time-label", "09:00"),
            wheels);
        const body = mkEl("div", "engine-dt-body"); body.append(calPane, timePane);
        const presets = mkEl("div", "engine-time-picker__presets js-dt-presets");
        [["today", "Today"], ["tomorrow", "Tomorrow"], ["+7", "+7 days"], ["+14", "+14 days"],
            ["+30", "+30 days"], ["eom", "End of month"]].forEach(([k, l]) => {
            const c = mkBtn("engine-time-picker__chip", __t(l)); c.dataset.preset = k; presets.appendChild(c);
        });
        const footer = mkEl("div", "engine-time-picker__footer");
        footer.append(mkBtn("btn btn-sm btn-ghost-secondary js-dt-clear", __t("Clear")),
            mkEl("span", "extra-small text-body-secondary font-monospace js-dt-range-hint"),
            mkBtn("btn btn-sm btn-primary px-3 js-dt-apply", __t("Apply")));
        pop.append(body, presets, footer); document.body.appendChild(pop);
        return pop;
    }

    function syncTimePane(smooth = false) {
        if (!st.pop || !st.withTime) return;
        const lbl = st.pop.querySelector(".js-dt-time-label");
        if (lbl) lbl.textContent = `${pad2(st.sh)}:${pad2(st.smin)}`;
        [[st.pop.querySelector(".js-dt-wheel-h"), st.sh], [st.pop.querySelector(".js-dt-wheel-m"), st.smin]]
            .forEach(([w, active]) => {
                w?.scrollTo?.({ top: active * ITEM_HEIGHT, behavior: smooth ? "smooth" : "auto" });
                w?.querySelectorAll(".engine-time-wheel__item")
                    .forEach((it) => it.classList.toggle("is-selected", Number(it.dataset.val || 0) === active));
            });
    }

    function computeRangeCls(iso, selIso) {
        if (!st.peerIso) return "";
        const b = st.hoverIso || selIso;
        const [lo, hi] = st.peerIso <= b ? [st.peerIso, b] : [b, st.peerIso];
        if (iso === lo && iso === hi) return "is-range-start is-range-end";
        if (iso === lo) return "is-range-start";
        if (iso === hi) return "is-range-end";
        return (iso > lo && iso < hi) ? "is-in-range" : "";
    }

    function renderGridCells(grid, today, selIso) {
        grid.textContent = "";
        buildMonthMatrix(st.vy, st.vm).forEach((c, idx) => {
            if (idx % 7 === 0) grid.appendChild(mkEl("span", "engine-dt-kw-cell", String(c.isoWeek)));
            const cls = ["engine-dt-day", c.outside ? "is-outside" : "", c.iso === today ? "is-today" : "",
                c.iso === selIso ? "is-selected" : "", computeRangeCls(c.iso, selIso)].filter(Boolean).join(" ");
            const b = mkBtn(cls, String(c.day));
            b.dataset.iso = c.iso; b.disabled = isDateDisabled(c.iso, st.bounds, today);
            grid.appendChild(b);
        });
    }

    function renderPopoverState(scrollSmooth = false) {
        if (!st.pop) return;
        st.pop.classList.toggle("has-time-pane", st.withTime);
        st.pop.querySelector(".js-dt-time-pane")?.classList.toggle("d-none", !st.withTime);
        const lbl = st.pop.querySelector(".js-dt-month-label");
        const lang = document.documentElement?.lang || "en";
        if (lbl) lbl.textContent = new Date(st.vy, st.vm, 1).toLocaleDateString(lang, { month: "long" });
        const yearInp = st.pop.querySelector(".js-dt-year-jump");
        if (yearInp && document.activeElement !== yearInp) yearInp.value = String(st.vy);
        const hint = st.pop.querySelector(".js-dt-range-hint");
        const op = st.isEnd ? "≥" : "≤";
        if (hint) hint.textContent = st.peerIso ? `${op} ${st.peerIso}` : "";
        const now = new Date();
        const today = formatIsoDate(now.getFullYear(), now.getMonth(), now.getDate());
        const grid = st.pop.querySelector(".js-dt-grid");
        if (grid) renderGridCells(grid, today, formatIsoDate(st.sy, st.sm, st.sd));
        syncTimePane(scrollSmooth);
    }

    function commitToActiveInput() {
        if (!st.input) return;
        const val = formatValue({ year: st.sy, month: st.sm, day: st.sd, hour: st.sh, minute: st.smin }, st.withTime);
        st.input.value = val;
        st.input.dispatchEvent(new Event("input", { bubbles: true }));
        st.input.dispatchEvent(new Event("change", { bubbles: true }));
        const rc = resolvePairedRangeContext(st.input);
        if (!rc.isEnd && rc.peerInput && rc.peerIso && rc.peerIso < val.slice(0, 10)) {
            const peerDt = rc.peerInput.dataset?.dtMode === "datetime" || rc.peerInput.type === "datetime-local";
            rc.peerInput.value = peerDt ? `${val.slice(0, 10)}T${pad2(st.sh)}:${pad2(st.smin)}` : val.slice(0, 10);
            rc.peerInput.dispatchEvent(new Event("input", { bubbles: true }));
            rc.peerInput.dispatchEvent(new Event("change", { bubbles: true }));
        }
    }

    function shiftMonth(d) {
        st.vm += d; if (st.vm < 0) { st.vm = 11; st.vy -= 1; } else if (st.vm > 11) { st.vm = 0; st.vy += 1; }
        renderPopoverState(false);
    }
    function handlePopClick(e) {
        const dayBtn = e.target.closest?.(".engine-dt-day");
        if (dayBtn && !dayBtn.disabled) {
            const p = parseValue(dayBtn.dataset.iso);
            st.sy = st.vy = p.year; st.sm = st.vm = p.month; st.sd = p.day; renderPopoverState(false);
            if (!st.withTime) { commitToActiveInput(); closePopover(); }
            return;
        }
        const wi = e.target.closest?.(".engine-time-wheel__item");
        if (wi) {
            if (wi.closest(".engine-time-wheel")?.dataset?.wheel === "hour") st.sh = Number(wi.dataset.val || 0);
            else st.smin = Number(wi.dataset.val || 0);
            syncTimePane(true); return;
        }
        const chip = e.target.closest?.("[data-preset]");
        if (!chip) return;
        const [b, k] = [new Date(), chip.dataset.preset];
        if (k === "tomorrow") b.setDate(b.getDate() + 1);
        else if (k === "eom") b.setMonth(b.getMonth() + 1, 0);
        else if (k !== "today") b.setDate(b.getDate() + Number(k));
        st.sy = st.vy = b.getFullYear(); st.sm = st.vm = b.getMonth(); st.sd = b.getDate();
        renderPopoverState(true);
        if (!st.withTime) { commitToActiveInput(); closePopover(); }
    }

    function bindWheelScroll(pop, sel, isH) {
        const w = pop.querySelector(sel);
        let t = null;
        w?.addEventListener("scroll", () => {
            if (t) clearTimeout(t);
            t = setTimeout(() => {
                const idx = Math.max(0, Math.min(isH ? 23 : 59, Math.round(w.scrollTop / ITEM_HEIGHT)));
                if (isH) st.sh = idx; else st.smin = idx;
                syncTimePane(false);
            }, 45);
        });
    }

    function bindPopoverEvents(pop) {
        pop.querySelector(".js-dt-prev")?.addEventListener("click", () => shiftMonth(-1));
        pop.querySelector(".js-dt-next")?.addEventListener("click", () => shiftMonth(1));
        pop.querySelector(".js-dt-year-jump")?.addEventListener("change", (e) => {
            const y = Number.parseInt(e.target.value, 10);
            if (y >= 1900 && y <= 2100) { st.vy = y; renderPopoverState(false); }
        });
        pop.addEventListener("mouseover", (e) => {
            const d = e.target.closest?.(".engine-dt-day");
            if (st.peerIso && d?.dataset?.iso && d.dataset.iso !== st.hoverIso) {
                st.hoverIso = d.dataset.iso; renderPopoverState(false);
            }
        });
        pop.addEventListener("keydown", (e) => {
            if (e.target?.classList?.contains("js-dt-year-jump")) return;
            const nav = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
            if (nav[e.key]) {
                e.preventDefault();
                const d = new Date(st.sy, st.sm, st.sd + nav[e.key]);
                st.sy = st.vy = d.getFullYear(); st.sm = st.vm = d.getMonth(); st.sd = d.getDate();
                renderPopoverState(false);
            } else if (e.key === "PageUp" || e.key === "PageDown") {
                e.preventDefault(); shiftMonth(e.key === "PageUp" ? -1 : 1);
            } else if (e.key === "Enter" && !e.target?.closest?.("button")) {
                e.preventDefault(); commitToActiveInput(); closePopover();
            }
        });
        pop.addEventListener("click", handlePopClick);
        bindWheelScroll(pop, ".js-dt-wheel-h", true);
        bindWheelScroll(pop, ".js-dt-wheel-m", false);
        pop.querySelector(".js-dt-clear")?.addEventListener("click", () => {
            if (st.input) {
                st.input.value = "";
                st.input.dispatchEvent(new Event("input", { bubbles: true }));
                st.input.dispatchEvent(new Event("change", { bubbles: true }));
            }
            closePopover();
        });
        pop.querySelector(".js-dt-apply")?.addEventListener("click", () => { commitToActiveInput(); closePopover(); });
    }

    function applyFallbackPos(anchor) {
        if (!st.pop) return;
        if ((globalThis.innerWidth || 1024) <= 575) { st.pop.style.left = ""; st.pop.style.top = ""; return; }
        const rect = anchor?.getBoundingClientRect?.();
        if (!rect) return;
        const maxLeft = (globalThis.innerWidth || 1024) - (st.withTime ? 448 : 340) - 12;
        st.pop.style.left = `${Math.max(12, Math.min(rect.left, maxLeft)) + (globalThis.scrollX || 0)}px`;
        st.pop.style.top = `${rect.bottom + 6 + (globalThis.scrollY || 0)}px`;
    }

    function positionPopoverDom(anchor) {
        if ((globalThis.innerWidth || 1024) <= 575) { st.pop.style.left = ""; st.pop.style.top = ""; return; }
        const fui = globalThis.FloatingUIDOM;
        if (!fui?.computePosition) { applyFallbackPos(anchor); return; }
        fui.computePosition(anchor, st.pop, {
            placement: "bottom-start",
            middleware: [fui.offset?.(6), fui.flip?.(), fui.shift?.({ padding: 12 })].filter(Boolean),
        }).then(({ x, y }) => { st.pop.style.left = `${Math.round(x)}px`; st.pop.style.top = `${Math.round(y)}px`; })
            .catch(() => applyFallbackPos(anchor));
    }

    function openPopover(inputEl, bounds = {}, anchorEl = null) {
        if (!inputEl || inputEl.disabled || inputEl.readOnly) return;
        if (!st.pop) { st.pop = buildPopoverDom(); bindPopoverEvents(st.pop); }
        st.input = inputEl; st.disp = anchorEl?.querySelector?.(".js-am-smart-dt-display") || inputEl;
        st.withTime = inputEl.type === "datetime-local" || inputEl.dataset?.dtMode === "datetime";
        const rc = resolvePairedRangeContext(inputEl);
        st.peerIso = rc.peerIso; st.isEnd = rc.isEnd; st.hoverIso = ""; st.bounds = { ...(bounds || {}) };
        if (st.isEnd && st.peerIso && (!st.bounds.min || st.bounds.min < st.peerIso)) st.bounds.min = st.peerIso;
        const p = parseValue(inputEl.value);
        st.sy = st.vy = p.year; st.sm = st.vm = p.month; st.sd = p.day; st.sh = p.hour; st.smin = p.minute;
        st.pop.classList.remove("d-none"); renderPopoverState(false);
        positionPopoverDom(anchorEl || inputEl);
    }

    function closePopover() {
        if (!st.pop || st.pop.classList.contains("d-none")) return;
        st.pop.classList.add("d-none"); const f = st.disp; st.input = null; st.disp = null; f?.focus?.();
    }

    function enhanceDateInput(inputEl, bounds = {}) {
        if (!inputEl || inputEl.dataset?.dtEnhanced === "1" || inputEl.disabled || inputEl.readOnly) return;
        if (inputEl.dataset) inputEl.dataset.dtEnhanced = "1";
        if (globalThis.AmmonlyDateTimeFastInput?.upgradeInput) {
            globalThis.AmmonlyDateTimeFastInput.upgradeInput(inputEl, bounds, openPopover, closePopover);
            return;
        }
        const p = inputEl.parentElement;
        if (!p || p.querySelector?.(".js-trigger-dt-picker")) return;
        const isDt = inputEl.type === "datetime-local" || inputEl.dataset?.dtMode === "datetime";
        const btn = mkBtn("btn btn-sm btn-outline-secondary js-trigger-dt-picker", "",
            __t(isDt ? "Select date and time" : "Select date"));
        btn.appendChild(mkIcon(isDt ? "bi-calendar2-week" : "bi-calendar-event"));
        btn.addEventListener("click", (e) => {
            e.preventDefault();
            if (st.pop && !st.pop.classList.contains("d-none") && st.input === inputEl) closePopover();
            else openPopover(inputEl, bounds, p);
        });
        const nb = p.querySelector?.(".engine-detail-quick-edit-btn, .engine-field-pointer-hint");
        if (nb) p.insertBefore(btn, nb); else p.appendChild(btn);
    }

    function init(root = document) {
        const sel = '.engine-form-field-group input[type="date"], '
            + '.engine-form-field-group input[type="datetime-local"]';
        (root || document).querySelectorAll?.(sel)?.forEach((inp) => {
            const raw = inp.closest?.("[data-am-mechanism]")?.dataset?.amMechanism;
            let b = {};
            if (raw) { try { b = JSON.parse(raw)?.bounds || {}; } catch { b = {}; } }
            if (inp.min && !b.min) b.min = inp.min;
            if (inp.max && !b.max) b.max = inp.max;
            enhanceDateInput(inp, b);
        });
    }

    if (typeof document !== "undefined") {
        document.addEventListener?.("click", (e) => {
            const isTrig = e.target.closest?.(".js-trigger-dt-picker, .js-am-smart-dt-wrap");
            if (st.pop && !st.pop.classList.contains("d-none") && !st.pop.contains(e.target) && !isTrig) closePopover();
        });
        const onKey = (e) => { if (e.key === "Escape") closePopover(); };
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped("engine_dt_picker", onKey);
        } else globalThis.document?.addEventListener?.("keydown", onKey);
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
    }
    globalThis.AmmonlyDateTimePicker = {
        init, open: openPopover, close: closePopover, enhanceDateInput, computeIsoWeek, parseValue, formatValue,
        parseShortcutDate, buildMonthMatrix, isDateDisabled,
    };
})();
