/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file keyboard-manager.js
 * @description Core keyboard shortcuts registry, preference persistence, and keydown dispatcher.
 * @module Shared/KeyboardManager
 */

(function (root, factory) {
    const validator = root.AmmonlyKeyboardValidator
        || (typeof require === "function" ? require("./keyboard-validator.js") : null);
    const exported = factory(validator);
    root.AmmonlyKeyboardManager = exported;
    if (typeof module === "object" && module.exports) {
        module.exports = exported;
    }
})(typeof globalThis !== "undefined" ? globalThis : this, function (Validator) {
    "use strict";
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const STORAGE_KEY = "keyboard_custom_shortcuts";
    const SINGLE_KEY_STORAGE = "keyboard_single_key_enabled";

    function isVisibleSearchInput(el) {
        if (!el || el.hidden || el.classList?.contains("d-none") || el.closest?.(".d-none")) {
            return false;
        }
        return el.offsetParent !== null;
    }

    function findVisibleTopbarSearchInput() {
        const candidates = document.querySelectorAll("#topbar-global-search, #shop-search-input");
        for (const candidate of candidates) {
            if (isVisibleSearchInput(candidate)) {
                return candidate;
            }
        }
        const fallbackSearch = document.getElementById("topbar-global-search");
        return isVisibleSearchInput(fallbackSearch) ? fallbackSearch : null;
    }

    function executeGlobalSearchAction() {
        if (typeof globalThis.AmmonlyGlobalSearch?.toggle === "function") {
            globalThis.AmmonlyGlobalSearch.toggle();
            return;
        }
        const modalEl = document.getElementById("global-search-modal");
        if (modalEl && globalThis.bootstrap?.Modal) {
            const modalInst = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
            if (modalEl.classList?.contains("show")) {
                modalInst.hide();
            } else {
                modalInst.show();
            }
            return;
        }
        const visibleSearch = findVisibleTopbarSearchInput();
        if (visibleSearch) {
            visibleSearch.focus();
            visibleSearch.select?.();
            return;
        }
        const mobileBtn = document.getElementById("btn-topbar-mobile-search")
            || document.getElementById("btn-mobile-search");
        mobileBtn?.click?.();
    }

    function executeNavigateOrClick(btnId, fallbackPath) {
        const btn = document.getElementById(btnId);
        if (btn) {
            btn.click();
        } else {
            globalThis.AmmonlySafeRedirector?.safeRedirect(fallbackPath, fallbackPath);
        }
    }

    function executeLogoutAction() {
        const logoutBtn = document.getElementById("btn-topbar-logout")
            || document.getElementById("btn-mobile-logout");
        const logoutForm = logoutBtn?.closest("form") || document.querySelector('form[action$="/logout"]');
        if (!logoutForm) {
            return;
        }
        if (typeof logoutForm.requestSubmit === "function") {
            logoutForm.requestSubmit();
        } else {
            logoutForm.submit();
        }
    }

    function executeShortcutsHelpAction() {
        const modal = document.getElementById("modal-keyboard-shortcuts");
        if (modal && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modal).show();
        }
    }

    function executeCloseModalAction() {
        const openModal = document.querySelector(".modal.show");
        if (openModal && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getInstance(openModal)?.hide();
            return;
        }
        const popover = document.getElementById("topbar-search-help-popover");
        if (popover && !popover.classList.contains("d-none")) {
            document.getElementById("btn-topbar-search-help-close")?.click();
        }
    }

    const DEFAULT_ACTIONS = [
        {
            id: "global_search",
            name: "Global search",
            description: "Opens or toggles the global search command palette.",
            category: "Navigation",
            defaultChord: "Ctrl+K",
            allowInInput: true,
            execute: executeGlobalSearchAction,
        },
        {
            id: "open_mail",
            name: "Mail / Webmail",
            description: "Navigates to the webmail module or opens the inbox.",
            category: "Navigation",
            defaultChord: "Ctrl+Shift+M",
            allowInInput: false,
            execute: () => executeNavigateOrClick("btn-topbar-mail", "/mail"),
        },
        {
            id: "open_calendar",
            name: "Calendar",
            description: "Navigates to the schedule / event calendar view.",
            category: "Navigation",
            defaultChord: "Ctrl+Shift+A",
            allowInInput: false,
            execute: () => executeNavigateOrClick("btn-topbar-calendar", "/calendar"),
        },
        {
            id: "user_switcher",
            name: "User switcher",
            description: "Opens the identity selection (impersonation) dialog.",
            category: "System",
            defaultChord: "Ctrl+Shift+U",
            allowInInput: false,
            execute: () => document.getElementById("btn-topbar-user-switcher")?.click(),
        },
        {
            id: "logout",
            name: "Sign out",
            description: "Signs out of the active user session on the current tier.",
            category: "System",
            defaultChord: "Alt+Shift+Q",
            allowInInput: false,
            execute: executeLogoutAction,
        },
        {
            id: "shortcuts_help",
            name: "Keyboard shortcuts help",
            description: "Opens this dialog showing active keyboard shortcuts.",
            category: "System",
            defaultChord: "?",
            allowInInput: false,
            execute: executeShortcutsHelpAction,
        },
        {
            id: "close_modal",
            name: "Close window / Cancel",
            description: "Closes the active modal or popover, or blurs focused inputs.",
            category: "Global",
            defaultChord: "Escape",
            allowInInput: true,
            execute: executeCloseModalAction,
        },
    ];

    function loadManagerPreferences(manager) {
        try {
            const prefs = globalThis.AmmonlyPreferenceManager;
            const custom = prefs ? prefs.get(STORAGE_KEY) : null;
            const rawCustom = custom || JSON.parse(globalThis.localStorage?.getItem(STORAGE_KEY) || "{}");
            for (const [id, chord] of Object.entries(rawCustom)) {
                if (manager.actions.has(id)) {
                    manager.actions.get(id).customChord = chord;
                }
            }
            const singlePref = prefs ? prefs.get(SINGLE_KEY_STORAGE) : null;
            manager.isSingleKeyEnabled = singlePref !== null ? Boolean(singlePref) : true;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function saveManagerPreferences(manager) {
        try {
            const overrides = {};
            for (const [id, action] of manager.actions.entries()) {
                if (action.customChord && action.customChord !== action.defaultChord) {
                    overrides[id] = action.customChord;
                }
            }
            const prefs = globalThis.AmmonlyPreferenceManager;
            if (prefs) {
                prefs.set(STORAGE_KEY, overrides);
                prefs.set(SINGLE_KEY_STORAGE, manager.isSingleKeyEnabled);
            } else if (globalThis.localStorage) {
                globalThis.localStorage.setItem(STORAGE_KEY, JSON.stringify(overrides));
                globalThis.localStorage.setItem(SINGLE_KEY_STORAGE, JSON.stringify(manager.isSingleKeyEnabled));
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function checkInputActive() {
        const el = document.activeElement;
        if (!el) return false;
        const tag = el.tagName?.toLowerCase();
        return tag === "input" || tag === "textarea" || tag === "select" || el.isContentEditable;
    }

    function canExecuteAction(manager, action, chord, inInput) {
        const isSingle = !chord.includes("+") && !["Escape", "F1", "F2", "F3"].includes(chord);
        if (isSingle && !manager.isSingleKeyEnabled) {
            return false;
        }
        return !(inInput && !action.allowInInput);
    }

    function isPolishAltGrEvent(event) {
        return Boolean(
            (event.ctrlKey && event.altKey)
            || (typeof event.getModifierState === "function" && event.getModifierState("AltGraph"))
        );
    }

    function dispatchScopedHandlers(manager, event) {
        if (!manager.scopedHandlers || manager.scopedHandlers.size === 0) return false;
        const altGr = isPolishAltGrEvent(event);
        for (const spec of manager.scopedHandlers.values()) {
            if (altGr && spec.blockAltGr !== false && event.key !== "Escape") continue;
            if (typeof spec.when === "function" && !spec.when(event)) continue;
            if (spec.handler(event) === true) {
                return true;
            }
        }
        return false;
    }

    function dispatchManagerKeydown(manager, event) {
        if (typeof manager.recordingHandler === "function") {
            manager.recordingHandler(event);
            return;
        }
        if (dispatchScopedHandlers(manager, event)) {
            return;
        }
        const chord = Validator.eventToChord(event);
        if (!chord) return;
        const inInput = manager.isInputActive();

        for (const action of manager.actions.values()) {
            const activeChord = manager.getActiveChord(action.id);
            if (Validator.normalizeChord(activeChord) !== chord || !canExecuteAction(manager, action, chord, inInput)) {
                continue;
            }
            event.preventDefault?.();
            event.stopPropagation?.();
            action.execute();
            const liveRegion = document.getElementById("a11y-live-region");
            if (liveRegion) {
                liveRegion.textContent = `${__t("Executed shortcut:")} ${__t(action.name)}`;
            }
            break;
        }
    }

    class KeyboardManager {
        constructor() {
            this.actions = new Map(DEFAULT_ACTIONS.map((a) => [a.id, { ...a }]));
            this.scopedHandlers = new Map();
            this.isSingleKeyEnabled = true;
            this.recordingHandler = null;
            this.boundKeydown = this.onKeydown.bind(this);
            this.loadPreferences();
        }

        registerScoped(scopeId, handlerOrSpec) {
            if (!scopeId) return;
            const spec = typeof handlerOrSpec === "function"
                ? { handler: handlerOrSpec, when: null, blockAltGr: true }
                : handlerOrSpec;
            if (!spec || typeof spec.handler !== "function") return;
            this.scopedHandlers.set(String(scopeId), spec);
        }

        unregisterScoped(scopeId) {
            this.scopedHandlers.delete(String(scopeId));
        }

        loadPreferences() {
            loadManagerPreferences(this);
        }

        savePreferences() {
            saveManagerPreferences(this);
        }

        getActiveChord(actionId) {
            const action = this.actions.get(actionId);
            return action ? (action.customChord || action.defaultChord) : "";
        }

        getAllActiveChordsMap() {
            const map = {};
            for (const [id] of this.actions.entries()) {
                map[id] = this.getActiveChord(id);
            }
            return map;
        }

        isInputActive() {
            return checkInputActive();
        }

        onKeydown(event) {
            dispatchManagerKeydown(this, event);
        }

        setShortcut(actionId, newChord) {
            const existing = this.getAllActiveChordsMap();
            const validation = Validator.validate(actionId, newChord, existing);
            if (!validation.valid) return validation;

            const action = this.actions.get(actionId);
            if (action) {
                action.customChord = validation.chord;
                this.savePreferences();
            }
            return validation;
        }

        resetShortcut(actionId) {
            const action = this.actions.get(actionId);
            if (action) {
                delete action.customChord;
                this.savePreferences();
            }
        }

        resetAll() {
            for (const action of this.actions.values()) {
                delete action.customChord;
            }
            this.isSingleKeyEnabled = true;
            this.savePreferences();
        }

        setSingleKeyEnabled(enabled) {
            this.isSingleKeyEnabled = Boolean(enabled);
            this.savePreferences();
        }

        setRecordingHandler(handler) {
            this.recordingHandler = handler;
        }

        init() {
            document.removeEventListener?.("keydown", this.boundKeydown);
            document.addEventListener?.("keydown", this.boundKeydown);
        }
    }

    function bootKeyboardManagerInstance(inst) {
        if (typeof document === "undefined" || !document) return inst;
        if (document.readyState === "loading" && typeof document.addEventListener === "function") {
            document.addEventListener("DOMContentLoaded", () => inst.init());
        } else {
            inst.init();
        }
        return inst;
    }

    return bootKeyboardManagerInstance(new KeyboardManager());
});
