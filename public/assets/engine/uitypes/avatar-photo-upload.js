/**
 * Ammonly Avatar & Photo Picker - Photo Upload Module.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SQL_PREFIX_RE = /^[a-z]+_$/i;
    const boundElements = new WeakSet();
    let currentSelectedFile = null;
    let onUploadSuccessCallback = null;
    let activeContextProvider = null;

    function resolveTierApiPrefix() {
        const raw = globalThis.AmmonlyUtils.resolveBasePath();
        const trimmed = String(raw ?? "").trim();
        const cleanBase = SQL_PREFIX_RE.test(trimmed) ? "" : trimmed;
        const slug = cleanBase.split("/").filter(Boolean).join("/");
        return slug ? `/api/v1/${slug}` : "/api/v1";
    }

    function bindDropzoneListeners(dropzone) {
        if (!dropzone || boundElements.has(dropzone)) return;
        boundElements.add(dropzone);
        dropzone.addEventListener("click", () => document.getElementById("avatar-file-input")?.click());
        dropzone.addEventListener("dragover", (e) => {
            e.preventDefault();
            dropzone.classList.add("is-dragover");
        });
        dropzone.addEventListener("dragleave", () => dropzone.classList.remove("is-dragover"));
        dropzone.addEventListener("drop", (e) => {
            e.preventDefault();
            dropzone.classList.remove("is-dragover");
            if (e.dataTransfer?.files?.[0]) handleSelectedPhoto(e.dataTransfer.files[0]);
        });
    }

    function bindFileAndActionButtons(fileInput, cancelBtn, confirmBtn) {
        if (fileInput && !boundElements.has(fileInput)) {
            boundElements.add(fileInput);
            fileInput.addEventListener("change", () => {
                if (fileInput.files?.[0]) handleSelectedPhoto(fileInput.files[0]);
            });
        }
        if (cancelBtn && !boundElements.has(cancelBtn)) {
            boundElements.add(cancelBtn);
            cancelBtn.addEventListener("click", resetUploadState);
        }
        if (confirmBtn && !boundElements.has(confirmBtn)) {
            boundElements.add(confirmBtn);
            confirmBtn.addEventListener("click", () => {
                if (currentSelectedFile) uploadPhotoToServer(currentSelectedFile, confirmBtn);
            });
        }
    }

    function bindCropAndPasteEnhancements() {
        const modalEl = document.getElementById("modal-avatar-photo-picker");
        if (modalEl && !boundElements.has(modalEl)) {
            boundElements.add(modalEl);
            modalEl.addEventListener("paste", (e) => {
                const files = globalThis.AmmonlyImageCropper?.extractClipboardImageFiles?.(e) || [];
                if (files[0]) { e.preventDefault(); handleSelectedPhoto(files[0]); }
            });
        }
        const previewArea = document.getElementById("avatar-upload-preview-area");
        if (!previewArea || previewArea.querySelector?.(".js-avatar-crop-btn") || !globalThis.AmmonlyImageCropper) {
            return;
        }
        const cropBtn = Object.assign(document.createElement("button"), {
            type: "button",
            className: "btn btn-sm btn-outline-primary me-1 js-avatar-crop-btn",
            textContent: __t("Crop 1:1"),
        });
        cropBtn.addEventListener("click", async () => {
            if (!currentSelectedFile || !globalThis.AmmonlyImageCropper?.openCropModal) return;
            const cropped = await globalThis.AmmonlyImageCropper.openCropModal(currentSelectedFile, {
                aspectRatio: 1, maxDimension: 512,
            });
            if (cropped) handleSelectedPhoto(cropped);
        });
        document.getElementById("btn-confirm-photo-upload")?.before?.(cropBtn);
    }

    function initPhotoUpload(onSuccess, contextProvider = null) {
        if (typeof onSuccess === "function") onUploadSuccessCallback = onSuccess;
        if (typeof contextProvider === "function") activeContextProvider = contextProvider;
        const dropzone = document.getElementById("avatar-photo-dropzone");
        const fileInput = document.getElementById("avatar-file-input");
        if (!dropzone || !fileInput) return;

        bindDropzoneListeners(dropzone);
        bindFileAndActionButtons(
            fileInput,
            document.getElementById("btn-cancel-photo-upload"),
            document.getElementById("btn-confirm-photo-upload")
        );
        bindCropAndPasteEnhancements();
    }

    function handleSelectedPhoto(file) {
        if (!String(file?.type || "").startsWith("image/")) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "warning",
                __t("Select a valid image file (JPG, PNG, WebP, GIF).")
            );
            return;
        }
        currentSelectedFile = file;
        const reader = new FileReader();
        const previewImg = document.getElementById("avatar-upload-crop-img");
        const fileNameEl = document.getElementById("avatar-upload-file-name");
        const dropzone = document.getElementById("avatar-photo-dropzone");
        const previewArea = document.getElementById("avatar-upload-preview-area");

        reader.onload = (evt) => {
            if (previewImg) {
                previewImg.src = evt.target.result;
            }
            if (fileNameEl) {
                fileNameEl.textContent = `${file.name} (${Math.round(file.size / 1024)} KB)`;
            }
            if (dropzone) {
                dropzone.classList.add("d-none");
            }
            if (previewArea) {
                previewArea.classList.remove("d-none");
            }
        };
        reader.readAsDataURL(file);
    }

    function resetUploadState() {
        currentSelectedFile = null;
        const fileInput = document.getElementById("avatar-file-input");
        const previewArea = document.getElementById("avatar-upload-preview-area");
        const dropzone = document.getElementById("avatar-photo-dropzone");

        if (fileInput) {
            fileInput.value = "";
        }
        if (previewArea) {
            previewArea.classList.add("d-none");
        }
        if (dropzone) {
            dropzone.classList.remove("d-none");
        }
    }

    function buildUploadTarget(formData) {
        const ctx = (typeof activeContextProvider === "function" ? activeContextProvider() : null) || {};
        const params = new URLSearchParams();
        if (ctx.moduleId) {
            const mid = String(ctx.moduleId);
            formData.append("module_id", mid);
            params.set("module_id", mid);
        }
        if (ctx.module) {
            const mod = String(ctx.module).trim();
            if (mod) {
                formData.append("module", mod);
                params.set("module", mod);
            }
        }
        if (ctx.recordId) {
            const rid = String(ctx.recordId);
            formData.append("record_id", rid);
            params.set("record_id", rid);
        }
        const queryStr = params.toString() ? `?${params.toString()}` : "";
        return `${resolveTierApiPrefix()}/engine/avatar/upload${queryStr}`;
    }

    function extractUploadErrorMessage(data, status) {
        if (typeof globalThis.AmmonlyApiClient?.normalizeErrorMessage === "function") {
            const normalized = globalThis.AmmonlyApiClient.normalizeErrorMessage(data, status);
            if (normalized && !/^HTTP\s+\d+$/i.test(normalized)) {
                return normalized;
            }
        }
        if (typeof data?.error === "string" && data.error !== "") {
            return data.error;
        }
        if (typeof data?.error?.message === "string" && data.error.message !== "") {
            return data.error.message;
        }
        if (typeof data?.message === "string" && data.message !== "") {
            return data.message;
        }
        return __t("Photo upload failed.");
    }

    function uploadPhotoToServer(file, btnEl) {
        const dom = globalThis.AmmonlyDom;
        dom.setButtonBusy(btnEl, __t("Uploading..."));

        const formData = new FormData();
        formData.append("photo", file);
        const uploadUrl = buildUploadTarget(formData);

        const csrfToken = globalThis.AmmonlyApiClient?.getCsrfToken?.() || "";
        const headers = csrfToken ? { "X-CSRF-Token": csrfToken } : {};

        globalThis.AmmonlyApiClient.raw(uploadUrl, {
            method: "POST",
            headers,
            credentials: "same-origin",
            body: formData,
        })
            .then((res) => res.json().then((data) => ({ ok: res.ok, status: res.status, data })))
            .then(({ ok, status, data }) => {
                dom.restoreButton(btnEl);
                const uploadedUrl = data?.data?.avatar_url || data?.avatar_url;
                if (ok && uploadedUrl) {
                    resetUploadState();
                    if (typeof onUploadSuccessCallback === "function") {
                        onUploadSuccessCallback(uploadedUrl);
                    }
                } else {
                    (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                        "danger",
                        extractUploadErrorMessage(data, status)
                    );
                }
            })
            .catch((err) => {
                dom.restoreButton(btnEl);
                console.error("[AvatarPhotoUpload] Upload error", err);
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    "danger",
                    __t("An error occurred while uploading the photo.")
                );
            });
    }

    root.AmmonlyAvatarPhotoUpload = {
        init: initPhotoUpload,
        reset: resetUploadState,
        resolveTierApiPrefix,
    };
})(globalThis);
