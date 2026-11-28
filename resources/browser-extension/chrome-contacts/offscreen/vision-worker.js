/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file offscreen/vision-worker.js
 * @description Volatile RAM-only OffscreenCanvas cropper and native Chromium BarcodeDetector (QR code) worker.
 * Never persists screenshots or image buffers to disk or storage (OWASP ASVS 5.0.0 V14.3).
 */
(function () {
    async function loadBitmapFromDataUrl(dataUrl) {
        const res = await fetch(dataUrl);
        const blob = await res.blob();
        return createImageBitmap(blob);
    }

    async function decodeQrFromDataUrl(dataUrl, cropRect) {
        if (typeof BarcodeDetector === "undefined") {
            return { ok: false, reason: "BARCODE_DETECTOR_UNAVAILABLE" };
        }

        const bitmap = await loadBitmapFromDataUrl(dataUrl);
        try {
            const dpr = Number(cropRect?.dpr || 1);
            const sx = cropRect ? Math.max(0, Math.round(cropRect.x * dpr)) : 0;
            const sy = cropRect ? Math.max(0, Math.round(cropRect.y * dpr)) : 0;
            const sw = cropRect ? Math.min(bitmap.width - sx, Math.round(cropRect.width * dpr)) : bitmap.width;
            const sh = cropRect ? Math.min(bitmap.height - sy, Math.round(cropRect.height * dpr)) : bitmap.height;

            if (sw <= 4 || sh <= 4) {
                return { ok: false, reason: "EMPTY_REGION" };
            }

            const canvas = new OffscreenCanvas(sw, sh);
            const ctx = canvas.getContext("2d", { willReadFrequently: true });
            ctx.drawImage(bitmap, sx, sy, sw, sh, 0, 0, sw, sh);

            const detector = new BarcodeDetector({ formats: ["qr_code"] });
            const codes = await detector.detect(canvas);
            if (Array.isArray(codes) && codes.length > 0 && codes[0].rawValue) {
                return { ok: true, rawValue: String(codes[0].rawValue) };
            }
            return { ok: false, reason: "NO_QR_FOUND" };
        } finally {
            bitmap.close();
        }
    }

    chrome.runtime.onMessage.addListener((msg, _sender, sendResponse) => {
        if (msg?.target !== "offscreen" || msg?.type !== "DECODE_QR_IMAGE") {
            return false;
        }
        decodeQrFromDataUrl(msg.dataUrl, msg.rect || null)
            .then((result) => sendResponse(result))
            .catch((err) => sendResponse({ ok: false, reason: String(err?.message || "QR_DECODE_ERROR") }));
        return true;
    });
})();
