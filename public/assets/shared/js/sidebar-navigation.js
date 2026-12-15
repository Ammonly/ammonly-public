/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/sidebar-navigation.js
 * @description Manages accordion state with single active group + explorer group and collapsible top categories.
 */

(function () {
    "use strict";

    /**
     * Resolves the ID of the module dropdown collapse group containing the currently active module link.
     */
    function getActiveGroupId(accordion) {
        const activeLink = accordion.querySelector(
            ".sidebar-subitem-link.active, .nav-link.active:not(.sidebar-pinned-link)"
        );
        const parentCollapse = activeLink?.closest(".dropdown-menu.collapse");
        return parentCollapse?.id || null;
    }

    /** Closes previously opened non-active explorer groups when a new module group is shown. */
    function collapseOtherExplorerGroups(accordion, newlyOpenedId) {
        const newlyOpenedEl = document.getElementById(newlyOpenedId);
        if (!newlyOpenedEl || !newlyOpenedEl.classList.contains("dropdown-menu")) return;
        const activeGroupId = getActiveGroupId(accordion);
        accordion.querySelectorAll(".dropdown-menu.collapse.show").forEach((collapseEl) => {
            const elId = collapseEl.id;
            if (elId !== activeGroupId && elId !== newlyOpenedId) {
                collapseEl.classList.remove("show");
                const toggleBtn = accordion.querySelector(`button[data-bs-target="#${elId}"]`);
                if (toggleBtn) {
                    toggleBtn.classList.add("collapsed");
                    toggleBtn.setAttribute("aria-expanded", "false");
                }
            }
        });
    }

    /**
     * Closes all other top-level categories and their dropdowns when another category is opened.
     */
    function collapseOtherCategories(accordion, targetCategoryId) {
        const categoryCollapses = accordion.querySelectorAll(".nav-category-collapse");
        categoryCollapses.forEach((catEl) => {
            if (catEl.id !== targetCategoryId) {
                catEl.classList.remove("show");
                const toggleBtn = accordion.querySelector(
                    `button[data-bs-target="#${catEl.id}"]`
                );
                if (toggleBtn) {
                    toggleBtn.classList.add("collapsed");
                    toggleBtn.setAttribute("aria-expanded", "false");
                }
                catEl.querySelectorAll(".dropdown-menu.collapse.show").forEach((sub) => {
                    sub.classList.remove("show");
                    const subBtn = accordion.querySelector(
                        `button[data-bs-target="#${sub.id}"]`
                    );
                    if (subBtn) {
                        subBtn.classList.add("collapsed");
                        subBtn.setAttribute("aria-expanded", "false");
                    }
                });
            }
        });
    }

    /**
     * Synchronizes top-level categories (.nav-category-collapse) state based on active link.
     */
    function syncCategoryStates(accordion) {
        const categoryCollapses = accordion.querySelectorAll(".nav-category-collapse");
        if (categoryCollapses.length === 0) {
            return;
        }

        let activeCat = null;
        categoryCollapses.forEach((catEl) => {
            if (catEl.querySelector(".active")) {
                activeCat = catEl;
            }
        });

        if (!activeCat) {
            const currentScope = accordion.dataset.currentScope || "admin";
            categoryCollapses.forEach((catEl) => {
                const btn = accordion.querySelector(`button[data-bs-target="#${catEl.id}"]`);
                const isClient = btn && btn.classList.contains("nav-category-badge--client");
                if ((currentScope === "client" && isClient) || (currentScope !== "client" && !isClient)) {
                    activeCat = catEl;
                }
            });
        }

        categoryCollapses.forEach((catEl) => {
            const toggleBtn = accordion.querySelector(`button[data-bs-target="#${catEl.id}"]`);
            if (catEl === activeCat) {
                catEl.classList.add("show");
                if (toggleBtn) {
                    toggleBtn.classList.remove("collapsed");
                    toggleBtn.setAttribute("aria-expanded", "true");
                }
            } else {
                catEl.classList.remove("show");
                if (toggleBtn) {
                    toggleBtn.classList.add("collapsed");
                    toggleBtn.setAttribute("aria-expanded", "false");
                }
                catEl.querySelectorAll(".dropdown-menu.collapse.show").forEach((sub) => {
                    sub.classList.remove("show");
                    const subBtn = accordion.querySelector(`button[data-bs-target="#${sub.id}"]`);
                    if (subBtn) {
                        subBtn.classList.add("collapsed");
                        subBtn.setAttribute("aria-expanded", "false");
                    }
                });
            }
        });
    }

    /**
     * Checks if a navigation link route matches the current path.
     *
     * @param {string} href Target link href attribute.
     * @param {string} currentPath Current window location pathname.
     * @param {boolean} allowCleanMatch Whether to allow de-scoped module matching.
     * @returns {boolean} True if route should be considered active.
     */
    function collectKnownSidebarTierSlugs() {
        const knownSlugs = new Set(["panel", "helpdesk", "crm", "shop"]);
        const dynTier = String(
            document.getElementById("sidebar-menu-accordion")?.dataset?.appTier
            || document.body?.dataset?.appTier
            || document.documentElement?.getAttribute("data-tier")
            || ""
        ).trim().toLowerCase();
        if (/^[a-z][a-z0-9_-]{1,31}$/.test(dynTier)) knownSlugs.add(dynTier);
        const switcher = document.getElementById("sidebar-tier-switcher");
        Array.from(switcher?.options || []).forEach((opt) => {
            const v = String(opt?.value || "").trim().toLowerCase();
            if (/^[a-z][a-z0-9_-]{1,31}$/.test(v)) knownSlugs.add(v);
        });
        return knownSlugs;
    }

    function normalizeSidebarCurrentPath(rawPath) {
        const path = String(rawPath || "/");
        const activeTier = String(
            document.getElementById("sidebar-menu-accordion")?.dataset?.appTier
            || document.body?.dataset?.appTier
            || document.documentElement?.getAttribute("data-tier")
            || ""
        ).trim().toLowerCase();
        if (activeTier === "shop") return path;
        if (path === "/") return "/dashboard";
        const slugs = Array.from(collectKnownSidebarTierSlugs());
        const rootTier = new RegExp(`^\\/(${slugs.join("|")})\\/?$`).exec(path)?.[1];
        return rootTier && rootTier !== "shop" ? `/${rootTier}/dashboard` : path;
    }

    function matchesNormalizedTierRoute(href, currentPath) {
        const tierRe = new RegExp(`^\\/(${Array.from(collectKnownSidebarTierSlugs()).join("|")})\\/`);
        const normHref = href.replace(tierRe, "/");
        const normCurrent = currentPath.replace(tierRe, "/");
        if (normHref === "/") return false;
        const isExact = normCurrent === normHref;
        const isPrefix = normHref !== "/dashboard" && normCurrent.startsWith(normHref + "/");
        if (!isExact && !isPrefix) return false;
        const currentTier = (tierRe.exec(currentPath) || [])[1] || "";
        const hrefTier = (tierRe.exec(href) || [])[1] || "";
        return !(currentTier && hrefTier && currentTier !== hrefTier);
    }

    function isRouteMatch(href, currentPath, allowCleanMatch) {
        if (!href || href === "#") return false;
        if (href === currentPath) return true;
        if (href !== "/" && href !== "/dashboard" && currentPath.startsWith(href + "/")) return true;
        if (!allowCleanMatch || !matchesNormalizedTierRoute(href, currentPath)) return false;

        return true;
    }

    /**
     * Resolves the navigation source ('pinned' or 'menu') from sessionStorage or cookie.
     *
     * @returns {string} Navigation source identifier.
     */
    function getNavSource() {
        try {
            const sessionVal = globalThis.sessionStorage?.getItem("ammonly_nav_source");
            if (sessionVal === "pinned" || sessionVal === "menu") {
                return sessionVal;
            }
            const match = document.cookie.match(/(?:^|;\s*)ammonly_nav_source=([^;]+)/);
            if (match?.[1]) {
                const cookieVal = decodeURIComponent(match[1]);
                if (cookieVal === "pinned" || cookieVal === "menu") {
                    return cookieVal;
                }
            }
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
        return "menu";
    }

    function persistNavSource(source) {
        try {
            globalThis.sessionStorage?.setItem("ammonly_nav_source", source);
            const secureAttr = globalThis.location?.protocol === "https:" ? "; Secure" : "";
            document.cookie = `ammonly_nav_source=${source}; path=/; SameSite=Lax${secureAttr}`;
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
    }

    function resolveScrollStorageKey() {
        const tier = document.getElementById("sidebar-menu-accordion")?.dataset?.appTier
            || document.body?.dataset?.appTier || "panel";
        return `ammonly_sidebar_scroll_${tier}`;
    }

    function persistSidebarScroll() {
        try {
            const scroller = document.getElementById("sidebar-menu");
            if (scroller && typeof scroller.scrollTop === "number") {
                globalThis.sessionStorage?.setItem(resolveScrollStorageKey(), String(Math.max(0, scroller.scrollTop)));
            }
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
    }

    function restoreSidebarScroll() {
        try {
            const scroller = document.getElementById("sidebar-menu");
            const raw = globalThis.sessionStorage?.getItem(resolveScrollStorageKey());
            const saved = raw !== null && raw !== undefined ? Number.parseInt(raw, 10) : Number.NaN;
            if (scroller && Number.isFinite(saved) && saved > 0) {
                scroller.scrollTop = saved;
            }
        } catch (e) {
            globalThis.AmmonlyDebug?.(e);
        }
    }

    function initClickSourceTracking() {
        document.addEventListener("click", (event) => {
            const link = event.target?.closest?.("a");
            if (!link) {
                return;
            }
            const isPinned = link.closest("#sidebar-pinned-items-container")
                || link.classList.contains("sidebar-pinned-link");
            if (isPinned) {
                persistNavSource("pinned");
                persistSidebarScroll();
            } else if (link.closest("#sidebar-menu-accordion")) {
                persistNavSource("menu");
                persistSidebarScroll();
            }
        }, true);
        document.getElementById("sidebar-menu")?.addEventListener?.("scroll", persistSidebarScroll, { passive: true });
    }

    /**
     * Activates a matching navigation link and optionally expands its parent group accordion.
     *
     * @param {HTMLElement} link Active navigation link element.
     * @param {boolean} expandParent Whether to expand parent group dropdown collapse.
     */
    function activateNavLink(link, expandParent = true) {
        link.classList.add("active");
        if (!expandParent) {
            return;
        }

        const parentCollapse = link.closest(".dropdown-menu.collapse");
        if (parentCollapse) {
            parentCollapse.classList.add("show");
            const toggleBtn = document.querySelector(`button[data-bs-target="#${parentCollapse.id}"]`);
            if (toggleBtn) {
                toggleBtn.classList.remove("collapsed");
                toggleBtn.setAttribute("aria-expanded", "true");
            }
        }
    }

    function findMatchingSidebarLink(navLinks, currentPath) {
        for (const allowDeScoped of [false, true]) {
            for (const link of navLinks) {
                if (isRouteMatch(link.getAttribute("href"), currentPath, allowDeScoped)) {
                    return link;
                }
            }
        }
        return null;
    }

    function syncExpandedGroupsForActiveLink(accordion, activeLink) {
        const isPinnedSource = getNavSource() === "pinned";
        activateNavLink(activeLink, !isPinnedSource);
        const activeGroupId = isPinnedSource ? null : getActiveGroupId(accordion);
        if (!isPinnedSource && !activeGroupId) {
            return;
        }
        accordion.querySelectorAll(".dropdown-menu.collapse.show").forEach((collapseEl) => {
            if (!isPinnedSource && collapseEl.id === activeGroupId) {
                return;
            }
            collapseEl.classList.remove("show");
            const toggleBtn = accordion.querySelector(`button[data-bs-target="#${collapseEl.id}"]`);
            if (toggleBtn) {
                toggleBtn.classList.add("collapsed");
                toggleBtn.setAttribute("aria-expanded", "false");
            }
        });
    }

    /**
     * Synchronizes active route link in sidebar on page load or after HTMX swaps.
     * Ensures only the current active group is expanded on fresh page navigation.
     */
    function syncSidebarState() {
        const accordion = document.getElementById("sidebar-menu-accordion");
        if (!accordion) return;
        const navLinks = accordion.querySelectorAll(".nav-link:not(.sidebar-pinned-link), .sidebar-subitem-link");
        const activeLink = findMatchingSidebarLink(navLinks, normalizeSidebarCurrentPath(globalThis.location.pathname));
        if (activeLink) syncExpandedGroupsForActiveLink(accordion, activeLink);
        syncCategoryStates(accordion);
    }

    /**
     * Initializes Bootstrap collapse listeners for single-explorer accordion and top-level categories.
     */
    function initCollapseListeners() {
        const accordion = document.getElementById("sidebar-menu-accordion");
        if (!accordion || accordion.dataset.listenersBound === "true") {
            return;
        }

        accordion.dataset.listenersBound = "true";

        const handleCollapse = (event) => {
            const target = event.target;
            if (!target || !target.id) {
                return;
            }
            if (target.classList.contains("dropdown-menu")) {
                collapseOtherExplorerGroups(accordion, target.id);
                const parentCat = target.closest(".nav-category-collapse");
                if (parentCat) {
                    collapseOtherCategories(accordion, parentCat.id);
                }
            } else if (target.classList.contains("nav-category-collapse")) {
                collapseOtherCategories(accordion, target.id);
            }
        };

        accordion.addEventListener("show.bs.collapse", handleCollapse);
        accordion.addEventListener("shown.bs.collapse", handleCollapse);
    }

    function markSidebarReady() {
        const accordion = document.getElementById("sidebar-menu-accordion");
        if (!accordion) return;
        const activate = () => { accordion.dataset.sidebarReady = "true"; };
        if (typeof globalThis.requestAnimationFrame === "function") {
            globalThis.requestAnimationFrame(activate);
        } else {
            activate();
        }
    }

    function init() {
        initClickSourceTracking();
        syncSidebarState();
        restoreSidebarScroll();
        initCollapseListeners();
        markSidebarReady();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }

    document.body?.addEventListener("htmx:afterOnLoad", syncSidebarState);
})();
