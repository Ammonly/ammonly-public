/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file engine-time-picker.js
 * @description Enterprise iOS/Android-style visual time picker with tumbler wheels and manual input mask.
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
    let activeUnit = "hour";
    /** Pads number to two digits. */
    function pad2(num) {
        return String(num).padStart(2, "0");
    }
    /** Formats hours and minutes into HH:MM string. */
    function formatTime(hour, minute) {
        return `${pad2(hour)}:${pad2(minute)}`;
    }
    /** Parses HH:MM string into numeric parts. */
    function parseTime(val) {
        const parts = String(val || "").trim().split(":");
        let h = Number.parseInt(parts[0], 10);
        let m = Number.parseInt(parts[1], 10);
        if (Number.isNaN(h) || h < 0 || h > 23) h = 8;
        if (Number.isNaN(m) || m < 0 || m > 59) m = 0;
        return { hour: h, minute: m };
    }
    /** Builds popover DOM elements on demand. */
    function createPopover() {
        if (popoverEl) return popoverEl;
        popoverEl = document.createElement("div");
        popoverEl.id = "engine-time-picker-popover";
        popoverEl.className = "engine-time-picker-popover d-none";
        popoverEl.setAttribute("role", "dialog");
        popoverEl.setAttribute("aria-label", "Time picker selector");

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
                <button type="button" class="engine-time-picker__chip" data-time="16:00">16:00</button>
                <button type="button" class="engine-time-picker__chip" data-time="16:30">16:30</button>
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

    /** Populates hour (00-23) and minute (00-59) items in the wheels. */
    function populateWheels() {
        const hourWheel = popoverEl.querySelector(".js-wheel-hours");
        const minWheel = popoverEl.querySelector(".js-wheel-minutes");
        if (!hourWheel || !minWheel) return;

        const hourNodes = [];
        for (let h = 0; h < 24; h++) {
            hourNodes.push(globalThis.AmmonlyDom.el("div", {
                className: "engine-time-wheel__item",
                dataset: { val: h },
                textContent: pad2(h),
            }));
        }
        globalThis.AmmonlyDom.setChildren(hourWheel, hourNodes);

        const minNodes = [];
        for (let m = 0; m < 60; m++) {
            minNodes.push(globalThis.AmmonlyDom.el("div", {
                className: "engine-time-wheel__item",
                dataset: { val: m },
                textContent: pad2(m),
            }));
        }
        globalThis.AmmonlyDom.setChildren(minWheel, minNodes);
    }

    /** Scrolls wheel column to target index. */
    function scrollWheelTo(wheel, index, smooth = true) {
        if (!wheel) return;
        const targetScroll = index * ITEM_HEIGHT;
        wheel.scrollTo({
            top: targetScroll,
            behavior: smooth ? "smooth" : "auto",
        });
    }

    /** Synchronizes wheels and digital display with currentHour and currentMinute. */
    function syncDisplayAndWheels(smooth = true) {
        if (!popoverEl) return;
        const hourBtn = popoverEl.querySelector(".js-digit-hour");
        const minBtn = popoverEl.querySelector(".js-digit-minute");
        if (hourBtn) hourBtn.textContent = pad2(currentHour);
        if (minBtn) minBtn.textContent = pad2(currentMinute);

        const hourWheel = popoverEl.querySelector(".js-wheel-hours");
        const minWheel = popoverEl.querySelector(".js-wheel-minutes");
        if (hourWheel) {
            scrollWheelTo(hourWheel, currentHour, smooth);
            highlightActiveItem(hourWheel, currentHour);
        }
        if (minWheel) {
            scrollWheelTo(minWheel, currentMinute, smooth);
            highlightActiveItem(minWheel, currentMinute);
        }
    }

    /** Updates selected visual class on items inside wheel. */
    function highlightActiveItem(wheel, selectedVal) {
        wheel.querySelectorAll(".engine-time-wheel__item").forEach((item) => {
            const val = Number.parseInt(item.dataset.val || "0", 10);
            item.classList.toggle("is-selected", val === selectedVal);
        });
    }

    /** Debounced wheel scroll listener to calculate center snap item. */
    function handleWheelScroll(wheel, isHour) {
        const scrollTop = wheel.scrollTop;
        const idx = Math.round(scrollTop / ITEM_HEIGHT);
        const max = isHour ? 23 : 59;
        const clamped = Math.max(0, Math.min(max, idx));

        if (isHour) {
            currentHour = clamped;
            popoverEl.querySelector(".js-digit-hour").textContent = pad2(clamped);
            highlightActiveItem(wheel, clamped);
        } else {
            currentMinute = clamped;
            popoverEl.querySelector(".js-digit-minute").textContent = pad2(clamped);
            highlightActiveItem(wheel, clamped);
        }
    }

    /** Binds interactive events inside the popover. */
    function bindPopoverEvents() {
        if (!popoverEl) return;

        // Toggle active unit between hour and minute
        popoverEl.querySelectorAll(".engine-time-picker__digit-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                activeUnit = btn.dataset.unit || "hour";
                popoverEl.querySelectorAll(".engine-time-picker__digit-btn").forEach((b) => {
                    b.classList.toggle("is-active", b === btn);
                });
            });
        });

        // Wheel click item
        popoverEl.addEventListener("click", (e) => {
            const item = e.target.closest(".engine-time-wheel__item");
            if (!item) return;
            const wheel = item.closest(".engine-time-wheel");
            if (!wheel) return;
            const val = Number.parseInt(item.dataset.val || "0", 10);
            const isHour = wheel.dataset.wheel === "hour";
            if (isHour) {
                currentHour = val;
            } else {
                currentMinute = val;
            }
            syncDisplayAndWheels(true);
        });

        // Scroll events with debounce timer
        const hourWheel = popoverEl.querySelector(".js-wheel-hours");
        const minWheel = popoverEl.querySelector(".js-wheel-minutes");
        let hTimer = null;
        let mTimer = null;

        hourWheel?.addEventListener("scroll", () => {
            if (hTimer) clearTimeout(hTimer);
            hTimer = setTimeout(() => handleWheelScroll(hourWheel, true), 40);
        });

        minWheel?.addEventListener("scroll", () => {
            if (mTimer) clearTimeout(mTimer);
            mTimer = setTimeout(() => handleWheelScroll(minWheel, false), 40);
        });

        // Presets chips
        popoverEl.querySelectorAll(".engine-time-picker__chip").forEach((chip) => {
            chip.addEventListener("click", () => {
                const t = parseTime(chip.dataset.time || "");
                currentHour = t.hour;
                currentMinute = t.minute;
                syncDisplayAndWheels(true);
            });
        });

        // Clear button
        popoverEl.querySelector(".js-time-btn-clear")?.addEventListener("click", () => {
            if (activeInput) {
                activeInput.value = "";
                dispatchChange(activeInput);
            }
            closePopover();
        });

        // Now button
        popoverEl.querySelector(".js-time-btn-now")?.addEventListener("click", () => {
            const now = new Date();
            currentHour = now.getHours();
            currentMinute = now.getMinutes();
            syncDisplayAndWheels(true);
        });

        // Apply button
        popoverEl.querySelector(".js-time-btn-apply")?.addEventListener("click", () => {
            if (activeInput) {
                activeInput.value = formatTime(currentHour, currentMinute);
                dispatchChange(activeInput);
            }
            closePopover();
        });
    }

    /** Dispatches standard input & change events for Yii3/Vanilla forms. */
    function dispatchChange(input) {
        input.dispatchEvent(new Event("input", { bubbles: true }));
        input.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /** Positions popover relative to input or anchor button. */
    function positionPopover(anchorEl) {
        if (!popoverEl || !anchorEl) return;
        const rect = anchorEl.getBoundingClientRect();
        const popoverWidth = 290;
        const popoverHeight = 310;
        const margin = 6;

        let left = rect.left;
        let top = rect.bottom + margin;

        if (left + popoverWidth > globalThis.innerWidth - 12) {
            left = globalThis.innerWidth - popoverWidth - 12;
        }
        if (left < 12) left = 12;

        if (top + popoverHeight > globalThis.innerHeight - 12 && rect.top > popoverHeight + margin) {
            top = rect.top - popoverHeight - margin;
        }

        popoverEl.style.left = `${left + globalThis.scrollX}px`;
        popoverEl.style.top = `${top + globalThis.scrollY}px`;
    }

    /** Opens time picker popover for given input element. */
    function openPopover(inputEl, anchorEl) {
        createPopover();
        activeInput = inputEl;

        const parsed = parseTime(inputEl.value);
        currentHour = parsed.hour;
        currentMinute = parsed.minute;

        popoverEl.classList.remove("d-none");
        positionPopover(anchorEl || inputEl);
        syncDisplayAndWheels(false);

        // Ensure active unit is hour on open
        activeUnit = "hour";
        popoverEl.querySelectorAll(".engine-time-picker__digit-btn").forEach((b) => {
            b.classList.toggle("is-active", b.dataset.unit === "hour");
        });
    }

    /** Closes time picker popover. */
    function closePopover() {
        if (!popoverEl || popoverEl.classList.contains("d-none")) return;
        popoverEl.classList.add("d-none");
        activeInput = null;
    }

    /** Auto-formatting on typing (e.g. typing 8 -> 08:, typing 1630 -> 16:30). */
    function handleTimeInputMask(e) {
        const input = e.target;
        let val = input.value.replace(/[^0-9:]/g, "");

        if (val.length === 2 && !val.includes(":") && e.inputType !== "deleteContentBackward") {
            const h = Number.parseInt(val, 10);
            if (h > 23) val = "23";
            val += ":";
        } else if (val.length === 1 && Number.parseInt(val, 10) > 2 && e.inputType !== "deleteContentBackward") {
            val = `0${val}:`;
        }

        if (val.length > 5) {
            val = val.slice(0, 5);
        }

        input.value = val;
    }

    function handleTimePickerDocClick(e) {
        const btn = e.target.closest(".js-trigger-time-picker");
        if (btn) {
            e.preventDefault();
            const targetId = btn.dataset.target;
            const input = targetId ? document.getElementById(targetId) : btn.parentElement?.querySelector("input");
            if (!input) return;
            const isOpenForSame = Boolean(
                popoverEl && !popoverEl.classList.contains("d-none") && activeInput === input
            );
            if (isOpenForSame) closePopover();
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
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    /** Global event listeners initialization. */
    function initTimePicker() {
        document.addEventListener("click", handleTimePickerDocClick);
        document.addEventListener("input", (e) => {
            if (e.target.matches(".js-time-picker-input")) {
                handleTimeInputMask(e);
            }
        });
        registerScopedKeydown("engine_time_picker", (e) => {
            if (e.key === "Escape") {
                closePopover();
                return;
            }
            if (e.target?.matches?.(".js-time-picker-input") && e.altKey && e.key === "ArrowDown") {
                e.preventDefault();
                openPopover(e.target, e.target.parentElement || e.target);
            }
        });
        globalThis.addEventListener?.("resize", () => {
            if (activeInput && popoverEl && !popoverEl.classList.contains("d-none")) {
                positionPopover(activeInput.parentElement || activeInput);
            }
        });
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", initTimePicker);
        } else {
            initTimePicker();
        }
    }

    globalThis.AmmonlyTimePicker = {
        open: openPopover,
        close: closePopover,
        parseTime: parseTime,
        formatTime: formatTime,
        pad2: pad2,
    };
})();
