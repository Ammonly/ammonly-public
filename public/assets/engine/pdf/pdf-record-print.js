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
            if (iframe && iframe.contentWindow) {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            }
        } catch (err) {
            console.warn("Direct iframe print failed, falling back to globalThis.open", err);
            if (iframe?.src) {
                globalThis.open(iframe.src, "_blank", "noopener,noreferrer");
            }
        }
    }

    function initPdfPrintModal() {
        const modalRoot = document.getElementById("modal-print-record");
        if (modalRoot?.dataset?.pdfModalInitialized === "1") {
            return;
        }
        if (modalRoot?.dataset) {
            modalRoot.dataset.pdfModalInitialized = "1";
        }

        const selectTpl = document.getElementById("select-pdf-template");
        const iframe = document.getElementById("iframe-pdf-preview");
        const downloadBtn = document.getElementById("btn-download-pdf-file");
        const printBtn = document.getElementById("btn-print-pdf-frame");
        const refreshBtn = document.getElementById("btn-refresh-pdf-preview");
        const filenameInput = document.getElementById("input-pdf-filename");
        const resetFilenameBtn = document.getElementById("btn-reset-pdf-filename");

        if (resetFilenameBtn && filenameInput) {
            resetFilenameBtn.addEventListener("click", () => {
                filenameInput.value = resetFilenameBtn.dataset.defaultFilename || "";
                if (selectTpl) {
                    selectTpl.dispatchEvent(new Event("change"));
                }
                filenameInput.focus();
            });
        }

        if (!selectTpl || !iframe) {
            return;
        }

        const recordId = selectTpl.dataset.recordId || "";
        const moduleName = selectTpl.dataset.module || "tickets";
        let scopedBase = String(selectTpl.dataset.basePath || modalRoot?.dataset.basePath || "");
        while (scopedBase.endsWith("/")) {
            scopedBase = scopedBase.slice(0, -1);
        }
        const prefixPdfPath = (rawPath) => {
            if (scopedBase) {
                return rawPath.startsWith(`${scopedBase}/`) ? rawPath : `${scopedBase}${rawPath}`;
            }
            return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
        };

        const updateDownloadUrl = () => {
            const templateId = selectTpl.value;
            if (!templateId || !downloadBtn) {
                return;
            }
            const filename = normalizePdfFilename(filenameInput);
            let downloadUrl = prefixPdfPath(
                `/pdf/download/${encodeURIComponent(templateId)}/${encodeURIComponent(recordId)}`
                + `?module=${encodeURIComponent(moduleName)}`
            );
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
            iframe.src = prefixPdfPath(
                `/htmx/pdf/preview/${encodeURIComponent(templateId)}/${encodeURIComponent(recordId)}`
                + `?module=${encodeURIComponent(moduleName)}`
            );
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

        refreshBtn?.addEventListener("click", () => {
            const currentSrc = iframe.src;
            iframe.src = "about:blank";
            setTimeout(() => { iframe.src = currentSrc; }, 50);
        });

        printBtn?.addEventListener("click", () => printPdfIframe(iframe));
        updateDownloadUrl();
    }

    function handleModalSettle(evt) {
        const targetId = evt?.detail?.target?.id || evt?.target?.id || evt?.detail?.elt?.id || "";
        if (targetId !== "modal-print-record-container") {
            return;
        }
        initPdfPrintModal();
        const modalEl = document.getElementById("modal-print-record");
        const bs = typeof bootstrap !== "undefined" ? bootstrap : globalThis.bootstrap;
        if (modalEl && bs?.Modal) {
            bs.Modal.getOrCreateInstance(modalEl).show();
            const action = modalEl.dataset.action || "print";
            const filenameInput = document.getElementById("input-pdf-filename");
            if (action === "download" && filenameInput) {
                setTimeout(function () {
                    filenameInput.focus();
                    filenameInput.select?.();
                }, 250);
            }
        }
    }

    globalThis.AmmonlyPdfRecordPrint = { printPdfIframe, initPdfPrintModal, handleModalSettle };
    if (globalThis.__ammonlyPdfPrintBound) {
        return;
    }
    globalThis.__ammonlyPdfPrintBound = true;

    document.addEventListener("DOMContentLoaded", initPdfPrintModal);
    document.addEventListener("htmx:afterSettle", handleModalSettle);
    document.addEventListener("htmx:after:settle", handleModalSettle);
})();
