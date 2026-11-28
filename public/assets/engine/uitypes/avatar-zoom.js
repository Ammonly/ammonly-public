/**
 * Ammonly Avatar Zoom Modal Preview Controller.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function isSafeImageUrl(rawUrl) {
        const str = String(rawUrl || "").trim();
        if (!str || /[\u0000-\u001F\u007F"'<>\\]/.test(str)) {
            return false;
        }
        return (str.startsWith("/") && !str.startsWith("//")) || /^https?:\/\/[^\s]+$/i.test(str);
    }

    function setupZoomModal() {
        const updateZoom = (url, label) => {
            const safeUrl = isSafeImageUrl(url) ? String(url).trim() : "";
            const zoomImg = document.getElementById("modal-zoom-img");
            const zoomTitle = document.getElementById("modal-avatar-zoom-title");
            const zoomSub = document.getElementById("modal-avatar-zoom-sub");

            if (zoomImg && safeUrl) {
                zoomImg.src = safeUrl;
            }
            if (zoomTitle) {
                zoomTitle.textContent = label || __t("Avatar / Photo");
            }
            if (zoomSub) {
                zoomSub.textContent = safeUrl ? (safeUrl.split("/").pop() || "") : "";
            }
        };

        // Capture clicks on zoom button so parent avatar picker modal does not open
        document.addEventListener(
            "click",
            (e) => {
                const btn = e.target.closest(".btn-zoom-avatar");
                if (btn) {
                    e.stopPropagation();
                    updateZoom(btn.dataset.avatarUrl, btn.dataset.avatarLabel);
                }
            },
            true
        );

        const zoomModalEl = document.getElementById("modal-avatar-zoom-preview");
        if (zoomModalEl) {
            zoomModalEl.addEventListener("show.bs.modal", (event) => {
                const btn = event.relatedTarget;
                if (btn?.dataset) {
                    updateZoom(btn.dataset.avatarUrl, btn.dataset.avatarLabel);
                }
            });
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", setupZoomModal);
    } else {
        setupZoomModal();
    }
})();
