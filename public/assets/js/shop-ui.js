/** @license For full copyright and license information, please see the LICENSE.md file. */

/*
 * Ammonly Tier 4 Storefront — Global UI Interactions:
 * 1. Instant Dark/Light Theme Mode Switcher (persisted in ammonly_shop_theme_mode cookie)
 * 2. "/" Quick Command Search Focus Shortcut
 * 3. HTMX Cart-Updated Pulse & Accessible Toast Feedback
 * 4. Print Receipt Trigger ([data-shop-print])
 */

"use strict";

(() => {
    function readCsrfToken() {
        const shared = globalThis.AmmonlyUtils?.getCsrfToken?.();
        if (typeof shared === "string" && shared.trim() !== "") return shared.trim();
        const privTok = globalThis.AmmonlyShopPrivacy?.readCsrfToken?.();
        if (typeof privTok === "string" && privTok !== "") return privTok;
        const meta = document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content") || "";
        if (meta.trim() !== "") return meta.trim();
        const hxRaw = document.body?.getAttribute?.("hx-headers") || "";
        if (!hxRaw.startsWith("{")) return "";
        try { return String(JSON.parse(hxRaw)?.["X-CSRF-Token"] || ""); } catch (err) {
            globalThis.console?.warn?.("Invalid hx-headers JSON", err);
            return "";
        }
    }

    async function postPrivacyJson(url, payload) {
        if (!url || typeof globalThis.fetch !== "function") return null;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: "POST", credentials: "same-origin", body: JSON.stringify(payload),
                headers: {
                    "Content-Type": "application/json", Accept: "application/json",
                    "X-CSRF-Token": readCsrfToken(), "X-Requested-With": "XMLHttpRequest",
                },
            });
            const data = await res.json().catch(() => null);
            const nav = globalThis.AmmonlyShopPrivacy?.navigateSameOrigin;
            if (res.status === 401 && data?.login_url && nav) { nav(data.login_url, "/shop/login"); return data; }
            if (res.status === 403 && data?.redirect_url && nav) {
                nav(data.redirect_url, "/shop/account/privacy");
                return data;
            }
            globalThis.AmmonlyShopPrivacy?.syncFromSnapshot?.(data?.privacy);
            return data;
        } catch (err) {
            globalThis.console?.warn?.("Privacy persistence request failed", err);
            return null;
        }
    }

    function saveCookieConsent(selection) {
        const banner = document.getElementById("shopCookieBanner");
        if (banner) banner.hidden = true;
        if (document.body?.dataset) document.body.dataset.shopConsentDecided = "1";
        let payload;
        if (selection && typeof selection === "object") {
            payload = {
                preset: "custom", functional: Boolean(selection.functional),
                analytics: Boolean(selection.analytics), marketing: Boolean(selection.marketing),
            };
        } else {
            const safePreset = ["essential", "functional", "all"].includes(selection) ? selection : "essential";
            payload = { preset: safePreset };
        }
        return postPrivacyJson(document.body?.dataset?.shopPrivacyConsent || "", payload);
    }

    function resolveSelectedCookieConsent() {
        return {
            functional: Boolean(document.getElementById("cookieOptFunctional")?.checked),
            analytics: Boolean(document.getElementById("cookieOptAnalytics")?.checked),
            marketing: Boolean(document.getElementById("cookieOptMarketing")?.checked),
        };
    }

    function openCookiePreferencesModal(banner, trigger) {
        const modalEl = document.getElementById("shopCookieModal");
        const bsModal = globalThis.bootstrap?.Modal;
        const modalUrl = (trigger instanceof HTMLElement && trigger.dataset?.shopPrivacyModal)
            || document.body?.dataset?.shopPrivacyModal || "";
        if (modalEl && bsModal) {
            bsModal.getOrCreateInstance(modalEl).show();
            if (modalUrl && typeof globalThis.AmmonlyShopPrivacy?.loadModalContent === "function") {
                globalThis.AmmonlyShopPrivacy.loadModalContent(modalUrl);
            }
        } else if (banner) {
            banner.hidden = false;
        }
    }

    function handleCookieBannerClick(e, banner) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        const acceptBtn = target.closest("[data-shop-cookie-accept]");
        if (acceptBtn instanceof HTMLElement) {
            saveCookieConsent(acceptBtn.dataset.shopCookieAccept || "essential");
            return;
        }
        if (target.closest("[data-shop-cookie-save]")) {
            saveCookieConsent(resolveSelectedCookieConsent());
            return;
        }
        const openTrigger = target.closest("[data-shop-cookie-open]");
        if (openTrigger) openCookiePreferencesModal(banner, openTrigger);
    }

    function initCookieConsent() {
        const banner = document.getElementById("shopCookieBanner");
        if (banner && document.body?.dataset?.shopConsentDecided !== "1") banner.hidden = false;
        document.addEventListener("click", (e) => handleCookieBannerClick(e, banner));
    }

    function initHtmxValidationSwap() {
        document.body?.addEventListener("htmx:beforeSwap", (e) => {
            if (e.detail?.xhr?.status === 422) { e.detail.shouldSwap = true; e.detail.isError = false; }
        });
    }

    function syncThemeButtons(cleanMode) {
        const isDark = cleanMode === "dark";
        document.querySelectorAll("[data-shop-theme-toggle]").forEach((btn) => {
            btn.setAttribute("aria-pressed", isDark ? "true" : "false");
            const icon = btn.querySelector("i");
            if (icon) icon.className = isDark ? "bi bi-sun" : "bi bi-moon-stars";
        });
    }

    function applyThemeMode(mode, persist = true) {
        const cleanMode = mode === "light" ? "light" : "dark";
        document.body?.classList.toggle("shop-body-light", cleanMode === "light");
        document.body?.classList.toggle("shop-body-dark", cleanMode === "dark");
        document.documentElement.dataset.bsTheme = cleanMode;
        syncThemeButtons(cleanMode);
        const prefsUrl = document.body?.dataset?.shopPrivacyPreferences || "";
        if (persist && prefsUrl !== "") postPrivacyJson(prefsUrl, { theme_mode: cleanMode });
    }

    function initThemeToggle() {
        const isDark = document.documentElement?.dataset?.bsTheme === "dark"
            || Boolean(document.body?.classList?.contains?.("shop-body-dark"));
        if (document.documentElement?.dataset) {
            document.documentElement.dataset.theme = "tabler";
        }
        document.body?.classList?.toggle?.("theme-wcag", false);
        syncThemeButtons(isDark ? "dark" : "light");
        document.querySelectorAll("[data-shop-theme-toggle]").forEach((b) => b.addEventListener("click", () => {
            applyThemeMode(document.body.classList.contains("shop-body-light") ? "dark" : "light", true);
        }));
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function initSearchShortcut() {
        registerScopedKeydown("shop_ui_shortcuts", (e) => {
            const active = document.activeElement;
            const inInput = active instanceof HTMLInputElement || active instanceof HTMLTextAreaElement
                || active instanceof HTMLSelectElement || Boolean(active?.isContentEditable);
            if (e.ctrlKey && e.shiftKey && !e.altKey && !e.metaKey && e.key.toLowerCase() === "l" && !inInput) {
                const logoutForm = document.querySelector('form[action$="/logout"]');
                if (logoutForm instanceof HTMLFormElement) {
                    e.preventDefault();
                    if (typeof logoutForm.requestSubmit === "function") logoutForm.requestSubmit();
                    else logoutForm.submit();
                }
                return;
            }
            if (e.key !== "/" || e.ctrlKey || e.metaKey || e.altKey || inInput) return;
            const searchInput = document.querySelector(".shop-search-input");
            if (searchInput instanceof HTMLInputElement) {
                e.preventDefault();
                searchInput.focus();
                searchInput.select();
            }
        });
    }

    function bindToastLifecycle(toast, timeoutMs) {
        if (!(toast instanceof HTMLElement) || toast.dataset.boundToast === "1") return;
        toast.dataset.boundToast = "1";
        let timerId = null;
        const clear = () => { if (timerId !== null) clearTimeout(timerId); };
        const dismiss = () => { clear(); toast.remove(); };
        const arm = () => { clear(); if (timeoutMs > 0) timerId = setTimeout(dismiss, timeoutMs); };
        toast.querySelector("[data-store-toast-dismiss]")?.addEventListener("click", dismiss);
        toast.addEventListener("mouseenter", clear);
        toast.addEventListener("mouseleave", arm);
        toast.addEventListener("focusin", clear);
        toast.addEventListener("focusout", arm);
        arm();
    }

    function createToastBody(iconClass, message) {
        const left = Object.assign(document.createElement("div"), {
            className: "d-flex align-items-start gap-2 small fw-semibold",
        });
        const icon = Object.assign(document.createElement("i"), { className: `bi ${iconClass} fs-5 flex-shrink-0` });
        icon.setAttribute("aria-hidden", "true");
        const span = Object.assign(document.createElement("span"), { textContent: String(message) });
        left.append(icon, span);
        return left;
    }

    function showStoreToast(type, message) {
        const container = document.getElementById("store-toast-container");
        if (!container || !message) return;
        const norm = ["danger", "warning", "info", "success"].includes(type) ? type : "info";
        const icons = {
            danger: "bi-exclamation-triangle-fill text-danger", warning: "bi-exclamation-circle-fill text-warning",
            info: "bi-info-circle-fill text-info", success: "bi-check-circle-fill text-success",
        };
        const toast = Object.assign(document.createElement("div"), {
            className: `store-toast store-toast--${norm} p-3 d-flex align-items-start justify-content-between gap-3`,
        });
        toast.setAttribute("role", norm === "danger" || norm === "warning" ? "alert" : "status");
        const closeLbl = container.dataset.dismissLabel || "Dismiss notification";
        const closeBtn = Object.assign(document.createElement("button"), {
            type: "button", className: "store-toast__close", title: closeLbl,
        });
        closeBtn.dataset.storeToastDismiss = "1";
        closeBtn.setAttribute("aria-label", closeLbl);
        const closeIco = Object.assign(document.createElement("i"), { className: "bi bi-x-lg" });
        closeIco.setAttribute("aria-hidden", "true");
        closeBtn.appendChild(closeIco);
        toast.append(createToastBody(icons[norm], message), closeBtn);
        container.appendChild(toast);
        bindToastLifecycle(toast, norm === "success" ? 4200 : 6500);
    }

    function showCartToast() {
        const container = document.getElementById("store-toast-container");
        if (!container) return;
        const toast = Object.assign(document.createElement("div"), {
            className: "store-toast store-toast--success p-3 d-flex align-items-center justify-content-between gap-3",
        });
        toast.setAttribute("role", "status");
        const link = Object.assign(document.createElement("a"), {
            href: container.dataset.cartUrl || "/shop/cart", className: "shop-btn shop-btn--primary shop-btn--sm",
            textContent: container.dataset.viewCartLabel || "Cart",
        });
        const addedMsg = container.dataset.addedLabel || "Added to cart!";
        toast.append(createToastBody("bi-check-circle-fill text-success", addedMsg), link);
        container.appendChild(toast);
        bindToastLifecycle(toast, 3800);
    }

    function initStoreToasts() {
        document.querySelectorAll("#store-toast-container .store-toast").forEach((el) => {
            bindToastLifecycle(el, el.classList.contains("store-toast--danger") ? 7500 : 6000);
        });
        document.addEventListener("showToast", (evt) => {
            const d = evt instanceof CustomEvent ? evt.detail : null;
            if (d?.message) showStoreToast(d.type || "info", d.message);
        });
        globalThis.showToastNotification = (type, message) => showStoreToast(type, message);
    }

    function initCartFeedback() {
        document.body?.addEventListener("cart-updated", () => {
            ["cart-counter-badge", "cart-counter-badge-mobile", "header-cart-badge"].forEach((id) => {
                const b = document.getElementById(id);
                if (b) { b.classList.remove("cart-pulse"); b.getBoundingClientRect?.(); b.classList.add("cart-pulse"); }
            });
            const hasDrawer = Boolean(document.getElementById("shopMiniCartOffcanvas"));
            const container = document.getElementById("store-toast-container");
            if (!hasDrawer && container && !container.querySelector(".store-toast")) showCartToast();
        });
    }

    function initPrintButtons() {
        document.querySelectorAll("[data-shop-print]").forEach((btn) => btn.addEventListener("click", () => {
            globalThis.print?.();
        }));
    }

    const PRESET_DEFAULT_PRIMARY = {
        "orbital-pro": "#0284c7", "atelier-editorial": "#9a5b32", "pulse-bento": "#047857",
    };
    function initTemplateTokensAndHoverCards() {
        const root = document.documentElement;
        const hexRe = /^#[0-9a-fA-F]{3,8}$/;
        const activePreset = (root?.dataset?.shopPreset || "").trim().toLowerCase();
        const pCol = (root?.dataset?.shopColorPrimary || "").trim().toLowerCase();
        if (hexRe.test(pCol) && pCol !== PRESET_DEFAULT_PRIMARY[activePreset]) {
            if (root?.dataset) root.dataset.shopCustomColor = "1";
        }
        const toggleHoverImg = (e, showSecondary) => {
            const wrap = e.target instanceof Element ? e.target.closest(".product-card-img-wrap") : null;
            if (!wrap || wrap.contains(e.relatedTarget instanceof Node ? e.relatedTarget : null)) return;
            const sec = wrap.querySelector("[data-card-secondary-img]");
            const prim = wrap.querySelector(".product-card-img:not([data-card-secondary-img])");
            if (sec && prim) {
                prim.classList.toggle("d-none", showSecondary);
                sec.classList.toggle("d-none", !showSecondary);
            }
        };
        globalThis.__ammonlyCardHoverDelegated = true;
        document.addEventListener("mouseover", (e) => toggleHoverImg(e, true));
        document.addEventListener("mouseout", (e) => toggleHoverImg(e, false));
    }

    function appendPreviewParamsToHref(rawHref, cur, kept) {
        const [beforeHash, hashPart = ""] = rawHref.split("#", 2);
        const [pathname, queryPart = ""] = beforeHash.split("?", 2);
        const params = new globalThis.URLSearchParams(queryPart);
        kept.forEach((k) => { if (!params.has(k)) params.set(k, cur.get(k) || ""); });
        const qs = params.toString();
        return pathname + (qs ? `?${qs}` : "") + (hashPart ? `#${hashPart}` : "");
    }

    function propagatePreviewQueryToLinks(scope = document) {
        const rawSearch = globalThis.location?.search || "";
        if (!rawSearch || typeof globalThis.URLSearchParams !== "function") return;
        const cur = new globalThis.URLSearchParams(rawSearch);
        const kept = [
            "shop_theme", "template_style", "pv_token", "tp", "theme_mode",
            "preview_primary", "preview_accent", "preview_font", "preview_header",
            "preview_hero", "preview_cards", "preview_footer", "preview_topbar", "preview_show_footer",
        ].filter((k) => cur.has(k));
        if (kept.length === 0 || typeof scope?.querySelectorAll !== "function") return;
        scope.querySelectorAll('a[href^="/shop"]:not([data-shop-exit-preview])').forEach((link) => {
            const href = link.getAttribute("href") || "";
            if (href.startsWith("/shop")) link.setAttribute("href", appendPreviewParamsToHref(href, cur, kept));
        });
        scope.querySelectorAll('form[action^="/shop"]').forEach((form) => {
            if ((form.getAttribute("method") || "get").toLowerCase() !== "get") return;
            kept.forEach((k) => {
                if (form.querySelector(`input[name="${k}"]`)) return;
                const hid = Object.assign(document.createElement("input"), {
                    type: "hidden", name: k, value: cur.get(k) || "",
                });
                form.appendChild(hid);
            });
        });
    }

    function initHtmxPreviewAndQuickView() {
        document.body?.addEventListener("htmx:afterSwap", (e) => {
            const target = e.detail?.target || e.target;
            propagatePreviewQueryToLinks(target || document);
            if (target instanceof HTMLElement && target.id === "shopQuickViewBody") {
                const modalEl = document.getElementById("shopQuickViewModal");
                globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl)?.show();
                document.getElementById("shopQuickViewTitle")?.focus?.();
            }
        });
    }

    function initCartSteppers() {
        document.addEventListener("click", (e) => {
            const stepBtn = e.target instanceof Element ? e.target.closest("[data-cart-qty-step]") : null;
            if (!(stepBtn instanceof HTMLElement) || stepBtn.closest("[data-cart-qty-form]")) return;
            const delta = Number.parseInt(stepBtn.dataset.cartQtyStep || "0", 10);
            const input = stepBtn.closest(".shop-qty-stepper, .input-group, form")
                ?.querySelector('input[name="quantity"]');
            if (input instanceof HTMLInputElement && delta !== 0) {
                input.value = String(Math.max(1, Math.min(99, (Number.parseInt(input.value, 10) || 1) + delta)));
            }
        });
    }

    function initStorefrontUi() {
        [
            initTemplateTokensAndHoverCards, propagatePreviewQueryToLinks, initHtmxPreviewAndQuickView,
            initThemeToggle, initSearchShortcut, initStoreToasts, initCartFeedback,
            initPrintButtons, initCartSteppers, initCookieConsent, initHtmxValidationSwap,
        ].forEach((fn) => fn());
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initStorefrontUi);
    else initStorefrontUi();
})();
