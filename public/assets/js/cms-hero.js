/**
 * Ammonly Store — Accessible Hero Slider, Tax Toggle, Countdown & Storefront Plugin Interactions.
 * Conforms to WCAG 2.2 AA/AAA (2.2.2 pause/play, reduced-motion auto-pause), CSP strict, zero inline handlers.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    /** Checks whether user prefers reduced motion. */
    function isReducedMotionPreferred() {
        const mq = globalThis.matchMedia?.("(prefers-reduced-motion: reduce)");
        return Boolean(mq?.media === "(prefers-reduced-motion: reduce)" && mq.matches);
    }

    /** Toggles net/gross showcase price display on Hero cards and synchronizes global storefront price mode. */
    function bindHeroTaxToggle(taxToggle, priceEl, taxLabelEl) {
        const togglePriceView = () => {
            const curOpt = taxToggle.querySelector(".tax-option.active");
            const nextMode = (curOpt?.dataset?.mode || "gross") === "gross" ? "net" : "gross";
            if (typeof globalThis.AmmonlyShopB2bSwitcher?.setPriceMode === "function") {
                globalThis.AmmonlyShopB2bSwitcher.setPriceMode(nextMode);
                return;
            }
            const isGross = nextMode === "gross";
            taxToggle.querySelectorAll(".tax-option").forEach((o) => {
                o.classList.toggle("active", o.dataset?.mode === nextMode);
            });
            priceEl.textContent = (isGross ? priceEl.dataset.gross : priceEl.dataset.net) || priceEl.textContent;
            taxLabelEl.textContent = isGross
                ? (taxLabelEl.dataset?.grossLabel || __t("gross price (incl. VAT)"))
                : (taxLabelEl.dataset?.netLabel || __t("net price • VAT Invoice"));
            taxToggle.setAttribute("aria-checked", isGross ? "true" : "false");
        };
        taxToggle.addEventListener("click", togglePriceView);
        taxToggle.addEventListener("keydown", (e) => {
            if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                togglePriceView();
            }
        });
    }

    const noop = () => {};

    function syncSlideVideos(slides, activeIndex, paused, reduced) {
        for (let i = 0; i < slides.length; i += 1) {
            const v = slides[i].querySelector?.("[data-hero-video]");
            if (!v) continue;
            if (paused || i !== activeIndex) v.pause?.();
            else if (!reduced) v.play?.()?.catch?.(noop);
        }
    }

    /** Initializes accessible multi-slide Hero Carousels (WCAG 2.2.2 pause/play, keyboard arrows, reduced-motion). */
    function initHeroSliders() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return [];
        const controllers = [];
        doc.querySelectorAll("[data-hero-slider]").forEach((slider) => {
            const slides = Array.from(slider.querySelectorAll("[data-hero-slide]"));
            if (slides.length < 2) return;
            const dots = Array.from(slider.querySelectorAll("[data-hero-dot]"));
            const pauseBtn = slider.querySelector("[data-hero-pause]");
            const statusEl = slider.querySelector("[data-hero-status]");
            const autoplayMs = Math.max(0, Number.parseInt(slider.dataset?.autoplayMs || "6000", 10) || 0);
            const reduced = isReducedMotionPreferred();
            let index = 0;
            let paused = reduced || autoplayMs === 0;
            let timerId = null;

            const syncPauseBtn = () => {
                if (!pauseBtn) return;
                const lbl = paused
                    ? (pauseBtn.dataset?.labelPlay || "Play slideshow")
                    : (pauseBtn.dataset?.labelPause || "Pause slideshow");
                pauseBtn.setAttribute("aria-pressed", paused ? "true" : "false");
                pauseBtn.setAttribute("aria-label", lbl);
                pauseBtn.setAttribute("title", lbl);
                const icon = pauseBtn.querySelector?.("i");
                if (icon) icon.className = paused ? "bi bi-play-fill" : "bi bi-pause-fill";
            };
            const syncVideos = () => syncSlideVideos(slides, index, paused, reduced);
            const goTo = (nextIdx) => {
                index = ((nextIdx % slides.length) + slides.length) % slides.length;
                slides.forEach((s, i) => {
                    const active = i === index;
                    s.classList?.toggle("is-active", active);
                    s.hidden = !active;
                    if (active) s.removeAttribute?.("aria-hidden");
                    else s.setAttribute?.("aria-hidden", "true");
                });
                dots.forEach((d, i) => {
                    const active = i === index;
                    d.classList?.toggle("is-active", active);
                    if (active) d.setAttribute?.("aria-current", "true");
                    else d.removeAttribute?.("aria-current");
                });
                if (statusEl) statusEl.textContent = `${index + 1} / ${slides.length}`;
                syncVideos();
            };
            const stopTimer = () => { if (timerId !== null) { clearInterval(timerId); timerId = null; } };
            const startTimer = () => {
                stopTimer();
                if (!paused && autoplayMs > 0) {
                    timerId = setInterval(() => {
                        if (slider.isConnected === false) { stopTimer(); return; }
                        goTo(index + 1);
                    }, autoplayMs);
                }
            };
            slider._stopHeroTimer = stopTimer;
            const togglePause = () => {
                paused = !paused;
                syncPauseBtn();
                syncVideos();
                if (paused) stopTimer(); else startTimer();
            };

            const prevBtn = slider.querySelector("[data-hero-prev]");
            const nextBtn = slider.querySelector("[data-hero-next]");
            prevBtn?.addEventListener("click", () => { goTo(index - 1); startTimer(); });
            nextBtn?.addEventListener("click", () => { goTo(index + 1); startTimer(); });
            pauseBtn?.addEventListener("click", togglePause);
            dots.forEach((dot, i) => dot.addEventListener("click", () => { goTo(i); startTimer(); }));
            slider.addEventListener?.("keydown", (e) => {
                const map = { ArrowLeft: index - 1, ArrowRight: index + 1, Home: 0, End: slides.length - 1 };
                if (Object.hasOwn(map, e.key)) { e.preventDefault?.(); goTo(map[e.key]); }
            });
            ["mouseenter", "focusin"].forEach((ev) => slider.addEventListener?.(ev, stopTimer));
            ["mouseleave", "focusout"].forEach((ev) => slider.addEventListener?.(ev, startTimer));

            syncPauseBtn();
            syncVideos();
            startTimer();
            controllers.push({ goTo, togglePause, getIndex: () => index, isPaused: () => paused, stopTimer });
        });
        return controllers;
    }

    function initHeroVideoToggles() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return;
        const reduced = isReducedMotionPreferred();
        doc.querySelectorAll("[data-hero-video-toggle]").forEach((btn) => {
            const video = btn.closest?.(".ammonly-hero")?.querySelector?.("[data-hero-video]");
            if (!video) return;
            let paused = reduced;
            if (reduced) { video.pause?.(); btn.setAttribute("aria-pressed", "true"); }
            btn.addEventListener("click", () => {
                paused = !paused;
                if (paused) video.pause?.(); else video.play?.()?.catch?.(noop);
                const lbl = paused
                    ? (btn.dataset?.labelPlay || "Play background video")
                    : (btn.dataset?.labelPause || "Pause background video");
                btn.setAttribute("aria-pressed", paused ? "true" : "false");
                btn.setAttribute("aria-label", lbl);
                btn.setAttribute("title", lbl);
                const icon = btn.querySelector?.("i");
                if (icon) icon.className = paused ? "bi bi-play-fill" : "bi bi-pause-fill";
            });
        });
    }
    function bindHeroAnnouncementSlides(bar) {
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
        if (!isReducedMotionPreferred()) {
            if (bar._announcementTimer) clearInterval(bar._announcementTimer);
            bar._announcementTimer = setInterval(() => {
                if (bar.isConnected === false) { clearInterval(bar._announcementTimer); return; }
                show(idx + 1);
            }, rotateMs);
        }
    }
    function initAnnouncementBars() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return;
        if (typeof globalThis.AmmonlyShopHeaderV2?.bindAnnouncementBars === "function") {
            globalThis.AmmonlyShopHeaderV2.bindAnnouncementBars(doc);
            return;
        }
        doc.querySelectorAll("[data-announcement-bar]").forEach((bar) => {
            const key = `ammonly_bar_dismissed_${bar.dataset?.announcementBar || "default"}`;
            try {
                if (globalThis.sessionStorage?.getItem(key) === "1" || globalThis.localStorage?.getItem(key) === "1") {
                    bar.hidden = true; bar.classList?.add("d-none"); return;
                }
            } catch (err) { globalThis.console?.debug?.("[shop-hero] storage read skipped", err); }
            if (bar.dataset?.announcementDismissBound !== "1") {
                if (bar.dataset) bar.dataset.announcementDismissBound = "1";
                bar.querySelector?.("[data-announcement-dismiss]")?.addEventListener("click", () => {
                    bar.hidden = true; bar.classList?.add("d-none");
                    const logSkip = (e) => globalThis.console?.debug?.("[shop-hero] storage write skipped", e);
                    try { globalThis.sessionStorage?.setItem(key, "1"); } catch (e) { logSkip(e); }
                    try { globalThis.localStorage?.setItem(key, "1"); } catch (e) { logSkip(e); }
                });
            }
            bindHeroAnnouncementSlides(bar);
        });
    }
    function initCountdowns() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return;
        const pad = (n) => String(n).padStart(2, "0");
        doc.querySelectorAll("[data-countdown-until]").forEach((el) => {
            const targetTs = Date.parse(el.dataset?.countdownUntil || "");
            const display = el.querySelector?.("[data-countdown-display]") || el;
            if (!Number.isFinite(targetTs)) return;
            const ds = el.dataset || {};
            const [dL, hL, mL, sL, endedLbl] = [
                ds.labelD || "d", ds.labelH || "h", ds.labelM || "m", ds.labelS || "s", ds.labelEnded || "Offer ended",
            ];
            const tick = () => {
                const diff = Math.floor((targetTs - Date.now()) / 1000);
                if (diff <= 0) { display.textContent = endedLbl; el.dataset.countdownExpired = "1"; return false; }
                const [d, h, m, s] = [
                    Math.floor(diff / 86400), Math.floor((diff % 86400) / 3600),
                    Math.floor((diff % 3600) / 60), diff % 60,
                ];
                display.textContent = d > 0
                    ? `${d}${dL} ${pad(h)}${hL} ${pad(m)}${mL} ${pad(s)}${sL}`
                    : `${pad(h)}${hL} ${pad(m)}${mL} ${pad(s)}${sL}`;
                return true;
            };
            if (tick()) { const id = setInterval(() => { if (!tick()) clearInterval(id); }, 1000); }
        });
    }

    /** Binds interactive Lookbook Hotspot pins with Esc dismissal. */
    function initLookbookHotspots() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return;
        const closeAll = (scope) => {
            scope.querySelectorAll?.("[data-hotspot-btn]").forEach((b) => b.setAttribute("aria-expanded", "false"));
            scope.querySelectorAll?.("[data-hotspot-popover]").forEach((p) => { p.hidden = true; });
        };
        doc.querySelectorAll("[data-lookbook-widget]").forEach((widget) => {
            widget.querySelectorAll?.("[data-hotspot-btn]").forEach((btn) => {
                btn.addEventListener("click", (e) => {
                    e.stopPropagation?.();
                    const wasOpen = btn.getAttribute("aria-expanded") === "true";
                    closeAll(widget);
                    if (!wasOpen) {
                        btn.setAttribute("aria-expanded", "true");
                        const pop = btn.closest?.("[data-lookbook-pin]")?.querySelector?.("[data-hotspot-popover]");
                        if (pop) pop.hidden = false;
                    }
                });
            });
            widget.addEventListener?.("keydown", (e) => { if (e.key === "Escape") closeAll(widget); });
        });
    }

    /** Binds horizontal scroll-snap prev/next buttons on `.shop-scroller` and testimonials carousels. */
    function initScrollers() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return;
        const bindPair = (root, trackSel, prevSel, nextSel) => {
            const track = root.querySelector?.(trackSel);
            if (!track?.scrollBy) return;
            const step = () => Math.max(240, Math.floor((track.clientWidth || 320) * 0.8));
            const behavior = () => (isReducedMotionPreferred() ? "auto" : "smooth");
            root.querySelector?.(prevSel)?.addEventListener("click", () => {
                track.scrollBy({ left: -step(), behavior: behavior() });
            });
            root.querySelector?.(nextSel)?.addEventListener("click", () => {
                track.scrollBy({ left: step(), behavior: behavior() });
            });
        };
        doc.querySelectorAll("[data-shop-scroller]").forEach((el) => {
            bindPair(el, "[data-scroller-track]", "[data-scroller-prev]", "[data-scroller-next]");
        });
        doc.querySelectorAll("[data-testimonials-carousel]").forEach((el) => {
            bindPair(el, "[data-testimonial-track]", "[data-testimonial-prev]", "[data-testimonial-next]");
        });
    }

    function resolveProductPrefix(doc) {
        const b = globalThis.AmmonlyUtils?.resolveBasePath?.() ?? doc?.body?.dataset?.basePath ?? "/cms";
        return `${b}/p/`;
    }

    function bindSafeProductLinkPrefetch(doc) {
        const prefetched = new Set();
        const pfx = resolveProductPrefix(doc);
        doc.addEventListener?.("mouseover", (ev) => {
            const href = ev.target?.closest?.(`a[href^="${pfx}"]`)?.getAttribute?.("href") || "";
            if (!href || prefetched.has(href)) return;
            prefetched.add(href);
            const link = doc.createElement("link");
            link.rel = "prefetch";
            link.href = href;
            doc.head?.appendChild(link);
        });
    }

    function initSpeculationRules() {
        const doc = globalThis.document;
        if (!doc) return false;
        if (doc.getElementById("shop-speculation-rules")) return true;
        if (globalThis.trustedTypes) { bindSafeProductLinkPrefetch(doc); return true; }
        if (!globalThis.HTMLScriptElement?.supports?.("speculationrules")) return false;
        const script = doc.createElement("script");
        script.id = "shop-speculation-rules";
        script.type = "speculationrules";
        const nonce = doc.querySelector("script[nonce]")?.getAttribute("nonce");
        if (nonce) script.setAttribute("nonce", nonce);
        script.textContent = JSON.stringify({
            prerender: [{ where: { href_matches: `${resolveProductPrefix(doc)}*` }, eagerness: "moderate" }],
        });
        doc.head?.appendChild(script);
        return true;
    }

    function initCardHoverImages() {
        const doc = globalThis.document;
        if (!doc?.querySelectorAll) return;
        doc.querySelectorAll("[data-card-secondary-img]").forEach((secImg) => {
            const wrap = secImg.closest(".product-card-img-wrap");
            const primImg = wrap?.querySelector(".product-card-img:not([data-card-secondary-img])");
            if (!wrap || !primImg) return;
            const flip = (hover) => {
                (hover ? primImg : secImg).classList.add("d-none");
                (hover ? secImg : primImg).classList.remove("d-none");
            };
            wrap.addEventListener("mouseenter", () => flip(true));
            wrap.addEventListener("mouseleave", () => flip(false));
        });
    }
    function initHomeMerchTabs() {
        const doc = globalThis.document;
        if (!doc) return;
        const groups = new Set();
        const legacy = doc.getElementById("homeMerchTabs");
        if (legacy) groups.add(legacy);
        doc.querySelectorAll?.("[data-merch-tabs]").forEach((g) => groups.add(g));
        groups.forEach((tabs) => {
            const sync = (activeBtn) => {
                if (!activeBtn?.classList) return;
                tabs.querySelectorAll('[role="tab"]').forEach((btn) => {
                    const on = btn === activeBtn;
                    btn.classList.toggle("shop-btn--primary", on);
                    btn.classList.toggle("shop-btn--ghost", !on);
                    btn.classList.toggle("btn-shop-primary", on);
                    btn.classList.toggle("btn-shop-ghost", !on);
                    btn.setAttribute?.("aria-selected", on ? "true" : "false");
                });
            };
            tabs.addEventListener("shown.bs.tab", (e) => sync(e.target));
            tabs.addEventListener("click", (e) => sync(e.target?.closest?.('[role="tab"]') || e.target));
        });
    }
    function initHeroInteractions() {
        initSpeculationRules();
        if (!globalThis.__ammonlyCardHoverDelegated) initCardHoverImages();
        initHomeMerchTabs();
        initHeroSliders();
        initHeroVideoToggles();
        initAnnouncementBars();
        initCountdowns();
        initLookbookHotspots();
        initScrollers();
        const doc = globalThis.document;
        const taxToggle = doc?.getElementById("taxToggle");
        const priceEl = doc?.getElementById("showcasePrice");
        const taxLabelEl = doc?.getElementById("showcaseTaxLabel");
        if (taxToggle && priceEl && taxLabelEl) bindHeroTaxToggle(taxToggle, priceEl, taxLabelEl);
    }
    document.addEventListener?.("htmx:beforeCleanupElement", (event) => {
        const elt = event?.detail?.elt || event?.target;
        if (!elt) return;
        const q = (sel) => elt.querySelectorAll?.(sel) || [];
        [...(elt._stopHeroTimer ? [elt] : []), ...q("[data-hero-slider]")].forEach((s) => s._stopHeroTimer?.());
        [...(elt._announcementTimer ? [elt] : []), ...q("[data-announcement-bar]")].forEach((b) => {
            if (b._announcementTimer) { clearInterval(b._announcementTimer); delete b._announcementTimer; }
        });
    });
    globalThis.AmmonlyShopHero = {
        initSpeculationRules, initCardHoverImages, initHeroSliders, initAnnouncementBars,
        initCountdowns, initLookbookHotspots, initScrollers,
    };
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initHeroInteractions);
    else initHeroInteractions();
})();
