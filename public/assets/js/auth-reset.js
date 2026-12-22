/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file auth-reset.js
 * @description OWASP ASVS 5.0 tier-isolated UI preference synchronization (theme, mode, device,
 *              font size, locale) and native HTML5 Popover positioning for guest auth views.
 */
(() => {
  const BASELINE_TIERS = Object.freeze(["panel", "helpdesk", "crm", "shop"]);
  const ALLOWED_THEMES = Object.freeze(["tabler", "wcag"]);
  const ALLOWED_MODES = Object.freeze(["light", "dark"]);
  const ALLOWED_DEVICES = Object.freeze(["desktop", "tablet", "mobile"]);
  const ALLOWED_FONTS = Object.freeze(["small", "normal", "large"]);

  const isAcceptedTier = (slug) => {
    if (!/^[a-z][a-z0-9_-]{1,31}$/.test(slug)) return false;
    if (BASELINE_TIERS.includes(slug)) return true;
    const rootEl = document.documentElement;
    const isRegistered = rootEl?.dataset?.registeredTier === "1"
      || rootEl?.getAttribute?.("data-registered-tier") === "1";
    const bodyTier = (document.body?.dataset?.appTier || "").toLowerCase();
    return isRegistered || (bodyTier !== "" && bodyTier === slug);
  };

  const resolveTierKey = (shortKey) => {
    if (globalThis.AmmonlyUiPrefs?.key) {
      return globalThis.AmmonlyUiPrefs.key(shortKey);
    }
    const attrTier = (document.documentElement.dataset.tier || "").toLowerCase();
    const tier = isAcceptedTier(attrTier) ? attrTier : "panel";
    return "ammonly_" + tier + "_" + shortKey;
  };

  const writeTierPref = (shortKey, value) => {
    const fullKey = resolveTierKey(shortKey);
    const secureAttr = globalThis.location?.protocol === "https:" ? "; Secure" : "";
    try {
      localStorage.setItem(fullKey, value);
      document.cookie =
        fullKey + "=" + encodeURIComponent(value) + "; path=/; max-age=31536000; SameSite=Lax" + secureAttr;
    } catch (err) {
      globalThis.AmmonlyDebug?.(err);
    }
  };

  const applyThemeLive = (theme, device) => {
    const validTheme = ALLOWED_THEMES.includes(theme) ? theme : "tabler";
    const validDevice = ALLOWED_DEVICES.includes(device) ? device : "desktop";

    document.documentElement.dataset.theme = validTheme;
    document.documentElement.dataset.uiTheme = validTheme;
    document.documentElement.dataset.device = validDevice;

    document.body.classList.remove("theme-tabler", "theme-bootstrap", "theme-wcag");
    document.body.classList.add("theme-" + validTheme);

    document.body.classList.remove("ui-mode-desktop", "ui-mode-tablet", "ui-mode-mobile");
    document.body.classList.add("ui-mode-" + validDevice);

    const themeLink = /** @type {HTMLLinkElement | null} */ (document.getElementById("theme-version-css"));
    const newPath = "/assets/themes/" + validTheme + "/" + validDevice + "/theme.css";
    if (themeLink && new URL(themeLink.href, globalThis.location.origin).pathname !== newPath) {
      themeLink.setAttribute("href", newPath + "?v=" + Date.now().toString(36));
    }
  };

  const detectInitialDevice = () => {
    const keyDevice = resolveTierKey("ui_mode");
    try {
      const stored = localStorage.getItem(keyDevice);
      if (stored !== null) {
        if (ALLOWED_DEVICES.includes(stored)) {
          return stored;
        }
        localStorage.removeItem(keyDevice);
      }
      const ssrDevice = document.documentElement.dataset.device;
      if (ssrDevice && ALLOWED_DEVICES.includes(ssrDevice)) {
        return ssrDevice;
      }
      const isCoarse = globalThis.matchMedia?.("(pointer: coarse)")?.matches;
      const width = globalThis.innerWidth || document.documentElement.clientWidth;
      if (width < 768 && isCoarse) return "mobile";
      if (width < 1024 && isCoarse) return "tablet";
      return "desktop";
    } catch (err) {
      globalThis.AmmonlyDebug?.(err);
      return "desktop";
    }
  };

  const resolveActiveTheme = (themeSelect) => {
    const ssrTheme = document.documentElement.dataset.theme || "";
    const selectVal = themeSelect ? themeSelect.value : "";
    let resolved = "tabler";
    if (ALLOWED_THEMES.includes(ssrTheme)) {
      resolved = ssrTheme;
    } else if (ALLOWED_THEMES.includes(selectVal)) {
      resolved = selectVal;
    }

    if (themeSelect) {
      themeSelect.value = resolved;
    }
    writeTierPref("ui_theme", resolved);
    return resolved;
  };

  const syncHiddenFormFields = () => {
    const root = document.documentElement;
    const modeInput = /** @type {HTMLInputElement | null} */ (document.getElementById("input-theme-mode"));
    if (modeInput) {
      const modeCandidate = root.dataset.bsTheme || "light";
      modeInput.value = ALLOWED_MODES.includes(modeCandidate) ? modeCandidate : "light";
    }

    const fontInput = /** @type {HTMLInputElement | null} */ (document.getElementById("input-font-size"));
    if (fontInput) {
      const fontCandidate = root.dataset.fontSize || root.dataset.wcagFont || "normal";
      fontInput.value = ALLOWED_FONTS.includes(fontCandidate) ? fontCandidate : "normal";
    }

    const localeInput = /** @type {HTMLInputElement | null} */ (document.getElementById("input-locale"));
    if (localeInput) {
      const langCandidate = (root.getAttribute("lang") || "en").toLowerCase();
      const validLocale = /^[a-z]{2}$/.test(langCandidate) ? langCandidate : "en";
      localeInput.value = validLocale;
      writeTierPref("locale", validLocale);
    }
  };

  const syncPrefsSummaryFooter = (themeSelect, device) => {
    const summaryLabel = document.getElementById("auth-summary-label");
    const summaryIcon = document.getElementById("auth-summary-device-icon");
    if (summaryIcon) {
      const iconMap = { desktop: "bi-display", tablet: "bi-tablet-landscape", mobile: "bi-phone" };
      summaryIcon.className = "bi " + (iconMap[device] || "bi-display");
    }
    if (summaryLabel && themeSelect) {
      const selectedOpt = themeSelect.options[themeSelect.selectedIndex];
      const themeText = selectedOpt ? selectedOpt.textContent.trim() : "";
      const devLabelEl = document.querySelector('label[for="ui-mode-' + device + '"] span');
      const devText = devLabelEl ? devLabelEl.textContent.trim() : device;
      if (themeText && devText) {
        summaryLabel.textContent = themeText + " · " + devText;
      }
    }
  };

  const initPopoverPositioning = () => {
    const defaultTrigger = document.getElementById("btn-auth-prefs");
    const popover = document.getElementById("auth-prefs-popover");
    if (!defaultTrigger || !popover) {
      return;
    }
    let activeTrigger = defaultTrigger;
    document.querySelectorAll('[popovertarget="auth-prefs-popover"]').forEach((btn) => {
      btn.addEventListener("click", () => {
        activeTrigger = /** @type {HTMLElement} */ (btn);
      });
    });

    const positionPopover = () => {
      const floatingDom = globalThis.FloatingUIDOM;
      const placement = activeTrigger.id === "btn-auth-card-prefs" ? "top-end" : "bottom-end";
      const applyViewportFallback = () => {
        const rect = activeTrigger.getBoundingClientRect();
        const popWidth = popover.offsetWidth || 320;
        const left = Math.max(12, Math.min(rect.right - popWidth, globalThis.innerWidth - popWidth - 12));
        popover.style.left = Math.round(left + globalThis.scrollX) + "px";
        popover.style.top = Math.round(rect.bottom + globalThis.scrollY + 8) + "px";
      };
      if (floatingDom && typeof floatingDom.computePosition === "function") {
        floatingDom
          .computePosition(activeTrigger, popover, {
            placement,
            middleware: [
              floatingDom.offset(8),
              floatingDom.flip(),
              floatingDom.shift({ padding: 12 }),
            ],
          })
          .then(({ x, y }) => {
            popover.style.left = Math.round(x) + "px";
            popover.style.top = Math.round(y) + "px";
          })
          .catch(applyViewportFallback);
        return;
      }
      applyViewportFallback();
    };

    popover.addEventListener("toggle", (event) => {
      const toggleEvt = /** @type {ToggleEvent} */ (event);
      if (toggleEvt.newState === "open") {
        positionPopover();
      }
    });
    globalThis.addEventListener("resize", () => {
      if (popover.matches(":popover-open")) {
        positionPopover();
      }
    });
  };

  const initAuthPreferences = () => {
    const themeSelect = /** @type {HTMLSelectElement | null} */ (document.getElementById("select-ui-theme"));
    const deviceRadios = /** @type {NodeListOf<HTMLInputElement>} */ (
      document.querySelectorAll('input[name="ui_mode"]')
    );

    const getCurrentDevice = () => {
      const checked = /** @type {HTMLInputElement | null} */ (
        document.querySelector('input[name="ui_mode"]:checked')
      );
      return checked && ALLOWED_DEVICES.includes(checked.value) ? checked.value : "desktop";
    };

    const activeTheme = resolveActiveTheme(themeSelect);
    if (themeSelect) {
      themeSelect.addEventListener("change", () => {
        const selectedTheme = ALLOWED_THEMES.includes(themeSelect.value) ? themeSelect.value : "tabler";
        const currentDevice = getCurrentDevice();
        writeTierPref("ui_theme", selectedTheme);
        applyThemeLive(selectedTheme, currentDevice);
        const url = new URL(globalThis.location.href);
        url.searchParams.set("theme", selectedTheme);
        url.searchParams.set("device", currentDevice);
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(url.toString(), "/login");
      });
    }

    const resolvedDevice = detectInitialDevice();
    const activeRadio = /** @type {HTMLInputElement | null} */ (
      document.getElementById("ui-mode-" + resolvedDevice)
    );
    if (activeRadio) {
      activeRadio.checked = true;
    }

    deviceRadios.forEach((el) => {
      const radio = /** @type {HTMLInputElement} */ (el);
      radio.addEventListener("change", () => {
        if (radio.checked && ALLOWED_DEVICES.includes(radio.value)) {
          const currentTheme = themeSelect && ALLOWED_THEMES.includes(themeSelect.value)
            ? themeSelect.value
            : activeTheme;
          writeTierPref("ui_mode", radio.value);
          applyThemeLive(currentTheme, radio.value);
          syncPrefsSummaryFooter(themeSelect, radio.value);
        }
      });
    });

    applyThemeLive(activeTheme, resolvedDevice);
    syncPrefsSummaryFooter(themeSelect, resolvedDevice);
    syncHiddenFormFields();
    initPopoverPositioning();

    const loginForm = /** @type {HTMLFormElement | null} */ (document.getElementById("login-form"));
    if (loginForm) {
      loginForm.addEventListener("submit", () => {
        syncHiddenFormFields();
        if (themeSelect && ALLOWED_THEMES.includes(themeSelect.value)) {
          writeTierPref("ui_theme", themeSelect.value);
        }
        writeTierPref("ui_mode", getCurrentDevice());
      });
    }
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initAuthPreferences);
  } else {
    initAuthPreferences();
  }
})();
