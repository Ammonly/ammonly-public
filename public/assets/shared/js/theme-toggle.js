/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/theme-toggle.js
 * @description Manages light and dark mode toggling with OWASP ASVS 5.0 tier-isolated persistence.
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const BASELINE_TIERS = Object.freeze(["panel", "helpdesk", "crm", "shop"]);
    const ALLOWED_MODES = Object.freeze(["light", "dark"]);
    const DEFAULT_MODE = "light";

    function isAcceptedTier(slug) {
        if (!/^[a-z][a-z0-9_-]{1,31}$/.test(slug)) return false;
        if (BASELINE_TIERS.includes(slug)) return true;
        const rootEl = document.documentElement;
        const isRegistered = rootEl?.dataset?.registeredTier === "1"
            || rootEl?.getAttribute?.("data-registered-tier") === "1";
        const bodyTier = (document.body?.dataset?.appTier || "").toLowerCase();
        return isRegistered || (bodyTier !== "" && bodyTier === slug);
    }

    function resolveTierKey(shortKey) {
        if (globalThis.AmmonlyUiPrefs?.key) {
            return globalThis.AmmonlyUiPrefs.key(shortKey);
        }
        const attrTier = (document.documentElement.dataset.tier || "").toLowerCase();
        const tier = isAcceptedTier(attrTier) ? attrTier : "panel";
        return `ammonly_${tier}_${shortKey}`;
    }

    function getStoredThemeMode() {
        const keyMode = resolveTierKey("theme_mode");
        try {
            const stored = localStorage.getItem(keyMode);
            if (stored !== null) {
                if (ALLOWED_MODES.includes(stored)) {
                    return stored;
                }
                localStorage.removeItem(keyMode);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        if (document.cookie) {
            const match = document.cookie.split("; ").find((c) => c.startsWith(keyMode + "="));
            if (match) {
                const val = decodeURIComponent(match.slice(keyMode.length + 1));
                if (ALLOWED_MODES.includes(val)) {
                    return val;
                }
            }
        }
        const ssrMode = document.documentElement.dataset.bsTheme;
        if (ssrMode && ALLOWED_MODES.includes(ssrMode)) {
            return ssrMode;
        }
        if (globalThis.matchMedia?.("(prefers-color-scheme: dark)").matches) {
            return "dark";
        }
        return DEFAULT_MODE;
    }

    function updateThemeToggleWithLabel(btnId, isDark, darkIcon, lightIcon) {
        const btn = document.getElementById(btnId);
        if (!btn) {
            return;
        }
        const icon = btn.querySelector("i");
        if (icon) {
            icon.className = isDark ? darkIcon : lightIcon;
        }
        const label = isDark ? __t("Switch to light theme") : __t("Switch to dark theme");
        btn.title = label;
        btn.setAttribute("aria-label", label);
    }

    function updateThemeButtons(isDark) {
        const toggleBtnIcon = document.querySelector("#btn-profiles-theme-toggle i");
        if (toggleBtnIcon) {
            toggleBtnIcon.className = isDark ? "bi bi-sun-fill" : "bi bi-moon-stars-fill";
        }

        const avatarIcon = document.getElementById("profiles-theme-icon-indicator");
        if (avatarIcon) {
            avatarIcon.className = isDark ? "bi bi-sun-fill text-warning fs-3" : "bi bi-moon-stars-fill fs-3";
        }

        updateThemeToggleWithLabel(
            "btn-header-theme-toggle",
            isDark,
            "bi bi-sun-fill text-warning fs-3",
            "bi bi-moon-stars fs-3 text-body"
        );
        updateThemeToggleWithLabel(
            "btn-auth-theme-toggle",
            isDark,
            "bi bi-sun-fill text-warning",
            "bi bi-moon-stars-fill"
        );
    }

    function applyThemeMode(mode) {
        const validMode = ALLOWED_MODES.includes(mode) ? mode : DEFAULT_MODE;
        document.documentElement.dataset.bsTheme = validMode;
        if (document.documentElement.dataset.theme === "wcag") {
            if (validMode === "dark") {
                document.documentElement.dataset.wcagContrast = "high";
            } else {
                delete document.documentElement.dataset.wcagContrast;
            }
        }
        const keyMode = resolveTierKey("theme_mode");
        const secureAttr = globalThis.location?.protocol === "https:" ? "; Secure" : "";
        try {
            localStorage.setItem(keyMode, validMode);
            document.cookie = `${keyMode}=${validMode}; path=/; max-age=31536000; SameSite=Lax${secureAttr}`;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const hiddenModeInput = document.getElementById("input-theme-mode");
        if (hiddenModeInput instanceof HTMLInputElement) {
            hiddenModeInput.value = validMode;
        }

        updateThemeButtons(validMode === "dark");
    }

    function initThemeSwitcher() {
        const currentMode = getStoredThemeMode();
        applyThemeMode(currentMode);

        document.addEventListener("DOMContentLoaded", () => {
            const toggleTheme = () => {
                const activeMode = document.documentElement.dataset.bsTheme || DEFAULT_MODE;
                const newMode = activeMode === "dark" ? "light" : "dark";
                applyThemeMode(newMode);
            };

            const toggleBtn = document.getElementById("btn-profiles-theme-toggle");
            if (toggleBtn) {
                toggleBtn.addEventListener("click", toggleTheme);
            }

            const headerToggleBtn = document.getElementById("btn-header-theme-toggle");
            if (headerToggleBtn) {
                headerToggleBtn.addEventListener("click", toggleTheme);
            }

            const authToggleBtn = document.getElementById("btn-auth-theme-toggle");
            if (authToggleBtn) {
                authToggleBtn.addEventListener("click", toggleTheme);
            }
        });
    }

    globalThis.AmmonlyTheme = {
        applyThemeMode,
        getStoredThemeMode,
    };

    initThemeSwitcher();
})();
