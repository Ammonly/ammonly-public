/** @license For full copyright and license information, please see the LICENSE.md file. */

/*
 * Ammonly Tier 4 Storefront — Wishlist / Favorites Engine:
 * Guest localStorage (`ammonly_shop_wishlist_v1`) + cross-tab sync, authenticated optimistic API
 * toggle with rollback, DELETE removal, automatic guest-to-auth merge, and bulk add-all-to-cart.
 */

"use strict";

(() => {
    const STORAGE_KEY = "ammonly_shop_wishlist_v1";
    const MAX_GUEST_ITEMS = 50;
    const resolveTierSlug = () => {
        const raw = (document.documentElement?.dataset?.tier || document.body?.dataset?.appTier || "cms").trim();
        return /^[a-z0-9_-]+$/i.test(raw) ? raw.toLowerCase() : "cms";
    };
    const apiBase = () => `/api/v1/${resolveTierSlug()}/account/wishlist`;
    const cartApi = () => `/api/v1/${resolveTierSlug()}/cart/items`;

    /** @type {Set<number>} */
    let savedIds = new Set();
    let initialized = false;
    let mergeInProgress = false;

    const isAuth = () => document.body?.dataset?.shopActorType === "customer";
    const rootAttr = (name) => document.querySelector?.("[data-shop-wishlist-root]")?.getAttribute?.(name) || "";

    /** @returns {string} */
    function readCsrfToken() {
        const shared = globalThis.AmmonlyApiClient?.getCsrfToken?.() || globalThis.AmmonlyUtils?.getCsrfToken?.();
        return typeof shared === "string" ? shared.trim() : "";
    }

    /** @param {unknown} raw @returns {number[]} */
    function normalizeIds(raw) {
        if (!Array.isArray(raw)) return [];
        const unique = [];
        for (const item of raw) {
            const val = item && typeof item === "object" ? item.product_id : item;
            const num = Number.parseInt(String(val ?? ""), 10);
            if (Number.isInteger(num) && num > 0 && !unique.includes(num)) {
                unique.push(num);
                if (unique.length >= MAX_GUEST_ITEMS) break;
            }
        }
        return unique;
    }

    function readGuestStorage() {
        try {
            const raw = globalThis.localStorage?.getItem?.(STORAGE_KEY);
            return raw ? normalizeIds(JSON.parse(raw)) : [];
        } catch (err) {
            globalThis.console?.debug?.("Guest wishlist storage read failed", err);
            return [];
        }
    }

    function writeGuestStorage(ids) {
        try {
            const clean = normalizeIds(ids);
            if (clean.length === 0) globalThis.localStorage?.removeItem?.(STORAGE_KEY);
            else globalThis.localStorage?.setItem?.(STORAGE_KEY, JSON.stringify(clean));
        } catch (err) {
            globalThis.console?.debug?.("Guest wishlist storage write failed", err);
        }
    }

    function renderWishlistToast(message, tone = "info") {
        const container = message ? document.getElementById?.("store-toast-container") : null;
        if (!container || typeof document.createElement !== "function") return;
        const map = {
            danger: { cls: "danger", role: "alert", icon: "bi bi-exclamation-triangle-fill text-danger" },
            success: { cls: "success", role: "status", icon: "bi bi-heart-fill text-danger" },
            info: { cls: "info", role: "status", icon: "bi bi-info-circle-fill text-info" },
        };
        const meta = map[tone] || map.info;
        const toast = document.createElement("div");
        toast.className = `store-toast store-toast--${meta.cls} p-3 d-flex align-items-start gap-3`;
        toast.setAttribute("role", meta.role);
        const body = document.createElement("div");
        body.className = "d-flex align-items-start gap-2 small fw-semibold";
        const icon = document.createElement("i");
        icon.className = `${meta.icon} fs-5 flex-shrink-0`;
        icon.setAttribute("aria-hidden", "true");
        const span = document.createElement("span");
        span.textContent = message;
        body.appendChild(icon);
        body.appendChild(span);
        toast.appendChild(body);
        container.appendChild(toast);
        globalThis.setTimeout?.(() => toast.remove?.(), 3500);
    }

    /** @param {HTMLElement} btn */
    function syncButton(btn) {
        const pid = Number.parseInt(btn.dataset?.shopWishlistToggle || "0", 10);
        const active = pid > 0 && savedIds.has(pid);
        btn.setAttribute("aria-pressed", active ? "true" : "false");
        btn.classList?.toggle?.("is-active", active);
        const label = (active ? btn.dataset?.labelRemove : btn.dataset?.labelAdd) || "";
        if (label !== "") {
            btn.setAttribute("aria-label", label);
            btn.setAttribute("title", label);
        }
        const icon = btn.querySelector?.("i");
        if (icon?.classList) {
            icon.classList.toggle("bi-heart-fill", active);
            icon.classList.toggle("bi-heart", !active);
        }
    }

    function syncBadges() {
        const count = savedIds.size;
        for (const badge of document.querySelectorAll?.("[data-shop-wishlist-badge]") || []) {
            badge.textContent = String(count);
            if (!badge.hasAttribute?.("data-wishlist-always-show")) {
                badge.hidden = count === 0;
                badge.classList?.toggle?.("is-empty", count === 0);
            }
        }
    }

    function syncGridVisibility() {
        const grid = document.querySelector?.("[data-shop-wishlist-grid]");
        const emptyBox = document.querySelector?.("[data-shop-wishlist-empty]");
        if (!grid || !emptyBox) return;
        const toolbar = document.querySelector?.("[data-shop-wishlist-toolbar]");
        const isEmpty = (grid.querySelectorAll?.("[data-wishlist-card]") || []).length === 0;
        grid.hidden = isEmpty;
        if (toolbar) toolbar.hidden = isEmpty;
        emptyBox.hidden = !isEmpty;
    }

    function syncUI() {
        for (const btn of document.querySelectorAll?.(".shop-wishlist-btn[data-shop-wishlist-toggle]") || []) {
            syncButton(btn);
        }
        syncBadges();
        syncGridVisibility();
    }

    function emitUpdated() {
        if (typeof globalThis.CustomEvent !== "function" || !document.dispatchEvent) return;
        document.dispatchEvent(new globalThis.CustomEvent("shop:wishlist-updated", {
            detail: { count: savedIds.size, productIds: [...savedIds] },
        }));
    }

    /** @param {string} url @param {string} method @param {object|null} [body=null] */
    async function apiJson(url, method, body = null) {
        if (typeof globalThis.fetch !== "function") return { ok: false, status: 0, data: null };
        const headers = { Accept: "application/json" };
        if (method !== "GET") headers["X-CSRF-Token"] = readCsrfToken();
        const init = { method, credentials: "same-origin", headers };
        if (body !== null) {
            headers["Content-Type"] = "application/json";
            init.body = JSON.stringify(body);
        }
        try {
            const res = await globalThis.AmmonlyApiClient.raw(url, init);
            const data = await res.json().catch(() => null);
            return { ok: res.ok && Boolean(data?.success ?? true), status: res.status, data };
        } catch (err) {
            globalThis.console?.warn?.("Wishlist API request failed", err);
            return { ok: false, status: 0, data: null };
        }
    }

    /** @returns {Promise<boolean>} */
    async function mergeGuestItems() {
        if (!isAuth() || mergeInProgress) return false;
        const guestIds = readGuestStorage();
        if (guestIds.length === 0) return false;
        mergeInProgress = true;
        try {
            const res = await apiJson(`${apiBase()}/merge`, "POST", { items: guestIds });
            if (!res.ok || !res.data?.data) return false;
            writeGuestStorage([]);
            savedIds = new Set(normalizeIds(res.data.data.product_ids));
            syncUI();
            emitUpdated();
            if (Number(res.data.data.merged_count || 0) > 0 && document.querySelector?.("[data-shop-wishlist-root]")) {
                renderWishlistToast(rootAttr("data-toast-merged"), "success");
                globalThis.location?.reload?.();
            }
            return true;
        } finally {
            mergeInProgress = false;
        }
    }

    async function hydrateAuthenticatedState() {
        if (await mergeGuestItems()) return;
        const initialRaw = rootAttr("data-initial-ids");
        if (initialRaw.trim() !== "") {
            try {
                savedIds = new Set(normalizeIds(JSON.parse(initialRaw)));
                syncUI();
                return;
            } catch (err) {
                globalThis.console?.warn?.("Invalid initial wishlist snapshot", err);
            }
        }
        if (document.body?.dataset?.wishlistCount === "0") {
            savedIds = new Set();
            syncUI();
            return;
        }
        const toggleSel = ".shop-wishlist-btn[data-shop-wishlist-toggle]";
        const hasToggles = (document.querySelectorAll?.(toggleSel) || []).length > 0;
        if (!hasToggles && !document.querySelector?.("[data-shop-wishlist-root]")) return;
        const res = await apiJson(apiBase(), "GET");
        if (res.ok && res.data?.data) {
            savedIds = new Set(normalizeIds(res.data.data.product_ids));
            syncUI();
            emitUpdated();
        }
    }

    /** @param {number} productId @param {number} [variantId=0] @param {Element|null} [triggerBtn=null] */
    async function toggle(productId, variantId = 0, triggerBtn = null) {
        if (!Number.isInteger(productId) || productId <= 0) return false;
        if (!isAuth()) {
            const wasSaved = savedIds.has(productId);
            if (wasSaved) savedIds.delete(productId);
            else if (savedIds.size < MAX_GUEST_ITEMS) savedIds.add(productId);
            writeGuestStorage([...savedIds]);
            syncUI();
            emitUpdated();
            return !wasSaved;
        }
        if (triggerBtn?.getAttribute?.("data-wishlist-busy") === "1") return savedIds.has(productId);
        triggerBtn?.setAttribute?.("data-wishlist-busy", "1");
        const snapshot = new Set(savedIds);
        if (savedIds.has(productId)) savedIds.delete(productId);
        else savedIds.add(productId);
        syncUI();
        try {
            const payload = { product_id: productId, variant_id: Math.max(0, variantId) };
            const res = await apiJson(apiBase(), "POST", payload);
            if (!res.ok || !res.data?.data) {
                savedIds = snapshot;
                syncUI();
                renderWishlistToast(triggerBtn?.dataset?.toastError || rootAttr("data-toast-error"), "danger");
                return snapshot.has(productId);
            }
            savedIds = new Set(normalizeIds(res.data.data.product_ids));
            const finalSaved = Boolean(res.data.data.saved);
            if (!finalSaved) document.querySelector?.(`[data-wishlist-card="${productId}"]`)?.remove?.();
            syncUI();
            emitUpdated();
            return finalSaved;
        } finally {
            if (triggerBtn?.dataset) delete triggerBtn.dataset.wishlistBusy;
        }
    }

    /** @param {number} productId @param {HTMLElement|null} [triggerBtn=null] */
    async function remove(productId, triggerBtn = null) {
        if (!Number.isInteger(productId) || productId <= 0) return false;
        if (!isAuth()) {
            savedIds.delete(productId);
            writeGuestStorage([...savedIds]);
            syncUI();
            emitUpdated();
            return true;
        }
        if (triggerBtn?.dataset) triggerBtn.dataset.wishlistBusy = "1";
        const snapshot = new Set(savedIds);
        savedIds.delete(productId);
        syncUI();
        try {
            const res = await apiJson(`${apiBase()}/${productId}`, "DELETE");
            if (!res.ok || !res.data?.data) {
                savedIds = snapshot;
                syncUI();
                renderWishlistToast(rootAttr("data-toast-error"), "danger");
                return false;
            }
            savedIds = new Set(normalizeIds(res.data.data.product_ids));
            document.querySelector?.(`[data-wishlist-card="${productId}"]`)?.remove?.();
            syncUI();
            emitUpdated();
            return true;
        } finally {
            if (triggerBtn?.dataset) delete triggerBtn.dataset.wishlistBusy;
        }
    }

    /** @param {HTMLElement} card */
    async function addCardToCart(card) {
        const pid = Number.parseInt(card.dataset?.wishlistCard || "0", 10);
        if (pid <= 0) return { added: false, count: null };
        const vid = Number.parseInt(card.dataset?.wishlistVariant || "0", 10);
        const payload = vid > 0 ? { product_id: pid, variant_id: vid, quantity: 1 } : { product_id: pid, quantity: 1 };
        const res = await apiJson(cartApi(), "POST", payload);
        if (!res.ok) return { added: false, count: null };
        const cnt = res.data?.data?.items_count ?? res.data?.data?.count ?? null;
        return { added: true, count: typeof cnt === "number" ? cnt : null };
    }

    /** @param {HTMLElement|null} [triggerBtn=null] */
    async function addAllToCart(triggerBtn = null) {
        const cards = document.querySelectorAll?.("[data-wishlist-card][data-wishlist-cartable='1']") || [];
        if (cards.length === 0) return 0;
        triggerBtn?.setAttribute?.("aria-busy", "true");
        triggerBtn?.classList?.add?.("is-loading");
        let addedCount = 0;
        let lastCartCount = null;
        try {
            for (const card of cards) {
                const outcome = await addCardToCart(card);
                if (outcome.added) addedCount++;
                if (outcome.count !== null) lastCartCount = outcome.count;
            }
            if (lastCartCount !== null) {
                for (const badge of document.querySelectorAll?.("[data-shop-cart-badge]") || []) {
                    badge.textContent = String(lastCartCount);
                    badge.hidden = lastCartCount === 0;
                    badge.classList?.toggle?.("is-empty", lastCartCount === 0);
                }
            }
            if (addedCount > 0) {
                renderWishlistToast(rootAttr("data-toast-added-all"), "success");
                if (typeof globalThis.CustomEvent === "function") {
                    document.body?.dispatchEvent?.(new globalThis.CustomEvent("cartUpdated"));
                }
            }
            return addedCount;
        } finally {
            triggerBtn?.removeAttribute?.("aria-busy");
            triggerBtn?.classList?.remove?.("is-loading");
        }
    }

    /** @param {Event} event */
    function handleDocumentClick(event) {
        const target = event?.target;
        if (!target || typeof target.closest !== "function") return;
        const toggleBtn = target.closest(".shop-wishlist-btn[data-shop-wishlist-toggle]");
        if (toggleBtn) {
            event.preventDefault?.();
            const pid = Number.parseInt(toggleBtn.dataset?.shopWishlistToggle || "0", 10);
            const vid = Number.parseInt(toggleBtn.dataset?.shopWishlistVariant || "0", 10);
            toggle(pid, Number.isInteger(vid) && vid > 0 ? vid : 0, toggleBtn);
            return;
        }
        const removeBtn = target.closest("[data-shop-wishlist-remove]");
        if (removeBtn) {
            event.preventDefault?.();
            remove(Number.parseInt(removeBtn.dataset?.shopWishlistRemove || "0", 10), removeBtn);
            return;
        }
        const addAllBtn = target.closest("[data-shop-wishlist-add-all]");
        if (addAllBtn) {
            event.preventDefault?.();
            addAllToCart(addAllBtn);
        }
    }

    function init() {
        if (!initialized) {
            initialized = true;
            document.addEventListener?.("click", handleDocumentClick);
            document.body?.addEventListener?.("htmx:afterSwap", () => syncUI());
            globalThis.addEventListener?.("storage", (ev) => {
                if (ev?.key === STORAGE_KEY && !isAuth()) {
                    savedIds = new Set(readGuestStorage());
                    syncUI();
                    emitUpdated();
                }
            });
        }
        if (isAuth()) return hydrateAuthenticatedState();
        savedIds = new Set(readGuestStorage());
        syncUI();
        return Promise.resolve();
    }

    globalThis.AmmonlyShopWishlist = {
        STORAGE_KEY, init, toggle, remove, mergeGuestItems, addAllToCart, syncUI,
        getSavedIds: () => [...savedIds],
        resetForTests: () => { savedIds = new Set(); mergeInProgress = false; },
    };

    if (document.readyState === "loading") document.addEventListener?.("DOMContentLoaded", () => { init(); });
    else init();
})();
