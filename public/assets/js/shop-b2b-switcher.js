/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Corporate B2B Header Switcher & Shareable Cart Helpers:
 * - Net / Gross price display mode (`[data-shop-price-mode-toggle]`)
 * - NBP Multi-Currency (`PLN / EUR / USD`) live rate converter (`[data-shop-currency-select]`)
 * - Shareable Cart link copy helper (`[data-copy-share-link]`)
 */
(function initShopB2bSwitcher(root) {
    const STORAGE_MODE_KEY = "ammonly_shop_price_mode";
    const STORAGE_CURR_KEY = "ammonly_shop_currency";

    function readPref(key, fallback) {
        try {
            const val = root.localStorage ? root.localStorage.getItem(key) : null;
            return val || fallback;
        } catch (err) {
            if (root.console && typeof root.console.debug === "function") {
                root.console.debug("B2B storage read skipped:", err);
            }
            return fallback;
        }
    }

    function writePref(key, cookieName, value) {
        try {
            if (root.localStorage) {
                root.localStorage.setItem(key, value);
            }
        } catch (err) {
            if (root.console && typeof root.console.debug === "function") {
                root.console.debug("B2B storage write skipped:", err);
            }
        }
        if (root.document) {
            const secureAttr = root.location?.protocol === "https:" ? "; Secure" : "";
            root.document.cookie = cookieName + "=" + encodeURIComponent(value)
                + "; Path=/; Max-Age=2592000; SameSite=Lax" + secureAttr;
        }
    }

    function resolveBaseCurrency(doc) {
        const raw = String(doc?.body?.dataset?.baseCurrency || "").trim().toUpperCase();
        return /^[A-Z]{3}$/.test(raw) ? raw : "PLN";
    }

    function formatPriceAmount(amount) {
        const fixed = amount.toFixed(2);
        const [intPart, decPart] = fixed.split(".");
        const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, " ");
        return grouped + "," + decPart;
    }

    function clearLegacyPriceModePref() {
        try {
            root.localStorage?.removeItem?.(STORAGE_MODE_KEY);
        } catch (err) {
            root.console?.debug?.("B2B storage cleanup skipped:", err);
        }
    }

    function applyPriceDisplayMode(doc, _mode, rate, currencyCode) {
        const cleanMode = "gross";
        const numRate = Number.parseFloat(String(rate || "1")) || 1;
        const safeRate = numRate > 0 ? numRate : 1;
        const baseCurr = resolveBaseCurrency(doc);
        const code = String(currencyCode || baseCurr).toUpperCase();

        if (doc.body) {
            doc.body.dataset.priceDisplay = cleanMode;
            doc.body.dataset.activeCurrency = code;
        }

        doc.querySelectorAll("[data-price-gross]").forEach(function convertNode(el) {
            const baseAmount = Number.parseFloat(el.dataset.priceGross || "0");
            if (Number.isNaN(baseAmount)) {
                return;
            }
            const converted = code === baseCurr ? baseAmount : (baseAmount / safeRate);
            el.textContent = formatPriceAmount(converted) + " " + code;
        });

        doc.querySelectorAll("[data-price-net-sub]").forEach(function convertSubNode(el) {
            const rawSub = Number.parseFloat(el.dataset.priceNetSub || "0");
            if (Number.isNaN(rawSub)) {
                return;
            }
            const convertedSub = code === baseCurr ? rawSub : (rawSub / safeRate);
            if (el.dataset && el.dataset.priceNoSuffix === "1") {
                el.textContent = formatPriceAmount(convertedSub) + " " + code;
                return;
            }
            const suffix = translateShop("shop_price_net_suffix", "net");
            el.textContent = formatPriceAmount(convertedSub) + " " + code + " " + suffix;
        });
    }

    /**
     * Translates a `shop` catalog key through the shared `AmmonlyUtils.t()` dictionary.
     *
     * @param {string} key Catalog key without the `shop.` prefix.
     * @param {string} fallback English fallback used when no dictionary is loaded.
     * @param {Record<string, unknown>} [params] `{name}` placeholder values.
     * @returns {string} Localized message.
     */
    function translateShop(key, fallback, params) {
        const resolver = root.AmmonlyUtils?.t;
        if (typeof resolver === "function") {
            return resolver("shop." + key, fallback, params || null);
        }
        let msg = fallback;
        Object.entries(params || {}).forEach(([name, val]) => {
            msg = msg.replaceAll("{" + name + "}", String(val));
        });
        return msg;
    }

    /**
     * Collects matrix rows whose quantity input holds a positive integer.
     *
     * @param {ParentNode} matrixRoot `[data-b2b-matrix-root]` container.
     * @returns {HTMLFormElement[]} Row forms to submit.
     */
    function collectPositiveRows(matrixRoot) {
        return Array.from(matrixRoot.querySelectorAll("form[data-b2b-matrix-row]")).filter((form) => {
            const raw = String(form.querySelector("[data-b2b-bulk-qty]")?.value || "").trim();
            return (Number.parseInt(raw, 10) || 0) > 0;
        });
    }

    /**
     * Adds every matrix row with quantity > 0 to the cart (one `/shop/cart/add` POST per SKU, no batch API
     * exists) and reports added / failed rows instead of failing silently.
     *
     * @param {Document} doc Active document.
     * @param {HTMLElement} triggerBtn `[data-b2b-bulk-add-btn]` element.
     * @returns {Promise<number>} Number of rows added successfully.
     */
    async function submitB2bMatrixBulkAdd(doc, triggerBtn) {
        const matrixRoot = triggerBtn.closest("[data-b2b-matrix-root]") || doc;
        if (typeof root.fetch !== "function" || typeof root.FormData !== "function") {
            return 0;
        }
        const rows = collectPositiveRows(matrixRoot);
        if (rows.length === 0) {
            root.showToastNotification?.("info", translateShop(
                "b2b_bulk_empty_toast", "Enter a quantity greater than 0 for at least one product."
            ));
            return 0;
        }
        triggerBtn.disabled = true;
        triggerBtn.setAttribute?.("aria-busy", "true");
        let added = 0;
        let failed = 0;
        try {
            for (const form of rows) {
                try {
                    const res = await root.fetch(form.getAttribute("action") || "/shop/cart/add", {
                        method: "POST",
                        credentials: "same-origin",
                        headers: { "HX-Request": "true", "X-Requested-With": "XMLHttpRequest" },
                        body: new root.FormData(form),
                    });
                    if (res.ok) {
                        added += 1;
                    } else {
                        failed += 1;
                    }
                } catch (err) {
                    failed += 1;
                    root.console?.debug?.("B2B matrix row add failed:", err);
                }
            }
            if (added > 0) {
                doc.body?.dispatchEvent?.(new root.Event("cart-updated"));
                root.showToastNotification?.("success", translateShop(
                    "b2b_bulk_added_toast", "Added {count} product(s) to the cart.", { count: added }
                ));
            }
            if (failed > 0) {
                root.showToastNotification?.("warning", translateShop(
                    "b2b_bulk_failed_toast", "{count} product(s) could not be added to the cart.", { count: failed }
                ));
            }
        } finally {
            triggerBtn.disabled = false;
            triggerBtn.removeAttribute?.("aria-busy");
        }
        return added;
    }

    function resolveSelectedRate(doc, code) {
        const sel = doc.querySelector("[data-shop-currency-select]");
        if (!sel || !sel.options) {
            return 1;
        }
        for (let i = 0; i < sel.options.length; i += 1) {
            if (sel.options[i].value === code) {
                sel.selectedIndex = i;
                return Number.parseFloat(sel.options[i].dataset.rate || "1") || 1;
            }
        }
        return 1;
    }

    function copyShareLink(copyBtn) {
        if (!root.navigator?.clipboard) {
            return;
        }
        const path = copyBtn.getAttribute("data-copy-share-link") || "";
        const fullUrl = (root.location ? root.location.origin : "") + path;
        root.navigator.clipboard.writeText(fullUrl).catch((err) => {
            root.console?.debug?.("Clipboard copy failed:", err);
        });
        copyBtn.setAttribute("data-copied", "1");
    }

    function bindB2bControls(doc) {
        if (!doc) {
            return;
        }
        clearLegacyPriceModePref();
        const baseCurr = resolveBaseCurrency(doc);
        const currentMode = "gross";
        let currentCurr = readPref(STORAGE_CURR_KEY, baseCurr);
        let currentRate = resolveSelectedRate(doc, currentCurr);
        applyPriceDisplayMode(doc, currentMode, currentRate, currentCurr);

        doc.addEventListener("click", function onB2bClick(ev) {
            const target = ev.target;
            if (!target?.closest) {
                return;
            }
            const bulkBtn = target.closest("[data-b2b-bulk-add-btn]");
            if (bulkBtn) {
                ev.preventDefault();
                submitB2bMatrixBulkAdd(doc, bulkBtn);
                return;
            }
            const copyBtn = target.closest("[data-copy-share-link]");
            if (copyBtn) {
                copyShareLink(copyBtn);
            }
        });

        doc.addEventListener("change", function onCurrChange(ev) {
            const sel = ev.target && ev.target.matches && ev.target.matches("[data-shop-currency-select]")
                ? ev.target
                : null;
            if (!sel) {
                return;
            }
            currentCurr = String(sel.value || baseCurr).toUpperCase();
            const opt = sel.options[sel.selectedIndex];
            currentRate = opt ? (Number.parseFloat(opt.dataset.rate || "1") || 1) : 1;
            writePref(STORAGE_CURR_KEY, "ammonly_currency", currentCurr);
            applyPriceDisplayMode(doc, currentMode, currentRate, currentCurr);
        });

        doc.addEventListener("htmx:afterSettle", function onHtmxSettle() {
            applyPriceDisplayMode(doc, currentMode, currentRate, currentCurr);
        });
    }

    root.AmmonlyShopB2bSwitcher = {
        applyPriceDisplayMode: applyPriceDisplayMode,
        bindB2bControls: bindB2bControls,
        submitB2bMatrixBulkAdd: submitB2bMatrixBulkAdd
    };

    if (root.document) {
        if (root.document.readyState === "loading") {
            root.document.addEventListener("DOMContentLoaded", function onReady() {
                bindB2bControls(root.document);
            });
        } else {
            bindB2bControls(root.document);
        }
    }
})(globalThis);
