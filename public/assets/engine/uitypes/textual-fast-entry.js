/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file textual-fast-entry.js
 * @description Fast-entry UX enhancements for textual & security UITypes (1001..1008, 1030):
 *              Email domain typo suggestions (`1003`), Phone dial badge & AsYouType formatting (`1006`),
 *              Textarea auto-grow (`1002`), Postal/IBAN live masks (`1001`),
 *              and pattern-aware offline password entropy meter (`1008`, `1030`).
 * @module EngineUiTypes/TextualFastEntry
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const KNOWN_EMAIL_DOMAINS = [
        "gmail.com", "outlook.com", "hotmail.com", "yahoo.com", "icloud.com", "proton.me",
        "protonmail.com", "live.com", "msn.com", "wp.pl", "onet.pl", "interia.pl", "o2.pl",
        "gazeta.pl", "poczta.onet.pl", "op.pl", "vp.pl", "gmx.de", "web.de", "t-online.de",
    ];
    const TLD_FIXES = { con: "com", cmo: "com", ocm: "com", lp: "pl", pll: "pl", orgg: "org", ent: "net" };
    const COMMON_WEAK_STEMS = ["password", "haslo", "admin", "qwerty", "123456", "welcome", "ammonly", "letmein"];
    const POSTAL_KEY_RE = /(?:^|_)(?:zip|postal_code|postcode|kod_pocztowy)$/i;
    const IBAN_KEY_RE = /(?:^|_)(?:iban|bank_account|account_number)$/i;
    const IP_KEY_RE = /(?:^|_)(?:ip|ip_address|ipv4|cidr|subnet|allowed_ip)$/i;
    const EXCLUDED_TEXTAREA_RE = /\b(?:js-editor-source-surface|js-editor-backing-input|engine-json-editor)\b/;

    function trimTrailingDots(s) {
        let end = s.length;
        while (end > 0 && s[end - 1] === ".") end -= 1;
        return s.slice(0, end);
    }

    function levenshteinBounded(a, b, maxDist = 2) {
        if (Math.abs(a.length - b.length) > maxDist) return maxDist + 1;
        let prev = Array.from({ length: b.length + 1 }, (_, j) => j);
        for (let i = 1; i <= a.length; i++) {
            const curr = [i];
            let rowMin = i;
            for (let j = 1; j <= b.length; j++) {
                const cost = a[i - 1] === b[j - 1] ? 0 : 1;
                const val = Math.min(prev[j] + 1, curr[j - 1] + 1, prev[j - 1] + cost);
                curr.push(val);
                if (val < rowMin) rowMin = val;
            }
            if (rowMin > maxDist) return maxDist + 1;
            prev = curr;
        }
        return prev[b.length];
    }

    /** Suggests corrected email when domain has a typo within edit distance <= 2. */
    function suggestEmailCorrection(rawEmail) {
        const clean = String(rawEmail || "").trim().toLowerCase();
        const atIdx = clean.lastIndexOf("@");
        if (atIdx < 1 || atIdx >= clean.length - 3) return null;
        const local = clean.slice(0, atIdx);
        const origDomain = clean.slice(atIdx + 1);
        let domain = trimTrailingDots(origDomain);
        if (KNOWN_EMAIL_DOMAINS.includes(domain)) return null;

        const dotIdx = domain.lastIndexOf(".");
        if (dotIdx > 0) {
            const tld = domain.slice(dotIdx + 1);
            if (TLD_FIXES[tld]) domain = `${domain.slice(0, dotIdx)}.${TLD_FIXES[tld]}`;
        }
        if (KNOWN_EMAIL_DOMAINS.includes(domain) && domain !== origDomain) return `${local}@${domain}`;

        let bestDom = null;
        let bestDist = 3;
        for (const cand of KNOWN_EMAIL_DOMAINS) {
            const dist = levenshteinBounded(domain, cand, 2);
            if (dist > 0 && dist < bestDist) { bestDist = dist; bestDom = cand; }
        }
        return bestDom ? `${local}@${bestDom}` : null;
    }

    function resolveDialPrefixList() {
        const dials = globalThis.AmmonlyCountryCatalog?.DIAL_CODES;
        if (dials) return Array.from(new Set(Object.values(dials))).sort((a, b) => b.length - a.length);
        return ["380", "420", "421", "48", "49", "44", "33", "39", "34", "1"];
    }

    function groupNationalDigits(rest, dial) {
        const sizes = dial === "1" ? [3, 3, 4] : [3, 3, 3, 4];
        const parts = [];
        let pos = 0;
        for (const len of sizes) {
            if (pos >= rest.length) break;
            parts.push(rest.slice(pos, pos + len));
            pos += len;
        }
        if (pos < rest.length) parts.push(rest.slice(pos));
        return parts.join(" ");
    }

    /** Formats international or national phone numbers as the user types (`+48 501 234 567`). */
    function formatPhoneAsYouType(rawPhone, fallbackIso = "") {
        const str = String(rawPhone || "").replace(/^\s+/, "").replace(/^00/, "+");
        const hasPlus = str.startsWith("+");
        const digits = str.replaceAll(/\D/g, "").slice(0, 15);
        if (!digits) return hasPlus ? "+" : "";
        if (!hasPlus) {
            return digits.length <= 9 ? (digits.match(/.{1,3}/g) || [digits]).join(" ") : digits;
        }
        const dial = resolveDialPrefixList().find((d) => digits.startsWith(d))
            || (globalThis.AmmonlyCountryCatalog?.getDialCode?.(fallbackIso) || "");
        if (!dial || !digits.startsWith(dial)) return `+${digits}`;
        const rest = digits.slice(dial.length);
        return rest ? `+${dial} ${groupNationalDigits(rest, dial)}` : `+${dial}`;
    }

    function resolveIsoFromPhone(rawPhone, fallbackIso = "") {
        const cat = globalThis.AmmonlyCountryCatalog;
        const s = String(rawPhone || "").trim().replace(/^00/, "+");
        if (s.startsWith("+") && cat?.DIAL_CODES) {
            const digits = s.slice(1).replaceAll(/\D/g, "");
            const entries = Object.entries(cat.DIAL_CODES).sort((a, b) => b[1].length - a[1].length);
            const hit = entries.find(([, dial]) => digits.startsWith(dial));
            if (hit) return hit[0];
        }
        return cat?.normalizeCode?.(fallbackIso) || fallbackIso || "";
    }

    /** Formats 5-digit postal codes (`00-001`) and IBAN strings (`AA00 0000...`) live. */
    function applyLiveIdentifierMask(fieldKey, rawVal) {
        const s = String(rawVal || "");
        if (POSTAL_KEY_RE.test(fieldKey)) {
            if (!/^\d[\d-]*$/.test(s.trim())) return s;
            const digits = s.replaceAll(/\D/g, "").slice(0, 5);
            return digits.length > 2 ? `${digits.slice(0, 2)}-${digits.slice(2)}` : digits;
        }
        if (IBAN_KEY_RE.test(fieldKey)) {
            const clean = s.replaceAll(/[\s-]/g, "").toUpperCase().slice(0, 34);
            if (!/^[A-Z0-9]+$/.test(clean)) return s;
            return (clean.match(/.{1,4}/g) || [clean]).join(" ");
        }
        if (IP_KEY_RE.test(fieldKey) && !s.includes(":") && /^[\d.\s,/]+$/.test(s)) {
            return s.replaceAll(/\s*\/\s*/g, "/").replaceAll(/(?<=\d)[\s,]+(?=\d)/g, ".");
        }
        return s;
    }

    function countPoolSize(pwd) {
        let pool = 0;
        if (/[a-z]/.test(pwd)) pool += 26;
        if (/[A-Z]/.test(pwd)) pool += 26;
        if (/\d/.test(pwd)) pool += 10;
        if (/[^a-zA-Z\d]/.test(pwd)) pool += 33;
        return Math.max(pool, 10);
    }

    /** Offline pattern-aware password entropy estimator (`bits`, `score 0..4`, `label`). */
    function estimatePasswordEntropy(rawPwd) {
        const pwd = String(rawPwd || "");
        if (!pwd) return { bits: 0, score: 0, label: __t("Empty") };
        const pool = countPoolSize(pwd);
        let effLen = pwd.length * (0.5 + 0.5 * (new Set(pwd).size / pwd.length));
        const lower = pwd.toLowerCase();
        if (/(.)\1{2,}/.test(pwd)) effLen -= 2.5;
        if (/(?:0123|1234|2345|3456|4567|5678|6789|abcd|bcde|qwerty|asdf|zxcv)/i.test(pwd)) effLen -= 3;
        if (COMMON_WEAK_STEMS.some((w) => lower.includes(w))) effLen -= 5;
        const bits = Math.max(4, Math.round(Math.max(1, effLen) * Math.log2(pool)));
        let score = 0;
        if (bits >= 75) score = 4;
        else if (bits >= 56) score = 3;
        else if (bits >= 38) score = 2;
        else if (bits >= 24) score = 1;
        const labels = [__t("Very weak"), __t("Weak"), __t("Fair"), __t("Strong"), __t("Excellent")];
        return { bits, score, label: labels[score] };
    }

    function resolveFormCountryIso(el) {
        const form = el.closest?.("form, .modal-body, .offcanvas-body, .card-body");
        const sel = form?.querySelector?.(
            'select.engine-country-select, [name="country_code"], [name="address_country"], [name="billing_country"]'
        );
        return String(sel?.value || globalThis.document?.documentElement?.dataset?.defaultCountry || "")
            .trim().toUpperCase();
    }

    function enhanceEmailInput(inp) {
        if (!inp || inp.dataset?.amEmailFast === "1" || inp.disabled || inp.readOnly) return;
        inp.dataset.amEmailFast = "1";
        const host = inp.closest?.(".engine-field-input-wrapper") || inp.parentElement;
        if (!host) return;
        host.classList?.add?.("position-relative");
        const chip = Object.assign(document.createElement("button"), {
            type: "button",
            className: "badge bg-warning-subtle text-warning-emphasis border border-warning-subtle "
                + "position-absolute end-0 me-1 d-none font-monospace extra-small cursor-pointer "
                + "js-am-email-suggestion",
        });
        chip.setAttribute("aria-live", "polite");
        host.appendChild(chip);

        let suggestedVal = "";
        inp.addEventListener("blur", () => {
            suggestedVal = suggestEmailCorrection(inp.value) || "";
            chip.classList.toggle("d-none", !suggestedVal);
            if (suggestedVal) {
                const domain = suggestedVal.split("@")[1] || suggestedVal;
                const fullPrompt = `${__t("Did you mean")} ${suggestedVal}?`;
                chip.textContent = `→ @${domain}`;
                chip.title = fullPrompt;
                chip.setAttribute("aria-label", fullPrompt);
            }
        });
        inp.addEventListener("input", () => chip.classList.add("d-none"));
        chip.addEventListener("click", () => {
            if (!suggestedVal) return;
            inp.value = suggestedVal;
            chip.classList.add("d-none");
            inp.dispatchEvent(new Event("input", { bubbles: true }));
            inp.dispatchEvent(new Event("change", { bubbles: true }));
        });
    }

    function rowHasExplicitPatternMechanism(inp) {
        const raw = inp.closest?.("[data-am-mechanism]")?.dataset?.amMechanism;
        if (!raw) return null;
        try { return JSON.parse(raw); } catch { return null; }
    }

    function enhancePhoneInput(inp) {
        if (!inp || inp.dataset?.amPhoneFast === "1" || inp.disabled || inp.readOnly) return;
        if (inp.classList.contains("d-none") || !inp.parentElement) return;
        const mech = rowHasExplicitPatternMechanism(inp);
        if (mech?.widget === "phone_country_input" || mech?.widget === "masked_smart_input"
            || inp.parentElement.querySelector?.(".js-am-phone-dial-pill")) {
            return;
        }
        inp.dataset.amPhoneFast = "1";

        const badgeBtn = Object.assign(document.createElement("button"), {
            type: "button",
            className: "btn btn-sm btn-outline-secondary px-1.5 font-monospace extra-small js-am-phone-prefix-btn",
            title: __t("Insert international prefix"),
        });
        badgeBtn.setAttribute("aria-label", __t("Insert international prefix"));
        if (inp.parentElement.classList?.contains?.("input-group")) {
            inp.parentElement.insertBefore(badgeBtn, inp);
        } else {
            const wrap = Object.assign(document.createElement("div"), {
                className: "input-group input-group-sm flex-nowrap js-am-phone-wrap",
            });
            inp.parentElement.insertBefore(wrap, inp);
            wrap.append(badgeBtn, inp);
        }

        const updateBadge = () => {
            const formIso = resolveFormCountryIso(inp);
            const iso = resolveIsoFromPhone(inp.value, formIso);
            const dial = globalThis.AmmonlyCountryCatalog?.getDialCode?.(iso) || "";
            badgeBtn.dataset.iso = iso;
            badgeBtn.dataset.dial = dial;
            badgeBtn.textContent = dial ? `+${dial}` : "+";
        };
        updateBadge();
        const formScope = inp.closest?.("form, .modal-body, .offcanvas-body, .card-body");
        formScope?.querySelectorAll?.(
            'select.engine-country-select, [name="country_code"], [name="address_country"], [name="billing_country"]'
        )?.forEach((sel) => sel.addEventListener("change", updateBadge));

        badgeBtn.addEventListener("click", () => {
            const dial = badgeBtn.dataset.dial || "";
            const cur = inp.value.trim();
            if (!cur) inp.value = dial ? `+${dial} ` : "+";
            else if (!cur.startsWith("+")) {
                inp.value = dial ? formatPhoneAsYouType(`+${dial}${cur.replaceAll(/\D/g, "")}`) : `+${cur}`;
            }
            inp.focus?.();
            inp.dispatchEvent(new Event("input", { bubbles: true }));
        });
        inp.addEventListener("input", (e) => {
            if (!String(e?.inputType || "").startsWith("delete")) {
                const formatted = formatPhoneAsYouType(inp.value, badgeBtn.dataset.iso || "");
                if (formatted && formatted !== inp.value) inp.value = formatted;
            }
            updateBadge();
        });
    }

    function enhanceTextareaAutoGrow(ta) {
        if (!ta || ta.dataset?.amAutoGrow === "1" || EXCLUDED_TEXTAREA_RE.test(ta.className || "")) return;
        ta.dataset.amAutoGrow = "1";
        let counterEl = null;
        const card = ta.closest?.(".engine-descriptive-field-card");
        const headerHost = card?.querySelector?.(".engine-descriptive-field-header");
        const fallbackHost = ta.parentElement;
        const countScope = card || fallbackHost;
        if (!ta.disabled && !ta.readOnly && countScope && !countScope.querySelector?.(".js-am-char-count")) {
            if (headerHost) {
                counterEl = Object.assign(document.createElement("span"), {
                    className: "text-body-secondary extra-small font-monospace ms-auto pe-1 d-none js-am-char-count",
                });
                headerHost.appendChild(counterEl);
            } else if (fallbackHost) {
                fallbackHost.classList?.add?.("position-relative");
                counterEl = Object.assign(document.createElement("span"), {
                    className: "position-absolute bottom-0 end-0 me-5 mb-1 text-body-secondary extra-small "
                        + "font-monospace pe-none d-none js-am-char-count",
                });
                fallbackHost.appendChild(counterEl);
            }
        }
        const sync = () => {
            if (ta.scrollHeight) {
                ta.style.height = "auto";
                ta.style.height = `${Math.min(320, Math.max(68, ta.scrollHeight + 2))}px`;
            }
            if (counterEl) {
                const len = String(ta.value || "").length;
                const max = Number(ta.getAttribute?.("maxlength") || ta.maxLength || 0);
                counterEl.classList.toggle("d-none", len === 0);
                counterEl.textContent = max > 0 ? `${len} / ${max}` : String(len);
            }
        };
        ta.addEventListener("input", sync);
        sync();
    }

    function enhanceMaskedTextInputs(inp) {
        const key = inp.name || inp.id?.replace(/^field-/, "") || "";
        const isTarget = POSTAL_KEY_RE.test(key) || IBAN_KEY_RE.test(key) || IP_KEY_RE.test(key);
        if (!key || inp.dataset?.amIdMask === "1" || !isTarget) return;
        const mech = rowHasExplicitPatternMechanism(inp);
        if (mech?.patternRule || mech?.widget === "masked_smart_input") return;
        inp.dataset.amIdMask = "1";
        inp.addEventListener("input", (e) => {
            if (String(e?.inputType || "").startsWith("delete")) return;
            const next = applyLiveIdentifierMask(key, inp.value);
            if (next !== inp.value) inp.value = next;
        });
    }

    function enhancePasswordEntropy(inp) {
        if (!inp || inp.dataset?.amPwdFast === "1" || inp.disabled || inp.readOnly) return;
        const mech = rowHasExplicitPatternMechanism(inp);
        const row = inp.closest?.(".engine-form-field-group") || inp.parentElement;
        if (mech?.widget === "password_entropy_input" || row?.querySelector?.(".js-am-entropy-badge")) return;
        inp.dataset.amPwdFast = "1";
        const inGrp = Boolean(inp.parentElement?.classList?.contains?.("input-group"));
        const host = inp.parentElement;
        if (!host) return;
        if (!inGrp) host.classList?.add?.("position-relative");
        const posCls = inGrp ? "align-self-center mx-1" : "position-absolute end-0 me-1";
        const badge = Object.assign(document.createElement("span"), {
            className: "badge bg-secondary-subtle text-body-secondary border extra-small "
                + `font-monospace d-none ${posCls} js-am-entropy-badge`,
        });
        badge.setAttribute("role", "status");
        badge.setAttribute("aria-live", "polite");
        if (inGrp) host.insertBefore(badge, inp.nextSibling);
        else host.appendChild(badge);
        inp.addEventListener("input", () => {
            const v = String(inp.value || "");
            if (!v || /^•+$/.test(v)) { badge.classList.add("d-none"); return; }
            const est = estimatePasswordEntropy(v);
            const t = ["danger", "danger", "warning", "success", "success"][est.score] || "secondary";
            badge.className = `badge bg-${t}-subtle text-${t}-emphasis border border-${t}-subtle ${posCls} `
                + "extra-small font-monospace js-am-entropy-badge";
            badge.textContent = `${est.label} (${est.bits}b)`;
        });
    }

    function init(root = document) {
        const scope = root || document;
        scope.querySelectorAll?.('.engine-form-field-group input[type="email"]')?.forEach(enhanceEmailInput);
        scope.querySelectorAll?.('.engine-form-field-group input[type="tel"]')?.forEach(enhancePhoneInput);
        scope.querySelectorAll?.(
            ".engine-form-field-group textarea, .engine-descriptive-field-card textarea"
        )?.forEach(enhanceTextareaAutoGrow);
        scope.querySelectorAll?.('.engine-form-field-group input[type="text"]')?.forEach(enhanceMaskedTextInputs);
        scope.querySelectorAll?.('.engine-form-field-group input[type="password"]')?.forEach(enhancePasswordEntropy);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
    }

    globalThis.AmmonlyTextualFastEntry = Object.freeze({
        init, suggestEmailCorrection, formatPhoneAsYouType,
        resolveIsoFromPhone, applyLiveIdentifierMask, estimatePasswordEntropy,
    });
})();
