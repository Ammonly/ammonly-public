/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file datetime-fast-input.js
 * @description Single-icon fast keyboard Date/DateTime input upgrading native `<input type="date|datetime-local">`
 *              with segmented typing (`DD.MM.YYYY`), ArrowUp/Down segment stepping, and live NLP shortcut preview.
 * @module EngineUiTypes/DateTimeFastInput
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function mkEl(tag, cls = "", text = "") {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== "") el.textContent = String(text);
        return el;
    }

    function isPolishOrEuOrder() {
        const lang = String(globalThis.document?.documentElement?.lang || "en").toLowerCase();
        return !lang.startsWith("en-us");
    }

    function resolvePlaceholder(withTime) {
        const eu = isPolishOrEuOrder();
        if (withTime) return eu ? "DD.MM.RRRR GG:MM" : "YYYY-MM-DD HH:MM";
        return eu ? "DD.MM.RRRR (+7d)" : "YYYY-MM-DD (+7d)";
    }

    function isoToDisplay(isoRaw, withTime) {
        const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2}))?/.exec(String(isoRaw || "").trim());
        if (!m) return "";
        const dateStr = isPolishOrEuOrder() ? `${m[3]}.${m[2]}.${m[1]}` : `${m[1]}-${m[2]}-${m[3]}`;
        return withTime ? `${dateStr} ${m[4] || "09"}:${m[5] || "00"}` : dateStr;
    }

    function formatPureDigitChunks(d, withTime) {
        const parts = [d.slice(0, 2), d.slice(2, 4), d.slice(4, 8)].filter(Boolean);
        let out = parts.join(".");
        if (withTime && d.length > 8) out += ` ${d.slice(8, 10)}`;
        if (withTime && d.length > 10) out += `:${d.slice(10, 12)}`;
        return out;
    }

    function autoMaskDigits(rawText, withTime, isDeletion) {
        if (isDeletion || !isPolishOrEuOrder() || !/^\d+$/.test(rawText)) return rawText;
        const d = rawText.slice(0, withTime ? 12 : 8);
        return d.length >= 3 ? formatPureDigitChunks(d, withTime) : rawText;
    }

    function resolveDateSegmentUnit(pos, eu) {
        if (eu) {
            if (pos <= 2) return "day";
            return pos <= 5 ? "month" : "year";
        }
        if (pos <= 4) return "year";
        return pos <= 7 ? "month" : "day";
    }

    function applySegmentDelta(d, pos, withTime, eu, delta) {
        if (withTime && pos >= 11) {
            if (pos <= 13) d.setHours(d.getHours() + delta);
            else d.setMinutes(d.getMinutes() + delta * 5);
            return;
        }
        const unit = resolveDateSegmentUnit(pos, eu);
        if (unit === "day") d.setDate(d.getDate() + delta);
        else if (unit === "month") d.setMonth(d.getMonth() + delta);
        else d.setFullYear(d.getFullYear() + delta);
    }

    function stepIsoSegment(isoVal, withTime, caretPos, displayVal, delta) {
        const picker = globalThis.AmmonlyDateTimePicker;
        if (!picker) return null;
        const now = new Date();
        const fallback = picker.formatValue({
            year: now.getFullYear(), month: now.getMonth(), day: now.getDate(), hour: 9, minute: 0,
        }, withTime);
        const p = picker.parseValue(isoVal || fallback);
        const d = new Date(p.year, p.month, p.day, p.hour, p.minute);
        const pos = Math.max(0, Number(caretPos || 0));
        applySegmentDelta(d, pos, withTime, isPolishOrEuOrder(), delta);
        const nextIso = picker.formatValue({
            year: d.getFullYear(), month: d.getMonth(), day: d.getDate(),
            hour: d.getHours(), minute: d.getMinutes(),
        }, withTime);
        return { nextIso, keepPos: Math.min(pos, (displayVal || "").length || 10) };
    }

    const WEEKDAYS = {
        mon: 1, pon: 1, pn: 1, poniedzialek: 1, tue: 2, wt: 2, wtorek: 2, wed: 3, sr: 3, sroda: 3,
        thu: 4, czw: 4, cz: 4, czwartek: 4, fri: 5, pt: 5, piatek: 5, sat: 6, sob: 6, so: 6, sobota: 6,
        sun: 0, nd: 0, niedz: 0, niedziela: 0,
    };

    function stripDiacritics(s) {
        return String(s || "").normalize("NFD").replaceAll(/[\u0300-\u036f]/g, "").replaceAll(/[\u0142\u0141]/g, "l");
    }

    function resolveExtendedDate(token, refDate) {
        const t = stripDiacritics(token).toLowerCase().trim();
        const b = new Date(refDate.getTime());
        if (t === "now" || t === "teraz") return b;
        if (t === "koniec miesiaca") return new Date(b.getFullYear(), b.getMonth() + 1, 0, 9, 0);
        if (t === "bom" || t === "poczatek miesiaca") return new Date(b.getFullYear(), b.getMonth(), 1, 9, 0);
        if (t === "eoy" || t === "koniec roku") return new Date(b.getFullYear(), 11, 31, 9, 0);
        if (WEEKDAYS[t] !== undefined) {
            b.setDate(b.getDate() + (((WEEKDAYS[t] - b.getDay() + 7) % 7) || 7));
            return b;
        }
        const rel = /^([+-]\d{1,3})\s*(dni|days?|w|tyg|weeks?|m|mies|months?|y|r|years?)$/.exec(t);
        if (!rel) return null;
        const [n, u] = [Number(rel[1]), rel[2]];
        if (u.startsWith("d")) { b.setDate(b.getDate() + n); return b; }
        if (u.startsWith("w") || u.startsWith("tyg")) { b.setDate(b.getDate() + n * 7); return b; }
        const tm = b.getMonth() + (u.startsWith("m") ? n : n * 12);
        const [y, m0] = [b.getFullYear() + Math.floor(tm / 12), ((tm % 12) + 12) % 12];
        return new Date(y, m0, Math.min(b.getDate(), new Date(y, m0 + 1, 0).getDate()), b.getHours(), 0);
    }

    function resolveBaseKeyword(tok, refDate) {
        if (tok === "today" || tok === "dzis" || tok === "dzisiaj") return new Date(refDate.getTime());
        if (tok === "tomorrow" || tok === "jutro") return new Date(refDate.getTime() + 86400000);
        return null;
    }

    function parseExtendedShortcut(raw, withTime = false, refDate = new Date()) {
        const picker = globalThis.AmmonlyDateTimePicker;
        if (!picker?.formatValue) return null;
        const s = String(raw || "").trim().toLowerCase();
        const tail = /^(.*?)\s+(\d{1,2}):(\d{2})$/.exec(s);
        const eh = tail ? Number(tail[2]) : null;
        const em = tail ? Number(tail[3]) : null;
        if (eh !== null && (eh > 23 || em > 59)) return null;
        const tok = tail ? tail[1].trim() : s;
        const simple = tail ? resolveBaseKeyword(tok, refDate) : null;
        const target = simple || resolveExtendedDate(tok, refDate);
        if (!target) return null;
        const isNow = s === "now" || s === "teraz";
        return picker.formatValue({
            year: target.getFullYear(), month: target.getMonth(), day: target.getDate(),
            hour: eh ?? target.getHours(), minute: em ?? (isNow ? target.getMinutes() : 0),
        }, withTime);
    }

    function resolveCandidateIso(text, withTime, refDate = new Date()) {
        const trimmed = String(text || "").trim();
        if (!trimmed) return "";
        return globalThis.AmmonlyDateTimePicker?.parseShortcutDate?.(trimmed, withTime, refDate) || null;
    }

    function armImplicitSubmitGuard(form) {
        if (!form) return;
        form._amBlockImplicitEnterUntil = Date.now() + 120;
        if (form._amEnterSubmitGuardBound) return;
        form._amEnterSubmitGuardBound = true;
        form.addEventListener("submit", (ev) => {
            if (!ev.submitter && (form._amBlockImplicitEnterUntil || 0) > Date.now()) {
                ev.preventDefault();
                ev.stopImmediatePropagation?.();
            }
        }, true);
    }

    function installBackingValueObserver(backingInput, syncFromBacking) {
        const proto = Object.getPrototypeOf(backingInput);
        const desc = proto ? Object.getOwnPropertyDescriptor(proto, "value") : null;
        if (!desc?.get || !desc?.set || backingInput._amValueHooked) return;
        backingInput._amValueHooked = true;
        Object.defineProperty(backingInput, "value", {
            configurable: true,
            get() { return desc.get.call(this); },
            set(v) {
                desc.set.call(this, v);
                if (!this._amInternalSync) syncFromBacking();
            },
        });
    }

    function bindFastInputEvents(ctx) {
        const { backingInput, displayInp, previewBadge, btn, wrap, bounds, withTime, openPopover, closePopover } = ctx;
        const setBackingIso = (nextIso, fireChange = false) => {
            if (backingInput.value === nextIso && !fireChange) return;
            backingInput._amInternalSync = true;
            backingInput.value = nextIso;
            backingInput._amInternalSync = false;
            backingInput.dispatchEvent(new Event("input", { bubbles: true }));
            if (fireChange) backingInput.dispatchEvent(new Event("change", { bubbles: true }));
        };

        const commitOrRestore = () => {
            previewBadge.classList.add("d-none");
            const trimmed = displayInp.value.trim();
            if (!trimmed) {
                displayInp.classList.remove("is-invalid");
                displayInp.setCustomValidity?.("");
                setBackingIso("", true);
                return;
            }
            const candidate = resolveCandidateIso(trimmed, withTime);
            if (candidate) {
                displayInp.classList.remove("is-invalid");
                displayInp.setCustomValidity?.("");
                displayInp.value = isoToDisplay(candidate, withTime);
                setBackingIso(candidate, true);
            } else {
                displayInp.classList.add("is-invalid");
                displayInp.setCustomValidity?.(__t("Invalid format."));
                setBackingIso("", true);
            }
        };

        displayInp.addEventListener("input", (e) => {
            const isDel = String(e?.inputType || "").startsWith("delete");
            const masked = autoMaskDigits(displayInp.value, withTime, isDel);
            if (masked !== displayInp.value) displayInp.value = masked;
            const trimmed = displayInp.value.trim();
            if (!trimmed) {
                previewBadge.classList.add("d-none");
                displayInp.classList.remove("is-invalid");
                setBackingIso("", false);
                return;
            }
            const candidate = resolveCandidateIso(trimmed, withTime);
            if (!candidate) { previewBadge.classList.add("d-none"); return; }
            displayInp.classList.remove("is-invalid");
            displayInp.setCustomValidity?.("");
            setBackingIso(candidate, false);
            const showPill = /[a-zA-Z+-]/.test(trimmed) && !/^\d{4}-\d{2}-\d{2}/.test(trimmed);
            previewBadge.textContent = showPill ? `→ ${isoToDisplay(candidate, withTime)}` : "";
            previewBadge.classList.toggle("d-none", !showPill);
        });

        displayInp.addEventListener("blur", commitOrRestore);
        displayInp.addEventListener("keydown", (e) => {
            if (e.key === "ArrowUp" || e.key === "ArrowDown") {
                e.preventDefault();
                const res = stepIsoSegment(
                    backingInput.value, withTime, displayInp.selectionStart ?? 0,
                    displayInp.value, e.key === "ArrowUp" ? 1 : -1
                );
                if (res) {
                    displayInp.classList.remove("is-invalid");
                    displayInp.value = isoToDisplay(res.nextIso, withTime);
                    displayInp.setSelectionRange?.(res.keepPos, res.keepPos);
                    setBackingIso(res.nextIso, true);
                }
            } else if (e.key === "Enter") {
                armImplicitSubmitGuard(backingInput.form);
                e.preventDefault(); e.stopPropagation();
                commitOrRestore();
            } else if (e.altKey && e.key === "ArrowDown") {
                e.preventDefault();
                openPopover?.(backingInput, bounds, wrap);
            }
        });

        btn.addEventListener("click", (e) => {
            e.preventDefault();
            const pop = globalThis.document?.getElementById?.("engine-dt-picker-popover");
            if (pop && !pop.classList.contains("d-none")) closePopover?.();
            else openPopover?.(backingInput, bounds, wrap);
        });
    }

    function upgradeInput(backingInput, bounds, openPopover, closePopover) {
        if (!backingInput || backingInput.dataset?.amFastUpgraded === "1" || !backingInput.parentElement) return;
        backingInput.dataset.amFastUpgraded = "1";
        const parent = backingInput.parentElement;
        const withTime = backingInput.type === "datetime-local" || backingInput.dataset?.dtMode === "datetime";
        backingInput.dataset.dtMode = withTime ? "datetime" : "date";
        const origId = backingInput.id;
        const isRequired = backingInput.required;
        backingInput.required = false;
        backingInput.removeAttribute?.("required");
        backingInput.type = "hidden";

        const displayInp = Object.assign(mkEl("input",
            "form-control form-control-sm font-monospace js-am-smart-dt-display"), {
            type: "text", autocomplete: "off", spellcheck: false,
            required: isRequired, placeholder: resolvePlaceholder(withTime),
        });
        if (origId) {
            const dispId = `display-dt-${origId}`;
            displayInp.id = dispId;
            const escId = globalThis.CSS?.escape ? globalThis.CSS.escape(origId) : origId.replaceAll('"', '\\"');
            globalThis.document?.querySelector?.(`label[for="${escId}"]`)?.setAttribute("for", dispId);
        }
        const previewBadge = mkEl("span",
            "badge bg-primary-subtle text-primary-emphasis border border-primary-subtle "
            + "position-absolute d-none js-am-dt-nlp-badge");
        const btnLabel = __t(withTime ? "Select date and time" : "Select date");
        const btn = Object.assign(mkEl("button", "btn btn-sm btn-outline-secondary js-trigger-dt-picker"), {
            type: "button", title: btnLabel,
        });
        btn.setAttribute("aria-label", btnLabel);
        const icon = mkEl("i", `bi ${withTime ? "bi-calendar2-week" : "bi-calendar-event"}`);
        icon.setAttribute("aria-hidden", "true");
        btn.appendChild(icon);
        let wrap = parent;
        if (parent.classList?.contains?.("input-group")) {
            parent.classList.add("position-relative");
            const nextRef = backingInput.nextSibling;
            parent.insertBefore(displayInp, nextRef);
            parent.insertBefore(previewBadge, nextRef);
            parent.insertBefore(btn, nextRef);
        } else {
            wrap = mkEl("div", "input-group input-group-sm flex-nowrap position-relative js-am-smart-dt-wrap");
            wrap.append(displayInp, previewBadge, btn);
            parent.insertBefore(wrap, backingInput.nextSibling);
        }

        const syncFromBacking = () => {
            if (globalThis.document?.activeElement !== displayInp) {
                displayInp.value = isoToDisplay(backingInput.value, withTime);
                previewBadge.classList.add("d-none");
            }
        };
        installBackingValueObserver(backingInput, syncFromBacking);
        backingInput.addEventListener("change", syncFromBacking);
        backingInput.addEventListener("input", syncFromBacking);
        backingInput.form?.addEventListener?.("reset", () => setTimeout(syncFromBacking, 0));
        syncFromBacking();
        bindFastInputEvents({
            backingInput, displayInp, previewBadge, btn, wrap, bounds, withTime, openPopover, closePopover,
        });
    }

    globalThis.AmmonlyDateTimeFastInput = Object.freeze({
        upgradeInput, isoToDisplay, autoMaskDigits, stepIsoSegment, resolveCandidateIso, parseExtendedShortcut,
    });
})();
