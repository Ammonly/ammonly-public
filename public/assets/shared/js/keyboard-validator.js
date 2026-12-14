/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file keyboard-validator.js
 * @description Pure validator for keyboard shortcuts, collision prevention (Windows AltGr, browsers) and uniqueness.
 * @module Shared/KeyboardValidator
 */

(function (root, factory) {
    const exported = factory();
    root.AmmonlyKeyboardValidator = exported;
    if (typeof module === "object" && module.exports) {
        module.exports = exported;
    }
})(typeof globalThis !== "undefined" ? globalThis : this, function () {
    "use strict";
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    /**
     * Browser and OS reserved shortcuts that cannot or must not be overridden.
     * @type {ReadonlySet<string>}
     */
    const BROWSER_RESERVED = new Set([
        "Ctrl+W", "Cmd+W",
        "Ctrl+T", "Cmd+T",
        "Ctrl+N", "Cmd+N",
        "Ctrl+Shift+T", "Cmd+Shift+T",
        "Ctrl+Shift+W", "Cmd+Shift+W",
        "Ctrl+Tab", "Ctrl+Shift+Tab",
        "Ctrl+R", "Cmd+R",
        "F5", "Ctrl+F5",
        "Ctrl+L", "Cmd+L",
        "Alt+D",
        "Ctrl+Shift+I", "Cmd+Alt+I",
        "Ctrl+Shift+J", "Cmd+Alt+J",
        "Ctrl+Shift+C", "Cmd+Alt+C",
        "F12",
        "Ctrl+P", "Cmd+P",
        "Ctrl+H", "Cmd+Y",
        "Ctrl+J",
        "Ctrl+Shift+Delete",
    ]);

    /**
     * Characters that require AltGr in Polish Programmer's keyboard layout on Windows.
     * On Windows, AltGr emits Ctrl+Alt, so Ctrl+Alt or Alt combinations on these keys break typing.
     * @type {ReadonlySet<string>}
     */
    const POLISH_ALTGR_CHARS = new Set([
        "a", "c", "e", "l", "n", "o", "s", "x", "z",
        "\u0105", "\u0107", "\u0119", "\u0142", "\u0144", "\u00f3", "\u015b", "\u017a", "\u017c",
    ]);

    const MODIFIER_ALIASES = {
        ctrl: "Ctrl",
        control: "Ctrl",
        cmd: "Cmd",
        command: "Cmd",
        meta: "Cmd",
        alt: "Alt",
        option: "Alt",
        shift: "Shift",
    };
    const MODIFIER_ORDER = ["Ctrl", "Cmd", "Alt", "Shift"];

    function formatMainKeyToken(part) {
        return part.length === 1
            ? part.toUpperCase()
            : part.charAt(0).toUpperCase() + part.slice(1).toLowerCase();
    }

    /**
     * Normalizes chord string into canonical casing and modifier order (Ctrl+Shift+Alt+Key).
     *
     * @param {string} chord Raw chord string (e.g. "shift+ctrl+k", "ctrl + k").
     * @returns {string} Normalized chord string.
     */
    function normalizeChord(chord) {
        if (!chord || typeof chord !== "string") {
            return "";
        }

        const parts = chord.split("+").map((p) => p.trim()).filter(Boolean);
        const activeMods = new Set();
        let mainKey = "";

        for (const part of parts) {
            const mod = MODIFIER_ALIASES[part.toLowerCase()];
            if (mod) {
                activeMods.add(mod);
            } else {
                mainKey = formatMainKeyToken(part);
            }
        }

        const result = MODIFIER_ORDER.filter((m) => activeMods.has(m));
        if (mainKey) {
            result.push(mainKey);
        }
        return result.join("+");
    }

    /**
     * Converts a native KeyboardEvent into a normalized chord representation.
     *
     * @param {KeyboardEvent} event Native keyboard event.
     * @returns {string} Canonical chord string.
     */
    function eventToChord(event) {
        if (!event || typeof event.key !== "string" || !event.key) {
            return "";
        }

        const key = event.key;
        if (["Control", "Alt", "Shift", "Meta"].includes(key)) {
            return "";
        }

        const SHIFTED_SYMBOLS = new Set(["?", "!", "@", "#", "$", "%", "^", "&", "*", "(", ")", "_", "+"]);
        const parts = [];
        if (event.ctrlKey) parts.push("Ctrl");
        if (event.metaKey) parts.push("Cmd");
        if (event.altKey) parts.push("Alt");
        if (event.shiftKey && !SHIFTED_SYMBOLS.has(key)) parts.push("Shift");

        let displayKey = key;
        if (displayKey === " ") displayKey = "Space";
        if (displayKey.length === 1) displayKey = displayKey.toUpperCase();

        parts.push(displayKey);
        return parts.join("+");
    }

    /**
     * Checks if a given chord collides with Windows AltGr / Polish diacritics.
     *
     * @param {string} chord Normalized chord string.
     * @returns {boolean} True if collision detected.
     */
    function isAltGrCollision(chord) {
        const norm = normalizeChord(chord);
        const parts = norm.split("+");
        const hasAlt = parts.includes("Alt");
        const hasCtrl = parts.includes("Ctrl");
        const mainKey = parts.at(-1)?.toLowerCase();

        return hasAlt && (hasCtrl || parts.length === 2) && POLISH_ALTGR_CHARS.has(mainKey);
    }

    /**
     * Checks if a chord is reserved by common browsers or operating systems.
     *
     * @param {string} chord Normalized chord.
     * @returns {boolean} True if reserved.
     */
    function isBrowserReserved(chord) {
        const norm = normalizeChord(chord);
        return BROWSER_RESERVED.has(norm);
    }

    /**
     * Validates a shortcut for assignment to an action.
     *
     * @param {string} actionId Target action ID.
     * @param {string} rawChord Proposed key chord.
     * @param {Record<string, string>} existingShortcuts Map of actionId => current chord.
     * @returns {{ valid: boolean, chord: string, error: string|null, warning: string|null }}
     */
    function validate(actionId, rawChord, existingShortcuts = {}) {
        const chord = normalizeChord(rawChord);

        if (!chord) {
            return {
                valid: false,
                chord: "",
                error: __t("Keyboard shortcut cannot be empty."),
                warning: null,
            };
        }

        const parts = chord.split("+");
        const mainKey = parts.at(-1);
        if (["Ctrl", "Cmd", "Alt", "Shift"].includes(mainKey)) {
            return {
                valid: false,
                chord,
                error:
                    __t("Combination must include at least one function or character key in addition to a modifier."),
                warning: null,
            };
        }

        if (isBrowserReserved(chord)) {
            return {
                valid: false,
                chord,
                error: `${__t("Shortcut \"")}${chord}${__t("\" is reserved by the browser and cannot be overridden.")}`,
                warning: null,
            };
        }

        if (isAltGrCollision(chord)) {
            return {
                valid: false,
                chord,
                error: `${__t("Combination \"")}${chord}${__t("\" conflicts with Right Alt (AltGr) on Windows")} `
                    + __t("and will block typing accented characters."),
                warning: null,
            };
        }

        for (const [otherActionId, otherChord] of Object.entries(existingShortcuts)) {
            if (otherActionId !== actionId && normalizeChord(otherChord) === chord) {
                return {
                    valid: false,
                    chord,
                    error: `${__t("Shortcut \"")}${chord}` +
                        `${__t("\" is already assigned to another action in the system (")}${otherActionId}). `
                        + __t("Shortcuts must be unique."),
                    warning: null,
                };
            }
        }

        const isSingleKey = parts.length === 1 && !["Escape", "F1", "F2", "F3", "F4", "F5"].includes(chord);
        const warning = isSingleKey
            ? __t("Single-key shortcut. Per WCAG, it will be muted inside text inputs.")
            : null;

        return {
            valid: true,
            chord,
            error: null,
            warning,
        };
    }

    return {
        normalizeChord,
        eventToChord,
        isAltGrCollision,
        isBrowserReserved,
        validate,
    };
});
