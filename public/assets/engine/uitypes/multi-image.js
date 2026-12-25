/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file multi-image.js
 * @description Client-side controller for the multi_image UiTypee gallery and upload component.
 * @module EngineUiTypees/MultiImage
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function notifyToast(type, message) {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        } else if (typeof globalThis.AmmToast?.[type] === "function") {
            globalThis.AmmToast[type](message);
        }
    }

    const SAFE_RASTER_DATA_PREFIXES = [
        "data:image/png;base64,",
        "data:image/jpeg;base64,",
        "data:image/jpg;base64,",
        "data:image/gif;base64,",
        "data:image/webp;base64,",
    ];

    function decodeOnceOrRaw(val) {
        try { return decodeURI(val); } catch { return val; }
    }

    /**
     * Sanitizes an image URL to ensure it is a safe relative or absolute web URL.
     *
     * @param {string} url Input URL.
     * @returns {string} Sanitized URL or empty string.
     */
    function sanitizeImageUrl(url) {
        if (!url || typeof url !== "string" || /[\u0000-\u001F\u007F\\]/.test(url)) {
            return "";
        }
        const trimmed = url.trim();
        if (/[<>'"\s]/.test(trimmed)) {
            return "";
        }
        if (trimmed.startsWith("/") && !trimmed.startsWith("//")) {
            return "/" + encodeURI(decodeOnceOrRaw(trimmed.slice(1)));
        }
        for (const relPrefix of ["./", "../"]) {
            if (trimmed.startsWith(relPrefix) && !trimmed.startsWith(`${relPrefix}/`)) {
                return relPrefix + encodeURI(decodeOnceOrRaw(trimmed.slice(relPrefix.length)));
            }
        }
        const lower = trimmed.toLowerCase();
        for (const httpPrefix of ["https://", "http://"]) {
            if (lower.startsWith(httpPrefix)) {
                return httpPrefix + encodeURI(decodeOnceOrRaw(trimmed.slice(httpPrefix.length)));
            }
        }
        const dataPrefix = SAFE_RASTER_DATA_PREFIXES.find((p) => lower.startsWith(p));
        if (dataPrefix) {
            const b64 = trimmed.slice(dataPrefix.length);
            if (/^[a-z0-9+/=]+$/i.test(b64)) {
                return dataPrefix + encodeURI(b64);
            }
        }
        return "";
    }

    /**
     * Initializes all multi-image components on the page.
     */
    function initMultiImageComponents() {
        const containers = document.querySelectorAll(".js-multi-image-component:not([data-initialized='1'])");
        containers.forEach(function (container) {
            if (container instanceof HTMLElement) {
                setupComponent(container);
                container.dataset.initialized = "1";
            }
        });
    }

    /**
     * Configures a single multi-image component instance.
     *
     * @param {HTMLElement} container Component wrapper element.
     */
    function setupComponent(container) {
        const input = /** @type {HTMLInputElement|null} */ (container.querySelector(".js-multi-image-input"));
        const gallery = /** @type {HTMLElement|null} */ (container.querySelector(".js-gallery-grid"));
        const dropzone = /** @type {HTMLElement|null} */ (container.querySelector(".js-dropzone"));
        const fileInput = /** @type {HTMLInputElement|null} */ (container.querySelector(".js-file-input"));
        const progress = /** @type {HTMLElement|null} */ (container.querySelector(".js-upload-progress"));
        const emptyMsg = /** @type {HTMLElement|null} */ (container.querySelector(".js-gallery-empty"));
        const isReadonly = container.dataset.readonly === "1";
        const uploadUrl = container.dataset.uploadUrl || "/api/v1/engine/media/upload";

        let images = parseValue(input ? input.value : "[]");

        function handleRemoveImage(removeIdx) {
            images.splice(removeIdx, 1);
            syncInput();
            renderGallery();
        }

        function renderGallery() {
            if (!gallery) {
                return;
            }
            clearDomNode(gallery);

            if (images.length === 0) {
                if (emptyMsg) {
                    emptyMsg.classList.remove("d-none");
                }
                return;
            }

            if (emptyMsg) {
                emptyMsg.classList.add("d-none");
            }

            images.forEach(function (img, idx) {
                const card = createThumbnailCard(img, idx, isReadonly, handleRemoveImage);
                gallery.appendChild(card);
            });
        }

        function syncInput() {
            if (input) {
                input.value = JSON.stringify(images);
                input.dispatchEvent(new Event("change", { bubbles: true }));
            }
        }

        renderGallery();

        if (isReadonly || !dropzone || !fileInput) {
            return;
        }

        dropzone.addEventListener("click", function (e) {
            if (e.target !== fileInput) {
                fileInput.click();
            }
        });

        dropzone.addEventListener("keydown", function (/** @type {KeyboardEvent} */ e) {
            if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                fileInput.click();
            }
        });

        dropzone.addEventListener("dragover", function (e) {
            e.preventDefault();
            dropzone.classList.add("border-primary", "bg-primary-subtle");
        });

        dropzone.addEventListener("dragleave", function () {
            dropzone.classList.remove("border-primary", "bg-primary-subtle");
        });

        dropzone.addEventListener("drop", function (/** @type {DragEvent} */ e) {
            e.preventDefault();
            dropzone.classList.remove("border-primary", "bg-primary-subtle");
            if (e.dataTransfer?.files && e.dataTransfer.files.length > 0) {
                handleFilesUpload(e.dataTransfer.files);
            }
        });

        fileInput.addEventListener("change", function () {
            if (fileInput.files && fileInput.files.length > 0) {
                handleFilesUpload(fileInput.files);
                fileInput.value = "";
            }
        });

        function handleFilesUpload(fileList) {
            const formData = new FormData();
            for (const file of fileList) {
                formData.append("files[]", file);
            }

            if (progress) {
                progress.classList.remove("d-none");
            }

            const csrfToken = resolveCsrfToken();
            /** @type {Record<string, string>} */
            const headers = {};
            if (csrfToken) {
                headers["X-CSRF-Token"] = csrfToken;
            }

            globalThis.AmmonlyApiClient.raw(uploadUrl, {
                method: "POST",
                body: formData,
                headers: headers,
            })
                .then(function (res) {
                    if (!res.ok) {
                        throw new Error("Upload failed with HTTP status " + res.status);
                    }
                    return res.json();
                })
                .then(function (data) {
                    if (progress) {
                        progress.classList.add("d-none");
                    }
                    if (data?.success && Array.isArray(data.data?.files)) {
                        images.push(...data.data.files);
                        syncInput();
                        renderGallery();
                    } else if (data?.error) {
                        notifyToast("danger", String(data.error));
                    }
                })
                .catch(function (err) {
                    if (progress) {
                        progress.classList.add("d-none");
                    }
                    notifyToast("danger", `${__t("Error uploading files:")} ${err.message}`);
                });
        }
    }

    function createThumbnailCard(img, index, isReadonly, onRemove) {
        const col = document.createElement("div");
        col.className = "col";

        const card = document.createElement("div");
        card.className = "card h-100 position-relative shadow-sm border overflow-hidden multi-image-card";

        const imgWrapper = document.createElement("div");
        imgWrapper.className = "ratio ratio-1x1 bg-body-secondary position-relative cursor-pointer";
        imgWrapper.setAttribute("title", img.name || __t("Photo"));

        const imageEl = document.createElement("img");
        const safeThumb = sanitizeImageUrl(img.thumb || img.path);
        if (safeThumb) {
            imageEl.src = safeThumb;
        }
        imageEl.alt = img.name || __t("Photo thumbnail");
        imageEl.className = "object-fit-cover w-100 h-100";
        imageEl.loading = "lazy";

        imgWrapper.appendChild(imageEl);

        imgWrapper.addEventListener("click", function () {
            const safePreview = sanitizeImageUrl(img.path || img.thumb);
            if (safePreview) {
                openImagePreview(safePreview, img.name);
            }
        });

        card.appendChild(imgWrapper);

        if (!isReadonly) {
            const removeBtn = document.createElement("button");
            removeBtn.type = "button";
            removeBtn.className = "btn btn-sm btn-icon btn-danger position-absolute top-0 end-0 m-1 p-0.5 " +
                "rounded-circle opacity-75 hover-opacity-100 shadow-sm";
            removeBtn.style.width = "22px";
            removeBtn.style.height = "22px";
            removeBtn.style.lineHeight = "1";
            removeBtn.setAttribute("aria-label", "Delete photo");
            removeBtn.title = "Delete";
            removeBtn.innerHTML = '<i class="bi bi-x fs-6"></i>';

            removeBtn.addEventListener("click", function (e) {
                e.stopPropagation();
                onRemove(index);
            });

            card.appendChild(removeBtn);
        }

        const footer = document.createElement("div");
        footer.className = "card-footer p-1 text-truncate small text-center text-muted bg-body";
        footer.style.fontSize = "0.75rem";
        footer.textContent = img.name || "image.jpg";
        footer.title = img.name || "";
        card.appendChild(footer);

        col.appendChild(card);
        return col;
    }

    function parseValue(val) {
        if (!val || val === "[]") {
            return [];
        }
        try {
            const parsed = JSON.parse(val);
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }

    function resolveCsrfToken() {
        const meta = /** @type {HTMLMetaElement|null} */ (document.querySelector('meta[name="csrf-token"]'));
        if (meta?.content) {
            return meta.content;
        }
        const input = /** @type {HTMLInputElement|null} */ (document.querySelector('input[name="_csrf"]'));
        if (input?.value) {
            return input.value;
        }
        return "";
    }

    function openImagePreview(src, title) {
        let modal = document.getElementById("multi-image-preview-modal");
        if (!modal) {
            const closeLabel = __t("Close");
            modal = document.createElement("div");
            modal.id = "multi-image-preview-modal";
            modal.className = "modal fade";
            modal.tabIndex = -1;
            modal.setAttribute("aria-hidden", "true");
            modal.innerHTML =
                '<div class="modal-dialog modal-dialog-centered modal-xl">' +
                '  <div class="modal-content bg-dark border-0">' +
                '    <div class="modal-header border-0 py-2">' +
                '      <h6 class="modal-title text-white text-truncate js-preview-title"></h6>' +
                '      <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"' +
                '              aria-label="Close" title="Close"></button>' +
                '    </div>' +
                '    <div class="modal-body text-center p-0">' +
                '      <img src="" class="img-fluid js-preview-img rounded-bottom" alt="Preview"' +
                '           style="max-height: 85vh; object-fit: contain;">' +
                '    </div>' +
                '  </div>' +
                '</div>';
            const closeBtn = modal.querySelector?.(".btn-close");
            closeBtn?.setAttribute("aria-label", closeLabel);
            closeBtn?.setAttribute("title", closeLabel);
            document.body.appendChild(modal);
        }

        const imgEl = /** @type {HTMLImageElement|null} */ (modal.querySelector(".js-preview-img"));
        const titleEl = /** @type {HTMLElement|null} */ (modal.querySelector(".js-preview-title"));
        const safeSrc = sanitizeImageUrl(src);
        if (imgEl && safeSrc) {
            imgEl.src = safeSrc;
        }
        if (titleEl) {
            titleEl.textContent = title || __t("Photo preview");
        }

        if (globalThis.bootstrap?.Modal) {
            const bsModal = globalThis.bootstrap.Modal.getOrCreateInstance(modal);
            bsModal.show();
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initMultiImageComponents);
    } else {
        initMultiImageComponents();
    }

    document.addEventListener("htmx:afterSwap", initMultiImageComponents);
    document.addEventListener("htmx:load", initMultiImageComponents);

    globalThis.initMultiImageComponents = initMultiImageComponents;
    globalThis.AmmonlyMultiImage = {
        sanitizeImageUrl,
        initMultiImageComponents,
        openImagePreview,
    };
})();
