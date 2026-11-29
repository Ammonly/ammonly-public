/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-bulk-dropzone.js
 * @description Global Bulk Drag & Drop file upload for Documents List / Grid.
 * @module Engine/DocumentBulkDropzone
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            return meta.getAttribute("content");
        }
        const bodyHeaders = document.body.getAttribute("hx-headers");
        if (bodyHeaders) {
            try {
                const parsed = JSON.parse(bodyHeaders);
                return parsed["X-CSRF-Token"] || "";
            } catch {
                return "";
            }
        }
        return "";
    }

    function showToast(message, type = "success") {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
            return;
        }
        if (globalThis.AppToast && typeof globalThis.AppToast.show === "function") {
            globalThis.AppToast.show(message, type);
            return;
        }
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        }
    }

    let bulkListenersBound = false;

    function ensureBulkDropzoneOverlay() {
        let overlay = document.getElementById("document-bulk-dropzone-overlay");
        if (overlay) {
            return overlay;
        }
        overlay = document.createElement("div");
        overlay.id = "document-bulk-dropzone-overlay";
        overlay.className = "document-bulk-dropzone-overlay";
        overlay.innerHTML = `
                <div class="document-bulk-dropzone-card">
                    <i class="bi bi-cloud-arrow-up-fill document-dropzone-icon d-block mb-3"></i>
                    <h3 class="fw-bold mb-2">Drop files here</h3>
                    <p class="text-muted mb-0">
                        Files will be automatically added as new documents.<br>
                        You do not need to fill out the form manually.
                    </p>
                    <div class="js-bulk-progress d-none mt-4">
                        <div class="progress progress-sm">
                            <div class="progress-bar progress-bar-striped progress-bar-animated bg-primary w-100"></div>
                        </div>
                        <div class="small text-muted mt-2 js-bulk-status">Uploading files...</div>
                    </div>
                </div>
            `;
        document.body.appendChild(overlay);
        return overlay;
    }

    function bindBulkDragListeners() {
        if (bulkListenersBound) {
            return;
        }
        bulkListenersBound = true;
        let dragCounter = 0;

        globalThis.addEventListener("dragenter", (e) => {
            const activeOverlay = document.getElementById("document-bulk-dropzone-overlay");
            if (activeOverlay && e.dataTransfer?.types && Array.from(e.dataTransfer.types).includes("Files")) {
                dragCounter++;
                activeOverlay.classList.add("is-active");
            }
        });

        globalThis.addEventListener("dragleave", () => {
            dragCounter--;
            if (dragCounter <= 0) {
                dragCounter = 0;
                document.getElementById("document-bulk-dropzone-overlay")?.classList.remove("is-active");
            }
        });

        globalThis.addEventListener("dragover", (e) => {
            e.preventDefault();
        });
    }

    function setupBulkListDropzone() {
        const pathname = globalThis.location?.pathname || "";
        const base = globalThis.AmmonlyUtils?.resolveBasePath?.() || "";
        const isDocumentsRoute = (base !== "" && new RegExp(`^${base}\\/documents(?:\\/|$)`).test(pathname))
            || /^(\/(?:crm|helpdesk|shop|panel))?\/documents(\/|$)/.test(pathname);
        const isDetailOrEdit = /\/documents\/\d+/.test(pathname);

        if (!isDocumentsRoute || isDetailOrEdit) {
            return;
        }

        const overlay = ensureBulkDropzoneOverlay();
        bindBulkDragListeners();

        if (overlay.dataset.dropBound !== "true") {
            overlay.dataset.dropBound = "true";
            overlay.addEventListener("drop", (e) => {
                e.preventDefault();
                overlay.classList.remove("is-active");

                if (e.dataTransfer?.files?.length > 0) {
                    uploadBulkFiles(e.dataTransfer.files, overlay);
                }
            });
        }

        injectBulkUploadToolbarButton();
    }

    function uploadBulkFiles(files, overlay) {
        const formData = new FormData();
        Array.from(files).forEach((file) => {
            formData.append("files[]", file);
        });

        const progressContainer = overlay.querySelector(".js-bulk-progress");
        if (progressContainer) {
            progressContainer.classList.remove("d-none");
        }
        overlay.classList.add("is-active");

        const uploadUrl = globalThis.AmmonlyUtils?.prefixPath
            ? globalThis.AmmonlyUtils.prefixPath("/api/v1/documents/bulk-upload")
            : "/api/v1/documents/bulk-upload";
        fetch(uploadUrl, {
            method: "POST",
            headers: {
                "X-CSRF-Token": getCsrfToken(),
            },
            body: formData,
        })
            .then(async (res) => {
                const data = await res.json();
                if (!res.ok) {
                    throw new Error(data.message || data.error || "Failed to upload files.");
                }
                return data;
            })
            .then((resDate) => {
                const count = resDate.data ? resDate.data.count : files.length;
                showToast(`Successfully created ${count} new documents!`, "success");
                setTimeout(() => {
                    globalThis.location.reload();
                }, 600);
            })
            .catch((err) => {
                showToast(err.message, "danger");
                if (progressContainer) {
                    progressContainer.classList.add("d-none");
                }
                overlay.classList.remove("is-active");
            });
    }

    function injectBulkUploadToolbarButton() {
        if (document.getElementById("btn-bulk-upload-documents")) {
            return;
        }

        const actionsToolbar = document.querySelector(".page-header .btn-list") ||
            document.querySelector(".engine-actions-toolbar");
        if (!actionsToolbar) {
            return;
        }

        const hiddenInput = document.createElement("input");
        hiddenInput.type = "file";
        hiddenInput.multiple = true;
        hiddenInput.className = "d-none";
        hiddenInput.id = "input-bulk-upload-files";

        const btn = document.createElement("button");
        btn.type = "button";
        btn.id = "btn-bulk-upload-documents";
        btn.className = "btn btn-outline-primary d-inline-flex align-items-center gap-1.5";
        btn.innerHTML = `<i class="bi bi-cloud-arrow-up fs-4" aria-hidden="true"></i><span>${
            __t("Upload files")}</span>`;

        btn.addEventListener("click", () => hiddenInput.click());
        hiddenInput.addEventListener("change", () => {
            if (hiddenInput.files && hiddenInput.files.length > 0) {
                const overlay = document.getElementById("document-bulk-dropzone-overlay");
                uploadBulkFiles(hiddenInput.files, overlay);
            }
        });

        actionsToolbar.insertBefore(btn, actionsToolbar.firstChild);
        document.body.appendChild(hiddenInput);
    }

    globalThis.AmmonlyDocumentBulkDropzone = {
        setupBulkListDropzone,
    };
})();
