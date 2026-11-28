/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file Standalone Error Page Interaction Script (CSP Level 3 Compliant).
 * @description Provides clipboard copying and page reloading without inline event attributes.
 */
(function () {
    /**
     * Copies raw error report from hidden element to user clipboard.
     *
     * @param {HTMLElement} triggerBtn Trigger button element.
     */
    function copyReport(triggerBtn) {
        const reportEl = document.getElementById("raw-error-report")
            || triggerBtn.closest(".card-body, .card, body")?.querySelector("textarea.raw-error-report");
        if (!reportEl) {
            return;
        }

        const reportText = reportEl.value || reportEl.textContent || "";
        if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
            navigator.clipboard.writeText(reportText).then(() => {
                showSuccessFeedback(triggerBtn);
            }).catch(() => {
                fallbackCopy(reportEl, triggerBtn);
            });
            return;
        }

        fallbackCopy(reportEl, triggerBtn);
    }

    /**
     * Fallback copy using text range selection.
     *
     * @param {HTMLElement} reportEl Element containing text.
     * @param {HTMLElement} triggerBtn Trigger button element.
     */
    function fallbackCopy(reportEl, triggerBtn) {
        reportEl.classList.remove("d-none");
        reportEl.select();
        try {
            document.execCommand("copy");
            showSuccessFeedback(triggerBtn);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        } finally {
            reportEl.classList.add("d-none");
        }
    }

    /**
     * Updates button label with temporary success feedback.
     *
     * @param {HTMLElement} btn Trigger button.
     */
    function showSuccessFeedback(btn) {
        const originalText = btn.dataset.originalText || btn.innerText;
        btn.dataset.originalText = originalText;
        btn.innerText = "✅ Error report copied to clipboard!";
        setTimeout(() => {
            btn.innerText = originalText;
        }, 3000);
    }

    // Delegated click handler for error page actions
    document.addEventListener("DOMContentLoaded", () => {
        document.body.addEventListener("click", (event) => {
            const copyBtn = event.target.closest("#btn-copy-report, [data-action='copy-report']");
            if (copyBtn) {
                event.preventDefault();
                copyReport(copyBtn);
                return;
            }

            const reloadBtn = event.target.closest("[data-action='reload-page']");
            if (reloadBtn) {
                event.preventDefault();
                globalThis.location.reload();
            }
        });
    });
})();
