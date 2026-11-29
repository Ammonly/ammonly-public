/**
 * Ammonly Avatar & Photo Picker - Photo Upload Module.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let currentSelectedFile = null;
    let onUploadSuccessCallback = null;

    function initPhotoUpload(onSuccess) {
        onUploadSuccessCallback = onSuccess;
        const dropzone = document.getElementById("avatar-photo-dropzone");
        const fileInput = document.getElementById("avatar-file-input");
        const cancelBtn = document.getElementById("btn-cancel-photo-upload");
        const confirmBtn = document.getElementById("btn-confirm-photo-upload");

        if (!dropzone || !fileInput) {
            return;
        }

        dropzone.addEventListener("click", () => fileInput.click());

        dropzone.addEventListener("dragover", (e) => {
            e.preventDefault();
            dropzone.classList.add("is-dragover");
        });

        dropzone.addEventListener("dragleave", () => {
            dropzone.classList.remove("is-dragover");
        });

        dropzone.addEventListener("drop", (e) => {
            e.preventDefault();
            dropzone.classList.remove("is-dragover");
            if (e.dataTransfer.files?.[0]) {
                handleSelectedPhoto(e.dataTransfer.files[0]);
            }
        });

        fileInput.addEventListener("change", () => {
            if (fileInput.files?.[0]) {
                handleSelectedPhoto(fileInput.files[0]);
            }
        });

        if (cancelBtn) {
            cancelBtn.addEventListener("click", resetUploadState);
        }

        if (confirmBtn) {
            confirmBtn.addEventListener("click", () => {
                if (currentSelectedFile) {
                    uploadPhotoToServer(currentSelectedFile, confirmBtn);
                }
            });
        }
    }

    function handleSelectedPhoto(file) {
        if (!file.type.startsWith("image/")) {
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
                fileNameEl.textContent = file.name + " (" + Math.round(file.size / 1024) + " KB)";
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

    function uploadPhotoToServer(file, btnEl) {
        const origText = btnEl.innerHTML;
        btnEl.disabled = true;
        btnEl.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span> ${__t("Uploading...")}`;

        const formData = new FormData();
        formData.append("photo", file);

        const csrfTokenMeta = document.querySelector('meta[name="csrf-token"]');
        const headers = {};
        if (csrfTokenMeta) {
            headers["X-CSRF-Token"] = csrfTokenMeta.getAttribute("content");
        }

        const base = globalThis.AmmonlyUtils?.resolveBasePath?.() || "";
        const path = globalThis.location?.pathname || "";
        const match = /^\/(panel|crm|helpdesk|shop)(\/|$)/.exec(path);
        const fallbackSlug = match ? match[1] : "";
        const slug = base.startsWith("/") && base.length > 1 ? base.slice(1) : fallbackSlug;
        const apiPrefix = slug ? `/api/v1/${slug}` : "/api/v1";

        fetch(`${apiPrefix}/engine/avatar/upload`, {
            method: "POST",
            headers: headers,
            body: formData,
        })
            .then((res) => res.json())
            .then((data) => {
                btnEl.disabled = false;
                btnEl.innerHTML = origText;
                if (data?.avatar_url) {
                    resetUploadState();
                    if (typeof onUploadSuccessCallback === "function") {
                        onUploadSuccessCallback(data.avatar_url);
                    }
                } else {
                    (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                        "danger",
                        data?.error || __t("Photo upload failed.")
                    );
                }
            })
            .catch((err) => {
                btnEl.disabled = false;
                btnEl.innerHTML = origText;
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
    };
})(globalThis);
