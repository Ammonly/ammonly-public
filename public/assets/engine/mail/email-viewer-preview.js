/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * Isolated Email Client Preview Controller.
 *
 * Manages email preview interaction: clipboard copying, view expand/collapse,
 * print action, and paper theme toggle for sandboxed email frames.
 *
 * @package public/assets/engine/mail
 */
(function (global) {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Copies text to system clipboard with fallback support.
     *
     * @param {string} text Plain text content to copy.
     * @returns {Promise<boolean>} Success status.
     */
    async function copyToClipboard(text) {
        if (!text) {
            return false;
        }
        if (global.AmmonlyUtils?.copyToClipboard) {
            const ok = await global.AmmonlyUtils.copyToClipboard(text);
            if (ok) {
                return true;
            }
        }

        try {
            if (global.navigator?.clipboard?.writeText) {
                await global.navigator.clipboard.writeText(text);
                return true;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        try {
            const textarea = document.createElement("textarea");
            textarea.value = text;
            textarea.style.position = "fixed";
            textarea.style.opacity = "0";
            document.body.appendChild(textarea);
            textarea.select();
            const success = document.execCommand("copy");
            textarea.remove();
            return success;
        } catch {
            return false;
        }
    }

    /**
     * Handles copy button visual feedback toggle.
     *
     * @param {HTMLElement} btn Button element clicked.
     */
    function showCopyFeedback(btn) {
        const dom = globalThis.AmmonlyDom;
        const savedNodes = btn.childNodes
            ? Array.from(btn.childNodes).map((n) => (typeof n.cloneNode === "function" ? n.cloneNode(true) : n))
            : null;
        const savedText = btn.textContent || "";
        btn.classList.add("is-copied");
        const copiedText = typeof global.AmmonlyI18n?.t === "function"
            ? global.AmmonlyI18n.t("common.copied", "Copied!")
            : "Copied!";
        dom.setChildren(btn, [dom.icon("bi bi-check2 me-1"), dom.el("span", "", [copiedText])]);

        global.setTimeout(() => {
            btn.classList.remove("is-copied");
            if (savedNodes && savedNodes.length > 0) {
                dom.setChildren(btn, savedNodes);
            } else {
                dom.setText(btn, savedText);
            }
        }, 2000);
    }

    async function handleRawCopyClick(copyBtn, event) {
        event.preventDefault();
        const selector = copyBtn.getAttribute("data-clipboard-target");
        if (!selector) {
            return;
        }
        const targetEl = document.querySelector(selector);
        if (!targetEl) {
            return;
        }
        const copied = await copyToClipboard(targetEl.textContent || "");
        if (copied) {
            showCopyFeedback(copyBtn);
        }
    }

    function handleExpandPreviewClick(expandBtn, event) {
        event.preventDefault();
        const card = expandBtn.closest(".email-viewer-preview-card");
        if (!(card instanceof HTMLElement)) {
            return;
        }
        const isExpanded = card.classList.toggle("is-expanded");
        const icon = expandBtn.querySelector("i");
        if (icon) {
            icon.className = isExpanded
                ? "bi bi-fullscreen-exit fs-5 text-primary"
                : "bi bi-arrows-fullscreen fs-5 text-secondary";
        }
        expandBtn.setAttribute(
            "title",
            isExpanded ? __t("Collapse message view") : __t("Expand message view")
        );
    }

    function handlePrintEmailClick(printBtn, event) {
        event.preventDefault();
        const card = printBtn.closest(".email-viewer-preview-card");
        const iframe = card?.querySelector(".email-viewer-body-iframe");
        if (iframe instanceof HTMLIFrameElement && iframe.contentWindow) {
            try {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            } catch {
                global.print();
            }
        }
    }

    async function handleCopyEmailAddressClick(copyEmailBtn, event) {
        event.preventDefault();
        const emailAddr = copyEmailBtn.getAttribute("data-email");
        if (!emailAddr) {
            return;
        }
        const copied = await copyToClipboard(emailAddr);
        if (copied) {
            showCopyFeedback(copyEmailBtn);
        }
    }

    async function handlePreviewDocumentClick(event) {
        const target = event.target;
        if (!(target instanceof HTMLElement)) {
            return;
        }

        const copyBtn = target.closest(".btn-copy-raw-text");
        if (copyBtn instanceof HTMLElement) {
            await handleRawCopyClick(copyBtn, event);
            return;
        }

        const expandBtn = target.closest(".btn-email-expand-preview");
        if (expandBtn instanceof HTMLElement) {
            handleExpandPreviewClick(expandBtn, event);
            return;
        }

        const printBtn = target.closest(".btn-email-print");
        if (printBtn instanceof HTMLElement) {
            handlePrintEmailClick(printBtn, event);
            return;
        }

        const copyEmailBtn = target.closest(".btn-copy-email-address");
        if (copyEmailBtn instanceof HTMLElement) {
            await handleCopyEmailAddressClick(copyEmailBtn, event);
        }
    }

    /**
     * Initializes global event listeners for email client preview widgets.
     */
    function initEmailClientPreview() {
        document.addEventListener("click", handlePreviewDocumentClick);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initEmailClientPreview);
    } else {
        initEmailClientPreview();
    }
})(globalThis);
