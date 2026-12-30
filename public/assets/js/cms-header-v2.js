/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file cms-header-v2.js
 * @description Clean Commerce Storefront Header v2 controller:
 *  1. Smooth shrink-on-scroll hysteresis (`is-scrolled`) respecting `prefers-reduced-motion`
 *  2. Accessible desktop Mega-Menu (click, fine-pointer hover grace, Arrow/Home/End/Escape + focus return)
 *  3. Predictive Search combobox keyboard navigation (`ArrowDown`/`ArrowUp`/`Enter`/`Escape`, 250ms debounce)
 *  4. Mobile bottom-nav Search focus shortcut, currency mirror & zero-hiding Cart Badge live sync
 */
(function initShopHeaderV2(globalScope) {
    const doc = globalScope.document;
    if (!doc) return;

    const SHRINK_ON_PX = 56;
    const SHRINK_OFF_PX = 16;
    const HOVER_CLOSE_MS = 140;

    /** @returns {boolean} True when reduced motion is active. */
    function prefersReducedMotion() {
        return Boolean(globalScope.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches);
    }

    /**
     * Updates the header `is-scrolled` class using hysteresis to prevent layout oscillation.
     *
     * @param {Element|null} header Header element (`[data-shop-header-v2]`).
     * @param {number} scrollY Current vertical scroll offset.
     */
    function updateScrollState(header, scrollY) {
        if (!header) return;
        const y = Number.isFinite(scrollY) ? scrollY : 0;
        if (y > SHRINK_ON_PX) header.classList.add("is-scrolled");
        else if (y < SHRINK_OFF_PX) header.classList.remove("is-scrolled");
    }

    /** Binds passive scroll-shrink behavior to the storefront header. */
    function bindScrollShrink() {
        const header = doc.querySelector("[data-shop-header-v2]");
        if (!header) return;
        let rafPending = false;
        const onScroll = () => {
            if (rafPending) return;
            rafPending = true;
            const run = () => { rafPending = false; updateScrollState(header, Number(globalScope.scrollY || 0)); };
            if (typeof globalScope.requestAnimationFrame === "function") globalScope.requestAnimationFrame(run);
            else run();
        };
        updateScrollState(header, Number(globalScope.scrollY || 0));
        globalScope.addEventListener?.("scroll", onScroll, { passive: true });
    }

    /**
     * Closes all open mega-menu panels and optionally restores focus to the active trigger.
     *
     * @param {Element} navRoot Mega-menu `<nav>` container.
     * @param {boolean} [restoreFocus=false] Whether to return focus to the previously open trigger.
     */
    function closeAllMegaPanels(navRoot, restoreFocus = false) {
        let activeTrigger = null;
        navRoot.querySelectorAll("[data-mega-trigger]").forEach((trigger) => {
            if (trigger.getAttribute("aria-expanded") === "true") activeTrigger = trigger;
            trigger.setAttribute("aria-expanded", "false");
        });
        navRoot.querySelectorAll("[data-mega-panel]").forEach((panel) => { panel.hidden = true; });
        if (restoreFocus && activeTrigger && typeof activeTrigger.focus === "function") activeTrigger.focus();
    }

    /**
     * Opens a single mega-menu item's panel and closes sibling panels.
     *
     * @param {Element} navRoot Mega-menu `<nav>` container.
     * @param {Element} item `[data-mega-item]` container.
     */
    function openMegaPanel(navRoot, item) {
        const trigger = item.querySelector("[data-mega-trigger]");
        const panel = item.querySelector("[data-mega-panel]");
        if (!trigger || !panel) return;
        closeAllMegaPanels(navRoot, false);
        trigger.setAttribute("aria-expanded", "true");
        panel.hidden = false;
    }

    /**
     * Moves focus cyclically across an array of interactive elements.
     *
     * @param {Element[]} list Ordered focusable elements.
     * @param {number} currentIdx Currently focused index.
     * @param {number} delta Step delta (`1` or `-1`).
     */
    function focusWrapped(list, currentIdx, delta) {
        if (list.length === 0) return;
        list[(currentIdx + delta + list.length) % list.length]?.focus?.();
    }

    function handleMegaTopKeydown(navRoot, topControls, topTrigger, event) {
        const idx = topControls.indexOf(topTrigger);
        if (event.key === "ArrowRight") {
            event.preventDefault();
            focusWrapped(topControls, idx, 1);
            return;
        }
        if (event.key === "ArrowLeft") {
            event.preventDefault();
            focusWrapped(topControls, idx, -1);
            return;
        }
        if (event.key === "ArrowDown" && topTrigger.hasAttribute?.("data-mega-trigger")) {
            event.preventDefault();
            const item = topTrigger.closest("[data-mega-item]");
            if (!item) return;
            openMegaPanel(navRoot, item);
            item.querySelector("[data-mega-panel] [data-mega-link]")?.focus?.();
        }
    }

    function handleMegaPanelKeydown(panel, target, event) {
        const links = Array.from(panel.querySelectorAll("[data-mega-link]"));
        if (links.length === 0) return;
        const linkIdx = links.indexOf(target);
        const keyMap = {
            ArrowDown: () => focusWrapped(links, linkIdx < 0 ? -1 : linkIdx, 1),
            ArrowUp: () => focusWrapped(links, linkIdx < 0 ? 0 : linkIdx, -1),
            Home: () => links[0]?.focus?.(),
            End: () => links.at(-1)?.focus?.(),
        };
        const action = keyMap[event.key];
        if (action) { event.preventDefault(); action(); }
    }
    /** Handles keyboard navigation for the desktop Mega-Menu (`Arrow*`, `Home`, `End`, `Escape`). */
    function handleMegaKeydown(navRoot, event) {
        const target = event.target;
        if (!target || typeof target.closest !== "function") return;
        if (event.key === "Escape") { event.preventDefault(); closeAllMegaPanels(navRoot, true); return; }
        const topControls = Array.from(navRoot.querySelectorAll("[data-mega-trigger], [data-mega-top-link]"));
        const topTrigger = target.closest("[data-mega-trigger], [data-mega-top-link]");
        if (topTrigger && topControls.includes(topTrigger)) {
            handleMegaTopKeydown(navRoot, topControls, topTrigger, event);
            return;
        }
        const panel = target.closest("[data-mega-panel]");
        if (panel) handleMegaPanelKeydown(panel, target, event);
    }
    /** Binds desktop Mega-Menu click, hover (fine pointer), keyboard, and outside-click handlers. */
    function bindMegaMenu() {
        const navRoot = doc.querySelector("[data-shop-mega-menu]");
        if (!navRoot) return;
        let closeTimer = null;
        const canHover = Boolean(globalScope.matchMedia?.("(hover: hover) and (pointer: fine)")?.matches);
        navRoot.addEventListener("click", (ev) => {
            const trigger = ev.target?.closest?.("[data-mega-trigger]");
            if (!trigger) return;
            ev.preventDefault();
            const item = trigger.closest("[data-mega-item]");
            if (!item) return;
            if (trigger.getAttribute("aria-expanded") === "true") closeAllMegaPanels(navRoot, false);
            else openMegaPanel(navRoot, item);
        });
        if (canHover) {
            navRoot.querySelectorAll("[data-mega-item]").forEach((item) => {
                if (!item.querySelector("[data-mega-panel]")) return;
                item.addEventListener("mouseenter", () => {
                    if (closeTimer !== null) { globalScope.clearTimeout?.(closeTimer); closeTimer = null; }
                    openMegaPanel(navRoot, item);
                });
                item.addEventListener("mouseleave", () => {
                    closeTimer = globalScope.setTimeout?.(() => closeAllMegaPanels(navRoot, false), HOVER_CLOSE_MS);
                });
            });
        }
        navRoot.addEventListener("keydown", (ev) => handleMegaKeydown(navRoot, ev));
        doc.addEventListener("click", (ev) => {
            if (ev.target && typeof ev.target.closest === "function" && !ev.target.closest("[data-shop-mega-menu]")) {
                closeAllMegaPanels(navRoot, false);
            }
        });
    }
    /** Clears predictive search suggestions and optionally returns focus to the search input. */
    function clearSearchSuggestions(refocusInput = false) {
        const dropdown = doc.getElementById("shop-search-suggestions");
        if (dropdown) {
            if (typeof dropdown.replaceChildren === "function") dropdown.replaceChildren();
            else dropdown.textContent = "";
        }
        if (refocusInput) doc.querySelector(".shop-search-input")?.focus?.();
    }

    function isSearchContextTarget(target) {
        if (!target) return false;
        if (target.matches?.('input[name="q"]')) return true;
        return Boolean(target.closest?.("#shop-search-suggestions, .shop-search-panel"));
    }

    function moveSearchOptionFocus(options, activeIdx, step) {
        let startIdx = activeIdx;
        if (startIdx < 0) startIdx = step > 0 ? -1 : 0;
        const nextIdx = (startIdx + step + options.length) % options.length;
        options.forEach((opt, i) => opt.setAttribute("aria-selected", i === nextIdx ? "true" : "false"));
        options[nextIdx]?.focus?.();
    }

    function activateSelectedSearchOption(options, activeIdx, event) {
        if (activeIdx < 0) return;
        const href = options[activeIdx]?.getAttribute?.("href") || "";
        if (href === "" || !globalScope.AmmonlySafeRedirector?.safeRedirect) return;
        event.preventDefault();
        event.stopImmediatePropagation?.();
        const bp = globalScope.AmmonlyUtils?.resolveBasePath?.();
        const homeFallback = ((typeof bp === "string" && bp !== "")
            ? bp : (doc?.body?.dataset?.basePath ?? "/cms")) || "/";
        globalScope.AmmonlySafeRedirector.safeRedirect(href, homeFallback);
    }

    /**
     * Handles combobox keyboard navigation (`ArrowDown`, `ArrowUp`, `Enter`, `Escape`) on predictive search.
     *
     * @param {KeyboardEvent} event Keyboard event.
     */
    function handlePredictiveSearchKeydown(event) {
        if (!isSearchContextTarget(event.target)) return;
        const dropdown = doc.getElementById("shop-search-suggestions");
        if (!dropdown) return;
        const options = Array.from(dropdown.querySelectorAll("[data-search-option]"));
        if (event.key === "Escape") {
            const hasContent = options.length > 0 || Boolean(dropdown.childNodes?.length);
            if (!hasContent) return;
            event.preventDefault();
            event.stopImmediatePropagation?.();
            clearSearchSuggestions(true);
            return;
        }
        if (options.length === 0) return;
        const activeIdx = options.indexOf(doc.activeElement);
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            event.stopImmediatePropagation?.();
            moveSearchOptionFocus(options, activeIdx, event.key === "ArrowDown" ? 1 : -1);
            return;
        }
        if (event.key === "Enter") activateSelectedSearchOption(options, activeIdx, event);
    }

    /** Configures 250ms predictive search debounce, keyboard navigation, and outside-click dismissal. */
    function bindPredictiveSearch() {
        doc.querySelectorAll(".shop-search-input[hx-trigger]").forEach((input) => {
            const current = input.getAttribute("hx-trigger") || "";
            if (current.includes("delay:220ms")) {
                input.setAttribute("hx-trigger", current.replace("delay:220ms", "delay:250ms"));
            }
        });
        doc.addEventListener("keydown", handlePredictiveSearchKeydown, true);
        doc.addEventListener("click", (ev) => {
            if (ev.target && typeof ev.target.closest === "function" && !ev.target.closest(".shop-search-box")) {
                clearSearchSuggestions(false);
            }
        });
    }

    /**
     * Reads current cart count and syncs all cart badges, hiding them cleanly when count === 0.
     *
     * @param {number|null} [explicitCount=null] Optional explicit item count override.
     * @param {boolean} [animate=false] Whether to replay `cart-pulse` when count > 0.
     * @returns {number} Resolved cart item count.
     */
    function syncCartBadges(explicitCount = null, animate = false) {
        let count = explicitCount;
        if (count === null || !Number.isFinite(count)) {
            const src = doc.getElementById("cart-counter-badge")
                || doc.getElementById("cart-counter-badge-mobile")
                || doc.querySelector("[data-shop-cart-badge]");
            const parsed = Number.parseInt(String(src?.textContent || "0").trim(), 10);
            count = Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
        }
        const safeCount = Math.max(0, Math.floor(count));
        const seen = new Set();
        const collect = (el) => { if (el) seen.add(el); };
        collect(doc.getElementById("cart-counter-badge"));
        collect(doc.getElementById("cart-counter-badge-mobile"));
        doc.querySelectorAll("[data-shop-cart-badge]").forEach(collect);

        seen.forEach((badge) => {
            badge.textContent = String(safeCount);
            const isEmpty = safeCount === 0;
            badge.classList.toggle("is-empty", isEmpty);
            badge.hidden = isEmpty;
            if (animate && !isEmpty) {
                badge.classList.remove("cart-pulse");
                badge.getBoundingClientRect?.();
                badge.classList.add("cart-pulse");
            }
        });
        return safeCount;
    }

    /** Binds mobile bottom-nav Search focus, cart badge synchronization, and currency select mirroring. */
    function bindUtilities() {
        syncCartBadges(null, false);
        doc.body?.addEventListener("cart-updated", () => syncCartBadges(null, true));
        doc.body?.addEventListener("htmx:oobAfterSwap", () => syncCartBadges(null, false));
        doc.body?.addEventListener("htmx:afterSettle", () => syncCartBadges(null, false));

        doc.addEventListener("click", (ev) => {
            if (!ev.target?.closest?.("[data-shop-mobile-search-focus]")) return;
            ev.preventDefault();
            globalScope.scrollTo?.({ top: 0, behavior: prefersReducedMotion() ? "auto" : "smooth" });
            const input = doc.querySelector(".shop-search-input");
            if (input) { input.focus?.(); input.select?.(); }
        });

        doc.addEventListener("change", (ev) => {
            const sel = ev.target;
            if (!sel || !sel.matches?.("[data-shop-currency-select]")) return;
            doc.querySelectorAll("[data-shop-currency-select]").forEach((other) => {
                if (other !== sel && other.value !== sel.value) other.value = sel.value;
            });
        });
    }

    function readDismissFlag(storage, key) {
        try { return storage?.getItem(key) === "1"; } catch (err) {
            globalScope.console?.debug?.("[shop-header-v2] storage read skipped", err);
            return false;
        }
    }

    function writeDismissFlag(storage, key) {
        try { storage?.setItem(key, "1"); } catch (err) {
            globalScope.console?.debug?.("[shop-header-v2] storage write skipped", err);
        }
    }

    function bindAnnouncementSlides(bar) {
        if (bar.dataset?.announcementSlidesBound === "1") return;
        const slides = Array.from(bar.querySelectorAll?.("[data-announcement-slide]") || []);
        if (slides.length < 2) return;
        if (bar.dataset) bar.dataset.announcementSlidesBound = "1";
        let idx = 0;
        const show = (next) => {
            idx = ((next % slides.length) + slides.length) % slides.length;
            slides.forEach((s, i) => { s.hidden = i !== idx; s.classList?.toggle("is-active", i === idx); });
        };
        bar.querySelector?.("[data-announcement-prev]")?.addEventListener("click", () => show(idx - 1));
        bar.querySelector?.("[data-announcement-next]")?.addEventListener("click", () => show(idx + 1));
        const rotateMs = Math.max(1500, Number.parseInt(bar.dataset?.rotateMs || "5000", 10) || 5000);
        if (!prefersReducedMotion()) globalScope.setInterval?.(() => show(idx + 1), rotateMs);
    }

    /** Binds dismissible & rotating top announcement/notification bars across all storefront pages. */
    function bindAnnouncementBars(root = doc) {
        if (!root?.querySelectorAll) return;
        root.querySelectorAll("[data-announcement-bar]").forEach((bar) => {
            const storageKey = `ammonly_bar_dismissed_${bar.dataset?.announcementBar || "default"}`;
            if (readDismissFlag(globalScope.sessionStorage, storageKey)
                || readDismissFlag(globalScope.localStorage, storageKey)) {
                bar.hidden = true;
                bar.classList?.add("d-none");
                return;
            }
            if (bar.dataset?.announcementDismissBound !== "1") {
                if (bar.dataset) bar.dataset.announcementDismissBound = "1";
                bar.querySelector?.("[data-announcement-dismiss]")?.addEventListener("click", () => {
                    bar.hidden = true;
                    bar.classList?.add("d-none");
                    writeDismissFlag(globalScope.sessionStorage, storageKey);
                    writeDismissFlag(globalScope.localStorage, storageKey);
                });
            }
            bindAnnouncementSlides(bar);
        });
    }

    function init() {
        bindAnnouncementBars();
        bindScrollShrink();
        bindMegaMenu();
        bindPredictiveSearch();
        bindUtilities();
    }

    globalScope.AmmonlyShopHeaderV2 = {
        updateScrollState, openMegaPanel, closeAllMegaPanels,
        handleMegaKeydown, handlePredictiveSearchKeydown,
        clearSearchSuggestions, syncCartBadges, bindAnnouncementBars, init,
    };

    if (doc.readyState === "loading") doc.addEventListener("DOMContentLoaded", init);
    else init();
})(globalThis);
