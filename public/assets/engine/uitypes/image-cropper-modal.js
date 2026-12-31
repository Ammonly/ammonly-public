/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file image-cropper-modal.js
 * @description Interactive client-side Canvas 2D Image Cropper, Rotator (90° L/R), Zoomer,
 *              Clipboard Screenshot Extractor (`Ctrl+V`), and WebP Optimizer for UITypes 6012 & 8003.
 * @module EngineUiTypes/ImageCropper
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ASPECT_PRESETS = [
        { key: "1:1", label: "1:1", ratio: 1 },
        { key: "4:3", label: "4:3", ratio: 4 / 3 },
        { key: "16:9", label: "16:9", ratio: 16 / 9 },
        { key: "free", label: "Free", ratio: 0 },
    ];

    let modalEl = null;
    let activeState = null;

    function extractClipboardImageFiles(clipboardEvent) {
        const items = Array.from(clipboardEvent?.clipboardData?.items || []);
        const files = [];
        for (const item of items) {
            if (String(item.type || "").startsWith("image/")) {
                const f = item.getAsFile?.();
                if (f) files.push(f);
            }
        }
        return files;
    }

    /** Computes bounded source-to-target crop transformation geometry for deterministic testing & Canvas export. */
    function computeExportGeometry(srcW, srcH, rotationDeg, aspectRatio, zoom = 1, panX = 0, panY = 0, maxOut = 1600) {
        const normRot = ((rotationDeg % 360) + 360) % 360;
        const swapped = normRot === 90 || normRot === 270;
        const rotW = swapped ? srcH : srcW;
        const rotH = swapped ? srcW : srcH;
        const safeZoom = Math.max(1, Math.min(4, Number(zoom) || 1));

        let cropW = rotW / safeZoom;
        let cropH = rotH / safeZoom;
        if (aspectRatio > 0) {
            if (cropW / cropH > aspectRatio) cropW = cropH * aspectRatio;
            else cropH = cropW / aspectRatio;
        }
        const maxPanX = Math.max(0, (rotW - cropW) / 2);
        const maxPanY = Math.max(0, (rotH - cropH) / 2);
        const clampedX = Math.max(-maxPanX, Math.min(maxPanX, panX));
        const clampedY = Math.max(-maxPanY, Math.min(maxPanY, panY));

        const scaleDown = Math.min(1, maxOut / Math.max(cropW, cropH, 1));
        return {
            normRot,
            rotW,
            rotH,
            cropX: (rotW - cropW) / 2 - clampedX,
            cropY: (rotH - cropH) / 2 - clampedY,
            cropW,
            cropH,
            outW: Math.max(1, Math.round(cropW * scaleDown)),
            outH: Math.max(1, Math.round(cropH * scaleDown)),
        };
    }

    const MAX_WORK_CANVAS_DIM = 4096;

    function isCroppableRasterImage(file) {
        const t = String(file?.type || "").toLowerCase();
        return t.startsWith("image/") && t !== "image/gif" && !t.includes("svg");
    }

    function drawRotatedSourceCanvas(img, geom) {
        const scale = Math.min(1, MAX_WORK_CANVAS_DIM / Math.max(geom.rotW, geom.rotH, 1));
        const cw = Math.max(1, Math.round(geom.rotW * scale));
        const ch = Math.max(1, Math.round(geom.rotH * scale));
        const rotCanvas = document.createElement("canvas");
        rotCanvas.width = cw;
        rotCanvas.height = ch;
        const rctx = rotCanvas.getContext?.("2d");
        if (!rctx) return null;
        const iw = (img.naturalWidth || img.width) * scale;
        const ih = (img.naturalHeight || img.height) * scale;
        rctx.save();
        rctx.translate(cw / 2, ch / 2);
        rctx.rotate((geom.normRot * Math.PI) / 180);
        rctx.drawImage(img, -iw / 2, -ih / 2, iw, ih);
        rctx.restore();
        return { rotCanvas, scale };
    }

    function renderPreviewCanvas() {
        if (!activeState?.img || !modalEl) return;
        const canvas = modalEl.querySelector(".js-cropper-canvas");
        const ctx = canvas?.getContext?.("2d");
        if (!canvas || !ctx) return;

        const { img, rotation, ratio, zoom, panX, panY } = activeState;
        const geom = computeExportGeometry(
            img.naturalWidth || img.width || 400,
            img.naturalHeight || img.height || 400,
            rotation, ratio, zoom, panX, panY, 420
        );
        canvas.width = geom.outW;
        canvas.height = geom.outH;
        const work = drawRotatedSourceCanvas(img, geom);
        if (!work) return;
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(
            work.rotCanvas,
            geom.cropX * work.scale, geom.cropY * work.scale,
            geom.cropW * work.scale, geom.cropH * work.scale,
            0, 0, geom.outW, geom.outH
        );
    }

    function exportCroppedFile(state) {
        return new Promise((resolve) => {
            const { img, file, rotation, ratio, zoom, panX, panY, maxDimension } = state;
            const geom = computeExportGeometry(
                img.naturalWidth || img.width || 800,
                img.naturalHeight || img.height || 800,
                rotation, ratio, zoom, panX, panY, maxDimension || 1600
            );
            const work = drawRotatedSourceCanvas(img, geom);
            const outCanvas = document.createElement("canvas");
            outCanvas.width = geom.outW;
            outCanvas.height = geom.outH;
            const octx = outCanvas.getContext?.("2d");
            if (!work || !octx || typeof outCanvas.toBlob !== "function") {
                resolve(file);
                return;
            }
            octx.drawImage(
                work.rotCanvas,
                geom.cropX * work.scale, geom.cropY * work.scale,
                geom.cropW * work.scale, geom.cropH * work.scale,
                0, 0, geom.outW, geom.outH
            );

            const rawName = String(file?.name || "image");
            const dotPos = rawName.lastIndexOf(".");
            const baseName = dotPos > 0 ? rawName.slice(0, dotPos) : rawName;
            outCanvas.toBlob((blob) => {
                if (!blob) { resolve(file); return; }
                const ext = blob.type === "image/webp" ? "webp" : "png";
                resolve(new File([blob], `${baseName}-cropped.${ext}`, { type: blob.type }));
            }, "image/webp", 0.88);
        });
    }

    function mkBtn(cls, label, iconCls = "") {
        const b = Object.assign(document.createElement("button"), { type: "button", className: cls });
        if (iconCls) {
            const ic = document.createElement("i");
            ic.className = `bi ${iconCls}`;
            ic.setAttribute("aria-hidden", "true");
            b.appendChild(ic);
        }
        if (label) {
            const sp = document.createElement("span");
            sp.textContent = label;
            if (iconCls) sp.className = "ms-1";
            b.appendChild(sp);
        }
        return b;
    }

    function ensureCropModalDom() {
        if (modalEl) return modalEl;
        modalEl = document.createElement("div");
        modalEl.id = "ammonly-image-cropper-modal";
        modalEl.className = "modal fade ammonly-modal-stacked";
        modalEl.tabIndex = -1;
        modalEl.setAttribute("aria-hidden", "true");

        const dialog = Object.assign(document.createElement("div"), {
            className: "modal-dialog modal-dialog-centered modal-lg",
        });
        const content = Object.assign(document.createElement("div"), { className: "modal-content shadow-lg border" });
        const header = Object.assign(document.createElement("div"), { className: "modal-header py-2" });
        const title = Object.assign(document.createElement("h6"), {
            className: "modal-title fw-semibold", textContent: __t("Crop & optimize image"),
        });
        const closeX = Object.assign(document.createElement("button"), {
            type: "button", className: "btn-close", title: __t("Close"),
        });
        closeX.setAttribute("aria-label", __t("Close"));
        header.append(title, closeX);

        const body = Object.assign(document.createElement("div"), { className: "modal-body p-3" });
        const stage = Object.assign(document.createElement("div"), {
            className: "bg-body-tertiary border rounded d-flex align-items-center justify-content-center p-2 mb-2 "
                + "overflow-hidden engine-cropper-stage",
        });
        const canvas = Object.assign(document.createElement("canvas"), {
            className: "img-fluid rounded shadow-xs cursor-move js-cropper-canvas",
        });
        stage.appendChild(canvas);

        const controls = Object.assign(document.createElement("div"), {
            className: "d-flex flex-wrap align-items-center justify-content-between gap-2",
        });
        const ratioGroup = Object.assign(document.createElement("div"), {
            className: "btn-group btn-group-sm js-cropper-ratios",
        });
        ASPECT_PRESETS.forEach((p) => {
            const rb = mkBtn("btn btn-outline-secondary", __t(p.label));
            rb.dataset.ratio = String(p.ratio);
            ratioGroup.appendChild(rb);
        });

        const rotGroup = Object.assign(document.createElement("div"), { className: "d-flex align-items-center gap-1" });
        const rotL = mkBtn("btn btn-sm btn-outline-secondary js-crop-rot-l", "", "bi-arrow-counterclockwise");
        rotL.title = __t("Rotate left"); rotL.setAttribute("aria-label", __t("Rotate left"));
        const rotR = mkBtn("btn btn-sm btn-outline-secondary js-crop-rot-r", "", "bi-arrow-clockwise");
        rotR.title = __t("Rotate right"); rotR.setAttribute("aria-label", __t("Rotate right"));
        const zoomInp = Object.assign(document.createElement("input"), {
            type: "range", min: "1", max: "3", step: "0.05", value: "1",
            className: "form-range ms-2 engine-cropper-zoom js-crop-zoom",
        });
        zoomInp.setAttribute("aria-label", __t("Zoom"));
        rotGroup.append(rotL, rotR, zoomInp);
        controls.append(ratioGroup, rotGroup);
        body.append(stage, controls);

        const footer = Object.assign(document.createElement("div"), {
            className: "modal-footer py-2 justify-content-between",
        });
        const origBtn = mkBtn("btn btn-sm btn-ghost-secondary js-crop-use-orig", __t("Upload original"));
        const rightActions = Object.assign(document.createElement("div"), { className: "d-flex gap-2" });
        const cancelBtn = mkBtn("btn btn-sm btn-outline-secondary js-crop-cancel", __t("Cancel"));
        const applyBtn = mkBtn("btn btn-sm btn-primary js-crop-apply", __t("Apply & optimize WebP"), "bi-crop");
        rightActions.append(cancelBtn, applyBtn);
        footer.append(origBtn, rightActions);

        content.append(header, body, footer);
        dialog.appendChild(content);
        modalEl.appendChild(dialog);
        document.body.appendChild(modalEl);
        bindCropModalEvents(closeX, origBtn, cancelBtn, applyBtn, canvas, zoomInp, ratioGroup, rotL, rotR);
        return modalEl;
    }

    function finishModal(result) {
        const st = activeState;
        activeState = null;
        if (modalEl) {
            globalThis.bootstrap?.Modal?.getInstance?.(modalEl)?.hide?.();
            modalEl.classList.remove("show", "d-block");
        }
        st?.resolve?.(result);
    }

    function bindCropModalEvents(closeX, origBtn, cancelBtn, applyBtn, canvas, zoomInp, ratioGroup, rotL, rotR) {
        closeX.addEventListener("click", () => finishModal(null));
        cancelBtn.addEventListener("click", () => finishModal(null));
        origBtn.addEventListener("click", () => finishModal(activeState?.file || null));
        applyBtn.addEventListener("click", async () => {
            if (!activeState) return;
            const cropped = await exportCroppedFile(activeState);
            finishModal(cropped);
        });
        rotL.addEventListener("click", () => {
            if (!activeState) return;
            activeState.rotation = (activeState.rotation - 90 + 360) % 360;
            renderPreviewCanvas();
        });
        rotR.addEventListener("click", () => {
            if (!activeState) return;
            activeState.rotation = (activeState.rotation + 90) % 360;
            renderPreviewCanvas();
        });
        zoomInp.addEventListener("input", () => {
            if (!activeState) return;
            activeState.zoom = Number(zoomInp.value) || 1;
            renderPreviewCanvas();
        });
        ratioGroup.addEventListener("click", (e) => {
            const btn = e.target.closest?.("[data-ratio]");
            if (!btn || !activeState) return;
            activeState.ratio = Number(btn.dataset.ratio) || 0;
            ratioGroup.querySelectorAll("button").forEach((b) => b.classList.toggle("active", b === btn));
            renderPreviewCanvas();
        });
        modalEl.addEventListener("hidden.bs.modal", () => {
            if (activeState) finishModal(null);
        });
        let dragStart = null;
        canvas.addEventListener("pointerdown", (e) => {
            if (!activeState) return;
            dragStart = { x: e.clientX - activeState.panX, y: e.clientY - activeState.panY };
        });
        globalThis.addEventListener?.("pointermove", (e) => {
            if (!dragStart || !activeState) return;
            activeState.panX = e.clientX - dragStart.x;
            activeState.panY = e.clientY - dragStart.y;
            renderPreviewCanvas();
        });
        globalThis.addEventListener?.("pointerup", () => { dragStart = null; });
    }

    function openCropModal(file, options = {}) {
        if (!isCroppableRasterImage(file)) {
            return Promise.resolve(file);
        }
        ensureCropModalDom();
        return new Promise((resolve) => {
            const img = new Image();
            const reader = new FileReader();
            reader.onerror = () => resolve(file);
            reader.onload = (ev) => {
                img.onerror = () => resolve(file);
                img.onload = () => {
                    activeState = {
                        file, img, resolve,
                        rotation: 0,
                        ratio: options.aspectRatio !== undefined ? Number(options.aspectRatio) : 0,
                        zoom: 1, panX: 0, panY: 0,
                        maxDimension: options.maxDimension || 1600,
                    };
                    const zoomInp = modalEl.querySelector(".js-crop-zoom");
                    if (zoomInp) zoomInp.value = "1";
                    modalEl.querySelectorAll(".js-cropper-ratios button").forEach((b) => {
                        b.classList.toggle("active", Number(b.dataset.ratio) === activeState.ratio);
                    });
                    renderPreviewCanvas();
                    if (globalThis.bootstrap?.Modal) globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    else modalEl.classList.add("show", "d-block");
                };
                img.src = String(ev.target?.result || "");
            };
            reader.readAsDataURL(file);
        });
    }

    globalThis.AmmonlyImageCropper = Object.freeze({
        openCropModal,
        isCroppableRasterImage,
        computeExportGeometry,
        extractClipboardImageFiles,
    });
})();
