/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file Synchronous Early Theme & OWASP ASVS 5.0 Tier-Isolated UI Preferences Initialization
 * @module ThemeInit
 * @description Runs synchronously in <head> before page render to strictly validate and isolate
 *              the 5 UI preferences (ui_theme, theme_mode, locale, ui_mode, font_size) per tier
 *              using the SSR `data-ammonly-tiers` contract across subdomain and subfolder deployments.
 */
(function () {
    "use strict";

    const TIER_SLUG_RE = /^[a-z][a-z0-9_-]{1,31}$/;
    const ALLOWED_THEMES = Object.freeze(["tabler", "wcag"]);
    const ALLOWED_MODES = Object.freeze(["light", "dark"]);
    const ALLOWED_DEVICES = Object.freeze(["desktop", "tablet", "mobile"]);
    const ALLOWED_FONT_SIZES = Object.freeze(["small", "normal", "large"]);
    const ALLOWED_LOCALES = Object.freeze(["pl", "en"]);

    const root = document.documentElement;
    const isSecure = globalThis.location?.protocol === "https:";
    const secureAttr = isSecure ? "; Secure" : "";

    function parseHeadContractJson(raw) {
        if (!raw) return null;
        try { return JSON.parse(raw); } catch (err) { globalThis.AmmonlyDebug?.(err); return null; }
    }

    function readHeadTierCatalog() {
        const slugs = new Set();
        const addIfValid = (val) => {
            const s = String(val || "").trim().toLowerCase();
            if (TIER_SLUG_RE.test(s)) { slugs.add(s); return s; }
            return "";
        };
        const parsed = parseHeadContractJson(root.getAttribute("data-ammonly-tiers") || root.dataset?.ammonlyTiers);
        const tiersObj = (parsed?.tiers && typeof parsed.tiers === "object") ? parsed.tiers : {};
        for (const [k, item] of Object.entries(tiersObj)) addIfValid(item?.slug || k);
        const contractActive = addIfValid(parsed?.active?.slug);
        addIfValid(root.getAttribute("data-tier") || root.dataset?.tier);
        addIfValid(document.body?.dataset?.appTier);
        return { slugs, contractActive, hasContract: slugs.size > 0 };
    }

    const headCatalog = readHeadTierCatalog();

    const resolveActiveTier = function () {
        const attrTier = (root.getAttribute("data-tier") || root.dataset?.tier || "").trim().toLowerCase();
        if (TIER_SLUG_RE.test(attrTier)) return attrTier;
        if (headCatalog.contractActive) return headCatalog.contractActive;
        const path = globalThis.location?.pathname || "";
        const firstSeg = path.replace(/^\/+/, "").split("/")[0].toLowerCase();
        if (TIER_SLUG_RE.test(firstSeg) && (!headCatalog.hasContract || headCatalog.slugs.has(firstSeg))) {
            return firstSeg;
        }
        const host = (globalThis.location?.hostname || "").toLowerCase();
        for (const t of headCatalog.slugs) {
            if (host.startsWith(t + ".") || host.includes("." + t + ".")) return t;
        }
        return "panel";
    };

    const activeTier = resolveActiveTier();
    root.setAttribute("data-tier", activeTier);
    headCatalog.slugs.add(activeTier);
    const knownTiers = Object.freeze(Array.from(headCatalog.slugs));

    const tierKey = function (shortKey, tier) {
        const targetTier = tier && knownTiers.includes(tier) ? tier : activeTier;
        return "ammonly_" + targetTier + "_" + shortKey;
    };

    const expireCookie = function (cookieName) {
        document.cookie = cookieName + "=; path=/; max-age=0; SameSite=Lax" + secureAttr;
    };

    function purgeInvalidLocalStorage(allowedKeyValidators) {
        try {
            if (!globalThis.localStorage) {
                return;
            }
            const keysToPurge = [];
            for (let i = 0; i < globalThis.localStorage.length; i++) {
                const k = globalThis.localStorage.key(i);
                if (!k) continue;
                const allowedVals = allowedKeyValidators[k];
                if (!allowedVals) continue;
                const v = globalThis.localStorage.getItem(k);
                if (v === null || !allowedVals.includes(v)) {
                    keysToPurge.push(k);
                }
            }
            keysToPurge.forEach((k) => globalThis.localStorage.removeItem(k));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function purgeInvalidCookies(allowedKeyValidators) {
        if (!document.cookie) {
            return;
        }
        document.cookie.split("; ").forEach(function (part) {
            const eqIdx = part.indexOf("=");
            const cName = eqIdx > -1 ? part.slice(0, eqIdx) : part;
            const allowedVals = allowedKeyValidators[cName];
            if (!allowedVals) {
                return;
            }
            let cVal = "";
            if (eqIdx > -1) {
                try {
                    cVal = decodeURIComponent(part.slice(eqIdx + 1));
                } catch {
                    cVal = "";
                }
            }
            if (!allowedVals.includes(cVal)) {
                expireCookie(cName);
            }
        });
    }

    const sanitizeClientStorageAndCookies = function () {
        const validatorMap = {
            ui_theme: ALLOWED_THEMES,
            theme_mode: ALLOWED_MODES,
            ui_mode: ALLOWED_DEVICES,
            font_size: ALLOWED_FONT_SIZES,
            locale: ALLOWED_LOCALES
        };
        const allowedKeyValidators = {};
        knownTiers.forEach(function (t) {
            Object.keys(validatorMap).forEach(function (shortName) {
                allowedKeyValidators[tierKey(shortName, t)] = validatorMap[shortName];
            });
        });

        purgeInvalidLocalStorage(allowedKeyValidators);
        purgeInvalidCookies(allowedKeyValidators);
    };

    const readStrictStorage = function (shortKey, allowedValues) {
        const fullKey = tierKey(shortKey);
        try {
            const raw = globalThis.localStorage ? globalThis.localStorage.getItem(fullKey) : null;
            if (raw === null) {
                return null;
            }
            if (allowedValues.includes(raw)) {
                return raw;
            }
            globalThis.localStorage.removeItem(fullKey);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return null;
    };

    const writeStrictStorageAndCookie = function (shortKey, value, allowedValues) {
        if (!allowedValues.includes(value)) {
            return;
        }
        const fullKey = tierKey(shortKey);
        try {
            if (globalThis.localStorage) {
                globalThis.localStorage.setItem(fullKey, value);
            }
            document.cookie =
                fullKey + "=" + encodeURIComponent(value) + "; path=/; max-age=31536000; SameSite=Lax" + secureAttr;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    };

    const readStrictCookie = function (shortKey, allowedValues) {
        if (!document.cookie) {
            return null;
        }
        const fullKey = tierKey(shortKey);
        const prefix = fullKey + "=";
        const parts = document.cookie.split("; ");
        const item = parts.find(function (c) {
            return c.startsWith(prefix);
        });
        if (!item) {
            return null;
        }
        let val = "";
        try {
            val = decodeURIComponent(item.slice(prefix.length));
        } catch {
            return null;
        }
        if (allowedValues.includes(val)) {
            return val;
        }
        expireCookie(fullKey);
        return null;
    };

    sanitizeClientStorageAndCookies();

    // 1. Validate & synchronize active template theme (tabler | bootstrap | wcag)
    const ssrTheme = root.getAttribute("data-theme");
    const cookieTheme = readStrictCookie("ui_theme", ALLOWED_THEMES);
    const storedTheme = readStrictStorage("ui_theme", ALLOWED_THEMES);
    const resolvedTheme = (ssrTheme && ALLOWED_THEMES.includes(ssrTheme))
        ? ssrTheme
        : (cookieTheme || storedTheme || "tabler");
    root.setAttribute("data-theme", resolvedTheme);
    writeStrictStorageAndCookie("ui_theme", resolvedTheme, ALLOWED_THEMES);

    // 2. Validate & synchronize device layout mode (desktop | tablet | mobile)
    const ssrDevice = root.getAttribute("data-device");
    const cookieDevice = readStrictCookie("ui_mode", ALLOWED_DEVICES);
    const storedDevice = readStrictStorage("ui_mode", ALLOWED_DEVICES);
    const ssrValidDevice = (ssrDevice && ALLOWED_DEVICES.includes(ssrDevice)) ? ssrDevice : null;
    const resolvedDevice = cookieDevice || ssrValidDevice || storedDevice || "desktop";
    root.setAttribute("data-device", resolvedDevice);
    writeStrictStorageAndCookie("ui_mode", resolvedDevice, ALLOWED_DEVICES);

    // 3. Validate & synchronize color mode / contrast (light | dark)
    const cookieMode = readStrictCookie("theme_mode", ALLOWED_MODES);
    const storedMode = readStrictStorage("theme_mode", ALLOWED_MODES);
    const ssrMode = root.getAttribute("data-bs-theme");
    let resolvedMode = cookieMode || storedMode;
    if (!resolvedMode && ssrMode && ALLOWED_MODES.includes(ssrMode)) {
        resolvedMode = ssrMode;
    }
    if (!resolvedMode && globalThis.matchMedia?.("(prefers-color-scheme: dark)").matches) {
        resolvedMode = "dark";
    }
    resolvedMode = resolvedMode || "light";

    root.setAttribute("data-bs-theme", resolvedMode);
    if (resolvedTheme === "wcag") {
        if (resolvedMode === "dark") {
            root.setAttribute("data-wcag-contrast", "high");
        } else {
            root.removeAttribute("data-wcag-contrast");
        }
    }
    writeStrictStorageAndCookie("theme_mode", resolvedMode, ALLOWED_MODES);

    // 4. Validate & synchronize font size (small | normal | large) across all themes
    const cookieFont = readStrictCookie("font_size", ALLOWED_FONT_SIZES);
    const storedFont = readStrictStorage("font_size", ALLOWED_FONT_SIZES);
    const ssrFont = root.getAttribute("data-font-size") || root.getAttribute("data-wcag-font");
    const ssrValidFont = (ssrFont && ALLOWED_FONT_SIZES.includes(ssrFont)) ? ssrFont : "normal";
    const resolvedFont = cookieFont || storedFont || ssrValidFont;

    root.setAttribute("data-font-size", resolvedFont);
    root.setAttribute("data-wcag-font", resolvedFont);
    writeStrictStorageAndCookie("font_size", resolvedFont, ALLOWED_FONT_SIZES);

    // 5. Validate & synchronize locale (pl | en)
    const ssrLocale = (root.getAttribute("lang") || "").toLowerCase();
    const cookieLocale = readStrictCookie("locale", ALLOWED_LOCALES);
    const storedLocale = readStrictStorage("locale", ALLOWED_LOCALES);
    const resolvedLocale = ALLOWED_LOCALES.includes(ssrLocale)
        ? ssrLocale
        : (cookieLocale || storedLocale || "en");
    root.setAttribute("lang", resolvedLocale);
    writeStrictStorageAndCookie("locale", resolvedLocale, ALLOWED_LOCALES);

    if (!root.hasAttribute("data-spacing-density")) {
        root.setAttribute("data-spacing-density", "normal");
    }

    globalThis.AmmonlyUiPrefs = Object.freeze({
        getTier: () => activeTier,
        key: (shortKey) => tierKey(shortKey),
        read: readStrictStorage,
        readCookie: readStrictCookie,
        write: writeStrictStorageAndCookie
    });

    function resolveBootstrapRuntime() {
        if (typeof globalThis.bootstrap === "undefined" && globalThis.tabler) {
            globalThis.bootstrap = globalThis.tabler.bootstrap || globalThis.tabler;
        }
        return globalThis.bootstrap || globalThis.tabler?.bootstrap || globalThis.tabler || null;
    }

    function syncSingleSidebarTooltip(el, isCollapsed, TooltipCtor) {
        const titleText = el.getAttribute("data-sidebar-title") || "";
        const tip = TooltipCtor.getInstance(el);
        if (isCollapsed && titleText !== "") {
            if (!tip) {
                el._ammonlyTooltip = new TooltipCtor(el, {
                    title: titleText, placement: "right", trigger: "hover", boundary: "clippingParents"
                });
            } else {
                tip.setContent({ ".tooltip-inner": titleText });
                tip.enable();
            }
            return;
        }
        if (tip) {
            tip.hide();
            tip.disable();
        }
        el.removeAttribute("title");
    }

    function updateSidebarTooltips() {
        const TooltipCtor = resolveBootstrapRuntime()?.Tooltip;
        if (!TooltipCtor) {
            return;
        }
        const isCollapsed = root.classList.contains("sidebar-collapsed")
            || Boolean(document.body?.classList.contains("sidebar-collapsed"));
        document.querySelectorAll("#sidebar-menu [data-sidebar-title]").forEach((el) => {
            syncSingleSidebarTooltip(el, isCollapsed, TooltipCtor);
        });
    }

    function initMainSidebarToggle(isCurrentlyCollapsed) {
        const toggleBtn = document.getElementById("btn-toggle-main-sidebar");
        if (!toggleBtn || toggleBtn.dataset?.sidebarToggleBound === "1") {
            return;
        }
        if (toggleBtn.dataset) {
            toggleBtn.dataset.sidebarToggleBound = "1";
        }
        const updateBtnLabel = function (collapsed) {
            const label = collapsed ? "Expand full menu" : "Collapse menu to icon bar";
            toggleBtn.setAttribute("title", label);
            toggleBtn.setAttribute("aria-label", label);
            toggleBtn.setAttribute("aria-expanded", collapsed ? "false" : "true");
            const icon = toggleBtn.querySelector("i");
            if (icon) {
                icon.className = collapsed
                    ? "bi bi-layout-sidebar-inset-reverse fs-3 text-body"
                    : "bi bi-layout-sidebar-inset fs-3 text-body";
            }
        };

        updateBtnLabel(isCurrentlyCollapsed);
        toggleBtn.addEventListener("click", function () {
            const isCollapsed = root.classList.toggle("sidebar-collapsed");
            document.body?.classList.toggle("sidebar-collapsed", isCollapsed);
            updateBtnLabel(isCollapsed);
            updateSidebarTooltips();
            setTimeout(function () {
                updateSidebarTooltips();
                globalThis.dispatchEvent(new Event("resize"));
            }, 260);
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        const isCurrentlyCollapsed = root.classList.contains("sidebar-collapsed");
        if (isCurrentlyCollapsed && document.body) {
            document.body.classList.add("sidebar-collapsed");
        }
        const activeDensity = root.getAttribute("data-spacing-density");
        if (activeDensity && document.body) {
            document.body.setAttribute("data-spacing-density", activeDensity);
        }

        updateSidebarTooltips();
        globalThis.addEventListener("load", updateSidebarTooltips);
        globalThis.addEventListener("resize", updateSidebarTooltips);
        document.body?.addEventListener("htmx:afterOnLoad", updateSidebarTooltips);

        initMainSidebarToggle(isCurrentlyCollapsed);
    });
})();
