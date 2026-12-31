/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file numeric-currency-input.js
 * @description Fast numeric & currency input controller for UITypes 2001, 2002, 2003, and 3001:
 *              caret-preserving live thousands grouping, Numpad comma/dot normalization,
 *              accidental mouse-wheel mutation lock, and zero-eval inline math calculator (`=1250*1.23`).
 * @module EngineUiTypes/NumericCurrencyInput
 */
(function () {
    const EXCLUDED_CLASS_RE = new RegExp(
        "\\b(?:js-dt-year-jump|js-recurrence-interval-input|engine-recurrence-count-input|engine-reminder-val)\\b"
    );
    const COMMA_LANGS = ["pl", "de", "fr", "es", "it", "cs"];
    const OP_PRECEDENCE = { "+": 1, "-": 1, "*": 2, "/": 2 };

    function resolveSeparators() {
        const lang = String(globalThis.document?.documentElement?.lang || "en").toLowerCase().slice(0, 2);
        return { dec: COMMA_LANGS.includes(lang) ? "," : ".", grp: " " };
    }

    function resolveScaleFromStep(stepAttr, inputMode) {
        const raw = String(stepAttr || "").trim();
        if (inputMode === "numeric" && (!raw || raw === "1")) return 0;
        if (raw.includes(".")) return Math.min(8, raw.split(".")[1].length);
        return inputMode === "decimal" ? 2 : 0;
    }

    function isThousandsOnlySeparator(body, sepIdx, lastComma, lastDot) {
        const sepChar = body[sepIdx];
        const occurrences = body.split(sepChar).length - 1;
        const tailLen = body.length - sepIdx - 1;
        const singleKind = lastComma === -1 || lastDot === -1;
        return occurrences > 1 && tailLen === 3 && singleKind;
    }

    function splitIntegerAndFraction(body, scale) {
        const lastComma = body.lastIndexOf(",");
        const lastDot = body.lastIndexOf(".");
        const sepIdx = Math.max(lastComma, lastDot);
        if (sepIdx < 0 || scale <= 0 || isThousandsOnlySeparator(body, sepIdx, lastComma, lastDot)) {
            return { intRaw: body, fracPart: "" };
        }
        return {
            intRaw: body.slice(0, sepIdx),
            fracPart: body.slice(sepIdx + 1).replaceAll(/\D/g, "").slice(0, scale),
        };
    }

    /** Parses formatted or pasted numeric text (`1 250 000,50 PLN`, `$1,250.50`, `-42.5`) to canonical string. */
    function normalizeRawNumber(raw, scale = 2) {
        const cleaned = String(raw ?? "").trim().replaceAll(/[^\d.,+-]/g, "");
        if (!cleaned || cleaned === "-" || cleaned === "+") return "";
        const isNeg = cleaned.startsWith("-");
        const body = cleaned.replace(/^[+-]+/, "");
        if (!body) return "";

        const { intRaw, fracPart } = splitIntegerAndFraction(body, scale);
        const pureInt = intRaw.replaceAll(/\D/g, "").replace(/^0+(?=\d)/, "") || "0";
        const sign = (isNeg && (pureInt !== "0" || Number(fracPart) > 0)) ? "-" : "";
        if (scale <= 0 || fracPart === "") return `${sign}${pureInt}`;
        return `${sign}${pureInt}.${fracPart}`;
    }

    /** Formats canonical decimal (`1250000.5`) into grouped display string (`1 250 000,50`). */
    function formatDisplayNumber(canonical, scale = 2, padDecimals = false, seps = resolveSeparators()) {
        const s = String(canonical ?? "").trim();
        if (!s || !/^-?\d+(?:\.\d+)?$/.test(s)) return "";
        const isNeg = s.startsWith("-");
        const [intRaw, fracRaw = ""] = (isNeg ? s.slice(1) : s).split(".");
        const grouped = intRaw.replaceAll(/\B(?=(\d{3})+(?!\d))/g, seps.grp);
        const sign = isNeg ? "-" : "";
        if (scale <= 0) return `${sign}${grouped}`;
        const frac = padDecimals ? fracRaw.slice(0, scale).padEnd(scale, "0") : fracRaw.slice(0, scale);
        if (!frac && !padDecimals && !s.includes(".")) return `${sign}${grouped}`;
        return `${sign}${grouped}${seps.dec}${frac}`;
    }

    function canTakeUnarySign(prevTok) {
        return !prevTok || (typeof prevTok === "string" && prevTok !== ")" && prevTok !== "%");
    }

    function readNumberToken(clean, startIdx) {
        let end = startIdx + 1;
        while (end < clean.length && /[\d.]/.test(clean[end])) end += 1;
        const num = Number(clean.slice(startIdx, end));
        return Number.isFinite(num) ? { num, nextIdx: end } : null;
    }

    function isSignedNumberStart(clean, idx, prevTok) {
        const ch = clean[idx];
        if (ch !== "-" && ch !== "+") return false;
        return canTakeUnarySign(prevTok) && /[\d.]/.test(clean[idx + 1] || "");
    }

    function tokenizeExpression(rawExpr) {
        const clean = rawExpr.replace(/^=/, "").replaceAll(/\s+/g, "").replaceAll(",", ".");
        const hasMath = rawExpr.startsWith("=") || /[+\-*/%]/.test(clean.slice(1));
        if (!clean || !/^[\d.+\-*/()%]+$/.test(clean) || !hasMath) return null;
        const tokens = [];
        let i = 0;
        while (i < clean.length) {
            const ch = clean[i];
            if (/[\d.]/.test(ch) || isSignedNumberStart(clean, i, tokens.at(-1))) {
                const parsed = readNumberToken(clean, i);
                if (!parsed) return null;
                tokens.push(parsed.num);
                i = parsed.nextIdx;
            } else {
                tokens.push(ch);
                i += 1;
            }
        }
        return tokens;
    }

    function computeBinaryValue(a, b, op) {
        if (op === "+") return a + b;
        if (op === "-") return a - b;
        if (op === "*") return a * b;
        return b === 0 ? Number.NaN : (a / b);
    }

    function applyBinaryOp(stack, op) {
        if (stack.length < 2) return false;
        const b = stack.pop();
        const a = stack.pop();
        const res = computeBinaryValue(a, b, op);
        if (!Number.isFinite(res)) return false;
        stack.push(res);
        return true;
    }

    function drainOperatorsUntil(values, ops, stopBeforeParen, minPrec = 0) {
        while (ops.length > 0 && ops.at(-1) !== "(") {
            if (!stopBeforeParen && OP_PRECEDENCE[ops.at(-1)] < minPrec) break;
            if (!applyBinaryOp(values, ops.pop())) return false;
        }
        return true;
    }

    function processShuntingToken(tok, values, ops) {
        if (typeof tok === "number") { values.push(tok); return true; }
        if (tok === "%") {
            if (values.length === 0) return false;
            values.push(values.pop() / 100);
            return true;
        }
        if (tok === "(") { ops.push(tok); return true; }
        if (tok === ")") {
            return drainOperatorsUntil(values, ops, true) && ops.pop() === "(";
        }
        if (!drainOperatorsUntil(values, ops, false, OP_PRECEDENCE[tok])) return false;
        ops.push(tok);
        return true;
    }

    /** Deterministic zero-eval shunting-yard calculator supporting `+`, `-`, `*`, `/`, `(`, `)`, and `%`. */
    function evaluateMathExpression(rawExpr, scale = 2) {
        const tokens = tokenizeExpression(String(rawExpr || "").trim());
        if (!tokens) return null;
        const values = [];
        const ops = [];
        for (const tok of tokens) {
            if (!processShuntingToken(tok, values, ops)) return null;
        }
        if (!drainOperatorsUntil(values, ops, true) || ops.length > 0) return null;
        if (values.length !== 1 || !Number.isFinite(values[0])) return null;
        const factor = 10 ** Math.max(0, scale);
        const rounded = Math.round((values[0] + Number.EPSILON) * factor) / factor;
        return scale > 0 ? rounded.toFixed(scale) : String(Math.round(rounded));
    }

    function clampToBounds(canonical, minAttr, maxAttr, scale) {
        if (!canonical) return "";
        let num = Number(canonical);
        if (!Number.isFinite(num)) return canonical;
        let clamped = false;
        if (minAttr !== "" && Number.isFinite(Number(minAttr)) && num < Number(minAttr)) {
            num = Number(minAttr); clamped = true;
        }
        if (maxAttr !== "" && Number.isFinite(Number(maxAttr)) && num > Number(maxAttr)) {
            num = Number(maxAttr); clamped = true;
        }
        if (!clamped) return canonical;
        return scale > 0 ? num.toFixed(scale) : String(Math.round(num));
    }

    function countSignificantCharsLeft(str, caretPos) {
        let count = 0;
        for (let i = 0; i < Math.min(caretPos, str.length); i++) {
            if (/[\d.,-]/.test(str[i])) count += 1;
        }
        return count;
    }

    function restoreCaretBySignificantCount(formattedStr, targetSigCount) {
        if (targetSigCount <= 0) return 0;
        let seen = 0;
        for (let i = 0; i < formattedStr.length; i++) {
            if (/[\d.,-]/.test(formattedStr[i])) seen += 1;
            if (seen >= targetSigCount) return i + 1;
        }
        return formattedStr.length;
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

    function hookBackingValueProperty(backing, onExternalWrite) {
        const proto = Object.getPrototypeOf(backing);
        const desc = proto ? Object.getOwnPropertyDescriptor(proto, "value") : null;
        if (!desc?.get || !desc?.set || backing._amNumHooked) return;
        backing._amNumHooked = true;
        Object.defineProperty(backing, "value", {
            configurable: true,
            get() { return desc.get.call(this); },
            set(v) {
                desc.set.call(this, v);
                if (!this._amInternalNum) onExternalWrite();
            },
        });
    }

    function upgradeNumericInput(backing) {
        if (!backing || backing.dataset?.amNumUpgraded === "1" || backing.disabled || backing.readOnly) return;
        if (EXCLUDED_CLASS_RE.test(backing.className || "") || !backing.parentElement) return;
        backing.dataset.amNumUpgraded = "1";

        const scale = resolveScaleFromStep(backing.getAttribute("step"), backing.getAttribute("inputmode"));
        const padOnBlur = scale === 2;
        const minAttr = backing.getAttribute("min") ?? "";
        const maxAttr = backing.getAttribute("max") ?? "";
        const seps = resolveSeparators();
        const origId = backing.id;
        const isReq = backing.required;
        const placeholder = backing.getAttribute("placeholder") || "";
        const origCls = backing.className;

        backing.required = false;
        backing.removeAttribute?.("required");
        backing.type = "hidden";
        const disp = Object.assign(document.createElement("input"), {
            type: "text", inputMode: scale > 0 ? "decimal" : "numeric", autocomplete: "off",
            required: isReq, placeholder, className: `${origCls} font-monospace js-am-smart-num-display`,
        });
        if (origId) {
            disp.id = `display-num-${origId}`;
            const escId = globalThis.CSS?.escape ? globalThis.CSS.escape(origId) : origId.replaceAll('"', '\\"');
            globalThis.document?.querySelector?.(`label[for="${escId}"]`)?.setAttribute("for", disp.id);
        }
        const mathBadge = document.createElement("span");
        mathBadge.className = "badge bg-info-subtle text-info-emphasis border border-info-subtle "
            + "position-absolute end-0 me-2 d-none font-monospace extra-small pe-none js-am-math-badge";
        const inGroup = Boolean(backing.parentElement.classList?.contains?.("input-group"));
        if (inGroup) {
            backing.parentElement.classList.add("position-relative");
            backing.parentElement.insertBefore(disp, backing);
            backing.parentElement.appendChild(mathBadge);
        } else {
            const wrap = document.createElement("div");
            wrap.className = "position-relative flex-grow-1 d-flex align-items-center js-am-smart-num-wrap";
            wrap.append(disp, mathBadge);
            backing.parentElement.insertBefore(wrap, backing.nextSibling);
        }

        const setBacking = (val, fireChange = false) => {
            if (backing.value === val && !fireChange) return;
            backing._amInternalNum = true;
            backing.value = val;
            backing._amInternalNum = false;
            backing.dispatchEvent(new Event("input", { bubbles: true }));
            if (fireChange) backing.dispatchEvent(new Event("change", { bubbles: true }));
        };
        const syncFromBacking = () => {
            if (globalThis.document?.activeElement === disp) return;
            const norm = normalizeRawNumber(backing.value, scale);
            disp.value = norm ? formatDisplayNumber(norm, scale, padOnBlur, seps) : "";
            mathBadge.classList.add("d-none");
        };
        hookBackingValueProperty(backing, syncFromBacking);
        backing.addEventListener("change", syncFromBacking);
        backing.form?.addEventListener?.("reset", () => setTimeout(syncFromBacking, 0));
        syncFromBacking();

        disp.addEventListener("input", () => {
            const raw = disp.value;
            const trimmed = raw.trim();
            if (!trimmed) { mathBadge.classList.add("d-none"); setBacking("", false); return; }
            if (trimmed.startsWith("=") || /[+*/()%]|(?<=\d)-/.test(trimmed)) {
                const evaluated = evaluateMathExpression(trimmed, scale);
                if (evaluated !== null) {
                    mathBadge.textContent = `= ${formatDisplayNumber(evaluated, scale, padOnBlur, seps)}`;
                    mathBadge.classList.remove("d-none");
                    setBacking(evaluated, false);
                } else mathBadge.classList.add("d-none");
                return;
            }
            mathBadge.classList.add("d-none");
            const sigLeft = countSignificantCharsLeft(raw, disp.selectionStart ?? raw.length);
            const hasTrailingSep = scale > 0 && (raw.endsWith(",") || raw.endsWith("."))
                && !/[.,]/.test(raw.slice(0, -1));
            const norm = normalizeRawNumber(raw, scale);
            setBacking(norm, false);
            if (!norm) return;
            const formatted = formatDisplayNumber(norm, scale, false, seps) + (hasTrailingSep ? seps.dec : "");
            if (formatted !== raw) {
                disp.value = formatted;
                const nextPos = restoreCaretBySignificantCount(formatted, sigLeft);
                disp.setSelectionRange?.(nextPos, nextPos);
            }
        });

        const commitFinal = () => {
            mathBadge.classList.add("d-none");
            const trimmed = disp.value.trim();
            if (!trimmed) { setBacking("", true); return; }
            const exprVal = evaluateMathExpression(trimmed, scale);
            const norm = exprVal !== null ? exprVal : normalizeRawNumber(trimmed, scale);
            const clamped = clampToBounds(norm, minAttr, maxAttr, scale);
            disp.value = clamped ? formatDisplayNumber(clamped, scale, padOnBlur, seps) : "";
            setBacking(clamped, true);
        };
        disp.addEventListener("blur", commitFinal);
        const blockEnterSubmit = (e) => {
            if (e.key === "Enter") { e.preventDefault(); e.stopPropagation(); }
        };
        disp.addEventListener("keypress", blockEnterSubmit);
        disp.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                armImplicitSubmitGuard(backing.form);
                e.preventDefault(); e.stopPropagation(); commitFinal();
            } else if (e.key === "ArrowUp" || e.key === "ArrowDown") {
                e.preventDefault();
                const cur = Number(backing.value || 0) || 0;
                const delta = (e.key === "ArrowUp" ? 1 : -1) * (e.shiftKey ? 10 : 1);
                const nextRaw = scale > 0 ? (cur + delta).toFixed(scale) : String(Math.round(cur + delta));
                const clamped = clampToBounds(nextRaw, minAttr, maxAttr, scale);
                disp.value = formatDisplayNumber(clamped, scale, padOnBlur, seps);
                setBacking(clamped, true);
            }
        });
    }

    function init(root = document) {
        const sel = '.engine-form-field-group input[type="number"][inputmode="numeric"], '
            + '.engine-form-field-group input[type="number"][inputmode="decimal"], '
            + '[data-am-mechanism*="inline_calculator_input"] input:not([type="hidden"]), '
            + '[data-am-mechanism*="smart_numeric_input"] input:not([type="hidden"]), '
            + 'input[type="number"][data-am-fast-numeric="1"]';
        (root || document).querySelectorAll?.(sel)?.forEach(upgradeNumericInput);
    }

    if (typeof document !== "undefined") {
        document.addEventListener?.("wheel", (e) => {
            if (e.target?.tagName === "INPUT" && e.target.type === "number" && document.activeElement === e.target) {
                e.preventDefault();
            }
        }, { passive: false });
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
    }

    globalThis.AmmonlyNumericCurrencyInput = Object.freeze({
        init, upgradeNumericInput, normalizeRawNumber, formatDisplayNumber, evaluateMathExpression, clampToBounds,
    });
})();
