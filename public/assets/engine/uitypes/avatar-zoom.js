/**
 * Ammonly Avatar Zoom Modal Preview Controller.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let bound = false;

    function isSafeImageUrl(rawUrl) {
        const str = String(rawUrl || "").trim();
        if (!str || /[\u0000-\u001F\u007F"'<>\\]/.test(str)) {
            return false;
        }
        return (str.startsWith("/") && !str.startsWith("//")) || /^https?:\/\/[^\s]+$/i.test(str);
    }

    function activateStackedZoomModal(modalEl) {
        if (!modalEl) return;
        const openParents = Array.from(document.querySelectorAll?.(".modal.show") || [])
            .filter((el) => el !== modalEl);
        if (openParents.length === 0) {
            modalEl.classList?.remove("ammonly-modal-stacked");
            return;
        }
        modalEl.classList?.add("ammonly-modal-stacked");
        if (document.body && modalEl.parentElement !== document.body) {
            document.body.appendChild(modalEl);
        }
        modalEl.addEventListener?.("shown.bs.modal", () => {
            const backdrops = Array.from(document.querySelectorAll?.(".modal-backdrop") || []);
            const latestBackdrop = backdrops.at(-1);
            if (latestBackdrop && backdrops.length > 1) latestBackdrop.classList?.add("ammonly-backdrop-stacked");
        }, { once: true });
        modalEl.addEventListener?.("hidden.bs.modal", () => {
            modalEl.classList?.remove("ammonly-modal-stacked");
            if (document.querySelector?.(".modal.show")) {
                document.body?.classList?.add("modal-open");
            }
        }, { once: true });
    }

    function setupZoomModal() {
        if (bound) return;
        bound = true;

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
                const btn = e.target.closest?.(".btn-zoom-avatar");
                if (btn) {
                    e.stopPropagation();
                    updateZoom(btn.dataset.avatarUrl, btn.dataset.avatarLabel);
                    activateStackedZoomModal(document.getElementById("modal-avatar-zoom-preview"));
                }
            },
            true
        );

        document.addEventListener("show.bs.modal", (event) => {
            if (event.target?.id !== "modal-avatar-zoom-preview") return;
            activateStackedZoomModal(event.target);
            const btn = event.relatedTarget;
            if (btn?.dataset) {
                updateZoom(btn.dataset.avatarUrl, btn.dataset.avatarLabel);
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", setupZoomModal);
    } else {
        setupZoomModal();
    }
})();
