/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * SmartSearch 2.0 keyboard combobox navigation (`ArrowDown`, `ArrowUp`, `Escape`),
 * HTMX facet `<details data-facet-group>` open-state preservation,
 * Compare toggle with cookie initialization & fetch-failure rollback,
 * and Quick-View modal skeleton injection.
 */
(function initShopFacetsAndSearch(globalScope) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const doc = globalScope.document;
    if (!doc) {
        return;
    }

    const openFacetGroups = new Set();

    function captureOpenFacetGroups() {
        openFacetGroups.clear();
        doc.querySelectorAll("details[data-facet-group][open]").forEach((el) => {
            const code = el.getAttribute("data-facet-group");
            if (code) {
                openFacetGroups.add(code);
            }
        });
    }

    function restoreOpenFacetGroups() {
        openFacetGroups.forEach((code) => {
            const target = doc.querySelector(`details[data-facet-group="${CSS.escape(code)}"]`);
            if (target) {
                target.setAttribute("open", "");
            }
        });
    }

    function handleSearchKeydown(event) {
        const panel = doc.querySelector(".shop-search-panel")
            || doc.querySelector("#shop-search-suggestions, .shop-search-dropdown");
        if (!panel) {
            return;
        }
        const options = Array.from(panel.querySelectorAll("[data-search-option], a.shop-search-item"));
        if (options.length === 0) {
            return;
        }
        const activeIdx = options.indexOf(doc.activeElement);
        if (event.key === "ArrowDown") {
            event.preventDefault();
            const nextIdx = activeIdx < options.length - 1 ? activeIdx + 1 : 0;
            options[nextIdx].focus();
        } else if (event.key === "ArrowUp") {
            event.preventDefault();
            const prevIdx = activeIdx > 0 ? activeIdx - 1 : options.length - 1;
            options[prevIdx].focus();
        } else if (event.key === "Escape") {
            clearDomNode(panel);
        }
    }

    function applyStyleConfigTokens() {
        const root = doc.documentElement;
        if (!root?.style) {
            return;
        }
        const activeTheme = String(root.getAttribute?.("data-theme") || root.dataset?.theme || "").toLowerCase();
        const activePreset = String(
            root.getAttribute?.("data-shop-preset") || root.dataset?.shopPreset || ""
        ).toLowerCase();
        if (activeTheme === "wcag" || activePreset === "wcag-aaa") {
            root.style.removeProperty?.("--shop-accent-azure");
            root.style.removeProperty?.("--shop-accent-indigo");
            return;
        }
        const primary = root.getAttribute("data-shop-color-primary") || "";
        const accent = root.getAttribute("data-shop-color-accent") || "";
        const fontFamily = root.getAttribute("data-shop-font-family") || "";
        const hexRe = /^#[0-9a-fA-F]{6}$/;
        if (hexRe.test(primary)) {
            root.style.setProperty("--shop-accent-azure", primary);
        }
        if (hexRe.test(accent)) {
            root.style.setProperty("--shop-accent-indigo", accent);
        }
        const safeFont = fontFamily && !["serif", "mono", "sans"].includes(fontFamily);
        if (safeFont && /^[a-zA-Z0-9 ,'"_-]{2,80}$/.test(fontFamily)) {
            root.style.setProperty("--shop-font-sans", fontFamily);
        }
    }

    /**
     * Parses distinct positive product IDs from `data-compare-ids` or `shop_compare_ids` cookie.
     *
     * @returns {number[]}
     */
    function readCompareIds() {
        const tray = doc.querySelector?.("[data-compare-tray]");
        let raw = tray?.getAttribute?.("data-compare-ids") || "";
        if (!raw && typeof doc.cookie === "string") {
            const match = doc.cookie.match(/(?:^|;\s*)shop_compare_ids=([^;]*)/);
            if (match) {
                try {
                    raw = decodeURIComponent(match[1]);
                } catch {
                    raw = match[1];
                }
            }
        }
        const seen = [];
        String(raw).split(",").forEach((part) => {
            const id = Number.parseInt(part.trim(), 10);
            if (id > 0 && !seen.includes(id)) {
                seen.push(id);
            }
        });
        return seen.slice(0, 4);
    }

    /**
     * Synchronizes active visual and ARIA pressed states across all compare toggle buttons.
     *
     * @param {number[]} ids Active comparison product IDs.
     */
    function syncCompareButtons(ids) {
        const activeSet = new Set(ids.map((n) => Number(n)));
        doc.querySelectorAll?.("[data-compare-btn]")?.forEach((btn) => {
            const pid = Number.parseInt(btn.getAttribute("data-compare-btn") || "0", 10);
            const active = pid > 0 && activeSet.has(pid);
            btn.classList?.toggle("is-active", active);
            btn.setAttribute?.("aria-pressed", active ? "true" : "false");
        });
    }

    function dispatchCompareUpdated(detail) {
        if (typeof globalScope.CustomEvent === "function") {
            doc.dispatchEvent?.(new globalScope.CustomEvent("shop:compare-updated", { detail }));
        }
    }

    function handleCompareToggleSubmit(event) {
        const form = event.target?.closest?.("form[data-shop-compare-form], form[action$='/compare/toggle']");
        if (!form || typeof globalScope.fetch !== "function" || typeof globalScope.FormData !== "function") {
            return;
        }
        event.preventDefault();
        const btn = form.querySelector("button[type='submit']");
        const wasActive = Boolean(btn?.classList?.contains("is-active"));
        const pid = Number.parseInt(form.getAttribute("data-product-id") || "0", 10);
        const setBtnState = (active) => {
            btn?.classList?.toggle("is-active", active);
            btn?.setAttribute?.("aria-pressed", active ? "true" : "false");
        };
        setBtnState(!wasActive);

        globalScope.fetch(form.getAttribute("action") || "/shop/compare/toggle", {
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            body: new globalScope.FormData(form),
        }).then((res) => {
            if (!res || res.ok === false) {
                throw new Error(`HTTP ${res?.status || 500}`);
            }
            return typeof res.json === "function" ? res.json().catch(() => null) : null;
        }).then((data) => {
            if (data && Array.isArray(data.ids)) {
                syncCompareButtons(data.ids);
                dispatchCompareUpdated(data);
            } else if (pid > 0) {
                const cur = readCompareIds();
                const next = cur.includes(pid) ? cur.filter((x) => x !== pid) : cur.concat([pid]).slice(-4);
                syncCompareButtons(next);
                dispatchCompareUpdated({ ids: next, count: next.length });
            }
            const label = btn?.getAttribute?.("title") || "Comparison updated";
            globalScope.showToastNotification?.("success", label);
        }).catch((err) => {
            setBtnState(wasActive);
            const errMsg = globalScope.AmmonlyUtils?.t?.(
                "shop.compare_toggle_error",
                "Could not update comparison. Please try again."
            ) || "Could not update comparison. Please try again.";
            globalScope.showToastNotification?.("danger", errMsg);
            globalScope.console?.warn?.("Compare toggle failed", err);
        });
    }

    /**
     * Injects a clean `.shop-skeleton` placeholder into `#shopQuickViewBody` while HTMX loads product details.
     */
    function injectQuickViewSkeleton() {
        const body = doc.getElementById?.("shopQuickViewBody");
        if (!body || typeof doc.createElement !== "function") {
            return;
        }
        const wrap = doc.createElement("div");
        wrap.className = "row g-4 align-items-start p-1";
        wrap.setAttribute("role", "status");
        wrap.setAttribute("aria-live", "polite");

        const colImg = doc.createElement("div");
        colImg.className = "col-12 col-md-5";
        const imgSkel = doc.createElement("div");
        imgSkel.className = "shop-skeleton shop-skeleton--img";
        colImg.appendChild(imgSkel);

        const colInfo = doc.createElement("div");
        colInfo.className = "col-12 col-md-7 d-flex flex-column gap-2";
        for (let i = 0; i < 4; i++) {
            const line = doc.createElement("div");
            line.className = "shop-skeleton shop-skeleton--text";
            colInfo.appendChild(line);
        }

        wrap.appendChild(colImg);
        wrap.appendChild(colInfo);
        body.replaceChildren?.(wrap);

        const modalEl = doc.getElementById?.("shopQuickViewModal");
        if (modalEl) {
            globalScope.bootstrap?.Modal?.getOrCreateInstance?.(modalEl)?.show();
        }
    }

    function handleQuickViewClick(event) {
        const trigger = event.target?.closest?.("[data-shop-quick-view]");
        if (trigger) {
            injectQuickViewSkeleton();
        }
    }

    applyStyleConfigTokens();
    syncCompareButtons(readCompareIds());
    doc.addEventListener("htmx:beforeRequest", captureOpenFacetGroups);
    doc.addEventListener("htmx:afterSwap", () => {
        restoreOpenFacetGroups();
        syncCompareButtons(readCompareIds());
    });
    doc.addEventListener("submit", handleCompareToggleSubmit);
    doc.addEventListener("click", handleQuickViewClick);
    doc.addEventListener("keydown", (e) => {
        if (
            e.target &&
            (
                e.target.matches('input[name="q"]')
                || e.target.closest(".shop-search-panel, #shop-search-suggestions, .shop-search-dropdown")
            )
        ) {
            handleSearchKeydown(e);
        }
    });

    globalScope.AmmonlyShopFacetsSearch = {
        captureOpenFacetGroups,
        restoreOpenFacetGroups,
        handleSearchKeydown,
        applyStyleConfigTokens,
        readCompareIds,
        syncCompareButtons,
        handleCompareToggleSubmit,
        injectQuickViewSkeleton,
    };
})(globalThis);
