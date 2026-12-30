/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file portal-i18n.js
 * @description CSP-safe client-side EN/PL localization switcher for static portal.html gateway.
 */

(function () {
    const STORAGE_KEY = "ammonly_portal_lang";
    const SUPPORTED = ["en", "pl"];

    const PL_DICTIONARY = Object.freeze({
        page_title: "Ammonly Ecosystem Hub | Platforma Wielowarstwowa",
        meta_description: "Ammonly Ecosystem Hub - Panel Administracyjny, Przestrze\u0144 Robocza "
            + "oraz CMS i E-Commerce",
        lang_switcher_aria: "J\u0119zyk interfejsu",
        grid_aria: "Dost\u0119pne warstwy ekosystemu",
        brand_title: "Platforma Ammonly",
        architecture_badge: "Wielowarstwowa Architektura Chmurowa",
        heading: "Zintegrowana Brama Ekosystemu",
        subheading: "W\u0079bierz warstw\u0119 operacyjn\u0105 platformy Ammonly, aby si\u0119 zalogowa\u0107 "
            + "lub przej\u015b\u0107 do witryny CMS i e-commerce.",
        tier1_pill: "Warstwa 1 \u2022 Panel (t1_)",
        tier1_title: "Panel Administracyjny",
        tier1_desc: "Globalna p\u0142aszczyzna sterowania: to\u017csamo\u015b\u0107, s\u0142owniki systemowe, "
            + "katalog modu\u0142\u00f3w, macierze uprawnie\u0144, hub synchronizacji i dzienniki audytu.",
        tier1_auth_val: "Konto administratora",
        tier1_iso_val: "P\u0142aszczyzna sterowania (t1_)",
        tier1_cta: "Otw\u00f3rz Panel",
        tier2_pill: "Warstwa 2 \u2022 Workspace (t2_)",
        tier2_title: "Przestrze\u0144 Operacyjna",
        tier2_desc: "Wewn\u0119trzny system ewidencji i ERP: sprzeda\u017c, kontrahenci, katalog, "
            + "ksi\u0119gowo\u015b\u0107, projekty, zg\u0142oszenia, kalendarz, dokumenty i Webmail.",
        tier2_auth_val: "Konto robocze",
        tier2_iso_val: "Warstwa operacyjna (t2_)",
        tier2_cta: "Otw\u00f3rz Workspace",
        tier3_pill: "Warstwa 3 \u2022 CMS (t3_)",
        tier3_title: "CMS i E-Commerce",
        tier3_desc: "Publiczna strona WWW, tre\u015bci redakcyjne, formularze oraz e-commerce B2B i B2C: katalog "
            + "z wariantami, koszyk, realizacja zam\u00f3wie\u0144, portal klienta i synchronizacja.",
        tier3_auth_val: "Publiczny i B2B/B2C",
        tier3_iso_val: "Publiczna warstwa CMS (t3_)",
        tier3_cta: "Otw\u00f3rz CMS",
        meta_entry_path: "\u015acie\u017cka wej\u015bcia:",
        meta_entrypoint: "Punkt wej\u015bcia:",
        meta_authentication: "Uwierzytelnianie:",
        meta_isolation: "Izolacja:",
        meta_database: "Baza danych:",
        accounts_full_label: "Pe\u0142ne uprawnienia:",
        accounts_restricted_label: "Ograniczone:",
        footer_copy: "\u00a9 2026 Ammonly. Zintegrowany Wielowarstwowy Ekosystem Chmurowy. "
            + "Wszelkie prawa zastrze\u017cone.",
    });

    const englishBaseline = {
        captured: false,
        title: "",
        texts: new Map(),
        arias: new Map(),
        contents: new Map(),
    };

    function normalizeLang(raw) {
        const clean = String(raw || "").trim().toLowerCase().slice(0, 2);
        return SUPPORTED.includes(clean) ? clean : "";
    }

    function readStoredLang() {
        try {
            return normalizeLang(globalThis.localStorage?.getItem?.(STORAGE_KEY));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return "";
        }
    }

    function writeStoredLang(lang) {
        try {
            globalThis.localStorage?.setItem?.(STORAGE_KEY, lang);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function detectLanguage() {
        try {
            const qs = globalThis.location?.search || "";
            if (qs && typeof globalThis.URLSearchParams === "function") {
                const fromQuery = normalizeLang(new globalThis.URLSearchParams(qs).get("lang"));
                if (fromQuery) return fromQuery;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return readStoredLang() || normalizeLang(globalThis.navigator?.language) || "en";
    }

    function captureBaseline(doc) {
        if (englishBaseline.captured || !doc) return;
        englishBaseline.title = String(doc.title || "");
        doc.querySelectorAll?.("[data-portal-i18n]")?.forEach?.((node) => {
            const key = node.getAttribute?.("data-portal-i18n") || node.dataset?.portalI18n || "";
            if (key && !englishBaseline.texts.has(key)) {
                englishBaseline.texts.set(key, String(node.textContent || "").replace(/\s+/g, " ").trim());
            }
        });
        doc.querySelectorAll?.("[data-portal-i18n-aria]")?.forEach?.((node) => {
            const key = node.getAttribute?.("data-portal-i18n-aria") || node.dataset?.portalI18nAria || "";
            if (key && !englishBaseline.arias.has(key)) {
                englishBaseline.arias.set(key, String(node.getAttribute?.("aria-label") || ""));
            }
        });
        doc.querySelectorAll?.("[data-portal-i18n-content]")?.forEach?.((node) => {
            const key = node.getAttribute?.("data-portal-i18n-content") || node.dataset?.portalI18nContent || "";
            if (key && !englishBaseline.contents.has(key)) {
                englishBaseline.contents.set(key, String(node.getAttribute?.("content") || ""));
            }
        });
        englishBaseline.captured = true;
    }

    function applyLanguage(lang, persist = false) {
        const doc = globalThis.document;
        if (!doc) return "en";
        captureBaseline(doc);
        const clean = normalizeLang(lang) || "en";
        const isPl = clean === "pl";
        if (doc.documentElement) {
            doc.documentElement.lang = clean;
            doc.documentElement.setAttribute?.("lang", clean);
        }
        if (isPl && PL_DICTIONARY.page_title) {
            doc.title = PL_DICTIONARY.page_title;
        } else if (englishBaseline.title) {
            doc.title = englishBaseline.title;
        }
        doc.querySelectorAll?.("[data-portal-i18n]")?.forEach?.((node) => {
            const key = node.getAttribute?.("data-portal-i18n") || node.dataset?.portalI18n || "";
            const val = isPl ? PL_DICTIONARY[key] : englishBaseline.texts.get(key);
            if (val) node.textContent = val;
        });
        doc.querySelectorAll?.("[data-portal-i18n-aria]")?.forEach?.((node) => {
            const key = node.getAttribute?.("data-portal-i18n-aria") || node.dataset?.portalI18nAria || "";
            const val = isPl ? PL_DICTIONARY[key] : englishBaseline.arias.get(key);
            if (val) node.setAttribute?.("aria-label", val);
        });
        doc.querySelectorAll?.("[data-portal-i18n-content]")?.forEach?.((node) => {
            const key = node.getAttribute?.("data-portal-i18n-content") || node.dataset?.portalI18nContent || "";
            const val = isPl ? PL_DICTIONARY[key] : englishBaseline.contents.get(key);
            if (val) node.setAttribute?.("content", val);
        });
        doc.querySelectorAll?.("[data-portal-lang]")?.forEach?.((btn) => {
            const code = normalizeLang(btn.getAttribute?.("data-portal-lang") || btn.dataset?.portalLang);
            const active = code === clean;
            btn.classList?.toggle?.("is-active", active);
            btn.setAttribute?.("aria-pressed", active ? "true" : "false");
        });
        if (persist) writeStoredLang(clean);
        return clean;
    }

    function initPortalI18n() {
        const doc = globalThis.document;
        if (!doc) return;
        const buttons = doc.querySelectorAll?.("[data-portal-lang]") || [];
        const hasNodes = Boolean(doc.querySelector?.("[data-portal-i18n]")) || buttons.length > 0;
        if (!hasNodes) return;
        buttons.forEach?.((btn) => {
            if (btn.dataset?.boundPortalLang === "1") return;
            if (btn.dataset) btn.dataset.boundPortalLang = "1";
            btn.addEventListener?.("click", () => {
                const targetLang = btn.getAttribute?.("data-portal-lang") || btn.dataset?.portalLang || "en";
                applyLanguage(targetLang, true);
            });
        });
        applyLanguage(detectLanguage(), false);
    }

    globalThis.AmmonlyPortalI18n = Object.freeze({
        applyLanguage,
        detectLanguage,
        getSupportedLanguages: () => [...SUPPORTED],
    });

    if (globalThis.document?.readyState === "loading") {
        globalThis.document.addEventListener?.("DOMContentLoaded", initPortalI18n);
    } else {
        initPortalI18n();
    }
})();
