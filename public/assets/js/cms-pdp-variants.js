/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * PDP v2 Per-Axis Variant Matrix Controller:
 * - Interactive color/image swatches & spec chip selectors
 * - Marks unavailable cross-axis combinations
 * - Swaps main gallery image, sticky thumbnail, SKU, gross/regular/net/Omnibus prices, and stock badge
 */
(function initShopPdpVariants(globalScope) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const doc = globalScope.document;
    if (!doc) return;

    function resolveCurrency(priceDisplay) {
        const raw = (priceDisplay?.dataset?.currency || doc.body?.dataset?.activeCurrency
            || doc.body?.dataset?.baseCurrency || "").trim().toUpperCase();
        return /^[A-Z]{3}$/.test(raw) ? raw : "";
    }

    function formatMoney(amount, currency) {
        const fixed = Number(amount).toFixed(2);
        const [intPart, decPart] = fixed.split(".");
        const suffix = currency ? " " + currency : "";
        return `${intPart.replace(/\B(?=(\d{3})+(?!\d))/g, " ")},${decPart}${suffix}`;
    }

    function parseVariantMatrix() {
        const el = doc.getElementById("pdp-variants-data");
        if (!el) return [];
        try {
            const parsed = JSON.parse(el.textContent || "[]");
            return Array.isArray(parsed) ? parsed : [];
        } catch (err) {
            globalScope.console?.debug?.("Invalid PDP variant matrix JSON", err);
            return [];
        }
    }

    function updateStockBadge(badgeEl, isAvail, lowStock, qty) {
        if (!badgeEl) return;
        const span = doc.createElement("span");
        const icon = doc.createElement("i");
        const txt = doc.createElement("span");
        icon.setAttribute("aria-hidden", "true");
        if (!isAvail) {
            span.className = "shop-badge shop-badge--neutral";
            icon.className = "bi bi-x-circle";
            txt.textContent = badgeEl.dataset.lblUnavail || "Unavailable";
        } else if (lowStock && qty > 0) {
            span.className = "shop-badge shop-badge--low-stock";
            icon.className = "bi bi-exclamation-triangle";
            txt.textContent = (badgeEl.dataset.lblLow || "Only __COUNT__ left")
                .replace("__COUNT__", String(qty));
        } else {
            span.className = "shop-badge shop-badge--featured";
            icon.className = "bi bi-check2-circle";
            txt.textContent = badgeEl.dataset.lblAvail || "Available";
        }
        span.appendChild(icon);
        span.appendChild(txt);
        clearDomNode(badgeEl);
        badgeEl.appendChild(span);
    }

    function parseNumericAttr(raw) {
        return Number.parseFloat(String(raw || "").replace(/\s/g, "").replace(",", "."));
    }

    function applyVariantCorePrices(gross, net, curr, els) {
        if (!Number.isNaN(gross)) {
            const fmtGross = formatMoney(gross, curr);
            if (els.price) {
                els.price.textContent = fmtGross;
                els.price.dataset.priceGross = String(gross);
                if (!Number.isNaN(net)) els.price.dataset.priceNet = String(net);
            }
            if (els.mobilePrice) {
                els.mobilePrice.textContent = fmtGross;
                els.mobilePrice.dataset.priceGross = String(gross);
                if (!Number.isNaN(net)) els.mobilePrice.dataset.priceNet = String(net);
            }
        }
        if (!Number.isNaN(net) && els.netPrice) {
            els.netPrice.textContent = formatMoney(net, curr);
            els.netPrice.dataset.priceNetSub = String(net);
            if (!Number.isNaN(gross)) els.netPrice.dataset.priceGrossSub = String(gross);
        }
        globalScope.AmmonlyShopB2bSwitcher?.refresh?.(doc);
    }

    function applyVariantDiscountAndOmnibus(variant, gross, curr, els) {
        if (els.regular && els.discount && els.priceRoot) {
            const hasDisc = Boolean(variant?.regular_gross && variant.regular_gross > gross);
            els.priceRoot.classList.toggle("shop-price--sale", hasDisc);
            els.regular.classList.toggle("d-none", !hasDisc);
            els.discount.classList.toggle("d-none", !hasDisc || !variant?.discount_pct);
            if (hasDisc) els.regular.textContent = formatMoney(variant.regular_gross, curr);
            if (hasDisc && variant?.discount_pct) els.discount.textContent = `-${variant.discount_pct}%`;
        }
        if (!els.omnibus) return;
        const hasOmni = Boolean(variant?.omnibus_gross && variant.omnibus_gross > 0);
        els.omnibus.classList.toggle("d-none", !hasOmni);
        if (hasOmni) {
            const tpl = els.omnibus.dataset.omnibusTpl || "__PRICE__";
            els.omnibus.textContent = tpl.replace("__PRICE__", formatMoney(variant.omnibus_gross, curr));
        }
    }

    function decodeOnce(val) {
        try { return decodeURI(val); } catch { return val; }
    }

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

    function applyVariantMediaAndPrices(variant, input, els) {
        const curr = resolveCurrency(els.price);
        const gross = variant ? variant.price_gross : parseNumericAttr(input.dataset.variantPrice);
        const net = variant ? variant.price_net : parseNumericAttr(input.dataset.variantNetPrice);
        const sku = variant?.sku || input.dataset.variantSku || "";
        const safeImgUrl = sanitizeMediaUrl(variant?.thumbnail_url || input.dataset.variantImage || "");

        if (sku && els.sku) els.sku.textContent = sku;
        applyVariantCorePrices(gross, net, curr, els);
        applyVariantDiscountAndOmnibus(variant, gross, curr, els);
        if (!safeImgUrl) return;
        if (els.stickyThumb) els.stickyThumb.src = safeImgUrl;
        if (typeof globalScope.AmmonlyShopPdpExtras?.syncVariantImage === "function") {
            globalScope.AmmonlyShopPdpExtras.syncVariantImage(safeImgUrl);
        } else if (els.mainImg) {
            els.mainImg.src = safeImgUrl;
        }
    }

    /** Initializes per-axis swatches/chips and radio fallback variant syncing. */
    function initVariantSelection() {
        const radios = Array.from(doc.querySelectorAll('input[name="variant_id"]'));
        if (radios.length === 0) return;
        const matrix = parseVariantMatrix();
        const byId = new Map(matrix.map((v) => [String(v.id), v]));
        const els = {
            sku: doc.getElementById("product-sku-display"),
            priceRoot: doc.getElementById("pdp-price-root"),
            price: doc.getElementById("product-price-gross-display"),
            netPrice: doc.getElementById("product-price-net-display"),
            regular: doc.getElementById("pdp-regular-price-display"),
            discount: doc.getElementById("pdp-discount-badge"),
            omnibus: doc.getElementById("pdp-omnibus-price"),
            mobilePrice: doc.getElementById("mobile-price-display"),
            stickyThumb: doc.getElementById("pdp-sticky-thumb"),
            stickyVar: doc.getElementById("pdp-sticky-variant"),
            stickySubmit: doc.getElementById("pdp-sticky-submit-btn"),
            mainImg: doc.getElementById("main-product-image"),
            submit: doc.getElementById("pdp-add-submit-btn"),
            notify: doc.getElementById("notify-available"),
            stockBadge: doc.getElementById("pdp-stock-badge"),
            unavailMsg: doc.getElementById("pdp-variant-unavailable-msg"),
        };
        const axisButtons = Array.from(doc.querySelectorAll("[data-variant-axis][data-variant-value]"));

        const syncAxisButtons = (selectedAttrs) => {
            axisButtons.forEach((btn) => {
                const axis = btn.dataset.variantAxis || "";
                const val = btn.dataset.variantValue || "";
                const isSelected = selectedAttrs[axis] === val;
                const probe = { ...selectedAttrs, [axis]: val };
                const hasAvailMatch = matrix.length === 0 || matrix.some(
                    (v) => v.available && Object.entries(probe).every(([k, pv]) => !pv || v.attributes?.[k] === pv)
                );
                btn.setAttribute("aria-checked", isSelected ? "true" : "false");
                btn.classList.toggle(btn.classList.contains("shop-swatch") ? "is-selected" : "is-active", isSelected);
                btn.classList.toggle("is-unavailable", !hasAvailMatch);
                btn.setAttribute("aria-disabled", hasAvailMatch ? "false" : "true");
            });
            Object.entries(selectedAttrs).forEach(([axis, val]) => {
                const esc = axis.replaceAll('"', '\\"');
                const lbl = doc.querySelector(`[data-axis-selected-label="${esc}"]`);
                if (lbl && val) lbl.textContent = val;
            });
        };

        const syncVariantUi = (input, pushUrl) => {
            if (!input) return;
            const variant = byId.get(String(input.value)) || null;
            const isAvail = variant ? Boolean(variant.available) : input.dataset.variantAvailable !== "0";
            applyVariantMediaAndPrices(variant, input, els);
            updateStockBadge(
                els.stockBadge,
                isAvail,
                Boolean(variant?.low_stock),
                Number(variant?.stock_quantity || 0)
            );
            if (els.submit) els.submit.disabled = !isAvail;
            if (els.stickySubmit) els.stickySubmit.disabled = !isAvail;
            if (els.stickyVar) els.stickyVar.textContent = variant?.name || input.dataset.variantName || "";
            els.notify?.classList?.toggle("d-none", isAvail);
            els.unavailMsg?.classList?.toggle("d-none", isAvail);
            if (variant?.attributes && axisButtons.length > 0) syncAxisButtons(variant.attributes);
            if (pushUrl && globalScope.history?.replaceState && globalScope.location) {
                const url = new globalScope.URL(globalScope.location.href);
                url.searchParams.set("variant", input.value);
                globalScope.history.replaceState(null, "", url.toString());
            }
        };

        axisButtons.forEach((btn) => btn.addEventListener("click", () => {
            const axis = btn.dataset.variantAxis || "";
            const val = btn.dataset.variantValue || "";
            const checked = doc.querySelector('input[name="variant_id"]:checked');
            const current = byId.get(String(checked?.value || ""));
            const nextAttrs = { ...current?.attributes, [axis]: val };
            const match = matrix.find(
                (v) => Object.entries(nextAttrs).every(([k, pv]) => v.attributes?.[k] === pv)
            )
                || matrix.find((v) => v.available && v.attributes?.[axis] === val)
                || matrix.find((v) => v.attributes?.[axis] === val);
            if (!match) {
                els.unavailMsg?.classList?.remove("d-none");
                return;
            }
            const targetRadio = radios.find((r) => String(r.value) === String(match.id));
            if (targetRadio) {
                targetRadio.checked = true;
                syncVariantUi(targetRadio, true);
            }
        }));

        radios.forEach((input) => {
            if (input.checked) syncVariantUi(input, false);
            input.addEventListener("change", () => syncVariantUi(input, true));
        });
    }

    doc.addEventListener("DOMContentLoaded", initVariantSelection);
    globalScope.AmmonlyShopPdpVariants = Object.freeze({ initVariantSelection, formatMoney });
})(globalThis);
