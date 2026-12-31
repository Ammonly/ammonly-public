/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file color-picker.js
 * @description Advanced color picker controller providing dynamic palette generation,
 *              native HTML5 color picker sync, and hex input synchronization.
 * @module EngineUiTypes/ColorPicker
 */

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    /**
     * Converts HSL values to a 6-digit hex color string.
     *
     * @param {number} h Hue angle [0-360].
     * @param {number} s Saturation percentage [0-100].
     * @param {number} l Lightness percentage [0-100].
     * @returns {string} Hex color token (e.g. '#206bc4').
     */
    function hslToHex(h, s, l) {
        const lNorm = l / 100;
        const a = (s * Math.min(lNorm, 1 - lNorm)) / 100;
        const f = (n) => {
            const k = (n + h / 30) % 12;
            const color = lNorm - a * Math.max(Math.min(k - 3, 9 - k, 1), -1);
            return Math.round(255 * color).toString(16).padStart(2, "0");
        };
        return `#${f(0)}${f(8)}${f(4)}`;
    }

    /**
     * Generates a deterministic sequence of aesthetically pleasing, high-contrast colors
     * distributed using the golden angle across the hue spectrum.
     *
     * @param {number} count Number of colors to generate.
     * @returns {string[]} Array of hex color strings.
     */
    function generateHarmoniousPalette(count = 10) {
        const colors = [];
        const baseHue = Math.floor(Math.random() * 360);
        const goldenAngle = 137.508;
        for (let i = 0; i < count; i++) {
            const hue = Math.round((baseHue + i * goldenAngle) % 360);
            const sat = 70 + (i % 3) * 5;
            const light = 48 + (i % 2) * 5;
            colors.push(hslToHex(hue, sat, light));
        }
        return colors;
    }

    /**
     * Resolves target element within local context container before searching document.
     *
     * @param {Element|null} contextNode Context node (clicked button, swatch, or wrapper).
     * @param {string} selector CSS selector.
     * @returns {Element|null} Found element or null.
     */
    function findInContext(contextNode, selector) {
        if (!contextNode) {
            return null;
        }
        const scope = contextNode.closest(".engine-color-picker-control, form, .modal-content, .card")
            || contextNode.parentElement;
        return scope ? scope.querySelector(selector) : null;
    }

    /**
     * Updates target form input and dispatches change events.
     *
     * @param {string} fieldKey Field identifier.
     * @param {string} value Hex or semantic color token.
     * @param {Element|null} [contextNode=null] Context element for scoped lookup.
     * @returns {void}
     */
    function setTargetInputValue(fieldKey, value, contextNode = null) {
        const targetInput = findInContext(contextNode, `#field-${fieldKey}`)
            || findInContext(contextNode, `input[name="${fieldKey}"]`)
            || document.getElementById(`field-${fieldKey}`)
            || document.querySelector(`input[name="${fieldKey}"]`);
        if (targetInput) {
            targetInput.value = value;
            targetInput.dispatchEvent(new Event("change", { bubbles: true }));
            targetInput.dispatchEvent(new Event("input", { bubbles: true }));
        }
    }

    function relativeLuminance(hex) {
        const clean = String(hex || "").replace(/^#/, "");
        if (!/^[0-9a-fA-F]{6}$/.test(clean)) return null;
        const lin = [0, 2, 4].map((idx) => {
            const c = Number.parseInt(clean.slice(idx, idx + 2), 16) / 255;
            return c <= 0.03928 ? (c / 12.92) : (((c + 0.055) / 1.055) ** 2.4);
        });
        return 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2];
    }

    /** Computes WCAG 2.2 contrast ratio against white/dark text (`{ ratio, level, bestForeground }`). */
    function computeWcagContrast(hex) {
        const lum = relativeLuminance(hex);
        if (lum === null) return null;
        const vsWhite = (1 + 0.05) / (lum + 0.05);
        const vsBlack = (lum + 0.05) / (0 + 0.05);
        const bestRatio = Math.max(vsWhite, vsBlack);
        const rounded = Math.round(bestRatio * 10) / 10;
        let level = "Low";
        if (rounded >= 7) level = "AAA";
        else if (rounded >= 4.5) level = "AA";
        return { ratio: rounded, level, bestForeground: vsWhite >= vsBlack ? "#ffffff" : "#000000" };
    }

    function updateContrastBadge(fieldKey, hexColor, contextNode = null) {
        const badge = findInContext(contextNode, `#contrast-badge-${fieldKey}`)
            || document.getElementById(`contrast-badge-${fieldKey}`);
        if (!badge) return;
        const info = computeWcagContrast(hexColor);
        if (!info) return;
        let tone = "warning";
        if (info.level === "AAA") tone = "success";
        else if (info.level === "AA") tone = "primary";
        badge.className = `badge bg-${tone}-subtle text-${tone}-emphasis border border-${tone}-subtle `
            + "font-monospace extra-small px-1 js-color-contrast-badge";
        badge.textContent = info.level;
        badge.title = `WCAG ${info.ratio}:1 (${info.level})`;
    }

    /**
     * Synchronizes associated native picker, contrast badge, and hex text input elements.
     *
     * @param {string} fieldKey Field identifier.
     * @param {string} hexColor Hex color string.
     * @param {Element|null} [contextNode=null] Context element for scoped lookup.
     * @returns {void}
     */
    function syncCompanionInputs(fieldKey, hexColor, contextNode = null) {
        if (!hexColor || !hexColor.startsWith("#")) {
            return;
        }
        const nativePicker = findInContext(contextNode, `#native-color-${fieldKey}`)
            || document.getElementById(`native-color-${fieldKey}`);
        if (nativePicker) {
            nativePicker.value = hexColor;
        }
        const hexInput = findInContext(contextNode, `#hex-input-${fieldKey}`)
            || document.getElementById(`hex-input-${fieldKey}`);
        if (hexInput) {
            hexInput.value = hexColor.toUpperCase();
        }
        updateContrastBadge(fieldKey, hexColor, contextNode);
    }

    /**
     * Renders a fresh set of dynamic color swatches into the container.
     *
     * @param {HTMLElement} wrapper Swatches container.
     * @param {string} fKey Field key.
     * @returns {void}
     */
    function renderFreshSwatches(wrapper, fKey) {
        const newColors = generateHarmoniousPalette(10);
        clearDomNode(wrapper);
        newColors.forEach((hex, idx) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "engine-color-swatch-inline border-0 rounded-circle p-0 d-inline-flex "
                + "align-items-center justify-content-center" + (idx === 0 ? " active" : "");
            btn.style.setProperty("background-color", hex, "important");
            btn.dataset.fieldKey = fKey;
            btn.dataset.colorValue = hex;
            btn.dataset.colorHex = hex;
            btn.title = hex;
            btn.setAttribute("aria-label", hex);
            btn.setAttribute("aria-pressed", idx === 0 ? "true" : "false");
            btn.appendChild(
                globalThis.AmmonlyDom.icon(`bi bi-check2 text-white engine-swatch-check ${idx === 0 ? "" : "d-none"}`)
            );
            wrapper.appendChild(btn);
        });

        const firstHex = newColors[0];
        setTargetInputValue(fKey, firstHex, wrapper);
        syncCompanionInputs(fKey, firstHex, wrapper);
    }

    /**
     * Handles generate colors button click.
     *
     * @param {Event} e Click event.
     * @returns {void}
     */
    function handleGenerateClick(e) {
        const genBtn = e.target.closest(".engine-btn-generate-colors");
        if (!genBtn) {
            return;
        }
        e.preventDefault();
        const fKey = genBtn.dataset.fieldKey;
        const wrapper = findInContext(genBtn, `#swatches-wrapper-${fKey}`)
            || document.getElementById(`swatches-wrapper-${fKey}`)
            || genBtn.closest(".engine-color-picker-control")?.querySelector(".engine-color-swatches-wrapper");
        if (wrapper && fKey) {
            renderFreshSwatches(wrapper, fKey);
        }
    }

    /**
     * Handles clicking on individual color swatches.
     *
     * @param {Event} e Click event.
     * @returns {void}
     */
    function handleSwatchClick(e) {
        const swatch = e.target.closest(".engine-color-swatch-inline, .engine-color-swatch");
        if (!swatch || e.__ammonlyColorSwatchHandled) {
            return;
        }
        e.__ammonlyColorSwatchHandled = true;
        e.preventDefault();
        const colorVal = swatch.dataset.colorValue;
        const colorHex = swatch.dataset.colorHex || colorVal;
        const colorLabel = swatch.dataset.colorLabel || colorVal;
        const fKey = swatch.dataset.fieldKey;

        if (fKey) {
            setTargetInputValue(fKey, colorVal, swatch);
            syncCompanionInputs(fKey, colorHex, swatch);
        }

        const container = swatch.closest(".engine-color-picker-control")
            || swatch.closest(".engine-color-inline-container")
            || swatch.parentElement;
        if (container) {
            container.querySelectorAll(".engine-color-swatch-inline, .engine-color-swatch").forEach((s) => {
                s.classList.remove("active", "selected", "border-primary");
                s.setAttribute("aria-pressed", "false");
                s.querySelector(".engine-swatch-check")?.classList.add("d-none");
            });
            swatch.classList.add("active");
            swatch.setAttribute("aria-pressed", "true");
            swatch.querySelector(".engine-swatch-check")?.classList.remove("d-none");
            const labelEl = container.querySelector(".engine-color-active-label, .engine-color-active-badge")
                || (fKey ? document.getElementById(`label-${fKey}`) : null);
            if (labelEl) {
                labelEl.textContent = colorLabel;
            }
        }
    }

    /**
     * Handles native HTML5 color input changes.
     *
     * @param {Event} e Input event.
     * @returns {void}
     */
    function handleNativePickerInput(e) {
        const picker = e.target.closest(".engine-color-native-picker");
        if (!picker) {
            return;
        }
        const fKey = picker.dataset.fieldKey;
        const hex = picker.value.toLowerCase();
        setTargetInputValue(fKey, hex, picker);

        const hexInput = findInContext(picker, `#hex-input-${fKey}`)
            || document.getElementById(`hex-input-${fKey}`);
        if (hexInput) {
            hexInput.value = hex.toUpperCase();
        }
        updateContrastBadge(fKey, hex, picker);

        const wrapper = findInContext(picker, `#swatches-wrapper-${fKey}`)
            || document.getElementById(`swatches-wrapper-${fKey}`);
        wrapper?.querySelectorAll(".engine-color-swatch-inline").forEach((s) => {
            const match = (s.dataset.colorHex || s.dataset.colorValue) === hex;
            s.classList.toggle("active", match);
            s.setAttribute("aria-pressed", match ? "true" : "false");
            s.querySelector(".engine-swatch-check")?.classList.toggle("d-none", !match);
        });
    }

    /**
     * Handles manual hex text input editing.
     *
     * @param {Event} e Input event.
     * @returns {void}
     */
    function handleHexTextInput(e) {
        const hexInput = e.target.closest(".engine-color-hex-input");
        if (!hexInput) {
            return;
        }
        let val = hexInput.value.trim();
        if (!val.startsWith("#") && val.length > 0) {
            val = "#" + val;
        }
        if (/^#[0-9a-fA-F]{6}$/.test(val)) {
            const fKey = hexInput.dataset.fieldKey;
            const normHex = val.toLowerCase();
            setTargetInputValue(fKey, normHex, hexInput);
            const nativePicker = findInContext(hexInput, `#native-color-${fKey}`)
                || document.getElementById(`native-color-${fKey}`);
            if (nativePicker) {
                nativePicker.value = normHex;
            }
            updateContrastBadge(fKey, normHex, hexInput);
            const wrapper = findInContext(hexInput, `#swatches-wrapper-${fKey}`)
                || document.getElementById(`swatches-wrapper-${fKey}`);
            wrapper?.querySelectorAll(".engine-color-swatch-inline").forEach((s) => {
                const match = (s.dataset.colorHex || s.dataset.colorValue) === normHex;
                s.classList.toggle("active", match);
                s.setAttribute("aria-pressed", match ? "true" : "false");
                s.querySelector(".engine-swatch-check")?.classList.toggle("d-none", !match);
            });
        }
    }

    async function handleEyeDropperClick(e) {
        const btn = e.target.closest?.(".js-color-eyedropper-btn");
        if (!btn || typeof globalThis.EyeDropper !== "function") return;
        e.preventDefault();
        try {
            const res = await new globalThis.EyeDropper().open();
            const hex = String(res?.sRGBHex || "").toLowerCase();
            if (/^#[0-9a-f]{6}$/.test(hex)) {
                const fKey = btn.dataset.fieldKey;
                setTargetInputValue(fKey, hex, btn);
                syncCompanionInputs(fKey, hex, btn);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function applyColorHexBackgrounds(rootElement = document) {
        const hasEyeDropper = typeof globalThis.EyeDropper === "function";
        rootElement.querySelectorAll?.(".js-color-eyedropper-btn")?.forEach((btn) => {
            btn.classList.toggle("d-none", !hasEyeDropper);
        });
        rootElement.querySelectorAll?.(".engine-color-hex-input")?.forEach((inp) => {
            if (inp.dataset?.fieldKey && inp.value) updateContrastBadge(inp.dataset.fieldKey, inp.value, inp);
        });
        rootElement.querySelectorAll("[data-color-hex]").forEach((el) => {
            const hex = el.dataset.colorHex;
            if (hex && /^#[0-9a-fA-F]{3,8}$/.test(hex)) {
                el.style.setProperty("background-color", hex, "important");
            }
        });
    }

    function init() {
        document.addEventListener("click", handleGenerateClick);
        document.addEventListener("click", handleSwatchClick);
        document.addEventListener("click", handleEyeDropperClick);
        document.addEventListener("input", handleNativePickerInput);
        document.addEventListener("input", handleHexTextInput);
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => applyColorHexBackgrounds());
        } else {
            applyColorHexBackgrounds();
        }
        document.addEventListener("htmx:afterSwap", (e) => {
            applyColorHexBackgrounds(e.detail?.target || document);
        });
    }

    init();

    root.AmmonlyColorPicker = Object.freeze({
        applyColorHexBackgrounds,
        computeWcagContrast,
        generateHarmoniousPalette,
        hslToHex,
        renderFreshSwatches,
        syncCompanionInputs,
    });
})(globalThis);
