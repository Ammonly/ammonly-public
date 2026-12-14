/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-dropzone.js
 * @description Detail & Edit View: File Attachments Manager and dropzone coordinator.
 * @module Engine/DocumentDropzone
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const activeTabInstances = new Set();
    const getCsrfToken = () => globalThis.AmmonlyUtils?.getCsrfToken()
        || (document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "");
    const showToast = (message, type = "success") => {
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
    };
    function formatFileSize(bytes) {
        if (globalThis.AmmonlyDocumentUtils?.formatFileSize) {
            return globalThis.AmmonlyDocumentUtils.formatFileSize(bytes);
        }
        return String(bytes || 0) + " B";
    }
    function getExtensionBadgeClass(ext) {
        if (globalThis.AmmonlyDocumentUtils?.getExtensionBadgeClass) {
            return globalThis.AmmonlyDocumentUtils.getExtensionBadgeClass(ext);
        }
        return "badge-ext-zip";
    }
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function buildExistingFileRowHtml(f, docId) {
        const badgeClass = escapeHtml(getExtensionBadgeClass(f.file_extension));
        const safeExt = escapeHtml(f.file_extension || "file");
        const safeId = escapeHtml(f.id);
        const safeDocId = encodeURIComponent(docId);
        const safeFileIdUrl = encodeURIComponent(f.id);
        const rawDownloadUrl = `/documents/${safeDocId}/files/${safeFileIdUrl}/download`;
        const downloadUrl = globalThis.AmmonlyUtils?.prefixPath
            ? globalThis.AmmonlyUtils.prefixPath(rawDownloadUrl)
            : rawDownloadUrl;
        const safeSize = escapeHtml(f.file_size_fmt || formatFileSize(f.file_size));
        const safeDate = escapeHtml(f.created_at ? f.created_at.substring(0, 16) : "-");
        return `
            <tr id="doc-file-row-${safeId}">
                <td>
                    <span class="badge ${badgeClass} text-uppercase font-monospace px-1.5 py-1">${safeExt}</span>
                </td>
                <td><span class="fw-semibold text-body">${escapeHtml(f.file_name)}</span></td>
                <td class="text-muted small">${safeSize}</td>
                <td class="text-muted small">${safeDate}</td>
                <td class="text-end">
                    <a href="${escapeHtml(downloadUrl)}"
                       class="btn btn-icon btn-sm btn-ghost-primary"
                       title="${__t("Download file")}" aria-label="${__t("Download file")}"
                       target="_blank" rel="noopener noreferrer">
                        <i class="bi bi-download fs-4"></i>
                    </a>
                    <button type="button" class="btn btn-icon btn-sm btn-ghost-danger js-btn-delete-file"
                            data-file-id="${safeId}" title="${__t("Delete file")}" aria-label="${__t("Delete file")}">
                        <i class="bi bi-trash fs-4"></i>
                    </button>
                </td>
            </tr>`;
    }

    function buildStagedFileRowHtml(file, idx) {
        const ext = file.name.split(".").pop() || "";
        const badgeClass = escapeHtml(getExtensionBadgeClass(ext));
        return `
            <tr class="table-active">
                <td>
                    <span class="badge ${badgeClass} text-uppercase font-monospace px-1.5 py-1">
                        ${escapeHtml(ext || "file")}
                    </span>
                </td>
                <td>
                    <span class="fw-semibold text-body">${escapeHtml(file.name)}</span>
                    <span class="badge bg-primary-subtle text-primary ms-1.5 small">${__t("Pending save")}</span>
                </td>
                <td class="text-muted small">${escapeHtml(formatFileSize(file.size))}</td>
                <td class="text-primary small fw-medium">${__t("Save queue")}</td>
                <td class="text-end">
                    <button type="button" class="btn btn-icon btn-sm btn-ghost-danger js-btn-remove-staged"
                            data-staged-index="${idx}"
                            title="${__t("Remove from queue")}" aria-label="${__t("Remove from queue")}">
                        <i class="bi bi-x-lg fs-4"></i>
                    </button>
                </td>
            </tr>`;
    }

    async function syncOpenRecordFormBeforeUpload(docId) {
        const recordForm = document.getElementById("record-form");
        if (!recordForm || !globalThis.AmmonlyRecordForm?.extractFormData) {
            return;
        }
        try {
            const formPayload = globalThis.AmmonlyRecordForm.extractFormData(recordForm);
            const actionUrl = recordForm.getAttribute("action") || `/htmx/engine/documents/${docId}`;
            await globalThis.AmmonlyApiClient.raw(actionUrl, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify(formPayload),
            });
        } catch (err) {
            console.warn("Silent form save warning:", err);
        }
    }

    function bindDropzoneEvents(dropzone, fileInput, onFilesSelected) {
        if (!dropzone || !fileInput) {
            return;
        }
        dropzone.addEventListener("click", () => fileInput.click());
        dropzone.addEventListener("keydown", (e) => {
            if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                fileInput.click();
            }
        });
        dropzone.addEventListener("dragover", (e) => {
            e.preventDefault();
            dropzone.classList.add("is-dragover");
        });
        dropzone.addEventListener("dragleave", () => dropzone.classList.remove("is-dragover"));
        dropzone.addEventListener("drop", (e) => {
            e.preventDefault();
            dropzone.classList.remove("is-dragover");
            if (e.dataTransfer?.files?.length > 0) {
                onFilesSelected(e.dataTransfer.files);
            }
        });
        fileInput.addEventListener("change", () => {
            if (fileInput.files?.length > 0) {
                onFilesSelected(fileInput.files);
            }
        });
    }

    function setupDocumentFilesTab(container) {
        if (container.dataset.initialized === "true") {
            return;
        }
        container.dataset.initialized = "true";

        let docId = container.dataset.documentId || "";
        const dropzone = container.querySelector(".js-doc-dropzone");
        const fileInput = container.querySelector(".js-doc-file-input");
        const tbody = container.querySelector(".js-doc-files-tbody");
        const countBadge = container.querySelector(".js-doc-files-count");
        const stagedBadge = container.querySelector(".js-doc-staged-count");
        const progressEl = container.querySelector(".js-doc-upload-progress");
        const refreshBtn = container.querySelector(".js-btn-refresh-files");

        let existingFiles = [];
        let stagedFiles = [];

        function fetchFiles() {
            if (!docId) {
                return;
            }
            globalThis.AmmonlyApiClient.raw(`/api/v1/documents/${docId}/files`)
                .then((r) => r.json())
                .then((res) => {
                    if (res.success && Array.isArray(res.data)) {
                        existingFiles = res.data;
                        renderCombinedFiles();
                    }
                })
                .catch((err) => console.error("Failed to load files:", err));
        }

        function renderCombinedFiles() {
            if (countBadge) {
                countBadge.textContent = String(existingFiles.length);
            }
            if (stagedBadge) {
                if (stagedFiles.length > 0) {
                    stagedBadge.textContent = `${stagedFiles.length} ${__t("to save")}`;
                    stagedBadge.classList.remove("d-none");
                } else {
                    stagedBadge.textContent = "";
                    stagedBadge.classList.add("d-none");
                }
            }
            if (existingFiles.length === 0 && stagedFiles.length === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-4">`
                    + `<i class="bi bi-folder2-open fs-2 text-secondary mb-2 d-block"></i>`
                    + `${__t("No attached files. Drag files above to add them.")}</td></tr>`;
                return;
            }
            const existingHtml = existingFiles.map((f) => buildExistingFileRowHtml(f, docId)).join("");
            const stagedHtml = stagedFiles.map((file, idx) => buildStagedFileRowHtml(file, idx)).join("");
            tbody.innerHTML = existingHtml + stagedHtml;
        }

        function deleteFile(fileId) {
            globalThis.AmmonlyApiClient.raw(`/api/v1/documents/${docId}/files/${fileId}`, {
                method: "DELETE",
                headers: { "X-CSRF-Token": getCsrfToken() },
            })
                .then((r) => r.json())
                .then((res) => {
                    const msg = res.success
                        ? __t("File has been deleted.")
                        : (res.message || __t("Error while deleting file."));
                    showToast(msg, res.success ? "success" : "danger");
                    if (res.success) {
                        fetchFiles();
                    }
                })
                .catch((err) => showToast(err.message, "danger"));
        }

        async function uploadFilesToDocument(files, overrideDocId) {
            const targetId = overrideDocId || docId;
            if (!targetId) {
                return false;
            }
            const formData = new FormData();
            Array.from(files).forEach((file) => formData.append("files[]", file));
            progressEl?.classList.remove("d-none");

            try {
                const r = await globalThis.AmmonlyApiClient.raw(`/api/v1/documents/${targetId}/upload-files`, {
                    method: "POST",
                    headers: { "X-CSRF-Token": getCsrfToken() },
                    body: formData,
                });
                const data = await r.json();
                if (!r.ok) {
                    throw new Error(data.message || data.error || __t("File upload error."));
                }
                showToast(__t("Files attached successfully."), "success");
                if (docId) {
                    fetchFiles();
                }
                return true;
            } catch (err) {
                showToast(err.message, "danger");
                return false;
            } finally {
                progressEl?.classList.add("d-none");
            }
        }

        async function handleNewFiles(files) {
            if (!files || files.length === 0) {
                return;
            }
            const newFilesList = Array.from(files);
            if (!docId) {
                stagedFiles.push(...newFilesList);
                renderCombinedFiles();
                showToast(__t("Files added to queue. They will be saved with the document."), "info");
                return;
            }
            await syncOpenRecordFormBeforeUpload(docId);
            await uploadFilesToDocument(newFilesList);
        }

        tbody.addEventListener("click", async (e) => {
            const deleteBtn = e.target.closest(".js-btn-delete-file");
            if (deleteBtn) {
                if (await askConfirm(__t("Are you sure you want to delete this attachment?"))) {
                    deleteFile(deleteBtn.dataset.fileId);
                }
                return;
            }
            const removeStagedBtn = e.target.closest(".js-btn-remove-staged");
            if (!removeStagedBtn) {
                return;
            }
            const idx = Number.parseInt(removeStagedBtn.dataset.stagedIndex, 10);
            if (!Number.isNaN(idx) && idx >= 0 && idx < stagedFiles.length) {
                stagedFiles.splice(idx, 1);
                renderCombinedFiles();
            }
        });

        bindDropzoneEvents(dropzone, fileInput, handleNewFiles);
        refreshBtn?.addEventListener("click", fetchFiles);

        const tabApi = {
            container,
            hasStagedFiles: () => stagedFiles.length > 0,
            getStagedFiles: () => [...stagedFiles],
            clearStagedFiles: () => {
                stagedFiles = [];
                renderCombinedFiles();
            },
            uploadStagedFiles: async (targetId) => {
                if (stagedFiles.length === 0) {
                    return true;
                }
                const ok = await uploadFilesToDocument(stagedFiles, targetId);
                if (ok) {
                    stagedFiles = [];
                    docId = String(targetId);
                    container.dataset.documentId = String(targetId);
                    renderCombinedFiles();
                }
                return ok;
            },
        };
        activeTabInstances.add(tabApi);

        if (docId) {
            fetchFiles();
        } else {
            renderCombinedFiles();
        }
    }

    globalThis.AmmonlyDocumentDropzone = {
        setupDocumentFilesTab,
        hasPendingFiles: () => {
            for (const inst of activeTabInstances) {
                if (inst.hasStagedFiles()) {
                    return true;
                }
            }
            return false;
        },
        uploadPendingFiles: async (targetDocId) => {
            let allOk = true;
            for (const inst of activeTabInstances) {
                if (inst.hasStagedFiles()) {
                    const ok = await inst.uploadStagedFiles(targetDocId);
                    if (!ok) {
                        allOk = false;
                    }
                }
            }
            return allOk;
        },
        clearStagedFiles: () => {
            for (const inst of activeTabInstances) {
                inst.clearStagedFiles();
            }
        },
    };

    function init() {
        globalThis.AmmonlyDocumentBulkDropzone?.setupBulkListDropzone();
        document.querySelectorAll(".js-document-files-tab").forEach(setupDocumentFilesTab);
        document.querySelectorAll(".js-document-versions-tab").forEach((container) => {
            globalThis.AmmonlyDocumentVersions?.setupDocumentVersionsTab(container);
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }

    document.addEventListener("htmx:afterOnLoad", init);
})();
