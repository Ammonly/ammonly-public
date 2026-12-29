/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Ammonly Tier 4 Storefront — Catalog v2 Interactive Controller:
 *  1. Product Card multi-image gallery cycling (touch dots, horizontal swipe & desktop preview)
 *  2. Client-side facet option search for long facet groups (>8 items)
 *  3. Dual-range price slider synced with min/max numeric inputs + HTMX submit
 *  4. Sticky Floating Compare Tray (live DOM sync, remove item, clear all)
 *  5. Compare page "Highlight differences only" toggle
 */
(function initShopCatalogV2(globalScope) {
    const doc = globalScope.document;
    if (!doc) {
        return;
    }

    const SWIPE_THRESHOLD_PX = 32;

    /**
     * Activates a slide index inside a `[data-card-gallery]` container and updates dot states.
     *
     * @param {Element} galleryEl Gallery root element.
     * @param {number} targetIndex Desired zero-based slide index (wrapped).
     * @returns {number} Active slide index.
     */
    function setGallerySlide(galleryEl, targetIndex) {
        const slides = Array.from(galleryEl?.querySelectorAll?.("[data-gallery-slide]") || []);
        if (slides.length === 0) {
            return 0;
        }
        const safeIdx = ((targetIndex % slides.length) + slides.length) % slides.length;
        slides.forEach((img, idx) => {
            const active = idx === safeIdx;
            img.classList?.toggle("is-active", active);
            img.classList?.toggle("d-none", !active);
        });
        const dots = Array.from(galleryEl.querySelectorAll?.("[data-gallery-dot]") || []);
        dots.forEach((dot, idx) => {
            const active = idx === safeIdx;
            dot.classList?.toggle("is-active", active);
            if (active) {
                dot.setAttribute?.("aria-current", "true");
            } else {
                dot.removeAttribute?.("aria-current");
            }
        });
        galleryEl.dataset && (galleryEl.dataset.activeSlide = String(safeIdx));
        return safeIdx;
    }

    /**
     * Filters `[data-facet-option]` elements within the closest `[data-facet-searchable]` container.
     *
     * @param {HTMLInputElement} inputEl Facet search input.
     * @returns {number} Number of matching visible options.
     */
    function filterFacetOptions(inputEl) {
        const group = inputEl?.closest?.("[data-facet-searchable]");
        if (!group) {
            return 0;
        }
        const needle = String(inputEl.value || "").trim().toLowerCase();
        const items = Array.from(group.querySelectorAll?.("[data-facet-option]") || []);
        let visibleCount = 0;
        items.forEach((item) => {
            const haystack = String(item.getAttribute("data-facet-option") || item.textContent || "").toLowerCase();
            const matches = needle === "" || haystack.includes(needle);
            item.hidden = !matches;
            item.classList?.toggle("d-none", !matches);
            if (matches) {
                visibleCount++;
            }
        });
        const emptyEl = group.querySelector?.("[data-facet-no-matches]");
        if (emptyEl) {
            emptyEl.classList?.toggle("d-none", visibleCount > 0);
        }
        return visibleCount;
    }

    function clampNumber(val, lo, hi, fallback) {
        return Number.isFinite(val) ? Math.max(lo, Math.min(hi, val)) : fallback;
    }

    function computeRangeFromInputs(bounds, controls) {
        const rawMin = controls.minInput?.value ? Number.parseFloat(controls.minInput.value) : bounds.min;
        const rawMax = controls.maxInput?.value ? Number.parseFloat(controls.maxInput.value) : bounds.max;
        const curMin = clampNumber(rawMin, bounds.min, bounds.max, bounds.min);
        const curMax = clampNumber(rawMax, curMin, bounds.max, bounds.max);
        if (controls.minSlider) controls.minSlider.value = String(Math.round(curMin));
        if (controls.maxSlider) controls.maxSlider.value = String(Math.round(curMax));
        return { min: curMin, max: curMax };
    }

    function computeRangeFromSliders(bounds, controls) {
        let curMin = Number.parseFloat(controls.minSlider?.value ?? String(bounds.min));
        const curMax = Number.parseFloat(controls.maxSlider?.value ?? String(bounds.max));
        if (curMin > curMax) {
            curMin = curMax;
            if (controls.minSlider) controls.minSlider.value = String(curMin);
        }
        if (controls.minInput) controls.minInput.value = curMin > bounds.min ? String(curMin) : "";
        if (controls.maxInput) controls.maxInput.value = curMax < bounds.max ? String(curMax) : "";
        return { min: curMin, max: curMax };
    }

    /**
     * Synchronizes dual-range price sliders with numeric min/max inputs and CSS fill bounds.
     *
     * @param {Element} wrapperEl Facet body containing `[data-price-range]`.
     * @param {"slider"|"input"} source Which control initiated the update.
     * @returns {{ min: number, max: number }}
     */
    function syncPriceRange(wrapperEl, source = "slider") {
        const rangeBox = wrapperEl?.querySelector?.("[data-price-range]") || wrapperEl;
        if (!rangeBox) return { min: 0, max: 0 };
        const minB = Number.parseFloat(rangeBox.getAttribute("data-range-min") || "0") || 0;
        const rawMax = Number.parseFloat(rangeBox.getAttribute("data-range-max") || "10000") || 10000;
        const bounds = { min: minB, max: rawMax > minB ? rawMax : minB + 100 };
        const controls = {
            minSlider: rangeBox.querySelector?.("[data-price-range-min]"),
            maxSlider: rangeBox.querySelector?.("[data-price-range-max]"),
            minInput: wrapperEl.querySelector?.("[data-price-input-min]"),
            maxInput: wrapperEl.querySelector?.("[data-price-input-max]"),
        };
        const current = source === "input"
            ? computeRangeFromInputs(bounds, controls) : computeRangeFromSliders(bounds, controls);
        const span = bounds.max - bounds.min;
        const startPct = span > 0 ? ((current.min - bounds.min) / span) * 100 : 0;
        const endPct = span > 0 ? ((current.max - bounds.min) / span) * 100 : 100;
        rangeBox.style?.setProperty("--range-start", `${clampNumber(startPct, 0, 100, 0).toFixed(2)}%`);
        rangeBox.style?.setProperty("--range-end", `${clampNumber(endPct, 0, 100, 100).toFixed(2)}%`);
        return current;
    }

    function submitFacetForm(el) {
        const form = el?.closest?.("form[data-shop-facet-form]");
        if (!form) return;
        if (typeof globalScope.htmx?.trigger === "function") {
            globalScope.htmx.trigger(form, "submit");
        } else if (typeof form.requestSubmit === "function") {
            form.requestSubmit();
        } else {
            form.submit?.();
        }
    }

    function buildCompareTrayChip(item, removeTpl) {
        const chip = doc.createElement("div");
        chip.className = "shop-compare-tray__chip";
        chip.setAttribute("data-compare-tray-item", String(item.id));
        const img = doc.createElement("img");
        img.className = "shop-compare-tray__thumb";
        img.width = 36;
        img.height = 36;
        img.alt = String(item.name || "");
        img.src = sanitizeLocalUrl(item.image, "/assets/images/cms/placeholder-product.webp");
        const nameSpan = doc.createElement("span");
        nameSpan.className = "shop-compare-tray__name";
        nameSpan.textContent = String(item.name || "");
        const rmBtn = doc.createElement("button");
        rmBtn.type = "button";
        rmBtn.className = "shop-compare-tray__remove";
        rmBtn.setAttribute("data-compare-tray-remove", String(item.id));
        rmBtn.setAttribute("aria-label", removeTpl.replace("__NAME__", String(item.name || "")));
        rmBtn.textContent = "\u00d7";
        chip.appendChild(img);
        chip.appendChild(nameSpan);
        chip.appendChild(rmBtn);
        return chip;
    }

    /**
     * Renders the floating Compare Tray using safe DOM element creation (zero innerHTML).
     *
     * @param {Element} trayEl Floating tray root `[data-compare-tray]`.
     * @param {object} state Compare state (`ids`, `items`, `compare_url`).
     */
    function renderCompareTray(trayEl, state) {
        if (!trayEl) return;
        const ids = Array.isArray(state?.ids) ? state.ids.map((v) => Number(v)).filter((n) => n > 0) : [];
        const items = Array.isArray(state?.items) ? state.items : [];
        const count = ids.length;
        trayEl.setAttribute("data-compare-ids", ids.join(","));
        trayEl.setAttribute("data-compare-items", JSON.stringify(items));
        trayEl.hidden = count === 0;
        trayEl.classList?.toggle("is-hidden", count === 0);

        const listEl = trayEl.querySelector?.("[data-compare-tray-list]");
        const removeTpl = trayEl.getAttribute("data-compare-remove-tpl") || "Remove __NAME__";
        if (listEl && typeof doc.createElement === "function") {
            listEl.replaceChildren?.(...items.map((item) => buildCompareTrayChip(item, removeTpl)));
        }
        const ctaEl = trayEl.querySelector?.("[data-compare-tray-cta]");
        if (ctaEl) {
            const tpl = trayEl.getAttribute("data-compare-cta-tpl") || "Compare (__COUNT__)";
            ctaEl.textContent = tpl.replace("__COUNT__", String(count));
        }
        const linkEl = trayEl.querySelector?.("[data-compare-tray-link]");
        if (linkEl) {
            const rawBase = trayEl.getAttribute("data-shop-base");
            const base = rawBase === "" ? "" : sanitizeLocalUrl(rawBase, resolveShopBase());
            const fallbackUrl = sanitizeLocalUrl(`${base}/compare`, "/compare");
            const url = state?.compare_url || (count > 0 ? `${base}/compare?ids=${ids.join(",")}` : `${base}/compare`);
            linkEl.setAttribute("href", sanitizeLocalUrl(url, fallbackUrl));
        }
    }

    function resolveShopBase() {
        const b = globalScope.AmmonlyUtils?.resolveBasePath?.();
        return typeof b === "string" ? b : (doc?.body?.dataset?.basePath ?? "/cms");
    }

    function sanitizeLocalUrl(raw, fallback = `${resolveShopBase()}/compare`) {
        const clean = String(raw || "").trim();
        if (!clean.startsWith("/") || clean.startsWith("//") || clean.startsWith("/\\")) {
            return fallback;
        }
        try { return "/" + encodeURI(decodeURI(clean.slice(1))); } catch { return fallback; }
    }

    /**
     * Marks differing vs identical specification rows on `compare.twig` and toggles visibility.
     *
     * @param {Element} tableRoot Container `[data-compare-table-root]`.
     * @param {boolean} diffOnly Whether to hide identical rows.
     * @returns {{ diffCount: number, totalCount: number }}
     */
    function applyCompareDiffFilter(tableRoot, diffOnly) {
        if (!tableRoot) {
            return { diffCount: 0, totalCount: 0 };
        }
        const rows = Array.from(tableRoot.querySelectorAll?.("tr[data-compare-row]") || []);
        let diffCount = 0;
        rows.forEach((row) => {
            const cells = Array.from(row.querySelectorAll?.("td") || []);
            const values = cells.map((td) =>
                String(td.getAttribute("data-compare-val") ?? td.textContent ?? "").trim().toLowerCase()
            );
            const unique = new Set(values);
            const hasDiff = unique.size > 1;
            if (hasDiff) {
                diffCount++;
            }
            row.classList?.toggle("is-diff", diffOnly && hasDiff);
            row.classList?.toggle("is-same", !hasDiff);
            row.hidden = Boolean(diffOnly && !hasDiff);
            row.classList?.toggle("d-none", Boolean(diffOnly && !hasDiff));
        });
        const emptyEl = tableRoot.querySelector?.("[data-compare-diff-empty]");
        if (emptyEl) {
            emptyEl.classList?.toggle("d-none", !(diffOnly && rows.length > 0 && diffCount === 0));
        }
        return { diffCount, totalCount: rows.length };
    }

    function postTrayRemove(trayEl, productId) {
        if (!globalScope.AmmonlyApiClient?.raw || typeof globalScope.FormData !== "function") {
            return;
        }
        const rawBase = trayEl.getAttribute("data-shop-base");
        const shopBase = rawBase !== null ? rawBase : resolveShopBase();
        const csrfToken = globalScope.AmmonlyApiClient.getCsrfToken?.() || "";
        const fd = new globalScope.FormData();
        fd.append("product_id", String(productId));
        if (csrfToken) {
            fd.append("_csrf", csrfToken);
        }
        globalScope.AmmonlyApiClient.raw(`${shopBase}/compare/toggle`, {
            method: "POST",
            accept: "application/json",
            body: fd,
        }).then((res) => (res?.ok ? res.json() : Promise.reject(new Error("Toggle failed"))))
            .then((data) => {
                if (data && Array.isArray(data.ids)) {
                    renderCompareTray(trayEl, data);
                    globalScope.AmmonlyShopFacetsSearch?.syncCompareButtons?.(data.ids);
                }
            }).catch((err) => {
                globalScope.console?.warn?.("Compare tray remove failed", err);
            });
    }

    let swipeStartX = 0;
    let swipeStartY = 0;
    let swipeGallery = null;

    function bindDelegatedEvents() {
        doc.addEventListener("click", (event) => {
            const dot = event.target?.closest?.("[data-gallery-dot]");
            if (dot) {
                event.preventDefault();
                const gallery = dot.closest("[data-card-gallery]");
                const idx = Number.parseInt(dot.getAttribute("data-gallery-dot") || "0", 10);
                setGallerySlide(gallery, idx);
                return;
            }
            const rmBtn = event.target?.closest?.("[data-compare-tray-remove]");
            if (rmBtn) {
                const tray = rmBtn.closest("[data-compare-tray]");
                const pid = Number.parseInt(rmBtn.getAttribute("data-compare-tray-remove") || "0", 10);
                if (tray && pid > 0) {
                    postTrayRemove(tray, pid);
                }
            }
        });

        doc.addEventListener("touchstart", (event) => {
            const gallery = event.target?.closest?.("[data-card-gallery]");
            const touch = event.touches?.[0];
            if (gallery && touch) {
                swipeGallery = gallery;
                swipeStartX = touch.clientX;
                swipeStartY = touch.clientY;
            }
        }, { passive: true });

        doc.addEventListener("touchend", (event) => {
            const touch = event.changedTouches?.[0];
            if (!swipeGallery || !touch) {
                swipeGallery = null;
                return;
            }
            const dx = touch.clientX - swipeStartX;
            const dy = touch.clientY - swipeStartY;
            if (Math.abs(dx) >= SWIPE_THRESHOLD_PX && Math.abs(dx) > Math.abs(dy)) {
                const cur = Number.parseInt(swipeGallery.dataset?.activeSlide || "0", 10) || 0;
                setGallerySlide(swipeGallery, dx < 0 ? cur + 1 : cur - 1);
            }
            swipeGallery = null;
        }, { passive: true });

        doc.addEventListener("input", (event) => {
            const target = event.target;
            if (target?.matches?.("[data-facet-search-input]")) {
                filterFacetOptions(target);
            } else if (target?.matches?.("[data-price-range-min], [data-price-range-max]")) {
                syncPriceRange(target.closest(".shop-facet-body") || target.parentElement, "slider");
            } else if (target?.matches?.("[data-price-input-min], [data-price-input-max]")) {
                syncPriceRange(target.closest(".shop-facet-body") || target.parentElement, "input");
            }
        });

        doc.addEventListener("change", (event) => {
            const target = event.target;
            if (target?.matches?.("[data-compare-diff-toggle]")) {
                const root = doc.querySelector("[data-compare-table-root]");
                applyCompareDiffFilter(root, Boolean(target.checked));
                return;
            }
            const priceSel = "[data-price-range-min], [data-price-range-max],"
                + " [data-price-input-min], [data-price-input-max]";
            if (target?.matches?.(priceSel)) {
                submitFacetForm(target);
            }
        });

        doc.addEventListener("shop:compare-updated", (event) => {
            const tray = doc.querySelector("[data-compare-tray]");
            if (tray && event?.detail) {
                renderCompareTray(tray, event.detail);
            }
        });
    }

    function initSliders(scope) {
        scope.querySelectorAll?.(".shop-facet-body")?.forEach((body) => {
            if (body.querySelector?.("[data-price-range]")) {
                syncPriceRange(body, "slider");
            }
        });
    }

    bindDelegatedEvents();
    initSliders(doc);
    doc.addEventListener("htmx:afterSwap", (e) => initSliders(e?.detail?.target || doc));

    globalScope.AmmonlyShopCatalogV2 = {
        setGallerySlide, filterFacetOptions, syncPriceRange, renderCompareTray, applyCompareDiffFilter,
    };
})(globalThis);
