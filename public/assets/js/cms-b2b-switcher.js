/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Corporate B2B Header Switcher & Shareable Cart Helpers:
 * - Net / Gross price display mode (`[data-shop-price-mode-toggle]`)
 * - Multi-Currency live rate converter (`[data-shop-currency-select]`)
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
        const summaryCard = doc?.getElementById?.("checkout-summary-card");
        const checkoutCurr = String(summaryCard?.dataset?.currency || "").trim().toUpperCase();
        if (/^[A-Z]{3}$/.test(checkoutCurr)) {
            return checkoutCurr;
        }
        const raw = String(doc?.body?.dataset?.baseCurrency || "").trim().toUpperCase();
        return /^[A-Z]{3}$/.test(raw) ? raw : "EUR";
    }

    function formatPriceAmount(amount) {
        const fixed = amount.toFixed(2);
        const [intPart, decPart] = fixed.split(".");
        const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, " ");
        return grouped + "," + decPart;
    }

    function syncHeroControls(doc, cleanMode) {
        const isGross = cleanMode === "gross";
        doc.querySelectorAll("[data-hero-tax-toggle]").forEach(function syncToggle(toggle) {
            toggle.setAttribute("aria-checked", isGross ? "true" : "false");
            toggle.querySelectorAll(".tax-option").forEach(function syncOpt(opt) {
                opt.classList?.toggle("active", opt.dataset?.mode === cleanMode);
            });
        });
        doc.querySelectorAll("[data-hero-price]").forEach(function syncHeroPrice(el) {
            if (el.dataset?.priceGross !== undefined) {
                return;
            }
            const nextTxt = isGross ? el.dataset?.gross : el.dataset?.net;
            if (nextTxt) {
                el.textContent = nextTxt;
            }
        });
        doc.querySelectorAll("[data-hero-tax-label]").forEach(function syncHeroLbl(lbl) {
            const nextLbl = isGross ? lbl.dataset?.grossLabel : lbl.dataset?.netLabel;
            if (nextLbl) {
                lbl.textContent = nextLbl;
            }
        });
    }

    function syncModeButtonsAndTags(doc, cleanMode) {
        const isNet = cleanMode === "net";
        doc.querySelectorAll("[data-shop-price-mode-toggle]").forEach(function updateBtn(btn) {
            btn.setAttribute("aria-pressed", isNet ? "true" : "false");
            const badge = btn.querySelector("[data-price-mode-label]");
            if (!badge) {
                return;
            }
            const fallbackGross = translateShop("shop_b2b_gross_label", "GROSS").toUpperCase();
            const fallbackNet = translateShop("shop_b2b_net_label", "NET").toUpperCase();
            badge.textContent = isNet
                ? (badge.dataset?.netLabel || fallbackNet)
                : (badge.dataset?.grossLabel || fallbackGross);
        });
        doc.querySelectorAll("[data-price-mode-tag]").forEach(function updateTag(tag) {
            const nextTxt = isNet ? tag.dataset?.netLabel : tag.dataset?.grossLabel;
            if (nextTxt) {
                tag.textContent = nextTxt;
            }
        });
        syncHeroControls(doc, cleanMode);
    }

    function applyPriceDisplayMode(doc, mode, rate, currencyCode) {
        const cleanMode = mode === "net" ? "net" : "gross";
        const numRate = Number.parseFloat(String(rate || "1")) || 1;
        const safeRate = numRate > 0 ? numRate : 1;
        const baseCurr = resolveBaseCurrency(doc);
        const code = String(currencyCode || baseCurr).toUpperCase();

        if (doc.body) {
            doc.body.dataset.priceDisplay = cleanMode;
            doc.body.dataset.activeCurrency = code;
            doc.body.dataset.activeRate = String(safeRate);
        }
        syncModeButtonsAndTags(doc, cleanMode);

        doc.querySelectorAll("[data-price-gross]").forEach(function convertNode(el) {
            const useNet = cleanMode === "net" && el.dataset.priceNet !== undefined && el.dataset.priceNet !== "";
            const baseAmount = useNet
                ? Number.parseFloat(el.dataset.priceNet)
                : Number.parseFloat(el.dataset.priceGross || "0");
            if (!Number.isNaN(baseAmount)) {
                const converted = code === baseCurr ? baseAmount : (baseAmount / safeRate);
                el.textContent = formatPriceAmount(converted) + " " + code;
            }
        });

        doc.querySelectorAll("[data-price-net-sub]").forEach(function convertSubNode(el) {
            const useGrossSub = cleanMode === "net"
                && el.dataset.priceGrossSub !== undefined
                && el.dataset.priceGrossSub !== "";
            const rawSub = useGrossSub
                ? Number.parseFloat(el.dataset.priceGrossSub)
                : Number.parseFloat(el.dataset.priceNetSub || "0");
            if (Number.isNaN(rawSub)) {
                return;
            }
            const convertedSub = code === baseCurr ? rawSub : (rawSub / safeRate);
            if (el.dataset?.priceNoSuffix === "1") {
                el.textContent = formatPriceAmount(convertedSub) + " " + code;
                return;
            }
            const suffix = useGrossSub
                ? translateShop("shop_price_gross_suffix", "gross")
                : translateShop("shop_price_net_suffix", "net");
            el.textContent = formatPriceAmount(convertedSub) + " " + code + " " + suffix;
        });

        doc.querySelectorAll("[data-price-fixed]").forEach(function convertFixedNode(el) {
            const rawFixed = Number.parseFloat(el.dataset.priceFixed || "0");
            if (!Number.isNaN(rawFixed)) {
                const convertedFixed = code === baseCurr ? rawFixed : (rawFixed / safeRate);
                const prefix = el.dataset?.pricePrefix || "";
                el.textContent = prefix + formatPriceAmount(convertedFixed) + " " + code;
            }
        });
    }

    /** Translates a `shop` catalog key through `AmmonlyUtils.t()`. */
    function translateShop(key, fallback, params) {
        const resolver = root.AmmonlyUtils?.t;
        if (typeof resolver === "function") {
            return resolver("cms." + key, fallback, params || null);
        }
        let msg = fallback;
        Object.entries(params || {}).forEach(([name, val]) => {
            msg = msg.replaceAll("{" + name + "}", String(val));
        });
        return msg;
    }

    /** Collects matrix rows whose quantity input holds a positive integer. */
    function collectPositiveRows(matrixRoot) {
        return Array.from(matrixRoot.querySelectorAll("form[data-b2b-matrix-row]")).filter((form) => {
            const raw = String(form.querySelector("[data-b2b-bulk-qty]")?.value || "").trim();
            return (Number.parseInt(raw, 10) || 0) > 0;
        });
    }

    /** Submits every matrix row with quantity > 0 to the storefront cart add endpoint and reports results. */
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
        const base = root.AmmonlyUtils?.resolveBasePath?.() ?? doc?.body?.dataset?.basePath ?? "/cms";
        try {
            for (const form of rows) {
                try {
                    const targetAction = form.getAttribute("action") || `${base}/cart/add`;
                    const res = await root.AmmonlyApiClient.raw(targetAction, {
                        method: "POST",
                        headers: { "HX-Request": "true" },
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

    let activeState = { doc: null, mode: "gross", curr: "EUR", rate: 1, locked: false };

    function resolveTierPricePolicy(doc) {
        const ds = doc?.body?.dataset || {};
        const setting = String(ds.priceDisplaySetting || "").trim().toLowerCase();
        const defRaw = String(ds.priceDisplayDefault || "").trim().toLowerCase();
        const defaultMode = defRaw === "net" || setting === "net" || setting === "net_only" ? "net" : "gross";
        const locked = ds.priceDisplayLocked === "1" || setting === "gross_only" || setting === "net_only";
        return { defaultMode, locked };
    }

    function setPriceMode(nextMode) {
        if (activeState.locked) {
            return;
        }
        const clean = nextMode === "net" ? "net" : "gross";
        activeState.mode = clean;
        writePref(STORAGE_MODE_KEY, "ammonly_price_mode", clean);
        if (activeState.doc) {
            applyPriceDisplayMode(activeState.doc, activeState.mode, activeState.rate, activeState.curr);
        }
    }

    function refresh(targetDoc) {
        const d = targetDoc || activeState.doc;
        if (d) {
            applyPriceDisplayMode(d, activeState.mode, activeState.rate, activeState.curr);
        }
    }

    function bindB2bControls(doc) {
        if (!doc) {
            return;
        }
        const baseCurr = resolveBaseCurrency(doc);
        const isCheckoutPage = Boolean(doc.getElementById?.("checkout-summary-card"));
        const policy = resolveTierPricePolicy(doc);
        const storedMode = policy.locked ? policy.defaultMode : readPref(STORAGE_MODE_KEY, policy.defaultMode);
        activeState = {
            doc,
            mode: storedMode === "net" ? "net" : "gross",
            curr: isCheckoutPage ? baseCurr : readPref(STORAGE_CURR_KEY, baseCurr),
            rate: 1,
            locked: policy.locked,
        };
        activeState.rate = isCheckoutPage ? 1 : resolveSelectedRate(doc, activeState.curr);
        applyPriceDisplayMode(doc, activeState.mode, activeState.rate, activeState.curr);

        doc.addEventListener("click", function onB2bClick(ev) {
            const target = ev.target;
            if (!target?.closest) {
                return;
            }
            if (target.closest("[data-shop-price-mode-toggle]")) {
                ev.preventDefault();
                setPriceMode(activeState.mode === "net" ? "gross" : "net");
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
            const sel = ev.target?.matches?.("[data-shop-currency-select]") ? ev.target : null;
            if (!sel) {
                return;
            }
            activeState.curr = String(sel.value || baseCurr).toUpperCase();
            const opt = sel.options[sel.selectedIndex];
            activeState.rate = opt ? (Number.parseFloat(opt.dataset.rate || "1") || 1) : 1;
            doc.querySelectorAll("[data-shop-currency-select]").forEach((otherSel) => {
                if (otherSel !== sel) {
                    otherSel.value = activeState.curr;
                }
            });
            writePref(STORAGE_CURR_KEY, "ammonly_currency", activeState.curr);
            if (doc.getElementById?.("checkout-summary-card") && typeof root.location?.reload === "function") {
                root.location.reload();
                return;
            }
            applyPriceDisplayMode(doc, activeState.mode, activeState.rate, activeState.curr);
        });

        doc.addEventListener("htmx:afterSettle", function onHtmxSettle() {
            applyPriceDisplayMode(doc, activeState.mode, activeState.rate, activeState.curr);
        });
    }

    root.AmmonlyShopB2bSwitcher = {
        applyPriceDisplayMode: applyPriceDisplayMode,
        bindB2bControls: bindB2bControls,
        setPriceMode: setPriceMode,
        refresh: refresh,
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
