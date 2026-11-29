/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Client Controller for PDF Record Print & Preview Modal.
 *
 * Handles live template switching, iframe preview reloading,
 * filename customization, and direct browser print triggering.
 *
 * @package public/assets/engine/pdf
 */
(function () {
    function normalizePdfFilename(filenameInput) {
        let filename = filenameInput ? filenameInput.value.trim() : "";
        if (filename !== "" && !filename.toLowerCase().endsWith(".pdf")) {
            filename += ".pdf";
        }
        return filename;
    }

    function printPdfIframe(iframe) {
        try {
            if (iframe.contentWindow) {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            }
        } catch (err) {
            console.warn("Direct iframe print failed, falling back to globalThis.open", err);
            globalThis.open(iframe.src, "_blank", "noopener,noreferrer");
        }
    }

    function initPdfPrintModal() {
        const selectTpl = document.getElementById("select-pdf-template");
        const iframe = document.getElementById("iframe-pdf-preview");
        const downloadBtn = document.getElementById("btn-download-pdf-file");
        const printBtn = document.getElementById("btn-print-pdf-frame");
        const refreshBtn = document.getElementById("btn-refresh-pdf-preview");
        const filenameInput = document.getElementById("input-pdf-filename");
        const resetFilenameBtn = document.getElementById("btn-reset-pdf-filename");

        if (!selectTpl || !iframe) {
            return;
        }

        const recordId = selectTpl.dataset.recordId || "";
        const moduleName = selectTpl.dataset.module || "tickets";
        const modalRoot = document.getElementById("modal-print-record");
        let basePath = selectTpl.dataset.basePath || modalRoot?.dataset.basePath || "";
        while (basePath.endsWith("/")) {
            basePath = basePath.slice(0, -1);
        }

        const updateDownloadUrl = () => {
            const templateId = selectTpl.value;
            if (!templateId || !downloadBtn) {
                return;
            }
            const filename = normalizePdfFilename(filenameInput);
            let downloadUrl = basePath + "/pdf/download/" + encodeURIComponent(templateId)
                + "/" + encodeURIComponent(recordId) + "?module=" + encodeURIComponent(moduleName);
            if (filename !== "") {
                downloadUrl += "&filename=" + encodeURIComponent(filename);
                downloadBtn.setAttribute("download", filename);
            }
            downloadBtn.href = downloadUrl;
        };

        const updatePreview = () => {
            const templateId = selectTpl.value;
            if (!templateId) {
                return;
            }
            iframe.src = basePath + "/htmx/pdf/preview/" + encodeURIComponent(templateId)
                + "/" + encodeURIComponent(recordId) + "?module=" + encodeURIComponent(moduleName);
            updateDownloadUrl();
        };

        selectTpl.addEventListener("change", updatePreview);

        filenameInput?.addEventListener("input", updateDownloadUrl);
        filenameInput?.addEventListener("change", updateDownloadUrl);
        filenameInput?.addEventListener("keydown", (evt) => {
            if (evt.key === "Enter") {
                evt.preventDefault();
                updateDownloadUrl();
                downloadBtn?.click();
            }
        });

        if (resetFilenameBtn && filenameInput) {
            resetFilenameBtn.addEventListener("click", () => {
                filenameInput.value = resetFilenameBtn.dataset.defaultFilename || "";
                updateDownloadUrl();
                filenameInput.focus();
            });
        }

        refreshBtn?.addEventListener("click", () => {
            const currentSrc = iframe.src;
            iframe.src = "about:blank";
            setTimeout(() => { iframe.src = currentSrc; }, 50);
        });

        printBtn?.addEventListener("click", () => printPdfIframe(iframe));
        updateDownloadUrl();
    }

    document.addEventListener("DOMContentLoaded", initPdfPrintModal);
    globalThis.AmmonlyPdfRecordPrint = { printPdfIframe, initPdfPrintModal };
    document.addEventListener("htmx:afterOnLoad", function (evt) {
        if (evt.detail?.target?.id === "modal-print-record-container") {
            initPdfPrintModal();
            const modalEl = document.getElementById("modal-print-record");
            if (modalEl && typeof bootstrap !== "undefined" && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();

                const action = modalEl.dataset.action || "print";
                const filenameInput = document.getElementById("input-pdf-filename");
                if (action === "download" && filenameInput) {
                    setTimeout(function () {
                        filenameInput.focus();
                        filenameInput.select();
                    }, 250);
                }
            }
        }
    });
})();
