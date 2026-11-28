/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file about-license.js
 * @description Client-side controller for the Ammonly System License view (/about/licenses).
 * Manages switching between Official License (EN) and Unofficial Polish Translation (PL),
 * WAI-ARIA document tabs (BUSL-1.1, TERMS.md, GPL-3.0), keyboard navigation, and clipboard copy.
 * @module Modules/About/License
 */

(function () {
    const VALID_LANGS = new Set(["en", "pl"]);
    const VALID_DOCS = ["busl", "terms", "gpl"];

    /**
     * Synchronizes visible language articles, legal status banners, and active source file footer.
     *
     * @param {HTMLElement} root Root license container.
     * @param {string} nextLang Target language code ('en' or 'pl').
     */
    function applyLanguage(root, nextLang) {
        const lang = VALID_LANGS.has(nextLang) ? nextLang : "en";
        root.dataset.activeLang = lang;

        root.querySelectorAll("[data-license-lang-btn]").forEach((btn) => {
            const isMatch = btn.getAttribute("data-license-lang-btn") === lang;
            btn.classList.toggle("is-active", isMatch);
            btn.setAttribute("aria-pressed", isMatch ? "true" : "false");
        });

        root.querySelectorAll("[data-license-banner]").forEach((banner) => {
            const isMatch = banner.getAttribute("data-license-banner") === lang;
            banner.classList.toggle("d-none", !isMatch);
        });

        root.querySelectorAll("[data-license-doc-lang]").forEach((article) => {
            const isMatch = article.getAttribute("data-license-doc-lang") === lang;
            article.classList.toggle("d-none", !isMatch);
        });

        syncActiveFileLabel(root);
        syncLocationQuery(lang);
    }

    /**
     * Switches the active license document tab and panel (`busl`, `terms`, `gpl`).
     *
     * @param {HTMLElement} root Root license container.
     * @param {string} nextDoc Target document key.
     * @param {boolean} moveFocus Whether to move DOM focus to the activated tab button.
     */
    function applyDocumentTab(root, nextDoc, moveFocus = false) {
        const doc = VALID_DOCS.includes(nextDoc) ? nextDoc : "busl";
        root.dataset.activeDoc = doc;

        root.querySelectorAll("[data-license-doc-tab]").forEach((tab) => {
            const isMatch = tab.getAttribute("data-license-doc-tab") === doc;
            tab.classList.toggle("active", isMatch);
            tab.setAttribute("aria-selected", isMatch ? "true" : "false");
            tab.setAttribute("tabindex", isMatch ? "0" : "-1");
            if (isMatch && moveFocus) {
                tab.focus();
            }
        });

        root.querySelectorAll("[data-license-doc-panel]").forEach((panel) => {
            const isMatch = panel.getAttribute("data-license-doc-panel") === doc;
            panel.classList.toggle("d-none", !isMatch);
        });

        syncActiveFileLabel(root);
    }

    /**
     * Updates footer file badge and returns active raw `<textarea>` element.
     *
     * @param {HTMLElement} root Root license container.
     * @returns {HTMLTextAreaElement|null}
     */
    function syncActiveFileLabel(root) {
        const lang = root.dataset.activeLang || "en";
        const doc = root.dataset.activeDoc || "busl";
        const rawEl = root.querySelector(`[data-license-raw="${lang}:${doc}"]`);
        const fileLabel = root.querySelector("#about-license-active-file");
        if (fileLabel && rawEl) {
            const fileName = rawEl.getAttribute("data-license-file") || "LICENSE";
            fileLabel.textContent = fileName;
        }
        return rawEl;
    }

    /**
     * Updates `?license_lang=` in URL bar without triggering navigation.
     *
     * @param {string} lang Active language code.
     */
    function syncLocationQuery(lang) {
        if (!globalThis.history?.replaceState || !globalThis.location?.href) {
            return;
        }
        try {
            const url = new URL(globalThis.location.href);
            url.searchParams.set("license_lang", lang);
            globalThis.history.replaceState(null, "", url.pathname + url.search + url.hash);
        } catch (err) {
            globalThis.console?.warn?.("License URL state update skipped:", err);
        }
    }

    /**
     * Copies raw text of currently active `(lang, doc)` pair to clipboard and displays toast.
     *
     * @param {HTMLElement} root Root license container.
     * @param {HTMLElement} copyBtn Copy button element.
     */
    async function copyActiveLicense(root, copyBtn) {
        const rawEl = syncActiveFileLabel(root);
        const text = rawEl ? (rawEl.value || rawEl.textContent || "") : "";
        let copied = false;

        if (text !== "" && globalThis.AmmonlyUtils?.copyToClipboard) {
            copied = await globalThis.AmmonlyUtils.copyToClipboard(text);
        } else if (text !== "" && globalThis.navigator?.clipboard?.writeText) {
            try {
                await globalThis.navigator.clipboard.writeText(text);
                copied = true;
            } catch (err) {
                globalThis.console?.warn?.("Clipboard copy failed:", err);
                copied = false;
            }
        }

        const successMsg = copyBtn.getAttribute("data-copy-success") || "License text copied to clipboard.";
        const errorMsg = copyBtn.getAttribute("data-copy-error") || "Failed to copy license text to clipboard.";
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(copied ? "success" : "danger", copied ? successMsg : errorMsg);
        }
    }

    /**
     * Binds language switcher, document tabs, keyboard navigation, and copy button once per DOM root.
     */
    function initLicenseView() {
        const root = document.getElementById("about-license-root");
        if (!root || root.dataset.licenseBound === "1") {
            return;
        }
        root.dataset.licenseBound = "1";

        root.querySelectorAll("[data-license-lang-btn]").forEach((btn) => {
            btn.addEventListener("click", () => {
                applyLanguage(root, btn.getAttribute("data-license-lang-btn") || "en");
            });
        });

        root.querySelectorAll("[data-switch-to-en]").forEach((cta) => {
            cta.addEventListener("click", () => applyLanguage(root, "en"));
        });

        const tabButtons = Array.from(root.querySelectorAll("[data-license-doc-tab]"));
        tabButtons.forEach((tab, idx) => {
            tab.addEventListener("click", () => {
                applyDocumentTab(root, tab.getAttribute("data-license-doc-tab") || "busl", false);
            });
            tab.addEventListener("keydown", (event) => {
                let targetIdx = -1;
                if (event.key === "ArrowRight") {
                    targetIdx = (idx + 1) % tabButtons.length;
                } else if (event.key === "ArrowLeft") {
                    targetIdx = (idx - 1 + tabButtons.length) % tabButtons.length;
                } else if (event.key === "Home") {
                    targetIdx = 0;
                } else if (event.key === "End") {
                    targetIdx = tabButtons.length - 1;
                }
                if (targetIdx >= 0) {
                    event.preventDefault();
                    const nextDoc = tabButtons[targetIdx].getAttribute("data-license-doc-tab") || "busl";
                    applyDocumentTab(root, nextDoc, true);
                }
            });
        });

        const copyBtn = root.querySelector("#btn-copy-license");
        if (copyBtn) {
            copyBtn.addEventListener("click", () => {
                copyActiveLicense(root, copyBtn)?.catch?.((err) => globalThis.AmmonlyDebug?.(err));
            });
        }

        syncActiveFileLabel(root);
    }

    globalThis.AmmonlyAboutLicense = { initLicenseView, applyLanguage, applyDocumentTab };

    document.addEventListener("DOMContentLoaded", initLicenseView);
    document.addEventListener("htmx:afterSwap", initLicenseView);
    if (document.readyState !== "loading") {
        initLicenseView();
    }
})();
