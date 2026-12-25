/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-field-pattern-core.js
 * @description Axis-1 smart regex `<:fn:>` verifiers, mask formatters, storage normalizers,
 *              declarative bounds checker, and zero-eval arithmetic formula evaluator.
 * @module Engine/Record/FieldPatternCore
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const customFunctions = new Map();
    const stripSep = (v) => String(v || "").replace(/[\s\-_.]/g, "").toUpperCase();
    const groupBlocks = (s, sizes, sep = "-") => {
        const out = [];
        let pos = 0;
        for (const len of sizes) {
            if (pos >= s.length) break;
            out.push(s.slice(pos, pos + len));
            pos += len;
        }
        if (pos < s.length) out.push(s.slice(pos));
        return out.join(sep);
    };

    function mod97Iban(iban) {
        if (!/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(iban)) return false;
        const rearranged = iban.slice(4) + iban.slice(0, 4);
        let rem = 0;
        for (const ch of rearranged) {
            const code = ch.codePointAt(0);
            const digits = (code >= 65 && code <= 90) ? String(code - 55) : ch;
            for (const d of digits) rem = (rem * 10 + Number(d)) % 97;
        }
        return rem === 1;
    }

    const resolveIban = (raw, ctx, argField) => {
        const c = stripSep(raw);
        const cc = String((argField && ctx?.[argField]) || "").trim().toUpperCase();
        return (/^\d{26}$/.test(c) && cc === "PL") ? `PL${c}` : c;
    };

    const REGION_DIALS = {
        AT: "43", BE: "32", CA: "1", CH: "41", CZ: "420", DE: "49", DK: "45", EE: "372",
        ES: "34", FI: "358", FR: "33", GB: "44", HU: "36", IE: "353", IT: "39", LT: "370",
        LV: "371", NL: "31", NO: "47", PL: "48", PT: "351", RO: "40", SE: "46", SK: "421",
        UA: "380", UK: "44", US: "1",
    };
    const DIAL_PREFIXES = Array.from(new Set(Object.values(REGION_DIALS)))
        .sort((a, b) => b.length - a.length);

    function resolveCountryDial(ctx, argField) {
        const keys = [argField, "country_code", "billing_country", "address_country", "shipping_country",
            "_tier_country"].filter(Boolean);
        for (const k of keys) {
            const iso = String(ctx?.[k] || "").trim().toUpperCase();
            if (REGION_DIALS[iso]) return REGION_DIALS[iso];
        }
        return "";
    }

    function normalizePhoneDigits(raw, ctx, argField) {
        const cleaned = String(raw || "").trim().replaceAll("(0)", "").replace(/^00/, "+");
        const hasPlus = cleaned.startsWith("+");
        const digits = cleaned.replace(/\D/g, "");
        if (!digits) return "";
        if (hasPlus) return `+${digits}`;
        const dial = resolveCountryDial(ctx, argField);
        if (!dial) return digits;
        const local = (digits.length >= 9 && digits.startsWith("0")) ? digits.slice(1) : digits;
        return (local.startsWith(dial) && local.length > 9) ? `+${local}` : `+${dial}${local}`;
    }

    function extractPhoneDialPrefix(raw, ctx) {
        const cleaned = String(raw || "").trim().replace(/^00/, "+");
        if (cleaned.startsWith("+")) {
            const digits = cleaned.slice(1).replace(/\D/g, "");
            return DIAL_PREFIXES.find((d) => digits.startsWith(d)) || digits.slice(0, Math.min(2, digits.length));
        }
        return resolveCountryDial(ctx, null);
    }

    function formatInternationalPhone(raw, ctx, argField) {
        const norm = normalizePhoneDigits(raw, ctx, argField);
        if (!norm.startsWith("+")) {
            return /^\d{9}$/.test(norm) ? groupBlocks(norm, [3, 3, 3], " ") : String(raw || "").trim();
        }
        const digits = norm.slice(1);
        const dial = DIAL_PREFIXES.find((d) => digits.startsWith(d)) || digits.slice(0, Math.min(2, digits.length));
        const nat = digits.slice(dial.length);
        const grouped = (nat.match(/.{1,3}/g) || [nat]).join(" ");
        return nat ? `+${dial} ${grouped}` : norm;
    }

    function formatGroupsMask(c, raw, maskSpec) {
        if (!Array.isArray(maskSpec.groups)) return raw;
        const sp = String(maskSpec.stripPrefix || "");
        const hasPref = sp !== "" && c.startsWith(sp);
        const body = hasPref ? c.slice(sp.length) : c;
        const total = maskSpec.groups.reduce((a, b) => a + Number(b), 0);
        if (body.length !== total) return raw;
        const prefixOut = hasPref ? `${sp} ` : "";
        return `${prefixOut}${groupBlocks(body, maskSpec.groups, maskSpec.sep || "-")}`;
    }

    const MASK_FORMATTERS = {
        groups: (c, raw, spec) => formatGroupsMask(c, raw, spec),
        digits: (c, _raw, spec) => {
            const d = c.replace(/\D/g, "");
            return spec.maxDigits ? d.slice(0, Number(spec.maxDigits)) : d;
        },
        uppercase_trim: (c) => c,
        id_card: (c, raw) => (c.length === 9 ? `${c.slice(0, 3)} ${c.slice(3)}` : raw),
        iban_blocks: (c, raw, spec) =>
            (c.match(new RegExp(`.{1,${Number(spec.blockSize) || 4}}`, "g")) || [raw]).join(" "),
        phone_international: (_c, raw, _spec, ctx, arg) => formatInternationalPhone(raw, ctx, arg),
    };

    function formatByMaskSpec(raw, maskSpec, ctx, argField) {
        const handler = maskSpec?.type ? MASK_FORMATTERS[maskSpec.type] : null;
        return handler ? handler(stripSep(raw), raw, maskSpec, ctx, argField) : raw;
    }

    const BUILTIN_FNS = {
        nip: {
            validate: (raw) => {
                const d = stripSep(raw).replace(/^[A-Z]{2}/, "");
                if (!/^\d{10}$/.test(d)) return false;
                const sum = [6, 5, 7, 2, 3, 4, 5, 6, 7].reduce((a, w, i) => a + w * Number(d[i]), 0) % 11;
                return sum !== 10 && sum === Number(d[9]);
            },
            format: (raw) => {
                const c = stripSep(raw);
                const pref = /^[A-Z]{2}/.test(c) ? `${c.slice(0, 2)} ` : "";
                const d = c.replace(/^[A-Z]{2}/, "");
                return d.length === 10 ? `${pref}${groupBlocks(d, [3, 3, 2, 2], "-")}` : raw;
            },
            toStorage: (raw) => stripSep(raw),
        },
        tax_id: {
            validate: (raw) => {
                const c = stripSep(raw);
                return /^(?:PL)?\d{10}$/.test(c) ? BUILTIN_FNS.nip.validate(c) : /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(c);
            },
            format: (raw) => stripSep(raw),
            toStorage: (raw) => stripSep(raw),
        },
        pesel: {
            validate: (raw) => {
                const d = stripSep(raw);
                if (!/^\d{11}$/.test(d)) return false;
                const mm = Number(d.slice(2, 4)) % 20;
                const dd = Number(d.slice(4, 6));
                if (mm < 1 || mm > 12 || dd < 1 || dd > 31) return false;
                const sum = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3].reduce((a, w, i) => a + w * Number(d[i]), 0);
                return ((10 - (sum % 10)) % 10) === Number(d[10]);
            },
            format: (raw) => stripSep(raw),
            toStorage: (raw) => stripSep(raw),
        },
        regon: {
            validate: (raw) => {
                const d = stripSep(raw);
                const chk = (w, len) => {
                    const s = w.reduce((a, weight, i) => a + weight * Number(d[i]), 0) % 11;
                    return (s === 10 ? 0 : s) === Number(d[len - 1]);
                };
                if (/^\d{9}$/.test(d)) return chk([8, 9, 2, 3, 4, 5, 6, 7], 9);
                return /^\d{14}$/.test(d)
                    && chk([8, 9, 2, 3, 4, 5, 6, 7], 9)
                    && chk([2, 4, 8, 5, 0, 9, 7, 3, 6, 1, 2, 4, 8], 14);
            },
            format: (raw) => stripSep(raw),
            toStorage: (raw) => stripSep(raw),
        },
        krs: {
            validate: (raw) => /^\d{10}$/.test(stripSep(raw)) && Number(stripSep(raw)) > 0,
            format: (raw) => stripSep(raw).padStart(10, "0"),
            toStorage: (raw) => stripSep(raw).padStart(10, "0"),
        },
        id_card: {
            validate: (raw) => {
                const c = stripSep(raw);
                if (!/^[A-Z]{3}\d{6}$/.test(c)) return false;
                const val = (ch) => (ch >= "A" && ch <= "Z" ? ch.codePointAt(0) - 55 : Number(ch));
                const sum = [7, 3, 1, 0, 7, 3, 1, 7, 3].reduce((a, w, i) => a + w * val(c[i]), 0);
                return (sum % 10) === Number(c[3]);
            },
            format: (raw) => {
                const c = stripSep(raw);
                return c.length === 9 ? `${c.slice(0, 3)} ${c.slice(3)}` : raw;
            },
            toStorage: (raw) => stripSep(raw),
        },
        iban: {
            validate: (raw, ctx, argField) => mod97Iban(resolveIban(raw, ctx, argField)),
            format: (raw, ctx, argField) => {
                const c = resolveIban(raw, ctx, argField);
                return /^[A-Z]{2}\d{2}/.test(c) ? (c.match(/.{1,4}/g) || [c]).join(" ") : raw;
            },
            toStorage: (raw, ctx, argField) => resolveIban(raw, ctx, argField),
        },
        ean13: {
            validate: (raw) => {
                const d = stripSep(raw);
                if (!/^\d{13}$/.test(d)) return false;
                let sum = 0;
                for (let i = 0; i < 12; i++) sum += Number(d[i]) * (i % 2 === 0 ? 1 : 3);
                return ((10 - (sum % 10)) % 10) === Number(d[12]);
            },
            format: (raw) => stripSep(raw),
            toStorage: (raw) => stripSep(raw),
        },
        luhn: {
            validate: (raw) => {
                const d = stripSep(raw);
                if (!/^\d{8,19}$/.test(d)) return false;
                let sum = 0;
                let alt = false;
                for (let i = d.length - 1; i >= 0; i--) {
                    let n = Number(d[i]);
                    if (alt) { n *= 2; if (n > 9) n -= 9; }
                    sum += n;
                    alt = !alt;
                }
                return sum > 0 && (sum % 10) === 0;
            },
            format: (raw) => (stripSep(raw).match(/.{1,4}/g) || [raw]).join(" "),
            toStorage: (raw) => stripSep(raw),
        },
        phone: {
            validate: (raw, ctx, argField) => {
                const norm = normalizePhoneDigits(raw, ctx, argField);
                return norm.startsWith("+") ? /^\+[1-9]\d{6,14}$/.test(norm) : /^\d{7,15}$/.test(norm);
            },
            format: (raw, ctx, argField) => formatInternationalPhone(raw, ctx, argField),
            toStorage: (raw, ctx, argField) => normalizePhoneDigits(raw, ctx, argField),
        },
    };

    const getFunction = (name) => customFunctions.get(name) || BUILTIN_FNS[name] || null;

    const PREC = { "+": 1, "-": 1, "*": 2, "/": 2 };

    function computeBinaryOp(op, a, b) {
        if (op === "+") return a + b;
        if (op === "-") return a - b;
        if (op === "*") return a * b;
        return b === 0 ? null : a / b;
    }

    function popAndApplyOp(vals, ops) {
        const op = ops.pop();
        const b = vals.pop();
        const a = vals.pop();
        if (a === undefined || b === undefined) return false;
        const next = computeBinaryOp(op, a, b);
        if (next === null) return false;
        vals.push(next);
        return true;
    }

    function drainUntilParen(vals, ops) {
        while (ops.length && ops.at(-1) !== "(") {
            if (!popAndApplyOp(vals, ops)) return false;
        }
        return ops.pop() === "(";
    }

    function drainHigherOrEqualPrec(precVal, vals, ops) {
        while (ops.length && PREC[ops.at(-1)] >= precVal) {
            if (!popAndApplyOp(vals, ops)) return false;
        }
        return true;
    }

    function pushFormulaToken(t, prev, vals, ops) {
        if (/^\d/.test(t)) { vals.push(Number.parseFloat(t)); return true; }
        if (t === "(") { ops.push(t); return true; }
        if (t === ")") return drainUntilParen(vals, ops);
        if ((t === "-" || t === "+") && (prev === "(" || Boolean(PREC[prev]))) {
            vals.push(0);
            ops.push(t);
            return true;
        }
        if (!drainHigherOrEqualPrec(PREC[t], vals, ops)) return false;
        ops.push(t);
        return true;
    }

    function tokenizeFormula(expr) {
        const raw = String(expr || "").trim();
        if (!raw.startsWith("=")) return null;
        const body = raw.slice(1).replaceAll(",", ".").replace(/\s+/g, "");
        if (!body || body.length > 64 || !/^[0-9.+*/()-]+$/.test(body)) return null;
        const tokens = body.match(/\d+(?:\.\d+)?|[+*/()-]/g);
        return tokens && tokens.join("") === body ? tokens : null;
    }

    /** Safe shunting-yard arithmetic evaluator for `=100*1.23` (`+ - * / ( )`, zero `eval()`). */
    function evaluateSafeFormula(expr) {
        const tokens = tokenizeFormula(expr);
        if (!tokens) return null;
        const vals = [];
        const ops = [];
        for (let i = 0; i < tokens.length; i++) {
            if (!pushFormulaToken(tokens[i], i > 0 ? tokens[i - 1] : "(", vals, ops)) return null;
        }
        while (ops.length) {
            if (ops.at(-1) === "(" || !popAndApplyOp(vals, ops)) return null;
        }
        return (vals.length === 1 && Number.isFinite(vals[0])) ? Math.round(vals[0] * 10000) / 10000 : null;
    }

    function checkBounds(val, bounds) {
        const num = Number.parseFloat(val.replace(",", "."));
        if (!Number.isNaN(num)) {
            if (bounds.allow_negative === false && num < 0) return __t("Value cannot be negative.");
            if (bounds.min !== undefined && num < Number(bounds.min)) return __t("Value is below minimum allowed.");
            if (bounds.max !== undefined && num > Number(bounds.max)) return __t("Value exceeds maximum allowed.");
        }
        if (bounds.block_past_dates && /^\d{4}-\d{2}-\d{2}/.test(val)) {
            const now = new Date();
            const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}-`
                + String(now.getDate()).padStart(2, "0");
            if (val.slice(0, 10) < today) return __t("Past dates are not allowed for this field.");
        }
        return null;
    }

    function formatTokenCapture(fn, cap, tok, ctx) {
        return fn?.format ? fn.format(cap, ctx, tok.argField) : formatByMaskSpec(cap, tok.mask, ctx, tok.argField);
    }

    function applyTokenEvaluators(val, m, opts, spec, ctx) {
        let formatted = val;
        let storage = val;
        const canMask = spec?.widget === "masked_smart_input" || spec?.widget === "phone_country_input";
        for (const tok of (opts.tokens || [])) {
            const cap = m.groups?.[tok.group];
            if (!cap) continue;
            const fn = getFunction(tok.fn);
            if (fn && !fn.validate(cap, ctx, tok.argField)) {
                return { valid: false, error: opts.message?.template || __t("Checksum verification failed.") };
            }
            if (canMask) formatted = formatted.replace(cap, formatTokenCapture(fn, cap, tok, ctx));
            if (fn?.toStorage) storage = storage.replace(cap, fn.toStorage(cap, ctx, tok.argField));
        }
        return { valid: true, formatted, storage, verifiedChecksum: (opts.tokens || []).length > 0 };
    }

    function evaluatePatternAndBounds(rawValue, spec, ctx) {
        const val = String(rawValue ?? "").trim();
        if (!val) return { valid: true, formatted: val, storage: val };
        const boundErr = checkBounds(val, spec?.bounds || {});
        if (boundErr) return { valid: false, error: boundErr };
        const opts = spec?.patternRule?.options || spec?.patternRule;
        if (!opts?.jsRegex) return { valid: true, formatted: val, storage: val };
        let m = null;
        try {
            m = new RegExp(opts.jsRegex, opts.flags || "u").exec(val);
        } catch {
            return { valid: true, formatted: val };
        }
        if (!m) return { valid: false, error: opts.message?.template || __t("Invalid format.") };
        return applyTokenEvaluators(val, m, opts, spec, ctx);
    }

    globalThis.AmmonlyFieldPatternCore = {
        REGION_DIALS,
        registerFunction: (name, handler) => customFunctions.set(String(name), handler),
        getFunction,
        evaluateSafeFormula,
        evaluatePatternAndBounds,
        formatByMaskSpec,
        normalizePhoneDigits,
        formatInternationalPhone,
        extractPhoneDialPrefix,
        resolveCountryDial,
        mod97Iban,
    };
})();
