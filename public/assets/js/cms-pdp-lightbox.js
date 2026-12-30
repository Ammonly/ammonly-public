/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * PDP v2 Gallery Controller, Multi-Image Native `<dialog>` Lightbox (prev/next, keyboard,
 * touch swipe, zoom toggle, video slide), Client-Validated Back-in-Stock Alert, & CPQ Uploads.
 */
(function initShopPdpLightboxAndActions(globalScope) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const doc = globalScope.document;
    if (!doc) return;

    const EMAIL_REGEX = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
    const state = { slides: [], index: 0, zoomed: false };

    const readCsrf = () => (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || "";
    const decodeOnce = (val) => { try { return decodeURI(val); } catch { return val; } };

    function sanitizeMediaUrl(rawUrl) {
        const trimmed = String(rawUrl || "").trim();
        if (trimmed === "" || /[\u0000-\u001F\u007F\\]/.test(trimmed)) return "";
        if (trimmed.startsWith("/")) {
            return !trimmed.startsWith("//") ? "/" + encodeURI(decodeOnce(trimmed.slice(1))) : "";
        }
        const lower = trimmed.toLowerCase();
        for (const prefix of ["https://", "http://"]) {
            if (lower.startsWith(prefix)) return prefix + encodeURI(decodeOnce(trimmed.slice(prefix.length)));
        }
        return "";
    }

    /**
     * Validates a customer email address before dispatching Back-in-Stock POST requests.
     *
     * @param {string} raw Raw email input string.
     * @returns {boolean} True when format is valid.
     */
    function isValidEmail(raw) {
        return EMAIL_REGEX.test(String(raw || "").trim());
    }

    function loadSlides() {
        const dataEl = doc.getElementById("pdp-gallery-data");
        if (dataEl) {
            try {
                const parsed = JSON.parse(dataEl.textContent || "[]");
                if (Array.isArray(parsed) && parsed.length > 0) {
                    state.slides = parsed;
                    return state.slides;
                }
            } catch (err) {
                globalScope.console?.debug?.("Invalid PDP gallery JSON", err);
            }
        }
        const mainImg = doc.getElementById("main-product-image");
        if (mainImg?.src) {
            state.slides = [{ url: mainImg.src, thumb_url: mainImg.src, alt: mainImg.alt || "", type: "image" }];
        }
        return state.slides;
    }

    function bindHorizontalSwipe(el, onPrev, onNext) {
        if (!el?.addEventListener) return;
        let startX = null;
        el.addEventListener("touchstart", (ev) => {
            startX = ev.touches?.[0]?.clientX ?? ev.changedTouches?.[0]?.clientX ?? null;
        }, { passive: true });
        el.addEventListener("touchend", (ev) => {
            if (startX === null) return;
            const endX = ev.changedTouches?.[0]?.clientX ?? startX;
            const delta = endX - startX;
            startX = null;
            if (Math.abs(delta) >= 40) {
                if (delta < 0) onNext();
                else onPrev();
            }
        }, { passive: true });
    }

    function applySlideToVideo(vidEl, isVideo, safeItemUrl, safePosterUrl) {
        if (!vidEl) return;
        vidEl.classList?.toggle("d-none", !isVideo);
        if (!isVideo) {
            vidEl.pause?.();
            return;
        }
        if (safeItemUrl) vidEl.src = safeItemUrl;
        if (safePosterUrl) vidEl.poster = safePosterUrl;
    }

    function applySlideToMediaPair(imgEl, vidEl, item, keepExistingAlt) {
        const isVideo = item.type === "video";
        const safeItemUrl = sanitizeMediaUrl(item.url);
        if (imgEl) {
            if (!isVideo && safeItemUrl) {
                imgEl.src = safeItemUrl;
                imgEl.alt = item.alt || (keepExistingAlt ? imgEl.alt || "" : "");
            }
            imgEl.classList?.toggle("d-none", isVideo);
        }
        applySlideToVideo(vidEl, isVideo, safeItemUrl, sanitizeMediaUrl(item.poster_url));
        return isVideo;
    }

    function renderMainStage(idx) {
        const slides = state.slides.length > 0 ? state.slides : loadSlides();
        if (slides.length === 0) return;
        state.index = ((idx % slides.length) + slides.length) % slides.length;
        const isVideo = applySlideToMediaPair(
            doc.getElementById("main-product-image"),
            doc.getElementById("main-product-video"),
            slides[state.index],
            true
        );
        doc.getElementById("pdp-open-lightbox-btn")?.classList?.toggle("d-none", isVideo);
        (doc.querySelectorAll?.(".pdp-thumb-btn, .variant-swatch[data-image-url]") || []).forEach((btn, i) => {
            const active = i === state.index;
            btn.classList?.toggle("is-active", active);
            btn.classList?.toggle("active", active);
            btn.setAttribute?.("aria-current", active ? "true" : "false");
        });
        (doc.querySelectorAll?.("[data-gallery-dot]") || []).forEach((dot, i) => {
            const active = i === state.index;
            dot.classList?.toggle("is-active", active);
            dot.setAttribute?.("aria-current", active ? "true" : "false");
        });
    }

    /** Swaps main gallery image when selecting a product variant with its own thumbnail. */
    function syncVariantImage(url) {
        const safeUrl = sanitizeMediaUrl(url);
        if (!safeUrl) return;
        const slides = state.slides.length > 0 ? state.slides : loadSlides();
        const foundIdx = slides.findIndex((s) => s.url === url || s.thumb_url === url || s.url === safeUrl);
        if (foundIdx >= 0) {
            renderMainStage(foundIdx);
            return;
        }
        const mainImg = doc.getElementById("main-product-image");
        if (mainImg) {
            mainImg.src = safeUrl;
            mainImg.classList?.remove("d-none");
        }
        doc.getElementById("pdp-open-lightbox-btn")?.classList?.remove("d-none");
        const mainVid = doc.getElementById("main-product-video");
        if (mainVid) {
            mainVid.classList?.add("d-none");
            mainVid.pause?.();
        }
    }

    function initGalleryStage() {
        loadSlides();
        const thumbs = doc.querySelectorAll?.(".pdp-thumb-btn, .variant-swatch[data-image-url]") || [];
        thumbs.forEach((btn, idx) => {
            btn.addEventListener("click", () => {
                const slideIdx = Number.parseInt(btn.dataset?.slideIndex ?? String(idx), 10);
                renderMainStage(Number.isNaN(slideIdx) ? idx : slideIdx);
            });
        });
        (doc.querySelectorAll?.("[data-gallery-dot]") || []).forEach((dot) => {
            dot.addEventListener("click", () => {
                renderMainStage(Number.parseInt(dot.dataset?.galleryDot || "0", 10) || 0);
            });
        });
        doc.getElementById("pdp-gallery-prev")?.addEventListener("click", () => renderMainStage(state.index - 1));
        doc.getElementById("pdp-gallery-next")?.addEventListener("click", () => renderMainStage(state.index + 1));
        bindHorizontalSwipe(
            doc.getElementById("pdp-gallery-stage"),
            () => renderMainStage(state.index - 1),
            () => renderMainStage(state.index + 1)
        );
    }

    function buildLightboxThumbs(thumbsWrap, onSelect) {
        if (!thumbsWrap || state.slides.length <= 1) return;
        clearDomNode(thumbsWrap);
        state.slides.forEach((slide, i) => {
            const btn = doc.createElement("button");
            btn.type = "button";
            btn.className = "pdp-thumb-btn" + (i === state.index ? " is-active" : "");
            btn.setAttribute("aria-label", slide.alt || `Slide ${i + 1}`);
            const img = doc.createElement("img");
            const safeThumb = sanitizeMediaUrl(slide.thumb_url || slide.url);
            if (safeThumb) img.src = safeThumb;
            img.alt = "";
            img.width = 56;
            img.height = 56;
            img.className = "pdp-thumb-img";
            btn.appendChild(img);
            btn.addEventListener("click", () => onSelect(i));
            thumbsWrap.appendChild(btn);
        });
    }

    function initNativeLightbox() {
        const dialog = doc.getElementById("pdp-lightbox-dialog");
        const openBtn = doc.getElementById("pdp-open-lightbox-btn");
        const closeBtn = doc.getElementById("pdp-lightbox-close");
        const prevBtn = doc.getElementById("pdp-lightbox-prev");
        const nextBtn = doc.getElementById("pdp-lightbox-next");
        const zoomBtn = doc.getElementById("pdp-lightbox-zoom-btn");
        const counter = doc.getElementById("pdp-lightbox-counter");
        const lightImg = doc.getElementById("pdp-lightbox-img");
        const lightVid = doc.getElementById("pdp-lightbox-video");
        const thumbsWrap = doc.getElementById("pdp-lightbox-thumbs");
        if (!dialog || !openBtn) return;

        const setZoom = (zoomed) => {
            state.zoomed = Boolean(zoomed);
            lightImg?.classList?.toggle("is-zoomed", state.zoomed);
            if (zoomBtn) {
                zoomBtn.setAttribute?.("aria-pressed", state.zoomed ? "true" : "false");
                const lbl = state.zoomed ? zoomBtn.dataset?.zoomOutLabel : zoomBtn.dataset?.zoomInLabel;
                if (lbl) {
                    zoomBtn.setAttribute?.("aria-label", lbl);
                    zoomBtn.setAttribute?.("title", lbl);
                }
            }
        };

        const syncLightboxMedia = (item) => {
            applySlideToMediaPair(lightImg, lightVid, item, false);
        };

        const renderSlide = (idx) => {
            const slides = state.slides.length > 0 ? state.slides : loadSlides();
            const mainImg = doc.getElementById("main-product-image");
            if (slides.length === 0) {
                const safeMainSrc = sanitizeMediaUrl(mainImg?.src);
                if (safeMainSrc && lightImg) lightImg.src = safeMainSrc;
                return;
            }
            state.index = ((idx % slides.length) + slides.length) % slides.length;
            setZoom(false);
            syncLightboxMedia(slides[state.index]);
            if (counter) counter.textContent = `${state.index + 1} / ${slides.length}`;
            const multi = slides.length > 1;
            prevBtn?.classList?.toggle("d-none", !multi);
            nextBtn?.classList?.toggle("d-none", !multi);
            if (thumbsWrap?.children) {
                Array.from(thumbsWrap.children).forEach((el, i) => {
                    el.classList?.toggle("is-active", i === state.index);
                });
            }
        };

        const closeDialog = () => {
            setZoom(false);
            lightVid?.pause?.();
            if (typeof dialog.close === "function") dialog.close();
            else dialog.removeAttribute?.("open");
        };

        openBtn.addEventListener("click", () => {
            const mainImg = doc.getElementById("main-product-image");
            const slides = loadSlides();
            const matchIdx = mainImg?.src ? slides.findIndex((s) => s.url === mainImg.src) : -1;
            if (matchIdx >= 0) state.index = matchIdx;
            buildLightboxThumbs(thumbsWrap, renderSlide);
            renderSlide(state.index);
            if (mainImg?.src && matchIdx < 0 && lightImg) lightImg.src = mainImg.src;
            if (typeof dialog.showModal === "function") dialog.showModal();
            else dialog.setAttribute?.("open", "");
        });

        closeBtn?.addEventListener("click", closeDialog);
        prevBtn?.addEventListener("click", () => renderSlide(state.index - 1));
        nextBtn?.addEventListener("click", () => renderSlide(state.index + 1));
        zoomBtn?.addEventListener("click", () => setZoom(!state.zoomed));
        dialog.addEventListener?.("keydown", (ev) => {
            if (ev.key === "ArrowLeft") {
                ev.preventDefault?.();
                renderSlide(state.index - 1);
            } else if (ev.key === "ArrowRight") {
                ev.preventDefault?.();
                renderSlide(state.index + 1);
            } else if (ev.key === "Escape") {
                closeDialog();
            }
        });
        dialog.addEventListener?.("click", (ev) => {
            if (ev.target === dialog) closeDialog();
        });
        bindHorizontalSwipe(
            doc.getElementById("pdp-lightbox-stage"),
            () => { if (!state.zoomed) renderSlide(state.index - 1); },
            () => { if (!state.zoomed) renderSlide(state.index + 1); }
        );
    }

    /** Submits Back-in-Stock email notification after strict client-side email validation. */
    async function submitStockAlert() {
        const box = doc.querySelector("[data-stock-alert-box]");
        const emailInput = doc.getElementById("pdp-stock-alert-email");
        const feedback = doc.getElementById("pdp-stock-alert-feedback");
        if (!box || !emailInput || !feedback) return false;

        const email = emailInput.value.trim();
        if (!isValidEmail(email)) {
            emailInput.setAttribute?.("aria-invalid", "true");
            feedback.classList.remove("d-none");
            feedback.classList.remove?.("text-success");
            feedback.classList.add?.("text-danger");
            feedback.textContent = box.getAttribute?.("data-invalid-email-msg")
                || "Please enter a valid email address.";
            emailInput.focus?.();
            return false;
        }
        emailInput.setAttribute?.("aria-invalid", "false");
        const productId = Number.parseInt(box.getAttribute("data-stock-alert-box") || "0", 10);
        const checkedVar = doc.querySelector?.('input[name="variant_id"]:checked');
        const variantId = checkedVar ? (Number.parseInt(checkedVar.value, 10) || null) : null;
        const payload = variantId
            ? { product_id: productId, variant_id: variantId, email }
            : { product_id: productId, email };
        const base = globalScope.AmmonlyUtils?.resolveBasePath?.() ?? doc?.body?.dataset?.basePath ?? "/cms";
        const res = await globalScope.AmmonlyApiClient.raw(`${base}/stock-alert`, {
            method: "POST",
            headers: { "X-CSRF-Token": readCsrf() },
            body: payload,
        });
        const json = await res.json();
        feedback.classList.remove("d-none");
        feedback.classList.toggle?.("text-success", Boolean(res.ok));
        feedback.classList.toggle?.("text-danger", !res.ok);
        const fallbackMsg = res.ok ? (box.getAttribute?.("data-saved-msg") || "Saved.") : "Error.";
        feedback.textContent = json?.data?.message
            || globalScope.AmmonlyApiClient.extractError(json, fallbackMsg);
        return Boolean(res.ok);
    }

    function initCpqUploads() {
        doc.querySelectorAll("[data-cpq-file-input]").forEach((fileInput) => {
            fileInput.addEventListener("change", async () => {
                const code = fileInput.getAttribute("data-cpq-file-input");
                const file = fileInput.files?.[0];
                if (!code || !file) return;
                const fd = new globalScope.FormData();
                fd.append("cpq_file", file);
                const base = globalScope.AmmonlyUtils?.resolveBasePath?.() ?? doc?.body?.dataset?.basePath ?? "/cms";
                const res = await globalScope.AmmonlyApiClient.raw(`${base}/cpq/upload`, {
                    method: "POST",
                    headers: { "X-CSRF-Token": readCsrf() },
                    body: fd,
                });
                const json = await res.json();
                const hashEl = doc.getElementById(`cpq-hash-${code}`);
                const statusEl = doc.getElementById(`cpq-status-${code}`);
                if (statusEl) {
                    statusEl.classList.remove("d-none");
                    statusEl.textContent = res.ok
                        ? json?.data?.filename || "Uploaded"
                        : globalScope.AmmonlyApiClient.extractError(json, "Upload rejected");
                }
                if (res.ok && hashEl && json?.data?.download_hash) {
                    hashEl.value = json.data.download_hash;
                }
            });
        });
    }

    doc.addEventListener("DOMContentLoaded", () => {
        initGalleryStage();
        initNativeLightbox();
        initCpqUploads();
        doc.getElementById("pdp-stock-alert-btn")?.addEventListener("click", submitStockAlert);
    });

    globalScope.AmmonlyShopPdpExtras = {
        initGalleryStage,
        initNativeLightbox,
        submitStockAlert,
        initCpqUploads,
        syncVariantImage,
        isValidEmail,
    };
})(globalThis);
