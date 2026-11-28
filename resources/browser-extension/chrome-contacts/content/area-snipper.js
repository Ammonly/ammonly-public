/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file content/area-snipper.js
 * @description On-demand activeTab overlay allowing the user to drag a rectangle over a QR code on screen.
 */
(function () {
    if (globalThis.__ammonlySnipperActive) {
        return;
    }
    globalThis.__ammonlySnipperActive = true;

    const overlay = document.createElement("div");
    overlay.style.cssText = [
        "position:fixed",
        "inset:0",
        "z-index:2147483647",
        "cursor:crosshair",
        "background:rgba(15,23,42,0.35)",
        "user-select:none",
    ].join(";");

    const box = document.createElement("div");
    box.style.cssText = [
        "position:fixed",
        "border:2px solid #206bc4",
        "background:rgba(32,107,196,0.16)",
        "display:none",
        "pointer-events:none",
    ].join(";");
    overlay.appendChild(box);
    document.documentElement.appendChild(overlay);

    let startX = 0;
    let startY = 0;
    let dragging = false;

    function cleanup() {
        globalThis.__ammonlySnipperActive = false;
        globalThis.removeEventListener("keydown", onKeyDown, true);
        overlay.remove();
    }

    function onKeyDown(ev) {
        if (ev.key === "Escape") {
            cleanup();
        }
    }

    overlay.addEventListener("mousedown", (ev) => {
        dragging = true;
        startX = ev.clientX;
        startY = ev.clientY;
        box.style.left = `${startX}px`;
        box.style.top = `${startY}px`;
        box.style.width = "0px";
        box.style.height = "0px";
        box.style.display = "block";
    });

    overlay.addEventListener("mousemove", (ev) => {
        if (!dragging) {
            return;
        }
        const left = Math.min(startX, ev.clientX);
        const top = Math.min(startY, ev.clientY);
        const width = Math.abs(ev.clientX - startX);
        const height = Math.abs(ev.clientY - startY);
        box.style.left = `${left}px`;
        box.style.top = `${top}px`;
        box.style.width = `${width}px`;
        box.style.height = `${height}px`;
    });

    overlay.addEventListener("mouseup", (ev) => {
        if (!dragging) {
            return;
        }
        dragging = false;
        const rect = {
            x: Math.min(startX, ev.clientX),
            y: Math.min(startY, ev.clientY),
            width: Math.abs(ev.clientX - startX),
            height: Math.abs(ev.clientY - startY),
            dpr: globalThis.devicePixelRatio || 1,
        };
        cleanup();
        if (rect.width >= 16 && rect.height >= 16) {
            setTimeout(() => {
                (globalThis.browser || globalThis.chrome)?.runtime?.sendMessage({
                    type: "AMMONLY_SNIP_RECT_SELECTED",
                    rect,
                });
            }, 60);
        }
    });

    globalThis.addEventListener("keydown", onKeyDown, true);
})();
