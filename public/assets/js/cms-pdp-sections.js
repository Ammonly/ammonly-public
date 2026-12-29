/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * PDP v2 Content Sections Controller:
 * - Responsive Desktop Tabs <-> Mobile (< 992px) Accessible Accordions
 * - Smooth Jump-to-Reviews
 * - Reviews v2 (interactive star histogram filter, sort, show-more pagination, helpful votes)
 * - Star rating picker for review submission
 * - Horizontal `.shop-scroller` prev/next carousel navigation
 */
(function initShopPdpSections(globalScope) {
    const doc = globalScope.document;
    if (!doc) return;

    function activateSection(paneSelector) {
        if (!paneSelector) return;
        const targetPane = doc.querySelector(paneSelector);
        if (!targetPane) return;

        doc.querySelectorAll("#pdpTabContent .tab-pane").forEach((pane) => {
            const isTarget = pane === targetPane;
            pane.classList.toggle("show", isTarget);
            pane.classList.toggle("active", isTarget);
        });
        doc.querySelectorAll("#pdpTab [data-bs-target]").forEach((tabBtn) => {
            const isTarget = tabBtn.getAttribute("data-bs-target") === paneSelector;
            tabBtn.classList.toggle("active", isTarget);
            tabBtn.setAttribute("aria-selected", isTarget ? "true" : "false");
        });
        doc.querySelectorAll("[data-pdp-acc-target]").forEach((accBtn) => {
            const isTarget = accBtn.getAttribute("data-pdp-acc-target") === paneSelector;
            accBtn.setAttribute("aria-expanded", isTarget ? "true" : "false");
        });
    }

    /** Wires mobile accordion toggles and keeps desktop Bootstrap tabs in sync. */
    function initTabsAndAccordions() {
        const accBtns = doc.querySelectorAll("[data-pdp-acc-target]");
        accBtns.forEach((btn) => {
            btn.addEventListener("click", () => {
                const targetSel = btn.getAttribute("data-pdp-acc-target");
                const pane = targetSel ? doc.querySelector(targetSel) : null;
                if (!pane) return;
                const isOpen = btn.getAttribute("aria-expanded") === "true";
                if (isOpen) {
                    btn.setAttribute("aria-expanded", "false");
                    pane.classList.remove("show", "active");
                } else {
                    activateSection(targetSel);
                }
            });
        });

        doc.querySelectorAll("#pdpTab [data-bs-target]").forEach((tabBtn) => {
            tabBtn.addEventListener("click", () => {
                const sel = tabBtn.getAttribute("data-bs-target");
                if (sel && !globalScope.bootstrap?.Tab) {
                    activateSection(sel);
                }
            });
            tabBtn.addEventListener("shown.bs.tab", () => {
                const sel = tabBtn.getAttribute("data-bs-target");
                doc.querySelectorAll("[data-pdp-acc-target]").forEach((accBtn) => {
                    accBtn.setAttribute(
                        "aria-expanded",
                        accBtn.getAttribute("data-pdp-acc-target") === sel ? "true" : "false"
                    );
                });
            });
        });
    }

    /** Smoothly activates and scrolls to Reviews tab/accordion from Buy Box rating link. */
    function initJumpToReviews() {
        doc.getElementById("jump-to-reviews")?.addEventListener("click", (ev) => {
            ev.preventDefault();
            activateSection("#reviews-pane");
            const pane = doc.getElementById("reviews-pane") || doc.getElementById("reviews-tab");
            pane?.scrollIntoView?.({ behavior: "smooth", block: "start" });
        });
    }

    /** Reviews v2: star histogram filter, sort selector, show-more pagination, helpful votes. */
    function initReviewsV2() {
        const root = doc.querySelector("[data-reviews-root]");
        const listEl = doc.getElementById("pdp-reviews-list");
        if (!root || !listEl) return;

        const pageSize = Math.max(1, Number.parseInt(root.getAttribute("data-reviews-page-size") || "5", 10));
        const filterBtns = Array.from(root.querySelectorAll("[data-review-filter-star]"));
        const sortSelect = doc.getElementById("pdp-reviews-sort");
        const showMoreBtn = doc.getElementById("pdp-reviews-show-more");
        const countEl = doc.getElementById("pdp-reviews-visible-count");
        const clearChip = doc.getElementById("pdp-reviews-filter-clear");
        const clearLabel = doc.getElementById("pdp-reviews-filter-label");
        const resetBtn = doc.getElementById("pdp-reviews-reset-btn");
        const emptyBox = doc.getElementById("pdp-reviews-empty-filter");

        let activeStar = 0;
        let visibleLimit = pageSize;
        const allItems = Array.from(listEl.querySelectorAll("[data-review-item]"));

        const compareItems = (a, b, mode) => {
            const rA = Number.parseInt(a.dataset.rating || "0", 10);
            const rB = Number.parseInt(b.dataset.rating || "0", 10);
            const idA = Number.parseInt(a.dataset.reviewId || "0", 10);
            const idB = Number.parseInt(b.dataset.reviewId || "0", 10);
            const vA = a.dataset.verified === "1" ? 1 : 0;
            const vB = b.dataset.verified === "1" ? 1 : 0;
            if (mode === "highest") return rB - rA || idB - idA;
            if (mode === "lowest") return rA - rB || idB - idA;
            if (mode === "verified") return vB - vA || idB - idA;
            return idB - idA;
        };

        const render = () => {
            const sortMode = sortSelect?.value || "newest";
            const sorted = [...allItems].sort((a, b) => compareItems(a, b, sortMode));
            sorted.forEach((node) => listEl.appendChild(node));

            const matching = sorted.filter((node) => {
                if (activeStar <= 0) return true;
                return Number.parseInt(node.dataset.rating || "0", 10) === activeStar;
            });

            let shown = 0;
            sorted.forEach((node) => {
                const isMatch = matching.includes(node);
                const shouldShow = isMatch && shown < visibleLimit;
                node.classList.toggle("d-none", !shouldShow);
                if (shouldShow) shown += 1;
            });

            if (countEl) {
                const tpl = countEl.dataset.countTpl || "Showing __V__ of __T__";
                countEl.textContent = tpl.replace("__V__", String(shown)).replace("__T__", String(matching.length));
            }
            emptyBox?.classList?.toggle("d-none", matching.length > 0);
            showMoreBtn?.classList?.toggle("d-none", shown >= matching.length);
            clearChip?.classList?.toggle("d-none", activeStar <= 0);
            if (clearLabel && activeStar > 0) clearLabel.textContent = `${activeStar} \u2605`;

            filterBtns.forEach((btn) => {
                const star = Number.parseInt(btn.dataset.reviewFilterStar || "0", 10);
                const on = star === activeStar;
                btn.classList.toggle("is-active", on);
                btn.setAttribute("aria-pressed", on ? "true" : "false");
            });
        };

        const clearFilter = () => {
            activeStar = 0;
            visibleLimit = pageSize;
            render();
        };

        filterBtns.forEach((btn) => btn.addEventListener("click", () => {
            const star = Number.parseInt(btn.dataset.reviewFilterStar || "0", 10);
            activeStar = activeStar === star ? 0 : star;
            visibleLimit = pageSize;
            render();
        }));
        sortSelect?.addEventListener("change", render);
        showMoreBtn?.addEventListener("click", () => {
            visibleLimit += pageSize;
            render();
        });
        clearChip?.addEventListener("click", clearFilter);
        resetBtn?.addEventListener("click", clearFilter);

        root.querySelectorAll("[data-review-helpful-btn]").forEach((btn) => {
            const revId = btn.getAttribute("data-review-helpful-btn") || "";
            const key = `ammonly_rev_helpful_${revId}`;
            const countSpan = btn.querySelector("[data-helpful-count]");
            const textSpan = btn.querySelector("[data-helpful-text]");
            const syncVote = (voted) => {
                btn.setAttribute("aria-pressed", voted ? "true" : "false");
                if (countSpan) countSpan.textContent = voted ? "1" : "0";
                if (textSpan) {
                    textSpan.textContent = voted
                        ? (btn.dataset.thanksLabel || "Marked as helpful")
                        : (btn.dataset.helpfulLabel || "Helpful");
                }
            };
            try {
                if (globalScope.localStorage?.getItem(key) === "1") syncVote(true);
            } catch (err) {
                globalScope.console?.debug?.("Review helpful storage read skipped", err);
            }
            btn.addEventListener("click", () => {
                const next = btn.getAttribute("aria-pressed") !== "true";
                try {
                    if (next) globalScope.localStorage?.setItem(key, "1");
                    else globalScope.localStorage?.removeItem(key);
                } catch (err) {
                    globalScope.console?.debug?.("Review helpful storage write skipped", err);
                }
                syncVote(next);
            });
        });

        render();
    }

    /** Wires horizontal `.shop-scroller` carousel Prev/Next buttons. */
    function initScrollers() {
        doc.querySelectorAll("[data-shop-scroller]").forEach((scroller) => {
            const track = scroller.querySelector("[data-scroller-track]");
            const prevBtn = scroller.querySelector("[data-scroller-prev]");
            const nextBtn = scroller.querySelector("[data-scroller-next]");
            if (!track) return;
            const update = () => {
                const maxScroll = Math.max(0, (track.scrollWidth || 0) - (track.clientWidth || 0));
                if (prevBtn) prevBtn.disabled = (track.scrollLeft || 0) <= 2;
                if (nextBtn) nextBtn.disabled = maxScroll <= 2 || (track.scrollLeft || 0) >= maxScroll - 2;
            };
            const step = (dir) => {
                const delta = Math.max(240, Math.round((track.clientWidth || 320) * 0.8)) * dir;
                if (typeof track.scrollBy === "function") {
                    track.scrollBy({ left: delta, behavior: "smooth" });
                } else {
                    track.scrollLeft = Math.max(0, (track.scrollLeft || 0) + delta);
                }
                update();
            };
            prevBtn?.addEventListener("click", () => step(-1));
            nextBtn?.addEventListener("click", () => step(1));
            track.addEventListener?.("scroll", update, { passive: true });
            update();
        });
    }

    doc.addEventListener("DOMContentLoaded", () => {
        initTabsAndAccordions();
        initJumpToReviews();
        initReviewsV2();
        initScrollers();
    });

    globalScope.AmmonlyShopPdpSections = Object.freeze({
        activateSection,
        initTabsAndAccordions,
        initJumpToReviews,
        initReviewsV2,
        initScrollers,
    });
})(globalThis);
