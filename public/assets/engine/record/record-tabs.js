/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-tabs.js
 * @description Extension tabs navigation, coin mode toggle, and keyboard shortcuts for detail/edit views.
 * @module EngineRecord/Tabs
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Applies the tab view mode ('icons_only' or 'full') across all extension tab containers.
     *
     * @param {string} mode View mode: 'icons_only' or 'full'.
     * @returns {void}
     */
    function applyExtensionTabsMode(mode) {
        const isIconsOnly = mode === "icons_only";
        const coins = document.querySelectorAll(".tab-mode-coin:not(.section-mode-coin):not(.section-tabs-coin)");
        for (const coin of coins) {
            coin.classList.toggle("is-flipped", isIconsOnly);
        }

        const toolbars = document.querySelectorAll(".extension-tabs-toolbar, .engine-tabs-toolbar");
        for (const toolbar of toolbars) {
            toolbar.classList.toggle("extension-tabs--icons-only", isIconsOnly);
        }

        const buttons = document.querySelectorAll(".btn-tab-mode-toggle");
        for (const btn of buttons) {
            const title = isIconsOnly ? __t("Show icons and labels") : __t("Show icons only");
            btn.setAttribute("title", title);
            btn.setAttribute("aria-label", title);
        }

        try {
            globalThis.localStorage?.setItem("ammonly_extension_tabs_mode", isIconsOnly ? "icons_only" : "full");
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    /**
     * Applies the tab view mode ('icons_only' or 'full') across all record section tab containers.
     *
     * @param {string} mode View mode: 'icons_only' or 'full'.
     * @returns {void}
     */
    function applySectionTabsMode(mode) {
        const isIconsOnly = mode === "icons_only";
        const coins = document.querySelectorAll(".section-tabs-coin, .section-mode-coin");
        for (const coin of coins) {
            coin.classList.toggle("is-flipped", isIconsOnly);
        }

        const wrappers = document.querySelectorAll(".engine-section-tabs-wrapper");
        for (const wrapper of wrappers) {
            wrapper.classList.toggle("engine-section-tabs--icons-only", isIconsOnly);
        }

        const buttons = document.querySelectorAll(".btn-section-mode-toggle, .section-tabs-toggle-btn");
        for (const btn of buttons) {
            const title = isIconsOnly ? __t("Show labels only") : __t("Show icons only");
            btn.setAttribute("title", title);
            btn.setAttribute("aria-label", title);
        }

        try {
            globalThis.localStorage?.setItem("ammonly_section_tabs_mode", isIconsOnly ? "icons_only" : "full");
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    /**
     * Initializes the 3D coin flip toggle for 8/12 extension tabs.
     *
     * @returns {void}
     */
    function initExtensionTabsModeToggle() {
        let savedMode = null;
        try {
            savedMode = globalThis.localStorage?.getItem("ammonly_extension_tabs_mode");
        } catch {
            savedMode = null;
        }

        if (savedMode === "icons_only") {
            applyExtensionTabsMode("icons_only");
        } else {
            applyExtensionTabsMode("full");
        }
    }

    /**
     * Initializes the 3D coin flip toggle for record section tabs (default: icons_only).
     *
     * @returns {void}
     */
    function initSectionTabsModeToggle() {
        const toggleButtons = document.querySelectorAll(".btn-section-mode-toggle, .section-tabs-toggle-btn");
        if (toggleButtons.length === 0) {
            return;
        }

        let savedMode = null;
        try {
            savedMode = globalThis.localStorage?.getItem("ammonly_section_tabs_mode");
        } catch {
            savedMode = null;
        }

        if (savedMode === "full") {
            applySectionTabsMode("full");
        } else {
            applySectionTabsMode("icons_only");
        }
    }

    // Global delegate for clicking section or extension tab mode gear toggle buttons
    document.addEventListener("click", (event) => {
        const extToggleBtn = event.target.closest(
            ".btn-extension-mode-toggle, .btn-tab-mode-toggle, .tab-mode-coin-btn"
        );
        if (extToggleBtn && !extToggleBtn.classList.contains("btn-section-mode-toggle")) {
            event.preventDefault();
            event.stopPropagation();

            const toolbar = extToggleBtn.closest(".extension-tabs-toolbar, .engine-tabs-toolbar")
                || document.querySelector(".extension-tabs-toolbar, .engine-tabs-toolbar");
            const isIconsOnly = toolbar
                ? toolbar.classList.contains("extension-tabs--icons-only")
                : false;
            const nextMode = isIconsOnly ? "full" : "icons_only";

            applyExtensionTabsMode(nextMode);
            return;
        }

        const secToggleBtn = event.target.closest(".section-tabs-toggle-btn, .btn-section-mode-toggle");
        if (secToggleBtn) {
            event.preventDefault();
            event.stopPropagation();

            const wrapper = secToggleBtn.closest(".engine-section-tabs-wrapper")
                || document.querySelector(".engine-section-tabs-wrapper");
            const isIconsOnly = wrapper
                ? wrapper.classList.contains("engine-section-tabs--icons-only")
                : false;
            const nextMode = isIconsOnly ? "full" : "icons_only";

            applySectionTabsMode(nextMode);
        }
    });

    /**
     * Switches active tab button styling and ARIA attributes.
     *
     * @param {Element|null} navTabs Parent nav tabs container.
     * @param {Element} activeBtn Clicked tab button.
     */
    function switchActiveTabButton(navTabs, activeBtn) {
        if (!navTabs) {
            return;
        }
        const buttons = navTabs.querySelectorAll('.extension-tab-pill');
        for (const button of buttons) {
            button.classList.remove('active');
            button.setAttribute('aria-selected', 'false');
        }
        activeBtn.classList.add('active');
        activeBtn.setAttribute('aria-selected', 'true');
    }

    /**
     * Switches active tab pane container.
     *
     * @param {Element|null} tabContent Parent tab content container.
     * @param {Element} targetPane Target tab pane.
     */
    function switchActiveTabPane(tabContent, targetPane) {
        if (!tabContent) {
            return;
        }
        const panes = tabContent.querySelectorAll('.tab-pane');
        for (const pane of panes) {
            pane.classList.remove('show', 'active');
        }
        targetPane.classList.add('show', 'active');
    }

    /**
     * Toggles visibility of [+] Add record button matching active tab.
     *
     * @param {string} targetId Target tab identifier.
     */
    function switchActiveTabAddButton(targetId) {
        const containers = document.querySelectorAll('.extension-tab-add-container');
        for (const container of containers) {
            container.classList.add('d-none');
        }
        const activeAddWrapper = document.getElementById(`tab-add-wrapper-${targetId}`);
        if (activeAddWrapper) {
            activeAddWrapper.classList.remove('d-none');
        }
    }

    /**
     * Handles click on extension tab button.
     *
     * @param {Event} e Click event.
     */
    function onExtensionTabClick(e) {
        const btn = e.currentTarget;
        const targetSelector = btn.dataset.bsTarget;
        if (!targetSelector) {
            return;
        }
        const targetPane = document.querySelector(targetSelector);
        if (!targetPane) {
            return;
        }

        switchActiveTabButton(btn.closest('.extension-nav-tabs'), btn);
        switchActiveTabPane(targetPane.closest('.tab-content'), targetPane);

        const targetId = targetSelector.replace('#tab-content-', '');
        switchActiveTabAddButton(targetId);

        const lazyOutlet = targetPane.querySelector('[data-lazy-tab="1"]');
        if (lazyOutlet && !lazyOutlet.dataset.lazyLoaded) {
            lazyOutlet.dataset.lazyLoaded = '1';
            lazyOutlet.dispatchEvent(new CustomEvent('amm:activateLazyTab', { bubbles: false }));
        }

        if (globalThis.location && globalThis.history?.replaceState && e.isTrusted !== false) {
            try {
                const nextUrl = new URL(globalThis.location.href);
                nextUrl.searchParams.set('tab', targetId);
                const nextPath = nextUrl.pathname + nextUrl.search + nextUrl.hash;
                globalThis.history.replaceState(globalThis.history.state, '', nextPath);
            } catch (urlErr) {
                globalThis.AmmonlyDebug?.(urlErr);
            }
        }

        const navTabs = btn.closest('.extension-nav-tabs');
        const navId = navTabs?.id || 'default';
        try {
            globalThis.sessionStorage?.setItem(`ammonly_active_tab_${navId}`, targetId);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        btn.dispatchEvent(new CustomEvent('shown.bs.tab', {
            bubbles: true,
            detail: { targetPane: targetPane }
        }));

        document.dispatchEvent(new CustomEvent('extension-tab:shown', {
            detail: { targetId: targetId, targetPane: targetPane }
        }));
    }

    let shortcutsInitialized = false;

    /**
     * Initializes universal tab switching navigation across all extension tabs.
     */
    function initExtensionTabsNavigation() {
        const tabButtons = document.querySelectorAll(".extension-tab-pill");
        for (const btn of tabButtons) {
            btn.removeEventListener("click", onExtensionTabClick);
            btn.addEventListener("click", onExtensionTabClick);
        }

        const navTabs = document.querySelector(".extension-nav-tabs");
        if (navTabs) {
            let requestedUrlTab = null;
            try {
                requestedUrlTab = new URLSearchParams(globalThis.location?.search || "").get("tab");
            } catch {
                requestedUrlTab = null;
            }
            const navId = navTabs.id || "default";
            const targetTabId = requestedUrlTab || globalThis.sessionStorage?.getItem(`ammonly_active_tab_${navId}`);
            if (targetTabId) {
                const savedBtn = document.getElementById(`tab-btn-${targetTabId}`);
                if (savedBtn && !savedBtn.classList.contains("active")) {
                    savedBtn.click();
                }
            }
        }
    }

    function navigateToRecord(targetBtnId) {
        const btn = document.getElementById(targetBtnId);
        if (!btn?.href || btn.disabled || btn.classList?.contains("disabled")) {
            return false;
        }
        globalThis.AmmonlySafeRedirector?.safeRedirect(btn.href, "/");
        return true;
    }

    function isEditableTarget(target) {
        const tag = target?.tagName ? target.tagName.toUpperCase() : "";
        return tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT" || Boolean(target?.isContentEditable);
    }

    function handleNavigationKeydown(event) {
        if (!event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || isEditableTarget(event.target)) {
            return;
        }
        if (event.key === "ArrowLeft") {
            if (navigateToRecord("btn-nav-prev-record")) {
                event.preventDefault();
            }
        } else if (event.key === "ArrowRight") {
            if (navigateToRecord("btn-nav-next-record")) {
                event.preventDefault();
            }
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

    /**
     * Initializes keyboard navigation shortcuts (Alt + Left for Prev, Alt + Right for Next).
     *
     * @returns {void}
     */
    function initRecordNavigationShortcuts() {
        if (shortcutsInitialized) {
            return;
        }
        shortcutsInitialized = true;
        registerScopedKeydown("record_tabs_navigation", handleNavigationKeydown);
    }

    globalThis.AmmonlyRecordTabs = {
        applyExtensionTabsMode,
        initExtensionTabsModeToggle,
        applySectionTabsMode,
        initSectionTabsModeToggle,
        initExtensionTabsNavigation,
        initRecordNavigationShortcuts,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            initExtensionTabsModeToggle();
            initSectionTabsModeToggle();
            initExtensionTabsNavigation();
            initRecordNavigationShortcuts();
        });
    } else {
        initExtensionTabsModeToggle();
        initSectionTabsModeToggle();
        initExtensionTabsNavigation();
        initRecordNavigationShortcuts();
    }

    document.addEventListener("htmx:afterSwap", () => {
        initExtensionTabsModeToggle();
        initSectionTabsModeToggle();
        initExtensionTabsNavigation();
    });

    document.addEventListener("amm:surfaceSwapped", () => {
        initExtensionTabsModeToggle();
        initSectionTabsModeToggle();
        initExtensionTabsNavigation();
    });
})();

