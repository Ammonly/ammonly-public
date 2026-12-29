/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Handwritten Canvas Signature Pad for Document Signing.
 *
 * Supports high-DPI retina rendering, smooth Bézier strokes,
 * touch gestures, and Base64 PNG export.
 */
(() => {
    class DocumentSignaturePad {
        /**
         * @param {HTMLCanvasElement} canvas
         * @param {Object} options
         */
        constructor(canvas, options = {}) {
            this.canvas = canvas;
            this.ctx = canvas.getContext("2d");
            this.color = options.color || "#0f172a";
            this.lineWidth = options.lineWidth || 2.5;
            this.isDrawing = false;
            this.hasDrawn = false;
            this.lastX = 0;
            this.lastY = 0;

            this.initScale();
            this.bindEvents();
        }

        initScale() {
            const ratio = globalThis.devicePixelRatio || 1;
            const rect = this.canvas.getBoundingClientRect();
            const width = rect.width || 460;
            const height = rect.height || 180;

            this.canvas.width = width * ratio;
            this.canvas.height = height * ratio;
            this.ctx.scale(ratio, ratio);

            this.ctx.lineCap = "round";
            this.ctx.lineJoin = "round";
            this.ctx.strokeStyle = this.color;
            this.ctx.lineWidth = this.lineWidth;
        }

        bindEvents() {
            const getPos = (e) => {
                const rect = this.canvas.getBoundingClientRect();
                const clientX = e.touches ? e.touches[0].clientX : e.clientX;
                const clientY = e.touches ? e.touches[0].clientY : e.clientY;
                return {
                    x: clientX - rect.left,
                    y: clientY - rect.top,
                };
            };

            const startDraw = (e) => {
                if (e.cancelable) {
                    e.preventDefault();
                }
                this.isDrawing = true;
                clearSignatureFeedback(this.canvas);
                const pos = getPos(e);
                this.lastX = pos.x;
                this.lastY = pos.y;
            };

            const draw = (e) => {
                if (!this.isDrawing) {
                    return;
                }
                if (e.cancelable) {
                    e.preventDefault();
                }
                const pos = getPos(e);
                this.ctx.beginPath();
                this.ctx.moveTo(this.lastX, this.lastY);
                this.ctx.lineTo(pos.x, pos.y);
                this.ctx.stroke();
                this.lastX = pos.x;
                this.lastY = pos.y;
                this.hasDrawn = true;
            };

            const stopDraw = () => {
                this.isDrawing = false;
            };

            this.canvas.addEventListener("mousedown", startDraw);
            this.canvas.addEventListener("mousemove", draw);
            this.canvas.addEventListener("mouseup", stopDraw);
            this.canvas.addEventListener("mouseleave", stopDraw);

            this.canvas.addEventListener("touchstart", startDraw, { passive: false });
            this.canvas.addEventListener("touchmove", draw, { passive: false });
            this.canvas.addEventListener("touchend", stopDraw);
        }

        clear() {
            const ratio = globalThis.devicePixelRatio || 1;
            this.ctx.clearRect(0, 0, this.canvas.width / ratio, this.canvas.height / ratio);
            this.hasDrawn = false;
        }

        isEmpty() {
            return !this.hasDrawn;
        }

        toDataURL(type = "image/png") {
            return this.canvas.toDataURL(type);
        }

        toDateURL(type = "image/png") {
            return this.toDataURL(type);
        }
    }

    globalThis.DocumentSignaturePad = DocumentSignaturePad;

    function clearSignatureFeedback(canvas) {
        canvas.classList.remove("border-danger");
        const feedback = canvas.parentElement?.querySelector(".js-signature-validation-msg");
        if (feedback) {
            feedback.remove();
        }
    }

    function showSignatureFeedback(canvas, message) {
        if (typeof globalThis.AmmonlyToast?.warning === "function") {
            globalThis.AmmonlyToast.warning(message);
        } else if (typeof globalThis.AmmonlyNotify?.warning === "function") {
            globalThis.AmmonlyNotify.warning(message);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast("warning", message);
        }
        canvas.classList.add("border-danger");
        const container = canvas.parentElement;
        if (!container) {
            return;
        }
        let feedback = container.querySelector(".js-signature-validation-msg");
        if (!feedback) {
            feedback = document.createElement("div");
            feedback.className = "invalid-feedback d-block mt-1 js-signature-validation-msg";
            feedback.setAttribute("role", "alert");
            canvas.after(feedback);
        }
        feedback.textContent = message;
    }

    function initSignaturePads() {
        const canvases = document.querySelectorAll("canvas[data-signature-pad]");
        canvases.forEach((canvas) => {
            if (canvas._signaturePadInstance) {
                return;
            }
            const pad = new DocumentSignaturePad(canvas);
            canvas._signaturePadInstance = pad;

            const modal = canvas.closest(".modal") || canvas.parentElement;
            const clearBtn = modal?.querySelector?.("[data-action='clear-signature']");
            const submitBtn = modal?.querySelector?.("[data-action='save-signature']");
            const hiddenInput = modal?.querySelector?.("input[name='signature_data']");

            if (clearBtn) {
                clearBtn.addEventListener("click", () => {
                    pad.clear();
                    clearSignatureFeedback(canvas);
                });
            }

            if (submitBtn && hiddenInput) {
                submitBtn.addEventListener("click", (e) => {
                    if (pad.isEmpty()) {
                        e.preventDefault();
                        const msg = "Please provide a signature before saving.";
                        const translated = (globalThis.AmmonlyUtils?.t || globalThis.t)?.(msg) ?? msg;
                        showSignatureFeedback(canvas, translated);
                        return;
                    }
                    clearSignatureFeedback(canvas);
                    hiddenInput.value = pad.toDataURL();
                });
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initSignaturePads);
    } else {
        initSignaturePads();
    }
    document.addEventListener?.("htmx:afterSwap", initSignaturePads);
    document.body?.addEventListener?.("htmx:afterSwap", initSignaturePads);
})();
