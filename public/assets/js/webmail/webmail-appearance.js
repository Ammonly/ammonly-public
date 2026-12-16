/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-appearance.js
 * @description Manages Webmail workspace layouts (widescreen, bottom, list),
 *              visual skins (modern, elastic, classic, breeze), row density, and vertical split resizing.
 */

(function (root) {
    const KEY_LAYOUT = "ammonly_webmail_layout";
    const KEY_SKIN = "ammonly_webmail_skin";
    const KEY_DENSITY = "ammonly_webmail_density";
    const KEY_LIST_H = "ammonly_webmail_list_h";

    const ALLOWED_LAYOUTS = new Set(["widescreen", "bottom", "list"]);
    const ALLOWED_SKINS = new Set(["modern", "elastic", "classic", "breeze"]);
    const ALLOWED_DENSITIES = new Set(["compact", "comfortable", "spacious"]);

    function readPref(prefKey, storageKey, fallback) {
        try {
            const val = root.AmmonlyPreferenceManager
                ? root.AmmonlyPreferenceManager.get(prefKey, { module: "webmail" })
                : localStorage.getItem(storageKey);
            return val ? String(val) : fallback;
        } catch {
            return fallback;
        }
    }

    function savePref(prefKey, storageKey, value) {
        try {
            if (root.AmmonlyPreferenceManager) {
                root.AmmonlyPreferenceManager.set(prefKey, value, { module: "webmail" });
            } else {
                localStorage.setItem(storageKey, String(value));
            }
        } catch (err) {
            root.AmmonlyDebug?.(err);
        }
    }

    function normalizeLayout(raw) {
        if (raw === "3col" || !raw) {
            return "widescreen";
        }
        return ALLOWED_LAYOUTS.has(raw) ? raw : "widescreen";
    }

    function syncActiveMenuBadges(layout, skin, density) {
        document.querySelectorAll("[data-webmail-set-layout]").forEach(function (el) {
            const active = el.getAttribute("data-webmail-set-layout") === layout;
            el.classList.toggle("active", active);
            el.setAttribute("aria-pressed", active ? "true" : "false");
        });
        document.querySelectorAll("[data-webmail-set-skin]").forEach(function (el) {
            const active = el.getAttribute("data-webmail-set-skin") === skin;
            el.classList.toggle("active", active);
            el.setAttribute("aria-pressed", active ? "true" : "false");
        });
        document.querySelectorAll("[data-webmail-set-density]").forEach(function (el) {
            const active = el.getAttribute("data-webmail-set-density") === density;
            el.classList.toggle("active", active);
            el.setAttribute("aria-pressed", active ? "true" : "false");
        });
    }

    function setLayout(layout, persist = true) {
        const normalized = normalizeLayout(layout);
        const workspace = document.getElementById("webmail-workspace");
        if (workspace) {
            workspace.setAttribute("data-layout", normalized);
            if (normalized !== "list" && root.innerWidth >= 768) {
                workspace.classList.remove("is-viewing-message");
            }
        }
        if (persist) {
            savePref("webmail_layout_mode", KEY_LAYOUT, normalized);
            root.AmmonlyA11y?.announce?.("Webmail layout: " + normalized);
        }
        syncActiveMenuBadges(
            normalized,
            getCurrentSkin(),
            getCurrentDensity()
        );
    }

    function setSkin(skin, persist = true) {
        const safeSkin = ALLOWED_SKINS.has(skin) ? skin : "modern";
        const rootEl = document.getElementById("webmail-root-container");
        if (rootEl) {
            rootEl.setAttribute("data-webmail-skin", safeSkin);
        }
        if (persist) {
            savePref("webmail_skin", KEY_SKIN, safeSkin);
            root.AmmonlyA11y?.announce?.("Webmail theme: " + safeSkin);
        }
        syncActiveMenuBadges(getCurrentLayout(), safeSkin, getCurrentDensity());
    }

    function setDensity(density, persist = true) {
        const safeDensity = ALLOWED_DENSITIES.has(density) ? density : "comfortable";
        const rootEl = document.getElementById("webmail-root-container");
        if (rootEl) {
            rootEl.setAttribute("data-webmail-density", safeDensity);
        }
        if (persist) {
            savePref("webmail_density", KEY_DENSITY, safeDensity);
            root.AmmonlyA11y?.announce?.("Webmail density: " + safeDensity);
        }
        syncActiveMenuBadges(getCurrentLayout(), getCurrentSkin(), safeDensity);
    }

    function getCurrentLayout() {
        const ws = document.getElementById("webmail-workspace");
        return normalizeLayout(ws?.getAttribute("data-layout") || readPref("webmail_layout_mode", KEY_LAYOUT, ""));
    }

    function getCurrentSkin() {
        const rootEl = document.getElementById("webmail-root-container");
        const val = rootEl?.getAttribute("data-webmail-skin") || readPref("webmail_skin", KEY_SKIN, "modern");
        return ALLOWED_SKINS.has(val) ? val : "modern";
    }

    function getCurrentDensity() {
        const rootEl = document.getElementById("webmail-root-container");
        const val = rootEl?.getAttribute("data-webmail-density") ||
            readPref("webmail_density", KEY_DENSITY, "comfortable");
        return ALLOWED_DENSITIES.has(val) ? val : "comfortable";
    }

    function restorePreferences() {
        const ws = document.getElementById("webmail-workspace");
        const urlParams = new URLSearchParams(root.location?.search || "");
        const forcedLayout = urlParams.get("layout");
        const savedLayout = forcedLayout || readPref("webmail_layout_mode", KEY_LAYOUT, ws?.dataset?.layout || "");
        setLayout(savedLayout, false);
        setSkin(readPref("webmail_skin", KEY_SKIN, "modern"), false);
        setDensity(readPref("webmail_density", KEY_DENSITY, "comfortable"), false);

        const savedHeightPct = Number.parseFloat(readPref("webmail_list_h", KEY_LIST_H, ""));
        if (Number.isFinite(savedHeightPct) && savedHeightPct >= 22 && savedHeightPct <= 72) {
            document.documentElement.style.setProperty("--webmail-list-height", savedHeightPct + "%");
        }
    }

    function initVerticalSplitResizer() {
        const resizer = document.getElementById("resizer-list-preview");
        const workspace = document.getElementById("webmail-workspace");
        if (!resizer || !workspace) {
            return;
        }

        let dragging = false;
        let lastPct = 44;

        function onDown(e) {
            if (workspace.getAttribute("data-layout") !== "bottom") {
                return;
            }
            if (e.cancelable !== false) {
                e.preventDefault();
            }
            e.stopPropagation();
            dragging = true;
            workspace.classList.add("is-resizing-vertical");
            resizer.classList.add("is-resizing");
            document.addEventListener("mousemove", onMove);
            document.addEventListener("touchmove", onMove, { passive: false });
            document.addEventListener("mouseup", onUp);
            document.addEventListener("touchend", onUp);
        }

        function onMove(e) {
            if (!dragging) {
                return;
            }
            if (e.cancelable) {
                e.preventDefault();
            }
            const rect = workspace.getBoundingClientRect();
            if (rect.height <= 0) {
                return;
            }
            const clientY = e.touches?.[0] ? e.touches[0].clientY : e.clientY;
            const relY = clientY - rect.top;
            lastPct = Math.max(22, Math.min(72, Math.round((relY / rect.height) * 100)));
            document.documentElement.style.setProperty("--webmail-list-height", lastPct + "%");
        }

        function onUp() {
            if (!dragging) {
                return;
            }
            dragging = false;
            workspace.classList.remove("is-resizing-vertical");
            resizer.classList.remove("is-resizing");
            document.removeEventListener("mousemove", onMove);
            document.removeEventListener("touchmove", onMove);
            document.removeEventListener("mouseup", onUp);
            document.removeEventListener("touchend", onUp);
            savePref("webmail_list_h", KEY_LIST_H, String(lastPct));
        }

        resizer.addEventListener("mousedown", onDown, true);
        resizer.addEventListener("touchstart", onDown, { passive: false });
    }

    function bindDelegatedControls() {
        document.addEventListener("click", function (e) {
            const target = e.target instanceof Element ? e.target : null;
            if (!target) {
                return;
            }
            const layoutBtn = target.closest("[data-webmail-set-layout]");
            if (layoutBtn) {
                e.preventDefault();
                setLayout(layoutBtn.getAttribute("data-webmail-set-layout") || "widescreen", true);
                return;
            }
            const skinBtn = target.closest("[data-webmail-set-skin]");
            if (skinBtn) {
                e.preventDefault();
                setSkin(skinBtn.getAttribute("data-webmail-set-skin") || "modern", true);
                return;
            }
            const densityBtn = target.closest("[data-webmail-set-density]");
            if (densityBtn) {
                e.preventDefault();
                setDensity(densityBtn.getAttribute("data-webmail-set-density") || "comfortable", true);
            }
        });
    }

    function hydrateSettingsSignatureEditor() {
        const visual = document.getElementById("settings-signature-visual-editor");
        const source = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-signature-html"));
        if (!visual || !source || visual.dataset?.hydrated === "1") return;
        if (visual.dataset) visual.dataset.hydrated = "1";
        if (root.AmmonlyWebmailCompose?.setSanitizedHtml) {
            root.AmmonlyWebmailCompose.setSanitizedHtml(visual, source.value || "");
        } else {
            visual.textContent = source.value || "";
        }
    }

    function syncSettingsSignatureInputs() {
        const visual = document.getElementById("settings-signature-visual-editor");
        const source = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-signature-html"));
        if (!visual || !source) return;
        if (!visual.classList.contains("d-none")) {
            source.value = visual.innerHTML || "";
        }
    }

    function toggleSignatureSourceMode(btn) {
        const visual = document.getElementById("settings-signature-visual-editor");
        const source = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("settings-signature-html"));
        if (!visual || !source) return;
        const showVisual = visual.classList.contains("d-none");
        if (showVisual) {
            root.AmmonlyWebmailCompose?.setSanitizedHtml?.(visual, source.value || "");
        } else {
            source.value = visual.innerHTML || "";
        }
        visual.classList.toggle("d-none", !showVisual);
        source.classList.toggle("d-none", showVisual);
        btn?.classList.toggle("btn-primary", !showVisual);
        btn?.classList.toggle("btn-ghost-secondary", showVisual);
        (showVisual ? visual : source).focus?.();
    }

    function handleSignatureLinkClick(e) {
        e.preventDefault();
        const raw = typeof root.prompt === "function" ? root.prompt("https://") : "";
        const safe = root.AmmonlyWebmailCompose?.sanitizeLinkUrl?.(raw || "") || "";
        const visual = document.getElementById("settings-signature-visual-editor");
        if (safe && visual && !visual.classList.contains("d-none")) {
            visual.focus?.();
            document.execCommand("createLink", false, safe);
            syncSettingsSignatureInputs();
        }
    }

    function handleSignatureToolbarClick(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        const sigCmdBtn = target.closest("[data-sig-cmd]");
        if (sigCmdBtn) {
            e.preventDefault();
            const visual = document.getElementById("settings-signature-visual-editor");
            if (visual && !visual.classList.contains("d-none")) {
                visual.focus?.();
                document.execCommand(sigCmdBtn.getAttribute("data-sig-cmd") || "", false);
                syncSettingsSignatureInputs();
            }
            return;
        }
        const srcToggle = target.closest("[data-action='toggle-signature-source']");
        if (srcToggle) {
            e.preventDefault();
            toggleSignatureSourceMode(srcToggle);
            return;
        }
        if (target.closest("[data-action='sig-insert-link']")) {
            handleSignatureLinkClick(e);
        }
    }

    function initSettingsSignatureEditor() {
        document.body?.addEventListener("htmx:afterSwap", function (e) {
            if (e.detail?.target?.id === "webmail-settings-modal-container") hydrateSettingsSignatureEditor();
        });
        document.body?.addEventListener("htmx:beforeRequest", function (e) {
            if (e.detail?.elt?.id === "webmail-settings-form") syncSettingsSignatureInputs();
        });
        document.addEventListener("input", function (e) {
            const target = e.target instanceof Element ? e.target : null;
            if (!target) return;
            if (target.id === "settings-signature-visual-editor") {
                syncSettingsSignatureInputs();
                return;
            }
            const colorIn = target.closest("[data-sig-color]");
            const visual = colorIn ? document.getElementById("settings-signature-visual-editor") : null;
            if (colorIn && visual && !visual.classList.contains("d-none")) {
                visual.focus?.();
                document.execCommand("foreColor", false, /** @type {HTMLInputElement} */ (colorIn).value);
                syncSettingsSignatureInputs();
            }
        });
        document.addEventListener("click", handleSignatureToolbarClick);
    }

    root.AmmonlyWebmailAppearance = {
        setLayout: setLayout,
        setSkin: setSkin,
        setDensity: setDensity,
        restorePreferences: restorePreferences,
        hydrateSettingsSignatureEditor: hydrateSettingsSignatureEditor,
        init: function () {
            restorePreferences();
            initVerticalSplitResizer();
            bindDelegatedControls();
            initSettingsSignatureEditor();
        }
    };
})(globalThis);
