/**
 * @file public/assets/js/cms-toc-navigator.js
 * @description Universal Multi-Tier (Tier 1..N) Article TOC Navigator: ScrollSpy, reading progress,
 *   collapsible H3 subsections, docked quick-switcher, progressive `1/N` section-view mode
 *   (`hidden="until-found"` + `beforematch` + `beforeprint`), and contextual `[data-cms-back="1"]` guard.
 *   100% pure DOM API (zero `.innerHTML` / `DOMParser`, CSP & TrustedTypes compliant).
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    "use strict";

    function t(key, fallback) {
        const val = globalThis.AmmonlyUtils?.t?.(key, fallback);
        return typeof val === "string" && val !== "" && val !== key ? val : fallback;
    }

    function prefersReducedMotion() {
        return Boolean(globalThis.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches);
    }

    function hasModifierOrNonPrimaryClick(evt) {
        return evt.defaultPrevented || evt.button !== 0
            || evt.ctrlKey || evt.metaKey || evt.shiftKey || evt.altKey;
    }

    function shouldUseHistoryBack(anchor, evt) {
        if (hasModifierOrNonPrimaryClick(evt)) return false;
        const rawRef = typeof document.referrer === "string" ? document.referrer.trim() : "";
        const rawHref = anchor.getAttribute("href") || "";
        if (rawRef === "" || rawHref === "" || (globalThis.history?.length || 0) <= 1) return false;
        try {
            const baseOrigin = globalThis.location?.origin || "http://localhost";
            const refUrl = new URL(rawRef, baseOrigin);
            const targetUrl = new URL(rawHref, baseOrigin);
            return refUrl.origin === baseOrigin && refUrl.pathname === targetUrl.pathname;
        } catch {
            return false;
        }
    }

    function initContextualBackLinks(root) {
        if (typeof globalThis.AmmonlyShopStorefrontUi?.initContextualBackLinks === "function") {
            globalThis.AmmonlyShopStorefrontUi.initContextualBackLinks(root);
            return;
        }
        const links = root.querySelectorAll('a[data-cms-back="1"]');
        for (const link of links) {
            if (link.dataset.cmsBackBound === "1") continue;
            link.dataset.cmsBackBound = "1";
            link.addEventListener("click", (evt) => {
                if (shouldUseHistoryBack(link, evt)) {
                    evt.preventDefault();
                    globalThis.history.back();
                }
            });
        }
    }

    function appendOrCreateLead(prose, currentLead, node) {
        let lead = currentLead;
        if (!lead) {
            lead = document.createElement("div");
            lead.className = "cms-virtual-lead";
            prose.appendChild(lead);
        }
        lead.appendChild(node);
        return lead;
    }

    function partitionProseSections(prose) {
        if (prose.dataset.cmsSectionsPartitioned === "1") {
            return Array.from(prose.querySelectorAll(":scope > .cms-virtual-section"));
        }
        const directH2s = Array.from(prose.children).filter((el) => el.tagName === "H2" && el.id);
        if (directH2s.length < 2) return [];

        prose.dataset.cmsSectionsPartitioned = "1";
        const sections = [];
        let leadWrap = null;
        let currentSec = null;

        for (const node of Array.from(prose.childNodes)) {
            if (node.nodeType === 1 && node.tagName === "H2" && node.id) {
                currentSec = document.createElement("section");
                currentSec.className = "cms-virtual-section";
                currentSec.dataset.cmsSection = String(sections.length);
                currentSec.dataset.sectionHeadingId = node.id;
                sections.push(currentSec);
                prose.appendChild(currentSec);
                currentSec.appendChild(node);
            } else if (currentSec) {
                currentSec.appendChild(node);
            } else {
                leadWrap = appendOrCreateLead(prose, leadWrap, node);
            }
        }
        return sections;
    }

    function attachCollapseToggle(parentLi, groupChildren) {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "cms-toc-collapse-btn";
        btn.setAttribute("aria-expanded", "true");
        btn.setAttribute("aria-label", t("cms_toc_collapse_sub", "Collapse subsections"));
        btn.textContent = "▾";
        btn.addEventListener("click", (evt) => {
            evt.preventDefault();
            evt.stopPropagation();
            const nextState = btn.getAttribute("aria-expanded") !== "true";
            btn.setAttribute("aria-expanded", nextState ? "true" : "false");
            const lblKey = nextState ? "cms_toc_collapse_sub" : "cms_toc_expand_sub";
            const lblFb = nextState ? "Collapse subsections" : "Expand subsections";
            btn.setAttribute("aria-label", t(lblKey, lblFb));
            btn.textContent = nextState ? "▾" : "▸";
            groupChildren.forEach((li) => li.classList.toggle("is-toc-sub-collapsed", !nextState));
        });
        parentLi.classList.add("cms-toc-has-children");
        parentLi.appendChild(btn);
    }

    function buildCollapsibleGroups(tocNav) {
        if (tocNav.dataset.tocCollapsible === "0") return;
        let currentParent = null;
        let children = [];
        for (const li of Array.from(tocNav.querySelectorAll("li"))) {
            const isSub = li.dataset.tocLevel === "3" || li.classList.contains("ps-3");
            if (!isSub) {
                if (currentParent && children.length > 0) attachCollapseToggle(currentParent, children.slice());
                currentParent = li;
                children = [];
            } else if (currentParent) {
                children.push(li);
            }
        }
        if (currentParent && children.length > 0) attachCollapseToggle(currentParent, children.slice());
    }

    function createProgressTrack(tocNav) {
        if (tocNav.dataset.tocProgress === "0") return null;
        const wrap = document.createElement("div");
        wrap.className = "cms-toc-progress";
        wrap.setAttribute("role", "progressbar");
        wrap.setAttribute("aria-label", t("cms_toc_reading_progress", "Reading progress"));
        wrap.setAttribute("aria-valuemin", "0");
        wrap.setAttribute("aria-valuemax", "100");
        wrap.setAttribute("aria-valuenow", "0");
        const bar = document.createElement("div");
        bar.className = "cms-toc-progress-bar";
        wrap.appendChild(bar);
        tocNav.insertBefore(wrap, tocNav.firstChild);
        return { wrap, bar };
    }

    function buildDockedBar(prose, headings, onSelectId) {
        const dock = document.createElement("div");
        dock.className = "cms-toc-dock";
        const icon = document.createElement("i");
        icon.className = "bi bi-list-nested text-info";
        icon.setAttribute("aria-hidden", "true");
        const select = document.createElement("select");
        select.className = "form-select form-select-sm cms-toc-dock-select";
        select.setAttribute("aria-label", t("cms_table_of_contents", "On this page"));
        for (const h of headings) {
            const opt = document.createElement("option");
            opt.value = h.id;
            const rawText = (h.textContent || "").trim();
            opt.textContent = h.tagName === "H3" ? `  — ${rawText}` : rawText;
            select.appendChild(opt);
        }
        select.addEventListener("change", () => onSelectId(select.value, true));
        dock.append(icon, select);
        prose.parentElement?.insertBefore(dock, prose);
        return { dock, select };
    }

    function createModeToolbar(nav, onSwitchMode) {
        const bar = document.createElement("div");
        bar.className = "cms-toc-mode-bar";
        const scrollBtn = document.createElement("button");
        scrollBtn.type = "button";
        scrollBtn.className = "cms-toc-mode-btn";
        scrollBtn.textContent = t("cms_toc_full_article", "Full article");
        const secBtn = document.createElement("button");
        secBtn.type = "button";
        secBtn.className = "cms-toc-mode-btn";
        secBtn.textContent = t("cms_toc_section_view", "Section view");
        const badge = document.createElement("span");
        badge.className = "cms-toc-mode-badge tabular-nums";
        scrollBtn.addEventListener("click", () => onSwitchMode("scroll"));
        secBtn.addEventListener("click", () => onSwitchMode("sections"));
        bar.append(scrollBtn, secBtn, badge);
        const listEl = nav.querySelector("ol, ul");
        if (listEl) nav.insertBefore(bar, listEl);
        else nav.appendChild(bar);
        return { scrollBtn, secBtn, badge };
    }

    function createSectionStepper(prose, onStepDelta) {
        const wrap = document.createElement("nav");
        wrap.className = "cms-section-stepper";
        wrap.setAttribute("aria-label", t("cms_toc_section_view", "Section view"));
        const prevBtn = document.createElement("button");
        prevBtn.type = "button";
        prevBtn.className = "btn btn-sm btn-outline-secondary cms-section-prev";
        prevBtn.textContent = `← ${t("cms_toc_prev_section", "Previous section")}`;
        const counter = document.createElement("span");
        counter.className = "small fw-semibold text-body-secondary tabular-nums cms-section-counter";
        const nextBtn = document.createElement("button");
        nextBtn.type = "button";
        nextBtn.className = "btn btn-sm btn-outline-primary cms-section-next";
        nextBtn.textContent = `${t("cms_toc_next_section", "Next section")} →`;
        prevBtn.addEventListener("click", () => onStepDelta(-1));
        nextBtn.addEventListener("click", () => onStepDelta(1));
        wrap.append(prevBtn, counter, nextBtn);
        prose.after(wrap);
        return { wrap, prevBtn, counter, nextBtn };
    }

    function updateTocLinksSelection(tocNavs, dockUi, id) {
        if (!id) return;
        for (const nav of tocNavs) {
            nav.querySelectorAll('a[href^="#"]').forEach((a) => {
                const match = a.getAttribute("href") === `#${id}`;
                a.classList.toggle("is-active", match);
                if (match) a.setAttribute("aria-current", "location");
                else a.removeAttribute("aria-current");
            });
        }
        if (dockUi && dockUi.select.value !== id) dockUi.select.value = id;
    }

    function applySectionStateUi(state) {
        const isSec = state.mode === "sections" && state.sections.length >= 2;
        state.prose.dataset.cmsActiveMode = isSec ? "sections" : "scroll";
        state.sections.forEach((sec, idx) => {
            const hide = isSec && idx !== state.activeSecIdx;
            sec.classList.toggle("is-section-hidden", hide);
            if (hide) sec.setAttribute("hidden", "until-found");
            else sec.removeAttribute("hidden");
        });
        state.modeControls.forEach((ctrl) => {
            ctrl.scrollBtn.classList.toggle("is-active", !isSec);
            ctrl.scrollBtn.setAttribute("aria-pressed", !isSec ? "true" : "false");
            ctrl.secBtn.classList.toggle("is-active", isSec);
            ctrl.secBtn.setAttribute("aria-pressed", isSec ? "true" : "false");
            ctrl.badge.textContent = `${state.activeSecIdx + 1}/${state.sections.length}`;
            ctrl.badge.hidden = !isSec;
        });
        if (!state.stepperUi) return;
        state.stepperUi.wrap.hidden = !isSec;
        state.stepperUi.prevBtn.disabled = state.activeSecIdx <= 0;
        state.stepperUi.nextBtn.disabled = state.activeSecIdx >= state.sections.length - 1;
        const tpl = t("cms_toc_section_of", "Section {current} of {total}");
        state.stepperUi.counter.textContent = tpl
            .replace("{current}", String(state.activeSecIdx + 1))
            .replace("{total}", String(state.sections.length));
    }

    function bindTocClickAndObserver(tocNavs, headings, onSelectLink, onHeadingVisible) {
        for (const nav of tocNavs) {
            nav.addEventListener("click", (evt) => {
                const link = evt.target instanceof Element ? evt.target.closest('a[href^="#"]') : null;
                const rawHash = link ? (link.getAttribute("href") || "").slice(1) : "";
                if (!rawHash) return;
                evt.preventDefault();
                onSelectLink(rawHash, true);
            });
        }
        if (typeof globalThis.IntersectionObserver !== "function") return;
        const io = new globalThis.IntersectionObserver(
            (entries) => {
                const hit = entries.find((e) => e.isIntersecting && e.target.id);
                if (hit) onHeadingVisible(hit.target.id);
            },
            { rootMargin: "-80px 0px -65% 0px", threshold: [0, 1] }
        );
        headings.forEach((h) => io.observe(h));
    }

    function bindWindowScrollAndPrint(state, progressBars, navigateToHeading) {
        const updateScroll = () => {
            const rect = state.prose.getBoundingClientRect();
            const vh = globalThis.innerHeight || 800;
            const total = Math.max(1, rect.height - vh * 0.5);
            const pct = Math.max(0, Math.min(100, Math.round(((-rect.top + vh * 0.25) / total) * 100)));
            for (const p of progressBars) {
                p.bar.style.width = `${pct}%`;
                p.wrap.setAttribute("aria-valuenow", String(pct));
            }
            if (state.dockUi && state.tocNavs[0]) {
                const tocRect = state.tocNavs[0].getBoundingClientRect();
                state.dockUi.dock.classList.toggle("is-visible", tocRect.bottom < 64 && rect.bottom > 180);
            }
        };
        globalThis.addEventListener?.("scroll", updateScroll, { passive: true });
        globalThis.addEventListener?.("hashchange", () => {
            const h = (globalThis.location?.hash || "").replace(/^#/, "");
            if (h) navigateToHeading(h, true);
        });
        globalThis.addEventListener?.("beforeprint", () => {
            state.sections.forEach((sec) => {
                sec.removeAttribute("hidden");
                sec.classList.remove("is-section-hidden");
            });
        });
    }

    function wireMultiSectionControls(state, headings, navigateToHeading, setActive) {
        if (state.sections.length < 2) return;
        state.sections.forEach((sec, idx) => {
            sec.addEventListener("beforematch", () => {
                state.activeSecIdx = idx;
                applySectionStateUi(state);
                setActive(sec.dataset.sectionHeadingId || headings[0].id);
            });
        });
        const switchMode = (nextMode) => { state.mode = nextMode; applySectionStateUi(state); };
        state.tocNavs.forEach((nav) => state.modeControls.push(createModeToolbar(nav, switchMode)));
        state.stepperUi = createSectionStepper(state.prose, (delta) => {
            const nextIdx = state.activeSecIdx + delta;
            if (nextIdx >= 0 && nextIdx < state.sections.length) {
                navigateToHeading(state.sections[nextIdx].dataset.sectionHeadingId, true);
            }
        });
        applySectionStateUi(state);
    }

    function initArticleNavigator(scope) {
        const prose = scope.querySelector(".shop-page-body, .cms-article-body, .cms-blog-prose, .tpl-article-content");
        const tocNavs = Array.from(scope.querySelectorAll(".cms-article-toc, .cms-plugin-toc"));
        const headings = prose ? Array.from(prose.querySelectorAll("h2[id], h3[id]")) : [];
        if (!prose || tocNavs.length === 0 || headings.length === 0 || prose.dataset.cmsTocBound === "1") return null;
        prose.dataset.cmsTocBound = "1";

        const hasPluginToc = tocNavs.some((nav) => nav.classList.contains("cms-plugin-toc"));
        if (hasPluginToc) {
            tocNavs.filter((n) => n.classList.contains("cms-article-toc"))
                .forEach((n) => n.classList.add("cms-toc-inline-responsive"));
        }
        const progressBars = tocNavs.map(createProgressTrack).filter(Boolean);
        tocNavs.forEach(buildCollapsibleGroups);

        const sections = partitionProseSections(prose);
        const headingToSec = new Map();
        sections.forEach((sec, idx) => {
            sec.querySelectorAll("h2[id], h3[id]").forEach((h) => headingToSec.set(h.id, idx));
        });
        const initAttr = tocNavs.find((n) => n.dataset.tocMode)?.dataset.tocMode || "scroll";
        const state = {
            prose, tocNavs, sections, modeControls: [], stepperUi: null, dockUi: null,
            mode: sections.length >= 2 && initAttr === "sections" ? "sections" : "scroll",
            activeSecIdx: 0,
        };
        const setActive = (id) => updateTocLinksSelection(tocNavs, state.dockUi, id);
        const navigateToHeading = (id, scroll) => {
            const target = prose.querySelector(`#${CSS?.escape ? CSS.escape(id) : id}`) || document.getElementById(id);
            if (!target) return;
            if (headingToSec.has(id)) {
                state.activeSecIdx = headingToSec.get(id);
                if (state.mode === "sections") applySectionStateUi(state);
            }
            setActive(id);
            globalThis.history?.replaceState?.(null, "", `#${id}`);
            if (scroll && typeof target.scrollIntoView === "function") {
                target.scrollIntoView({ behavior: prefersReducedMotion() ? "auto" : "smooth", block: "start" });
            }
        };

        state.dockUi = !hasPluginToc && headings.length >= 2
            ? buildDockedBar(prose, headings, navigateToHeading)
            : null;
        wireMultiSectionControls(state, headings, navigateToHeading, setActive);
        bindTocClickAndObserver(tocNavs, headings, navigateToHeading, setActive);
        bindWindowScrollAndPrint(state, progressBars, navigateToHeading);

        const initHash = (globalThis.location?.hash || "").replace(/^#/, "");
        if (initHash && headingToSec.has(initHash)) navigateToHeading(initHash, false);
        else setActive(headings[0].id);

        return { setMode: (m) => { state.mode = m; applySectionStateUi(state); }, navigateToHeading };
    }

    function initAll(root) {
        const scope = root instanceof Element || root instanceof Document ? root : document;
        initContextualBackLinks(scope);
        return initArticleNavigator(scope);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => initAll(document));
    } else {
        initAll(document);
    }
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));

    globalThis.AmmonlyCmsTocNavigator = { initAll, initArticleNavigator, initContextualBackLinks };
})();
