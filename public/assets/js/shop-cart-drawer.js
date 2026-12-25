/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Cart v2 & Mini-Cart Offcanvas controller:
 * - Single-surface add-to-cart feedback: opens `#shopMiniCartOffcanvas` on `cart-updated`;
 *   falls back to a toast in `#store-toast-container` ONLY if the drawer is absent or disabled
 * - 400ms debounced HTMX qty auto-update on `/shop/cart` (no separate "Update" click required)
 * - Locks `[data-checkout-cta]` during in-flight HTMX cart mutations (race-condition guard)
 * - Auto-dismisses 6-second Undo banners (`#shop-cart-undo-banner`, `#shop-cart-page-undo-banner`)
 * - Powers country + postal-code aware Shipping Cost Estimator on `/shop/cart`
 */
(function initShopCartDrawer(globalScope) {
    const doc = globalScope.document;
    if (!doc) {
        return;
    }

    const fallbackTimers = new WeakMap();

    function formatStoreAmount(amount, currency) {
        const safe = Number.isFinite(amount) && amount >= 0 ? amount : 0;
        const [intPart, decPart] = safe.toFixed(2).split(".");
        const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, " ");
        return grouped + "," + decPart + " " + currency;
    }

    function openMiniCartDrawer() {
        const drawer = doc.getElementById("shopMiniCartOffcanvas");
        if (!drawer || drawer.dataset?.drawerDisabled === "1") {
            return false;
        }
        const OffcanvasCtor = globalScope.bootstrap?.Offcanvas;
        if (OffcanvasCtor) {
            OffcanvasCtor.getOrCreateInstance(drawer).show();
            return true;
        }
        drawer.classList.add("show");
        return true;
    }

    function sanitizeCartPath(rawUrl, fallback = "/shop/cart") {
        const clean = String(rawUrl || "").trim();
        if (!clean.startsWith("/") || clean.startsWith("//") || clean.startsWith("/\\")) {
            return fallback;
        }
        try { return "/" + encodeURI(decodeURI(clean.slice(1))); } catch { return fallback; }
    }

    function showFallbackToast() {
        const container = doc.getElementById("store-toast-container");
        const meta = doc.getElementById("shop-cart-toast-meta");
        if (!container || !meta || typeof doc.createElement !== "function") {
            return false;
        }
        const action = meta.getAttribute("data-action") || "added";
        const msg = meta.getAttribute("data-message") || "";
        const sub = meta.getAttribute("data-subtitle") || "";
        const cartUrl = sanitizeCartPath(meta.getAttribute("data-cart-url"));
        const cartLabel = meta.getAttribute("data-cart-label") || "Cart";
        const closeLabel = meta.getAttribute("data-close-label") || "Close";
        if (!msg) {
            return false;
        }

        const toast = doc.createElement("div");
        toast.className = "store-toast alert alert-dismissible p-3 mb-2 fade show d-flex align-items-center rounded-3";
        toast.setAttribute("role", "status");

        const icon = doc.createElement("i");
        icon.className = action === "removed"
            ? "bi bi-trash3 text-warning fs-4 me-3"
            : "bi bi-bag-check-fill text-success fs-4 me-3";
        icon.setAttribute("aria-hidden", "true");

        const body = doc.createElement("div");
        body.className = "flex-grow-1 me-2";
        const titleEl = doc.createElement("div");
        titleEl.className = "fw-bold shop-text-heading small";
        titleEl.textContent = msg;
        const subEl = doc.createElement("div");
        subEl.className = "extra-small shop-text-muted";
        subEl.textContent = sub;
        body.appendChild(titleEl);
        if (sub) {
            body.appendChild(subEl);
        }

        const link = doc.createElement("a");
        link.href = cartUrl;
        link.className = "shop-btn shop-btn--primary shop-btn--sm me-2";
        link.textContent = cartLabel;

        const closeBtn = doc.createElement("button");
        closeBtn.type = "button";
        closeBtn.className = "btn-close";
        closeBtn.setAttribute("data-bs-dismiss", "alert");
        closeBtn.setAttribute("aria-label", closeLabel);
        closeBtn.setAttribute("title", closeLabel);
        closeBtn.addEventListener?.("click", () => toast.remove?.());

        toast.appendChild(icon);
        toast.appendChild(body);
        toast.appendChild(link);
        toast.appendChild(closeBtn);
        if (typeof container.prepend === "function") {
            container.prepend(toast);
        } else {
            container.appendChild?.(toast);
        }
        globalScope.setTimeout?.(() => toast.remove?.(), 5000);
        return true;
    }

    function handleCartUpdatedFeedback() {
        const opened = openMiniCartDrawer();
        if (!opened) {
            showFallbackToast();
        }
        armUndoBannerTimer();
    }

    function setCheckoutButtonsLocked(locked) {
        doc.querySelectorAll("[data-checkout-cta]").forEach((btn) => {
            if (locked) {
                btn.classList.add("disabled");
                btn.setAttribute("aria-disabled", "true");
            } else {
                btn.classList.remove("disabled");
                btn.removeAttribute("aria-disabled");
            }
        });
    }

    function armUndoBannerTimer() {
        ["shop-cart-undo-banner", "shop-cart-page-undo-banner"].forEach((id) => {
            const banner = doc.getElementById(id);
            if (!banner || banner.dataset?.undoArmed === "1") {
                return;
            }
            if (banner.dataset) {
                banner.dataset.undoArmed = "1";
            }
            globalScope.setTimeout?.(() => {
                banner.classList.add("d-none");
            }, 6000);
        });
    }

    function filterEstimatorMethodsByCountry(box) {
        const countrySel = box.querySelector("[data-ship-est-country]");
        const methodSel = box.querySelector("[data-ship-est-method]");
        if (!countrySel || !methodSel || !methodSel.options) {
            return;
        }
        const cc = String(countrySel.value || "").trim().toUpperCase();
        let firstEligibleIdx = -1;
        let currentEligible = true;
        Array.from(methodSel.options).forEach((opt, idx) => {
            const rawAllowed = opt.getAttribute?.("data-allowed-countries") || opt.dataset?.allowedCountries || "";
            let allowed = [];
            if (rawAllowed.startsWith("[")) {
                try {
                    const parsed = JSON.parse(rawAllowed);
                    allowed = Array.isArray(parsed) ? parsed : [];
                } catch {
                    allowed = [];
                }
            }
            const ok = allowed.length === 0 || cc === "" || allowed.includes(cc);
            opt.disabled = !ok;
            opt.hidden = !ok;
            if (ok && firstEligibleIdx === -1) {
                firstEligibleIdx = idx;
            }
            if (idx === methodSel.selectedIndex && !ok) {
                currentEligible = false;
            }
        });
        if (!currentEligible && firstEligibleIdx >= 0) {
            methodSel.selectedIndex = firstEligibleIdx;
        }
    }

    function formatEstimatorPostal(box) {
        const countrySel = box.querySelector("[data-ship-est-country]");
        const postalEl = box.querySelector("[data-ship-est-postal]");
        if (!postalEl) {
            return;
        }
        const cc = String(countrySel?.value || "").trim().toUpperCase();
        if (cc === "PL") {
            const digits = String(postalEl.value || "").replace(/\D/g, "");
            postalEl.value = digits.length > 2 ? digits.slice(0, 2) + "-" + digits.slice(2, 5) : digits;
        } else {
            postalEl.value = String(postalEl.value || "").replace(/[^A-Za-z0-9 \-]/g, "").slice(0, 10);
        }
    }

    function updateShippingEstimator() {
        const box = doc.querySelector("[data-shipping-estimator]");
        const sel = box?.querySelector("[data-ship-est-method]");
        const out = box?.querySelector("[data-ship-est-output]");
        if (!box || !sel || !out) {
            return;
        }
        filterEstimatorMethodsByCountry(box);
        const rawCurr = String(box.getAttribute?.("data-currency") || "").trim().toUpperCase();
        const bodyCurr = String(doc.body?.dataset?.activeCurrency || doc.body?.dataset?.baseCurrency || "")
            .trim().toUpperCase();
        let curr = "EUR";
        if (/^[A-Z]{3}$/.test(rawCurr)) {
            curr = rawCurr;
        } else if (/^[A-Z]{3}$/.test(bodyCurr)) {
            curr = bodyCurr;
        }
        const gross = Number.parseFloat(box.getAttribute("data-cart-gross") || "0");
        const freeMin = Number.parseFloat(box.getAttribute("data-free-threshold") || "0");
        const opt = sel.options?.[sel.selectedIndex ?? 0];
        const freeEligible = (opt?.getAttribute?.("data-free-eligible") ?? opt?.dataset?.freeEligible ?? "1") !== "0";
        if (freeEligible && freeMin > 0 && gross >= freeMin) {
            out.textContent = formatStoreAmount(0, curr);
            return;
        }
        const rawRate = opt?.getAttribute?.("data-rate") ?? opt?.dataset?.rate ?? sel.dataset?.rate ?? "0";
        const rate = Number.parseFloat(String(rawRate));
        out.textContent = formatStoreAmount(rate, curr);
    }

    function dispatchCartQtyCommit(form) {
        if (!form) {
            return;
        }
        if (globalScope.htmx && typeof form.dispatchEvent === "function" && typeof globalScope.Event === "function") {
            form.dispatchEvent(new globalScope.Event("shop-qty-commit", { bubbles: false }));
            return;
        }
        const prev = fallbackTimers.get(form);
        if (prev) {
            globalScope.clearTimeout?.(prev);
        }
        const timerId = globalScope.setTimeout?.(() => {
            if (typeof form.requestSubmit === "function") {
                form.requestSubmit();
            } else {
                form.submit?.();
            }
        }, 400);
        if (timerId !== undefined) {
            fallbackTimers.set(form, timerId);
        }
    }

    function bindCartPageQtySteppers(root) {
        const scope = root || doc;
        scope.querySelectorAll("[data-cart-qty-form]").forEach((form) => {
            if (form.dataset?.qtyBound === "1") {
                return;
            }
            if (form.dataset) {
                form.dataset.qtyBound = "1";
            }
            const input = form.querySelector("[data-cart-qty-input]");
            if (!input) {
                return;
            }
            form.querySelectorAll("[data-cart-qty-step]").forEach((btn) => {
                btn.addEventListener("click", () => {
                    const delta = Number.parseInt(btn.getAttribute("data-cart-qty-step") || "0", 10) || 0;
                    const cur = Number.parseInt(input.value || "1", 10);
                    const min = Number.parseInt(input.getAttribute("min") || "0", 10);
                    const max = Number.parseInt(input.getAttribute("max") || "99", 10);
                    const next = Math.max(min, Math.min(max, (Number.isFinite(cur) ? cur : 1) + delta));
                    if (String(next) !== String(input.value)) {
                        input.value = String(next);
                        dispatchCartQtyCommit(form);
                    }
                });
            });
            input.addEventListener("input", () => {
                const parsed = Number.parseInt(input.value || "", 10);
                if (Number.isFinite(parsed) && parsed >= 0) {
                    dispatchCartQtyCommit(form);
                }
            });
        });
    }

    function bindShippingEstimatorControls(root) {
        const scope = root || doc;
        const box = scope.querySelector?.("[data-shipping-estimator]")
            || doc.querySelector("[data-shipping-estimator]");
        if (!box || box.dataset?.estBound === "1") {
            updateShippingEstimator();
            return;
        }
        if (box.dataset) {
            box.dataset.estBound = "1";
        }
        box.querySelector("[data-ship-est-method]")?.addEventListener("change", updateShippingEstimator);
        box.querySelector("[data-ship-est-country]")?.addEventListener("change", () => {
            formatEstimatorPostal(box);
            updateShippingEstimator();
        });
        box.querySelector("[data-ship-est-postal]")?.addEventListener("input", () => {
            formatEstimatorPostal(box);
        });
        updateShippingEstimator();
    }

    function bindCopyClipButtons(root) {
        const scope = root || doc;
        scope.querySelectorAll("[data-copy-clip]").forEach((btn) => {
            if (btn.dataset?.copyBound === "1") {
                return;
            }
            if (btn.dataset) {
                btn.dataset.copyBound = "1";
            }
            btn.addEventListener("click", async () => {
                const text = btn.getAttribute("data-copy-clip") || "";
                if (!text) {
                    return;
                }
                const copier = globalScope.AmmonlyUtils?.copyToClip
                    || globalScope.AmmonlyUtils?.copyToClipboard;
                let ok = false;
                if (typeof copier === "function") {
                    try {
                        const res = await copier(text);
                        ok = res !== false;
                    } catch {
                        ok = false;
                    }
                } else if (globalScope.navigator?.clipboard?.writeText) {
                    try {
                        await globalScope.navigator.clipboard.writeText(text);
                        ok = true;
                    } catch {
                        ok = false;
                    }
                }
                if (ok) {
                    const labelEl = btn.querySelector("[data-copy-label]") || btn;
                    const orig = labelEl.textContent || "";
                    const copiedText = btn.getAttribute("data-copied-label") || "Copied!";
                    labelEl.textContent = copiedText;
                    btn.classList?.add("is-copied");
                    globalScope.setTimeout?.(() => {
                        labelEl.textContent = orig;
                        btn.classList?.remove("is-copied");
                    }, 2200);
                }
            });
        });
    }

    doc.body?.addEventListener("cart-updated", handleCartUpdatedFeedback);
    doc.body?.addEventListener("cart-page-updated", () => {
        bindCartPageQtySteppers(doc);
        bindShippingEstimatorControls(doc);
        armUndoBannerTimer();
    });
    doc.body?.addEventListener("htmx:beforeRequest", (ev) => {
        const path = ev.detail?.requestConfig?.path || "";
        if (path.includes("/shop/cart/")) {
            setCheckoutButtonsLocked(true);
        }
    });
    doc.body?.addEventListener("htmx:afterRequest", () => {
        setCheckoutButtonsLocked(false);
        armUndoBannerTimer();
    });
    doc.body?.addEventListener("htmx:afterSwap", (ev) => {
        const target = ev.detail?.target || doc;
        bindCartPageQtySteppers(target);
        bindShippingEstimatorControls(target);
        bindCopyClipButtons(target);
        armUndoBannerTimer();
    });

    doc.addEventListener("DOMContentLoaded", () => {
        bindCartPageQtySteppers(doc);
        bindShippingEstimatorControls(doc);
        bindCopyClipButtons(doc);
        armUndoBannerTimer();
    });

    globalScope.AmmonlyShopCartDrawer = {
        openMiniCartDrawer,
        showFallbackToast,
        handleCartUpdatedFeedback,
        setCheckoutButtonsLocked,
        updateShippingEstimator,
        bindCartPageQtySteppers,
        dispatchCartQtyCommit,
        bindCopyClipButtons,
    };
})(globalThis);
