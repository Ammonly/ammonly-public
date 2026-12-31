/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file engine-time-picker.js
 * @description Enterprise visual & keyboard fast-entry time picker with tumbler wheels,
 *              Floating UI collision-aware positioning, smart shorthand normalization (`930` -> `09:30`),
 *              and ArrowUp/ArrowDown segment stepping.
 * @module Engine/TimePicker
 */
(function () {
    "use strict";
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ITEM_HEIGHT = 40;
    let activeInput = null;
    let popoverEl = null;
    let currentHour = 8;
    let currentMinute = 0;

    const pad2 = (num) => String(num).padStart(2, "0");
    const formatTime = (hour, minute) => `${pad2(hour)}:${pad2(minute)}`;

    /** Parses flexible time strings (`08:30`, `830`, `9`, `1645`, `14.30`) into `{hour, minute}`. */
    function parseTime(val) {
        const cleaned = String(val || "").trim().replace(/[.;-]/g, ":");
        if (cleaned.includes(":")) {
            const parts = cleaned.split(":");
            let h = Number.parseInt(parts[0], 10);
            let m = Number.parseInt(parts[1] || "0", 10);
            if (Number.isNaN(h) || h < 0 || h > 23) h = 8;
            if (Number.isNaN(m) || m < 0 || m > 59) m = 0;
            return { hour: h, minute: m };
        }
        const digits = cleaned.replace(/\D/g, "");
        if (!digits) return { hour: 8, minute: 0 };
        if (digits.length <= 2) {
            const h = Number.parseInt(digits, 10);
            return { hour: Math.min(23, Math.max(0, h)), minute: 0 };
        }
        if (digits.length === 3) {
            const h1 = Number.parseInt(digits.slice(0, 1), 10);
            const m1 = Number.parseInt(digits.slice(1), 10);
            if (m1 <= 59) return { hour: h1, minute: m1 };
            const h2 = Math.min(23, Number.parseInt(digits.slice(0, 2), 10));
            const m2 = Math.min(59, Number.parseInt(digits.slice(2), 10) * 10);
            return { hour: h2, minute: m2 };
        }
        const h = Math.min(23, Number.parseInt(digits.slice(0, 2), 10));
        const m = Math.min(59, Number.parseInt(digits.slice(2, 4), 10));
        return { hour: h, minute: m };
    }

    /** Normalizes free-typed shorthand on blur/Enter (`9` -> `09:00`, `930` -> `09:30`, `1645` -> `16:45`). */
    function normalizeShorthandTime(raw) {
        const s = String(raw || "").trim();
        if (!s) return "";
        const p = parseTime(s);
        return formatTime(p.hour, p.minute);
    }

    /** Steps hour or minute segment via ArrowUp/ArrowDown based on caret position. */
    function stepTimeValue(raw, caretPos, delta, minuteStep = 5) {
        const p = parseTime(raw || "08:00");
        const isMinuteSeg = Number(caretPos || 0) > 2;
        let total = p.hour * 60 + p.minute;
        total += isMinuteSeg ? (delta * minuteStep) : (delta * 60);
        const wrapped = ((total % 1440) + 1440) % 1440;
        return {
            formatted: formatTime(Math.floor(wrapped / 60), wrapped % 60),
            selection: isMinuteSeg ? [3, 5] : [0, 2],
        };
    }

    function createPopover() {
        if (popoverEl) return popoverEl;
        popoverEl = document.createElement("div");
        popoverEl.id = "engine-time-picker-popover";
        popoverEl.className = "engine-time-picker-popover d-none";
        popoverEl.setAttribute("role", "dialog");
        popoverEl.setAttribute("aria-label", __t("Select time"));

        const esc = (s) => globalThis.AmmonlyUtils?.escapeHtml?.(s) ?? String(s ?? "");
        globalThis.AmmonlyDom.setSanitizedHtml(popoverEl, `
            <div class="engine-time-picker__header">
                <button type="button" class="engine-time-picker__digit-btn js-digit-hour is-active"
                        data-unit="hour" title="${esc(__t("Select hour"))}">08</button>
                <span class="engine-time-picker__colon">:</span>
                <button type="button" class="engine-time-picker__digit-btn js-digit-minute"
                        data-unit="minute" title="${esc(__t("Select minutes"))}">00</button>
            </div>
            <div class="engine-time-picker__wheels">
                <div class="engine-time-picker__lens"></div>
                <div class="engine-time-picker__fade-top"></div>
                <div class="engine-time-picker__fade-bottom"></div>
                <div class="engine-time-wheel js-wheel-hours" data-wheel="hour"></div>
                <div class="engine-time-wheel js-wheel-minutes" data-wheel="minute"></div>
            </div>
            <div class="engine-time-picker__presets">
                <button type="button" class="engine-time-picker__chip" data-time="08:00">08:00</button>
                <button type="button" class="engine-time-picker__chip" data-time="08:30">08:30</button>
                <button type="button" class="engine-time-picker__chip" data-time="09:00">09:00</button>
                <button type="button" class="engine-time-picker__chip" data-time="12:00">12:00</button>
                <button type="button" class="engine-time-picker__chip" data-time="14:00">14:00</button>
                <button type="button" class="engine-time-picker__chip" data-time="16:00">16:00</button>
                <button type="button" class="engine-time-picker__chip" data-time="17:00">17:00</button>
            </div>
            <div class="engine-time-picker__footer">
                <button type="button" class="btn btn-sm btn-ghost-secondary js-time-btn-clear">
                    ${esc(__t("Clear"))}
                </button>
                <button type="button" class="btn btn-sm btn-ghost-primary js-time-btn-now">${esc(__t("Now"))}</button>
                <button type="button" class="btn btn-sm btn-primary js-time-btn-apply px-3">
                    ${esc(__t("Apply"))}
                </button>
            </div>
        `);

        document.body.appendChild(popoverEl);
        populateWheels();
        bindPopoverEvents();
        return popoverEl;
    }

    function populateWheels() {
        const hourWheel = popoverEl.querySelector(".js-wheel-hours");
        const minWheel = popoverEl.querySelector(".js-wheel-minutes");
        if (!hourWheel || !minWheel) return;

        const mkItems = (max) => Array.from({ length: max }, (_, idx) => globalThis.AmmonlyDom.el("div", {
            className: "engine-time-wheel__item",
            dataset: { val: idx },
            textContent: pad2(idx),
        }));
        globalThis.AmmonlyDom.setChildren(hourWheel, mkItems(24));
        globalThis.AmmonlyDom.setChildren(minWheel, mkItems(60));
    }

    function scrollWheelTo(wheel, index, smooth = true) {
        wheel?.scrollTo?.({ top: index * ITEM_HEIGHT, behavior: smooth ? "smooth" : "auto" });
    }

    function highlightActiveItem(wheel, selectedVal) {
        wheel?.querySelectorAll(".engine-time-wheel__item").forEach((item) => {
            item.classList.toggle("is-selected", Number.parseInt(item.dataset.val || "0", 10) === selectedVal);
        });
    }

    function syncDisplayAndWheels(smooth = true) {
        if (!popoverEl) return;
        const hourBtn = popoverEl.querySelector(".js-digit-hour");
        const minBtn = popoverEl.querySelector(".js-digit-minute");
        if (hourBtn) hourBtn.textContent = pad2(currentHour);
        if (minBtn) minBtn.textContent = pad2(currentMinute);

        const hourWheel = popoverEl.querySelector(".js-wheel-hours");
        const minWheel = popoverEl.querySelector(".js-wheel-minutes");
        scrollWheelTo(hourWheel, currentHour, smooth);
        highlightActiveItem(hourWheel, currentHour);
        scrollWheelTo(minWheel, currentMinute, smooth);
        highlightActiveItem(minWheel, currentMinute);
    }

    function handleWheelScroll(wheel, isHour) {
        const clamped = Math.max(0, Math.min(isHour ? 23 : 59, Math.round(wheel.scrollTop / ITEM_HEIGHT)));
        if (isHour) {
            currentHour = clamped;
            popoverEl.querySelector(".js-digit-hour").textContent = pad2(clamped);
        } else {
            currentMinute = clamped;
            popoverEl.querySelector(".js-digit-minute").textContent = pad2(clamped);
        }
        highlightActiveItem(wheel, clamped);
    }

    function dispatchChange(input) {
        input.dispatchEvent(new Event("input", { bubbles: true }));
        input.dispatchEvent(new Event("change", { bubbles: true }));
    }

    function bindPopoverEvents() {
        if (!popoverEl) return;
        popoverEl.querySelectorAll(".engine-time-picker__digit-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                popoverEl.querySelectorAll(".engine-time-picker__digit-btn")
                    .forEach((b) => b.classList.toggle("is-active", b === btn));
            });
        });
        popoverEl.addEventListener("click", (e) => {
            const item = e.target.closest(".engine-time-wheel__item");
            const wheel = item?.closest(".engine-time-wheel");
            if (!item || !wheel) return;
            const val = Number.parseInt(item.dataset.val || "0", 10);
            if (wheel.dataset.wheel === "hour") currentHour = val; else currentMinute = val;
            syncDisplayAndWheels(true);
        });
        const bindWheel = (sel, isH) => {
            const w = popoverEl.querySelector(sel);
            let timer = null;
            w?.addEventListener("scroll", () => {
                if (timer) clearTimeout(timer);
                timer = setTimeout(() => handleWheelScroll(w, isH), 40);
            });
        };
        bindWheel(".js-wheel-hours", true);
        bindWheel(".js-wheel-minutes", false);

        popoverEl.querySelectorAll(".engine-time-picker__chip").forEach((chip) => {
            chip.addEventListener("click", () => {
                const t = parseTime(chip.dataset.time || "");
                currentHour = t.hour; currentMinute = t.minute;
                syncDisplayAndWheels(true);
                if (activeInput) {
                    activeInput.value = formatTime(currentHour, currentMinute);
                    dispatchChange(activeInput);
                }
                closePopover();
            });
        });
        popoverEl.querySelector(".js-time-btn-clear")?.addEventListener("click", () => {
            if (activeInput) { activeInput.value = ""; dispatchChange(activeInput); }
            closePopover();
        });
        popoverEl.querySelector(".js-time-btn-now")?.addEventListener("click", () => {
            const now = new Date();
            currentHour = now.getHours(); currentMinute = now.getMinutes();
            syncDisplayAndWheels(true);
        });
        popoverEl.querySelector(".js-time-btn-apply")?.addEventListener("click", () => {
            if (activeInput) {
                activeInput.value = formatTime(currentHour, currentMinute);
                dispatchChange(activeInput);
            }
            closePopover();
        });
    }

    function applyFallbackPosition(anchorEl) {
        const rect = anchorEl.getBoundingClientRect();
        let left = Math.max(12, Math.min(rect.left, (globalThis.innerWidth || 1024) - 302));
        let top = rect.bottom + 6;
        if (top + 310 > (globalThis.innerHeight || 768) - 12 && rect.top > 316) top = rect.top - 316;
        popoverEl.style.left = `${left + (globalThis.scrollX || 0)}px`;
        popoverEl.style.top = `${top + (globalThis.scrollY || 0)}px`;
    }

    function positionPopover(anchorEl) {
        if (!popoverEl || !anchorEl) return;
        if ((globalThis.innerWidth || 1024) <= 575) {
            popoverEl.style.left = "";
            popoverEl.style.top = "";
            return;
        }
        const fui = globalThis.FloatingUIDOM;
        if (fui?.computePosition) {
            fui.computePosition(anchorEl, popoverEl, {
                placement: "bottom-start",
                middleware: [fui.offset?.(6), fui.flip?.(), fui.shift?.({ padding: 12 })].filter(Boolean),
            }).then(({ x, y }) => {
                popoverEl.style.left = `${Math.round(x)}px`;
                popoverEl.style.top = `${Math.round(y)}px`;
            }).catch(() => applyFallbackPosition(anchorEl));
            return;
        }
        applyFallbackPosition(anchorEl);
    }

    function openPopover(inputEl, anchorEl) {
        createPopover();
        activeInput = inputEl;
        const parsed = parseTime(inputEl.value);
        currentHour = parsed.hour;
        currentMinute = parsed.minute;
        popoverEl.classList.remove("d-none");
        positionPopover(anchorEl || inputEl);
        syncDisplayAndWheels(false);
    }

    function closePopover() {
        if (!popoverEl || popoverEl.classList.contains("d-none")) return;
        popoverEl.classList.add("d-none");
        activeInput = null;
    }

    function handleTimeInputMask(e) {
        const input = e.target;
        const raw = input.value.replace(/[^0-9:.;]/g, "").replace(/[.;]/g, ":");
        const isDel = String(e.inputType || "").startsWith("delete");
        if (!raw.includes(":") && raw.length >= 3 && !isDel) {
            input.value = normalizeShorthandTime(raw.slice(0, 4));
            return;
        }
        let val = raw;
        if (val.length === 2 && !val.includes(":") && !isDel) {
            const h = Math.min(23, Number.parseInt(val, 10));
            val = `${pad2(h)}:`;
        } else if (val.length === 1 && Number.parseInt(val, 10) > 2 && !isDel) {
            val = `0${val}:`;
        }
        input.value = val.slice(0, 5);
    }

    function handleTimePickerDocClick(e) {
        const btn = e.target.closest(".js-trigger-time-picker");
        if (btn) {
            e.preventDefault();
            const targetId = btn.dataset.target;
            const input = targetId ? document.getElementById(targetId) : btn.parentElement?.querySelector("input");
            if (!input) return;
            if (popoverEl && !popoverEl.classList.contains("d-none") && activeInput === input) closePopover();
            else openPopover(input, btn.parentElement || btn);
            return;
        }
        if (popoverEl && !popoverEl.classList.contains("d-none")
            && !popoverEl.contains(e.target) && !e.target.closest(".engine-time-picker-group")) {
            closePopover();
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        globalThis.document?.addEventListener?.("keydown", handler);
    }

    function initTimePicker() {
        document.addEventListener("click", handleTimePickerDocClick);
        document.addEventListener("input", (e) => {
            if (e.target.matches?.(".js-time-picker-input")) handleTimeInputMask(e);
        });
        document.addEventListener("focusout", (e) => {
            if (e.target?.matches?.(".js-time-picker-input") && e.target.value.trim()) {
                const norm = normalizeShorthandTime(e.target.value);
                if (norm !== e.target.value) { e.target.value = norm; dispatchChange(e.target); }
            }
        });
        registerScopedKeydown("engine_time_picker", (e) => {
            if (e.key === "Escape") { closePopover(); return; }
            if (!e.target?.matches?.(".js-time-picker-input")) return;
            if (e.altKey && e.key === "ArrowDown") {
                e.preventDefault();
                openPopover(e.target, e.target.parentElement || e.target);
            } else if (e.key === "ArrowUp" || e.key === "ArrowDown") {
                e.preventDefault();
                const delta = e.key === "ArrowUp" ? 1 : -1;
                const step = e.shiftKey ? 1 : 5;
                const res = stepTimeValue(e.target.value, e.target.selectionStart ?? 0, delta, step);
                e.target.value = res.formatted;
                e.target.setSelectionRange?.(res.selection[0], res.selection[1]);
                dispatchChange(e.target);
            }
        });
        globalThis.addEventListener?.("resize", () => {
            if (activeInput && popoverEl && !popoverEl.classList.contains("d-none")) {
                positionPopover(activeInput.parentElement || activeInput);
            }
        });
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initTimePicker);
        else initTimePicker();
    }

    globalThis.AmmonlyTimePicker = {
        open: openPopover,
        close: closePopover,
        parseTime,
        formatTime,
        normalizeShorthandTime,
        stepTimeValue,
        pad2,
    };
})();
