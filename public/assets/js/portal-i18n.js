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
        meta_description: "Ammonly Ecosystem Hub - Panel Administracyjny, Helpdesk, CRM oraz Sklep internetowy",
        lang_switcher_aria: "J\u0119zyk interfejsu",
        grid_aria: "Dost\u0119pne warstwy ekosystemu",
        brand_title: "Platforma Ammonly",
        architecture_badge: "Wielowarstwowa Architektura Chmurowa",
        heading: "Zintegrowana Brama Ekosystemu",
        subheading: "W\u0079bierz warstw\u0119 operacyjn\u0105 platformy Ammonly, aby si\u0119 zalogowa\u0107 "
            + "lub przej\u015b\u0107 do sklepu internetowego.",
        tier1_pill: "Warstwa 1 \u2022 Panel",
        tier1_pill_db: "Warstwa 1 \u2022 p_",
        tier1_title: "Panel Administracyjny",
        tier1_desc: "Globalna p\u0142aszczyzna sterowania: zarz\u0105dzanie kontami administrator\u00f3w, "
            + "s\u0142owniki systemowe, konfiguracja modu\u0142\u00f3w, uprawnienia i centralne dzienniki audytu.",
        tier1_auth_val: "Konto administratora",
        tier1_iso_val: "P\u0142aszczyzna sterowania",
        tier1_cta: "Otw\u00f3rz Panel",
        tier2_pill: "Warstwa 2 \u2022 Helpdesk",
        tier2_pill_db: "Warstwa 2 \u2022 h_",
        tier2_title: "Helpdesk Klienta",
        tier2_desc: "Obs\u0142uga zg\u0142osze\u0144 i serwis klienta: wielokana\u0142owy ticketing, kolejki wsparcia, "
            + "automatyzacja SLA, historia spraw oraz komunikacja z klientami.",
        tier2_auth_val: "Operator / Klient",
        tier2_iso_val: "Wsparcie klienta",
        tier2_cta: "Otw\u00f3rz Helpdesk",
        tier3_pill: "Warstwa 3 \u2022 CRM",
        tier3_pill_db: "Warstwa 3 \u2022 c_",
        tier3_title: "SaaS CRM",
        tier3_title_erp: "SaaS CRM & ERP",
        tier3_desc: "Operacyjne procesy biznesowe: zarz\u0105dzanie firmami, szanse sprzeda\u017cy, "
            + "kalendarz, zadania, dokumenty oraz zintegrowana skrzynka Webmail.",
        tier3_auth_val: "Konto robocze",
        tier3_iso_val: "Przestrze\u0144 operacyjna",
        tier3_cta: "Otw\u00f3rz CRM",
        tier4_pill: "Warstwa 4 \u2022 Sklep",
        tier4_pill_db: "Warstwa 4 \u2022 s_",
        tier4_title: "Sklep Internetowy",
        tier4_desc: "Nowoczesny sklep e-commerce B2C i B2B: katalog produkt\u00f3w i us\u0142ug z wariantami, "
            + "koszyk sesyjny, szybka realizacja zam\u00f3wie\u0144, faktury VAT i synchronizacja z CRM.",
        tier4_auth_val: "Publiczny i B2B/B2C",
        tier4_iso_val: "Publiczny sklep",
        tier4_cta: "Otw\u00f3rz Sklep",
        meta_entry_path: "\u015acie\u017cka wej\u015bcia:",
        meta_entrypoint: "Punkt wej\u015bcia:",
        meta_authentication: "Uwierzytelnianie:",
        meta_isolation: "Izolacja:",
        meta_database: "Baza danych:",
        meta_prefix_p: "Prefiks p_",
        meta_prefix_h: "Prefiks h_",
        meta_prefix_c: "Prefiks c_",
        meta_prefix_s: "Prefiks s_",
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
        const stored = readStoredLang();
        if (stored) return stored;
        const nav = normalizeLang(globalThis.navigator?.language);
        return nav || "en";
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
