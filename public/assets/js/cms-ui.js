/** @license For full copyright and license information, please see the LICENSE.md file. */

/* Ammonly CMS Storefront — Global UI Interactions (Theme, Search, HTMX, Toasts & Print). */
"use strict";

(() => {
    function readCsrfToken() {
        for (const cand of [
            globalThis.AmmonlyApiClient?.getCsrfToken?.(),
            globalThis.AmmonlyUtils?.getCsrfToken?.(),
            globalThis.AmmonlyShopPrivacy?.readCsrfToken?.(),
        ]) {
            if (typeof cand === "string" && cand.trim() !== "") return cand.trim();
        }
        return "";
    }

    const resolveStoreBase = () => {
        const b = globalThis.AmmonlyUtils?.resolveBasePath?.();
        return (typeof b === "string" && b !== "") ? b : (document?.body?.dataset?.basePath ?? "/cms");
    };
    async function postPrivacyJson(url, payload) {
        if (!url || typeof globalThis.fetch !== "function") return null;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: "POST", credentials: "same-origin", body: JSON.stringify(payload),
                headers: {
                    "Content-Type": "application/json", Accept: "application/json",
                    "X-CSRF-Token": readCsrfToken(),
                },
            });
            const data = await res.json().catch(() => null);
            const nav = globalThis.AmmonlyShopPrivacy?.navigateSameOrigin;
            const base = resolveStoreBase();
            if (res.status === 401 && data?.login_url && nav) { nav(data.login_url, `${base}/login`); return data; }
            if (res.status === 403 && data?.redirect_url && nav) {
                nav(data.redirect_url, `${base}/account/privacy`);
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
        const presetName = ["essential", "functional", "all"].includes(selection) ? selection : "essential";
        const payload = (selection && typeof selection === "object")
            ? {
                preset: "custom", functional: Boolean(selection.functional),
                analytics: Boolean(selection.analytics), marketing: Boolean(selection.marketing),
            }
            : { preset: presetName };
        return postPrivacyJson(document.body?.dataset?.shopPrivacyConsent || "", payload);
    }

    function resolveSelectedCookieConsent() {
        const chk = (id) => Boolean(document.getElementById(id)?.checked);
        return {
            functional: chk("cookieOptFunctional"), analytics: chk("cookieOptAnalytics"),
            marketing: chk("cookieOptMarketing"),
        };
    }
    function openCookiePreferencesModal(banner, trigger) {
        const modalEl = document.getElementById("shopCookieModal");
        const bsModal = globalThis.bootstrap?.Modal;
        const modalUrl = (trigger instanceof HTMLElement && trigger.dataset?.shopPrivacyModal)
            || document.body?.dataset?.shopPrivacyModal || "";
        if (modalEl && bsModal) {
            bsModal.getOrCreateInstance(modalEl).show();
            if (modalUrl) globalThis.AmmonlyShopPrivacy?.loadModalContent?.(modalUrl);
        } else if (banner) banner.hidden = false;
    }
    function handleCookieBannerClick(e, banner) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        const acceptBtn = target.closest("[data-shop-cookie-accept]");
        if (acceptBtn instanceof HTMLElement) return saveCookieConsent(acceptBtn.dataset.shopCookieAccept);
        if (target.closest("[data-shop-cookie-save]")) return saveCookieConsent(resolveSelectedCookieConsent());
        const openTrigger = target.closest("[data-shop-cookie-open]");
        if (openTrigger) openCookiePreferencesModal(banner, openTrigger);
    }
    function initCookieConsent() {
        const banner = document.getElementById("shopCookieBanner");
        if (banner && document.body?.dataset?.shopConsentDecided !== "1") banner.hidden = false;
        document.addEventListener("click", (e) => handleCookieBannerClick(e, banner));
    }
    function resolveHtmxErrorText(status) {
        const dict = globalThis.__AMMONLY_I18N__ || {};
        const tr = (key, fb) => {
            const v = globalThis.AmmonlyUtils?.t?.(key);
            return (v && v !== key) ? v : (dict[key] || dict[key.slice(5)] || fb);
        };
        if (status === 403 || status === 419) {
            return tr("cms.htmx_csrf_expired",
                "Session expired or invalid security token. Please refresh the page and retry.");
        }
        return status === 429
            ? tr("cms.htmx_rate_limited", "Too many requests. Please wait a moment and try again.")
            : tr("cms.htmx_server_error", "Service is temporarily unavailable. Please try again in a moment.");
    }
    function renderHtmxErrorFeedback(detail, status) {
        const msg = resolveHtmxErrorText(status);
        showStoreToast(status >= 500 ? "danger" : "warning", msg);
        const target = detail?.target instanceof HTMLElement ? detail.target : null;
        if (!target) return;
        let alertEl = target.children?.find?.((el) => el.dataset?.shopHtmxError === "1")
            || target.querySelector?.('[data-shop-htmx-error="1"]');
        if (!alertEl) {
            alertEl = Object.assign(document.createElement("div"), {
                className: "alert alert-warning py-2 px-3 mb-2 small rounded-3",
            });
            alertEl.dataset.shopHtmxError = "1";
            alertEl.setAttribute("role", "alert");
            target.appendChild(alertEl);
        }
        alertEl.textContent = String(msg);
    }
    function initHtmxValidationSwap() {
        document.body?.addEventListener("htmx:beforeSwap", (e) => {
            if (e.detail?.xhr?.status === 422) { e.detail.shouldSwap = true; e.detail.isError = false; }
        });
        document.body?.addEventListener("htmx:responseError", (e) => {
            const st = Number(e.detail?.xhr?.status || 0);
            if (st === 403 || st === 419 || st === 429 || st >= 500) renderHtmxErrorFeedback(e.detail, st);
        });
        document.body?.addEventListener("htmx:sendError", (e) => renderHtmxErrorFeedback(e.detail, 503));
    }
    function syncThemeButtons(cleanMode) {
        const isDark = cleanMode === "dark";
        document.querySelectorAll("[data-shop-theme-toggle]").forEach((btn) => {
            btn.setAttribute("aria-pressed", isDark ? "true" : "false");
            const icon = btn.querySelector("i");
            if (icon) icon.className = isDark ? "bi bi-sun" : "bi bi-moon-stars";
        });
    }
    function syncStorefrontThemeAttributes() {
        const rp = String(document.documentElement?.dataset?.shopPreset || "").trim().toLowerCase();
        const bp = String(document.body?.dataset?.shopPreset || "").trim().toLowerCase();
        const isWcag = rp === "wcag-aaa" || bp === "wcag-aaa";
        if (document.documentElement?.dataset) document.documentElement.dataset.theme = isWcag ? "wcag" : "tabler";
        if (isWcag) document.body?.classList?.add?.("theme-wcag");
        document.body?.classList?.toggle?.("theme-wcag", isWcag);
    }
    function applyThemeMode(mode, persist = true) {
        const cleanMode = mode === "light" ? "light" : "dark";
        document.body?.classList.toggle("shop-body-light", cleanMode === "light");
        document.body?.classList.toggle("shop-body-dark", cleanMode === "dark");
        document.documentElement.dataset.bsTheme = cleanMode;
        syncStorefrontThemeAttributes();
        syncThemeButtons(cleanMode);
        const prefsUrl = document.body?.dataset?.shopPrivacyPreferences || "";
        if (persist && prefsUrl !== "") postPrivacyJson(prefsUrl, { theme_mode: cleanMode });
    }
    function initThemeToggle() {
        const isDark = document.documentElement?.dataset?.bsTheme === "dark"
            || Boolean(document.body?.classList?.contains?.("shop-body-dark"));
        syncStorefrontThemeAttributes();
        syncThemeButtons(isDark ? "dark" : "light");
        document.querySelectorAll("[data-shop-theme-toggle]").forEach((b) => b.addEventListener("click", () => {
            const isLight = Boolean(document.body?.classList?.contains?.("shop-body-light"))
                || document.documentElement?.dataset?.bsTheme === "light";
            applyThemeMode(isLight ? "dark" : "light", true);
        }));
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            return globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
        }
        globalThis.document?.addEventListener?.("keydown", handler);
    }
    function initSearchShortcut() {
        registerScopedKeydown("shop_ui_shortcuts", (e) => {
            const active = document.activeElement;
            const inInput = active instanceof HTMLInputElement || active instanceof HTMLTextAreaElement
                || active instanceof HTMLSelectElement || Boolean(active?.isContentEditable);
            if (e.ctrlKey && e.shiftKey && !e.altKey && !e.metaKey && e.key.toLowerCase() === "l" && !inInput) {
                const f = document.querySelector('form[action$="/logout"]');
                if (f instanceof HTMLFormElement) {
                    e.preventDefault();
                    if (typeof f.requestSubmit === "function") f.requestSubmit(); else f.submit();
                }
                return;
            }
            if (e.key !== "/" || e.ctrlKey || e.metaKey || e.altKey || inInput) return;
            const searchInput = document.querySelector(".shop-search-input");
            if (searchInput instanceof HTMLInputElement) {
                e.preventDefault(); searchInput.focus(); searchInput.select();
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
        ["mouseenter", "focusin"].forEach((ev) => toast.addEventListener(ev, clear));
        ["mouseleave", "focusout"].forEach((ev) => toast.addEventListener(ev, arm));
        arm();
    }
    function createToastBody(iconClass, message) {
        const left = Object.assign(document.createElement("div"), {
            className: "d-flex align-items-start gap-2 small fw-semibold",
        });
        const icon = Object.assign(document.createElement("i"), { className: `bi ${iconClass} fs-5 flex-shrink-0` });
        icon.setAttribute("aria-hidden", "true");
        left.append(icon, Object.assign(document.createElement("span"), { textContent: String(message) }));
        return left;
    }
    function createToastEl(cls, role) {
        const toast = Object.assign(document.createElement("div"), { className: cls });
        toast.setAttribute("role", role);
        return toast;
    }
    function showStoreToast(type, message) {
        const container = document.getElementById("store-toast-container");
        if (!container || !message) return;
        const norm = ["danger", "warning", "info", "success"].includes(type) ? type : "info";
        const icons = {
            danger: "bi-exclamation-triangle-fill text-danger", warning: "bi-exclamation-circle-fill text-warning",
            info: "bi-info-circle-fill text-info", success: "bi-check-circle-fill text-success",
        };
        const toast = createToastEl(
            `store-toast store-toast--${norm} p-3 d-flex align-items-start justify-content-between gap-3`,
            norm === "danger" || norm === "warning" ? "alert" : "status"
        );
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
        const toast = createToastEl(
            "store-toast store-toast--success p-3 d-flex align-items-center justify-content-between gap-3", "status"
        );
        const link = Object.assign(document.createElement("a"), {
            href: container.dataset.cartUrl || `${resolveStoreBase()}/cart`,
            className: "shop-btn shop-btn--primary shop-btn--sm",
            textContent: container.dataset.viewCartLabel || "Cart",
        });
        const addedLbl = container.dataset.addedLabel || "Added to cart!";
        toast.append(createToastBody("bi-check-circle-fill text-success", addedLbl), link);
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
            const container = document.getElementById("store-toast-container");
            const hasToast = Boolean(container?.querySelector(".store-toast"));
            if (!document.getElementById("shopMiniCartOffcanvas") && container && !hasToast) showCartToast();
        });
    }
    const initPrintButtons = () => document.querySelectorAll("[data-shop-print]").forEach((btn) => {
        btn.addEventListener("click", () => globalThis.print?.());
    });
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
        const pfx = resolveStoreBase();
        const linkSel = pfx
            ? `a[href^="${pfx}"]:not([data-shop-exit-preview])`
            : 'a[href^="/"]:not([href^="//"]):not([data-shop-exit-preview])';
        scope.querySelectorAll(linkSel).forEach((link) => {
            const href = link.getAttribute("href") || "";
            if (pfx ? href.startsWith(pfx) : (href.startsWith("/") && !href.startsWith("//"))) {
                link.setAttribute("href", appendPreviewParamsToHref(href, cur, kept));
            }
        });
        const formSel = pfx ? `form[action^="${pfx}"]` : 'form[action^="/"]:not([action^="//"])';
        scope.querySelectorAll(formSel).forEach((form) => {
            if ((form.getAttribute("method") || "get").toLowerCase() !== "get") return;
            kept.forEach((k) => {
                if (!form.querySelector(`input[name="${k}"]`)) {
                    form.appendChild(Object.assign(document.createElement("input"), {
                        type: "hidden", name: k, value: cur.get(k) || "",
                    }));
                }
            });
        });
    }
    function initHtmxPreviewAndQuickView() {
        document.body?.addEventListener("htmx:afterSwap", (e) => {
            const target = e.detail?.target || e.target;
            propagatePreviewQueryToLinks(target || document);
            centerActiveAccountMobilePill();
            if (target instanceof HTMLElement && target.id === "shopQuickViewBody") {
                const modalEl = document.getElementById("shopQuickViewModal");
                globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl)?.show();
                document.getElementById("shopQuickViewTitle")?.focus?.();
            }
        });
    }
    function centerActiveAccountMobilePill() {
        document.querySelectorAll?.(".shop-account-mobile-tabs__track")?.forEach?.((track) => {
            const pill = track.querySelector?.(".shop-account-pill.is-active");
            if (!pill || !(track.clientWidth > 0)) return;
            const targetLeft = Math.max(0, pill.offsetLeft - (track.clientWidth - pill.offsetWidth) / 2);
            if (typeof track.scrollTo === "function") track.scrollTo({ left: targetLeft, behavior: "instant" });
            else track.scrollLeft = targetLeft;
        });
    }
    function initCartSteppers() {
        document.addEventListener("click", (e) => {
            const stepBtn = e.target instanceof Element ? e.target.closest("[data-cart-qty-step]") : null;
            if (!(stepBtn instanceof HTMLElement) || stepBtn.closest("[data-cart-qty-form]")) return;
            const delta = Number.parseInt(stepBtn.dataset.cartQtyStep || "0", 10);
            const scope = stepBtn.closest(".shop-qty-stepper, .input-group, form");
            const input = scope?.querySelector('input[name="quantity"]');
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
            centerActiveAccountMobilePill,
        ].forEach((fn) => fn());
    }
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initStorefrontUi);
    else initStorefrontUi();
})();
