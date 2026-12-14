/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/record/record-view-switcher.js
 * @description Single-Record View Switcher controller:
 *              - Keyboard power shortcuts `Alt+1..9` (AltGr-safe, input-safe)
 *              - Session cache mirror & HTMX swap lifecycle synchronization
 * @module Engine/Record/RecordViewSwitcher
 */
(() => {
    const SESSION_CACHE_PREFIX = "ammonly_active_record_view_v1_";
    let listenersBound = false;

    function isEditableTarget(target) {
        if (!target || typeof target.tagName !== "string") {
            return false;
        }
        const tag = target.tagName.toUpperCase();
        if (tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT") {
            return true;
        }
        return Boolean(target.isContentEditable);
    }

    function getSwitcherElement() {
        return document.querySelector(".engine-record-view-switcher");
    }

    function getActiveView() {
        const switcher = getSwitcherElement();
        if (switcher?.dataset?.activeView) {
            return switcher.dataset.activeView;
        }
        return document.getElementById("engine-record-view-outlet")?.dataset?.activeRecordView || "default";
    }

    function syncCachedViewFromDom() {
        const switcher = getSwitcherElement();
        const moduleName = switcher?.dataset?.module
            || document.getElementById("engine-record-view-outlet")?.dataset?.module
            || "";
        const activeSlug = getActiveView();
        if (!moduleName || !activeSlug) {
            return;
        }
        try {
            globalThis.sessionStorage?.setItem(`${SESSION_CACHE_PREFIX}${moduleName}`, activeSlug);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function activatePill(pillEl) {
        if (!pillEl || pillEl.classList.contains("active")) {
            return false;
        }
        const href = pillEl.getAttribute("href");
        if (typeof pillEl.click === "function") {
            pillEl.click();
            return true;
        }
        if (href && globalThis.AmmonlySafeRedirector?.safeRedirect) {
            globalThis.AmmonlySafeRedirector.safeRedirect(href, "/");
            return true;
        }
        return false;
    }

    function selectViewByIndex(indexOneBased) {
        const switcher = getSwitcherElement();
        if (!switcher) {
            return false;
        }
        const pill = switcher.querySelector(`.js-record-view-pill[data-record-view-index="${indexOneBased}"]`);
        return activatePill(pill);
    }

    function selectViewBySlug(slug) {
        const switcher = getSwitcherElement();
        if (!switcher || !slug) {
            return false;
        }
        const safeSlug = String(slug).trim().toLowerCase();
        const pills = switcher.querySelectorAll(".js-record-view-pill");
        for (const pill of pills) {
            if ((pill.dataset?.recordViewSlug || "").toLowerCase() === safeSlug) {
                return activatePill(pill);
            }
        }
        return false;
    }

    function handleKeydown(event) {
        if (!event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        if (isEditableTarget(event.target)) {
            return;
        }
        const key = String(event.key || "");
        const codeMatch = /^Digit([1-9])$/.exec(String(event.code || ""));
        const digit = codeMatch ? Number.parseInt(codeMatch[1], 10) : Number.parseInt(key, 10);
        if (!Number.isInteger(digit) || digit < 1 || digit > 9) {
            return;
        }
        if (selectViewByIndex(digit)) {
            event.preventDefault();
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function bindListeners() {
        if (listenersBound) {
            return;
        }
        listenersBound = true;
        registerScopedKeydown("record_view_switcher", handleKeydown);
        ["htmx:afterSwap", "htmx:historyRestore"].forEach((evtName) => {
            document.addEventListener(evtName, () => {
                syncCachedViewFromDom();
            });
        });
    }

    function init() {
        bindListeners();
        syncCachedViewFromDom();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }

    globalThis.AmmonlyRecordViewSwitcher = {
        init,
        getActiveView,
        selectViewByIndex,
        selectViewBySlug,
        handleKeydown,
    };
})();
