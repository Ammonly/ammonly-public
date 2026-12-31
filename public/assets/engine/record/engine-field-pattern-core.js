/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/** @file engine-field-pattern-core.js - Axis-1 `<:fn:>` verifiers, mask formatters, bounds & safe formulas. */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const customFunctions = new Map();
    const stripSep = (v) => String(v || "").replaceAll(/[\s\-_.]/g, "").toUpperCase();
    const groupBlocks = (s, sizes, sep = "-") => {
        const out = []; let pos = 0;
        for (const len of sizes) { if (pos >= s.length) break; out.push(s.slice(pos, pos + len)); pos += len; }
        if (pos < s.length) out.push(s.slice(pos));
        return out.join(sep);
    };

    function mod97Iban(iban) {
        if (!/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(iban)) return false;
        let rem = 0;
        for (const ch of (iban.slice(4) + iban.slice(0, 4))) {
            const code = ch.codePointAt(0);
            for (const d of ((code >= 65 && code <= 90) ? String(code - 55) : ch)) rem = (rem * 10 + Number(d)) % 97;
        }
        return rem === 1;
    }

    const normIso = (v) => globalThis.AmmonlyCountryCatalog?.normalizeCode?.(v)
        || String(v || "").trim().toUpperCase();
    const resolveIban = (raw, ctx, argField) => {
        const c = stripSep(raw);
        const cc = normIso((argField && ctx?.[argField]) || "");
        return (/^\d{26}$/.test(c) && cc === "PL") ? `PL${c}` : c;
    };

    const REGION_DIALS = {
        AT: "43", BE: "32", CA: "1", CH: "41", CZ: "420", DE: "49", DK: "45", EE: "372", ES: "34", FI: "358",
        FR: "33", GB: "44", HU: "36", IE: "353", IT: "39", LT: "370", LV: "371", NL: "31", NO: "47", PL: "48",
        PT: "351", RO: "40", SE: "46", SK: "421", UA: "380", UK: "44", US: "1",
    };
    const resolveAllDialPrefixes = () => {
        const catDials = globalThis.AmmonlyCountryCatalog?.DIAL_CODES;
        return Array.from(new Set(catDials ? Object.values(catDials) : Object.values(REGION_DIALS)))
            .sort((a, b) => b.length - a.length);
    };

    function resolveCountryDial(ctx, argField) {
        const keys = [argField, "country_code", "billing_country", "address_country", "shipping_country",
            "company_country", "_tier_country"].filter(Boolean);
        for (const k of keys) {
            const iso = normIso(ctx?.[k]);
            const dial = globalThis.AmmonlyCountryCatalog?.getDialCode?.(iso) || REGION_DIALS[iso] || "";
            if (dial) return dial;
        }
        return "";
    }

    function normalizePhoneDigits(raw, ctx, argField) {
        const cleaned = String(raw || "").trim().replaceAll("(0)", "").replace(/^00/, "+");
        const hasPlus = cleaned.startsWith("+");
        const digits = cleaned.replaceAll(/\D/g, "");
        if (!digits) return "";
        if (hasPlus) return `+${digits}`;
        const dial = resolveCountryDial(ctx, argField);
        if (!dial) return digits;
        const local = (digits.length >= 9 && digits.startsWith("0")) ? digits.slice(1) : digits;
        return (local.startsWith(dial) && local.length > 9) ? `+${local}` : `+${dial}${local}`;
    }

    function extractPhoneDialPrefix(raw, ctx) {
        const cleaned = String(raw || "").trim().replace(/^00/, "+");
        if (!cleaned.startsWith("+")) return resolveCountryDial(ctx, null);
        const digits = cleaned.slice(1).replaceAll(/\D/g, "");
        return resolveAllDialPrefixes().find((d) => digits.startsWith(d))
            || digits.slice(0, Math.min(2, digits.length));
    }

    function formatInternationalPhone(raw, ctx, argField) {
        const norm = normalizePhoneDigits(raw, ctx, argField);
        if (!norm.startsWith("+")) {
            return /^\d{9}$/.test(norm) ? groupBlocks(norm, [3, 3, 3], " ") : String(raw || "").trim();
        }
        const digits = norm.slice(1);
        const dial = resolveAllDialPrefixes().find((d) => digits.startsWith(d))
            || digits.slice(0, Math.min(2, digits.length));
        const nat = digits.slice(dial.length);
        return nat ? `+${dial} ${(nat.match(/.{1,3}/g) || [nat]).join(" ")}` : norm;
    }

    function formatGroupsMask(c, raw, maskSpec) {
        if (!Array.isArray(maskSpec.groups)) return raw;
        const sp = String(maskSpec.stripPrefix || "");
        const hasPref = sp !== "" && c.startsWith(sp);
        const body = hasPref ? c.slice(sp.length) : c;
        if (body.length !== maskSpec.groups.reduce((a, b) => a + Number(b), 0)) return raw;
        const prefixOut = hasPref ? `${sp} ` : "";
        return `${prefixOut}${groupBlocks(body, maskSpec.groups, maskSpec.sep || "-")}`;
    }

    function formatPostalCodeMask(c, raw, ctx, argField) {
        const cc = normIso((argField && ctx?.[argField]) || ctx?.country_code || ctx?.address_country || "");
        if (/^\d{5}$/.test(c) && (!cc || cc === "PL")) return `${c.slice(0, 2)}-${c.slice(2)}`;
        if (/^\d{9}$/.test(c) && cc === "US") return `${c.slice(0, 5)}-${c.slice(5)}`;
        if (/^\d{4}[A-Z]{2}$/.test(c)) return `${c.slice(0, 4)} ${c.slice(4)}`;
        return String(raw || "").trim().toUpperCase();
    }

    const TEMPLATE_MATCHERS = { "0": /\d/, "9": /\d/, A: /[A-Z]/, "*": /[A-Z0-9]/ };
    function formatPatternTemplate(c, raw, spec) {
        const tpl = String(spec?.template || "");
        if (!tpl || !c) return raw;
        let out = ""; let ci = 0;
        for (const m of tpl) {
            if (ci >= c.length) break;
            const rule = TEMPLATE_MATCHERS[m];
            if (!rule) { out += m; continue; }
            if (!rule.test(c[ci])) return raw;
            out += c[ci]; ci += 1;
        }
        return ci === c.length ? out : raw;
    }

    const MASK_FORMATTERS = {
        groups: (c, raw, spec) => formatGroupsMask(c, raw, spec),
        digits: (c, _raw, spec) => {
            const d = c.replaceAll(/\D/g, "");
            return spec.maxDigits ? d.slice(0, Number(spec.maxDigits)) : d;
        },
        uppercase_trim: (c, _raw, spec) => (spec?.maxLength ? c.slice(0, Number(spec.maxLength)) : c),
        id_card: (c, raw) => (c.length === 9 ? `${c.slice(0, 3)} ${c.slice(3)}` : raw),
        iban_blocks: (c, raw, spec) =>
            (c.match(new RegExp(`.{1,${Number(spec.blockSize) || 4}}`, "g")) || [raw]).join(" "),
        phone_international: (_c, raw, _spec, ctx, arg) => formatInternationalPhone(raw, ctx, arg),
        postal_code: (c, raw, _spec, ctx, arg) => formatPostalCodeMask(c, raw, ctx, arg),
        bic_swift: (c, raw) => ((c.length === 8 || c.length === 11) ? groupBlocks(c, [4, 2, 2, 3], " ") : raw),
        hex_pairs: (c, raw, spec) => {
            const hex = c.replaceAll(":", "").replaceAll(/[^0-9A-F]/g, "");
            const pairs = Number(spec?.pairs) || 6;
            return hex.length === pairs * 2 ? (hex.match(/.{1,2}/g) || [raw]).join(spec?.sep || ":") : raw;
        },
        time_hhmm: (c, raw) => {
            const d = c.replaceAll(/\D/g, "");
            if (d.length < 3 || d.length > 4) return raw;
            const p = d.length === 3 ? `0${d}` : d;
            const ok = Number(p.slice(0, 2)) <= 23 && Number(p.slice(2, 4)) <= 59;
            return ok ? `${p.slice(0, 2)}:${p.slice(2, 4)}` : raw;
        },
        pattern_template: (c, raw, spec) => formatPatternTemplate(c, raw, spec),
        ipv4_cidr: (_c, raw) => normalizeIpv4CidrJs(raw) || raw,
    };

    function normalizeIpv4CidrJs(raw) {
        const parts = String(raw || "").trim().replaceAll(/\s*\/\s*/g, "/").split("/");
        if (parts.length > 2) return null;
        const octs = parts[0].trim().split(/[\s.,]+/);
        if (octs.length !== 4 || octs.some((o) => !/^\d{1,3}$/.test(o) || Number(o) > 255)) return null;
        if (parts[1] !== undefined && (!/^\d{1,2}$/.test(parts[1]) || Number(parts[1]) > 32)) return null;
        const ip = octs.map((o) => String(Number(o))).join(".");
        return parts[1] !== undefined ? `${ip}/${Number(parts[1])}` : ip;
    }

    const formatByMaskSpec = (raw, maskSpec, ctx, argField) => {
        const handler = maskSpec?.type ? MASK_FORMATTERS[maskSpec.type] : null;
        return handler ? handler(stripSep(raw), raw, maskSpec, ctx, argField) : raw;
    };

    const BUILTIN_FNS = {
        nip: {
            validate: (raw) => {
                const d = stripSep(raw).replace(/^[A-Z]{2}/, "");
                if (!/^\d{10}$/.test(d)) return false;
                const sum = [6, 5, 7, 2, 3, 4, 5, 6, 7].reduce((a, w, i) => a + w * Number(d[i]), 0) % 11;
                return sum !== 10 && sum === Number(d[9]);
            },
            format: (raw) => {
                const c = stripSep(raw); const d = c.replace(/^[A-Z]{2}/, "");
                const pref = /^[A-Z]{2}/.test(c) ? `${c.slice(0, 2)} ` : "";
                return d.length === 10 ? `${pref}${groupBlocks(d, [3, 3, 2, 2], "-")}` : raw;
            },
            toStorage: stripSep,
        },
        tax_id: {
            validate: (raw) => {
                const c = stripSep(raw);
                return /^(?:PL)?\d{10}$/.test(c) ? BUILTIN_FNS.nip.validate(c) : /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(c);
            },
            format: stripSep, toStorage: stripSep,
        },
        pesel: {
            validate: (raw) => {
                const d = stripSep(raw);
                if (!/^\d{11}$/.test(d)) return false;
                const [mm, dd] = [Number(d.slice(2, 4)) % 20, Number(d.slice(4, 6))];
                if (mm < 1 || mm > 12 || dd < 1 || dd > 31) return false;
                const sum = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3].reduce((a, w, i) => a + w * Number(d[i]), 0);
                return ((10 - (sum % 10)) % 10) === Number(d[10]);
            },
            format: stripSep, toStorage: stripSep,
        },
        regon: {
            validate: (raw) => {
                const d = stripSep(raw);
                const chk = (w, len) => {
                    const rem = w.reduce((a, wt, i) => a + wt * Number(d[i]), 0) % 11;
                    return (rem % 10) === Number(d[len - 1]);
                };
                if (/^\d{9}$/.test(d)) return chk([8, 9, 2, 3, 4, 5, 6, 7], 9);
                return /^\d{14}$/.test(d) && chk([8, 9, 2, 3, 4, 5, 6, 7], 9)
                    && chk([2, 4, 8, 5, 0, 9, 7, 3, 6, 1, 2, 4, 8], 14);
            },
            format: stripSep, toStorage: stripSep,
        },
        krs: {
            validate: (raw) => /^\d{10}$/.test(stripSep(raw)) && Number(stripSep(raw)) > 0,
            format: (raw) => stripSep(raw).padStart(10, "0"), toStorage: (raw) => stripSep(raw).padStart(10, "0"),
        },
        id_card: {
            validate: (raw) => {
                const c = stripSep(raw);
                if (!/^[A-Z]{3}\d{6}$/.test(c)) return false;
                const val = (ch) => (ch >= "A" && ch <= "Z" ? ch.codePointAt(0) - 55 : Number(ch));
                return ([7, 3, 1, 0, 7, 3, 1, 7, 3].reduce((a, w, i) => a + w * val(c[i]), 0) % 10) === Number(c[3]);
            },
            format: (raw) => MASK_FORMATTERS.id_card(stripSep(raw), raw), toStorage: stripSep,
        },
        iban: {
            validate: (raw, ctx, argField) => mod97Iban(resolveIban(raw, ctx, argField)),
            format: (raw, ctx, argField) => {
                const c = resolveIban(raw, ctx, argField);
                return /^[A-Z]{2}\d{2}/.test(c) ? (c.match(/.{1,4}/g) || [c]).join(" ") : raw;
            },
            toStorage: resolveIban,
        },
        ean13: {
            validate: (raw) => {
                const d = stripSep(raw);
                if (!/^\d{13}$/.test(d)) return false;
                const sum = Array.from(d.slice(0, 12)).reduce((a, ch, i) => a + Number(ch) * (i % 2 ? 3 : 1), 0);
                return ((10 - (sum % 10)) % 10) === Number(d[12]);
            },
            format: stripSep, toStorage: stripSep,
        },
        luhn: {
            validate: (raw) => {
                const d = stripSep(raw);
                if (!/^\d{8,19}$/.test(d)) return false;
                let sum = 0; let alt = false;
                for (let i = d.length - 1; i >= 0; i--) {
                    let n = Number(d[i]) * (alt ? 2 : 1);
                    if (n > 9) n -= 9;
                    sum += n; alt = !alt;
                }
                return sum > 0 && (sum % 10) === 0;
            },
            format: (raw) => (stripSep(raw).match(/.{1,4}/g) || [raw]).join(" "), toStorage: stripSep,
        },
        phone: {
            validate: (raw, ctx, arg) => {
                const norm = normalizePhoneDigits(raw, ctx, arg);
                return norm.startsWith("+") ? /^\+[1-9]\d{6,14}$/.test(norm) : /^\d{7,15}$/.test(norm);
            },
            format: formatInternationalPhone, toStorage: normalizePhoneDigits,
        },
        postal_code: {
            validate: (raw, ctx, arg) => {
                const c = stripSep(raw);
                const cc = normIso((arg && ctx?.[arg]) || ctx?.country_code || "");
                return cc === "PL" ? /^\d{5}$/.test(c) : /^[A-Z0-9]{3,10}$/.test(c);
            },
            format: (raw, ctx, arg) => formatPostalCodeMask(stripSep(raw), raw, ctx, arg),
            toStorage: (raw, ctx, arg) => formatPostalCodeMask(stripSep(raw), raw, ctx, arg),
        },
        bic_swift: {
            validate: (raw) => /^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/.test(stripSep(raw)),
            format: (raw) => MASK_FORMATTERS.bic_swift(stripSep(raw), raw), toStorage: stripSep,
        },
        mac_address: {
            validate: (raw) => /^[0-9A-F]{12}$/.test(stripSep(raw).replaceAll(":", "")),
            format: (raw) => MASK_FORMATTERS.hex_pairs(stripSep(raw), raw, { pairs: 6, sep: ":" }),
            toStorage: (raw) => MASK_FORMATTERS.hex_pairs(stripSep(raw), raw, { pairs: 6, sep: ":" }),
        },
        vin: { validate: (raw) => /^[A-HJ-NPR-Z0-9]{17}$/.test(stripSep(raw)), format: stripSep, toStorage: stripSep },
        ipv4_cidr: {
            validate: (raw) => normalizeIpv4CidrJs(raw) !== null,
            format: (raw) => normalizeIpv4CidrJs(raw) || raw,
            toStorage: (raw) => normalizeIpv4CidrJs(raw) || String(raw || "").trim(),
        },
    };

    const getFunction = (name) => customFunctions.get(name) || BUILTIN_FNS[name] || null;
    const PREC = { "+": 1, "-": 1, "*": 2, "/": 2 };

    function computeBinaryOp(op, a, b) {
        if (op === "+") return a + b;
        if (op === "-") return a - b;
        if (op === "*") return a * b;
        return b === 0 ? null : (a / b);
    }
    function popAndApplyOp(vals, ops) {
        const [op, b, a] = [ops.pop(), vals.pop(), vals.pop()];
        const next = (a !== undefined && b !== undefined) ? computeBinaryOp(op, a, b) : null;
        if (next === null) return false;
        vals.push(next); return true;
    }
    function drainUntilParen(vals, ops) {
        while (ops.length && ops.at(-1) !== "(") { if (!popAndApplyOp(vals, ops)) return false; }
        return ops.pop() === "(";
    }
    function pushFormulaToken(t, prev, vals, ops) {
        if (/^\d/.test(t)) { vals.push(Number.parseFloat(t)); return true; }
        if (t === "(") { ops.push(t); return true; }
        if (t === ")") return drainUntilParen(vals, ops);
        if ((t === "-" || t === "+") && (prev === "(" || Boolean(PREC[prev]))) {
            vals.push(0); ops.push(t); return true;
        }
        while (ops.length && PREC[ops.at(-1)] >= PREC[t]) { if (!popAndApplyOp(vals, ops)) return false; }
        ops.push(t); return true;
    }

    function tokenizeFormula(expr) {
        const raw = String(expr || "").trim();
        if (!raw.startsWith("=")) return null;
        const body = raw.slice(1).replaceAll(",", ".").replaceAll(/\s+/g, "");
        if (!body || body.length > 64 || !/^[0-9.+*/()-]+$/.test(body)) return null;
        const tokens = body.match(/\d+(?:\.\d+)?|[+*/()-]/g);
        return (tokens && tokens.join("") === body) ? tokens : null;
    }

    function evaluateSafeFormula(expr) {
        const tokens = tokenizeFormula(expr);
        if (!tokens) return null;
        const vals = []; const ops = [];
        for (let i = 0; i < tokens.length; i++) {
            if (!pushFormulaToken(tokens[i], i > 0 ? tokens[i - 1] : "(", vals, ops)) return null;
        }
        while (ops.length) { if (ops.at(-1) === "(" || !popAndApplyOp(vals, ops)) return null; }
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
            const d = new Date();
            const today = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-`
                + String(d.getDate()).padStart(2, "0");
            if (val.slice(0, 10) < today) return __t("Past dates are not allowed for this field.");
        }
        return null;
    }
    const formatTokenCapture = (fn, cap, tok, ctx) =>
        (fn?.format ? fn.format(cap, ctx, tok.argField) : formatByMaskSpec(cap, tok.mask, ctx, tok.argField));

    function applyTokenEvaluators(val, m, opts, spec, ctx) {
        let formatted = val; let storage = val;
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
        try { m = new RegExp(opts.jsRegex, opts.flags || "u").exec(val); }
        catch { return { valid: true, formatted: val }; }
        if (!m) return { valid: false, error: opts.message?.template || __t("Invalid format.") };
        return applyTokenEvaluators(val, m, opts, spec, ctx);
    }

    globalThis.AmmonlyFieldPatternCore = {
        REGION_DIALS, registerFunction: (name, handler) => customFunctions.set(String(name), handler),
        getFunction, evaluateSafeFormula, evaluatePatternAndBounds, formatByMaskSpec,
        normalizePhoneDigits, formatInternationalPhone, extractPhoneDialPrefix, resolveCountryDial, mod97Iban,
    };
})();
