/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file multi-image.js
 * @description Client-side controller for UIType 8003 (`multi_image`): drag & drop upload,
 *              Ctrl+V clipboard screenshot paste, optional WebP cropper, SortableJS reordering,
 *              WCAG 2.2 keyboard move buttons, and lightbox preview.
 * @module EngineUiTypes/MultiImage
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SAFE_RASTER_DATA_PREFIXES = [
        "data:image/png;base64,", "data:image/jpeg;base64,", "data:image/jpg;base64,",
        "data:image/gif;base64,", "data:image/webp;base64,",
    ];

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }

    function notifyToast(type, message) {
        if (globalThis.AmmonlyUtils?.showToast) globalThis.AmmonlyUtils.showToast(type, message);
        else if (typeof globalThis.showToast === "function") globalThis.showToast(type, message);
        else if (typeof globalThis.AmmToast?.[type] === "function") globalThis.AmmToast[type](message);
    }

    function decodeOnceOrRaw(val) {
        try { return decodeURI(val); } catch { return val; }
    }

    function sanitizeImageUrl(url) {
        if (!url || typeof url !== "string" || /[\u0000-\u001F\u007F\\]/.test(url)) return "";
        const trimmed = url.trim();
        if (/[<>'"\s]/.test(trimmed)) return "";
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
            if (/^[a-z0-9+/=]+$/i.test(b64)) return dataPrefix + encodeURI(b64);
        }
        return "";
    }

    function parseValue(val) {
        if (!val || val === "[]") return [];
        try {
            const parsed = JSON.parse(val);
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }

    function initMultiImageComponents() {
        document.querySelectorAll(".js-multi-image-component:not([data-initialized='1'])").forEach((container) => {
            if (container instanceof HTMLElement) {
                setupComponent(container);
                container.dataset.initialized = "1";
            }
        });
    }

    function setupComponent(container) {
        const input = container.querySelector(".js-multi-image-input");
        const gallery = container.querySelector(".js-gallery-grid");
        const dropzone = container.querySelector(".js-dropzone");
        const fileInput = container.querySelector(".js-file-input");
        const progress = container.querySelector(".js-upload-progress");
        const emptyMsg = container.querySelector(".js-gallery-empty");
        const isReadonly = container.dataset.readonly === "1";
        const uploadUrl = container.dataset.uploadUrl || "/api/v1/engine/media/upload";
        let images = parseValue(input ? input.value : "[]");
        let sortableInst = null;

        function syncInput() {
            if (input) {
                input.value = JSON.stringify(images);
                input.dispatchEvent(new Event("change", { bubbles: true }));
            }
        }

        function moveImage(fromIdx, toIdx) {
            if (toIdx < 0 || toIdx >= images.length || fromIdx === toIdx) return;
            const [moved] = images.splice(fromIdx, 1);
            images.splice(toIdx, 0, moved);
            syncInput();
            renderGallery();
        }

        function handleRemoveImage(removeIdx) {
            images.splice(removeIdx, 1);
            syncInput();
            renderGallery();
        }

        function renderGallery() {
            if (!gallery) return;
            clearDomNode(gallery);
            if (images.length === 0) { emptyMsg?.classList.remove("d-none"); return; }
            emptyMsg?.classList.add("d-none");

            images.forEach((img, idx) => {
                gallery.appendChild(createThumbnailCard(img, idx, images.length, isReadonly, {
                    onRemove: handleRemoveImage, onMove: moveImage,
                }));
            });

            if (!isReadonly && !sortableInst && globalThis.Sortable?.create) {
                sortableInst = globalThis.Sortable.create(gallery, {
                    animation: 150,
                    onEnd: (evt) => {
                        if (typeof evt.oldIndex === "number" && typeof evt.newIndex === "number") {
                            moveImage(evt.oldIndex, evt.newIndex);
                        }
                    },
                });
            }
        }

        async function prepareAndUploadFiles(rawFileList, allowSingleCrop = false) {
            let files = Array.from(rawFileList || []);
            if (files.length === 0) return;
            if (allowSingleCrop && files.length === 1 && globalThis.AmmonlyImageCropper?.openCropModal) {
                const edited = await globalThis.AmmonlyImageCropper.openCropModal(files[0]);
                if (!edited) return;
                files = [edited];
            }
            const formData = new FormData();
            files.forEach((f) => formData.append("files[]", f));
            progress?.classList.remove("d-none");
            const csrf = globalThis.AmmonlyApiClient?.getCsrfToken?.() || "";
            const headers = csrf ? { "X-CSRF-Token": csrf } : {};

            globalThis.AmmonlyApiClient.raw(uploadUrl, { method: "POST", body: formData, headers })
                .then((res) => {
                    if (!res.ok) throw new Error("Upload failed with HTTP status " + res.status);
                    return res.json();
                })
                .then((data) => {
                    progress?.classList.add("d-none");
                    if (data?.success && Array.isArray(data.data?.files)) {
                        images.push(...data.data.files);
                        syncInput();
                        renderGallery();
                    } else if (data?.error) {
                        const msg = globalThis.AmmonlyApiClient.extractError(data, __t("File upload error."));
                        notifyToast("danger", msg);
                    }
                })
                .catch((err) => {
                    progress?.classList.add("d-none");
                    notifyToast("danger", `${__t("Error uploading files:")} ${err.message}`);
                });
        }

        renderGallery();
        if (isReadonly || !dropzone || !fileInput) return;

        dropzone.addEventListener("click", (e) => { if (e.target !== fileInput) fileInput.click(); });
        dropzone.addEventListener("keydown", (e) => {
            if (e.key === "Enter" || e.key === " ") { e.preventDefault(); fileInput.click(); }
        });
        dropzone.addEventListener("dragover", (e) => {
            e.preventDefault();
            dropzone.classList.add("border-primary", "bg-primary-subtle");
        });
        dropzone.addEventListener("dragleave", () => dropzone.classList.remove("border-primary", "bg-primary-subtle"));
        dropzone.addEventListener("drop", (e) => {
            e.preventDefault();
            dropzone.classList.remove("border-primary", "bg-primary-subtle");
            if (e.dataTransfer?.files?.length) prepareAndUploadFiles(e.dataTransfer.files, false);
        });
        container.addEventListener("paste", (e) => {
            const pasted = globalThis.AmmonlyImageCropper?.extractClipboardImageFiles?.(e) || [];
            if (pasted.length > 0) { e.preventDefault(); prepareAndUploadFiles(pasted, true); }
        });
        fileInput.addEventListener("change", () => {
            if (fileInput.files?.length) {
                prepareAndUploadFiles(fileInput.files, fileInput.files.length === 1);
                fileInput.value = "";
            }
        });
    }

    function createThumbnailCard(img, index, total, isReadonly, actions) {
        const col = document.createElement("div");
        col.className = "col";
        const card = document.createElement("div");
        card.className = "card h-100 position-relative shadow-sm border overflow-hidden multi-image-card";
        const imgWrapper = document.createElement("div");
        imgWrapper.className = "ratio ratio-1x1 bg-body-secondary position-relative cursor-pointer";
        imgWrapper.setAttribute("title", img.name || __t("Photo"));

        const imageEl = document.createElement("img");
        const safeThumb = sanitizeImageUrl(img.thumb || img.path);
        if (safeThumb) imageEl.src = safeThumb;
        imageEl.alt = img.name || __t("Photo thumbnail");
        imageEl.className = "object-fit-cover w-100 h-100";
        imageEl.loading = "lazy";
        imgWrapper.appendChild(imageEl);
        imgWrapper.addEventListener("click", () => {
            const safePreview = sanitizeImageUrl(img.path || img.thumb);
            if (safePreview) openImagePreview(safePreview, img.name);
        });
        card.appendChild(imgWrapper);

        if (!isReadonly) {
            if (total > 1) {
                const moveGroup = document.createElement("div");
                moveGroup.className = "position-absolute top-0 start-0 m-1 d-flex gap-0.5";
                if (index > 0) {
                    const prevB = mkOverlayIconBtn("btn-dark", "bi-chevron-left", __t("Move left"),
                        () => actions.onMove(index, index - 1));
                    moveGroup.appendChild(prevB);
                }
                if (index < total - 1) {
                    const nextB = mkOverlayIconBtn("btn-dark", "bi-chevron-right", __t("Move right"),
                        () => actions.onMove(index, index + 1));
                    moveGroup.appendChild(nextB);
                }
                card.appendChild(moveGroup);
            }
            const removeBtn = mkOverlayIconBtn("btn-danger position-absolute top-0 end-0 m-1",
                "bi-x fs-6", __t("Delete photo"), () => actions.onRemove(index));
            card.appendChild(removeBtn);
        }

        const footer = document.createElement("div");
        footer.className = "card-footer p-1 text-truncate extra-small text-center text-muted bg-body";
        footer.textContent = img.name || "image.jpg";
        footer.title = img.name || "";
        card.appendChild(footer);
        col.appendChild(card);
        return col;
    }

    function mkOverlayIconBtn(cls, iconCls, label, onClick) {
        const b = document.createElement("button");
        b.type = "button";
        b.className = `btn btn-sm btn-icon ${cls} p-0.5 rounded-circle opacity-75 shadow-sm engine-thumb-action-btn`;
        b.setAttribute("aria-label", label);
        b.title = label;
        b.appendChild(globalThis.AmmonlyDom.icon(`bi ${iconCls}`));
        b.addEventListener("click", (e) => { e.stopPropagation(); onClick(); });
        return b;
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
            globalThis.AmmonlyDom.setSanitizedHtml(
                modal,
                '<div class="modal-dialog modal-dialog-centered modal-xl">'
                + '  <div class="modal-content bg-dark border-0">'
                + '    <div class="modal-header border-0 py-2">'
                + '      <h6 class="modal-title text-white text-truncate js-preview-title"></h6>'
                + '      <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"'
                + '              aria-label="Close" title="Close"></button>'
                + '    </div>'
                + '    <div class="modal-body text-center p-0">'
                + '      <img src="" class="img-fluid js-preview-img rounded-bottom" alt="Preview"'
                + '           style="max-height: 85vh; object-fit: contain;">'
                + '    </div>'
                + '  </div>'
                + '</div>'
            );
            const closeBtn = modal.querySelector?.(".btn-close");
            closeBtn?.setAttribute("aria-label", closeLabel);
            closeBtn?.setAttribute("title", closeLabel);
            document.body.appendChild(modal);
        }

        const imgEl = modal.querySelector(".js-preview-img");
        const titleEl = modal.querySelector(".js-preview-title");
        const safeSrc = sanitizeImageUrl(src);
        if (imgEl && safeSrc) imgEl.src = safeSrc;
        if (titleEl) titleEl.textContent = title || __t("Photo preview");
        globalThis.bootstrap?.Modal?.getOrCreateInstance(modal)?.show();
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initMultiImageComponents);
    else initMultiImageComponents();
    document.addEventListener("htmx:afterSwap", initMultiImageComponents);
    document.addEventListener("htmx:load", initMultiImageComponents);

    globalThis.initMultiImageComponents = initMultiImageComponents;
    globalThis.AmmonlyMultiImage = { sanitizeImageUrl, initMultiImageComponents, openImagePreview };
})();
