/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Map Controls & Theme Manager
 *
 * Handles dark/light theme switching, hybrid MapTiler fallback tile layers,
 * zoom/center controls, sidebar collapse toggling, fullscreen mode, and sidebar tabs.
 *
 * @package App\Modules\Map
 */

(function () {
    const POLAND_BOUNDS = [
        [49.00, 14.12],
        [54.90, 24.15],
    ];
    const POLAND_CENTER = [52.0693, 19.4803];

    /**
     * Updates active tile layer URLs according to dark or light mode.
     *
     * @param {Object} state Map state reference.
     * @param {boolean} isDark Dark mode flag.
     */
    function updateThemeLayers(state, isDark) {
        const targetUrl = isDark ? state.tileDarkUrl : state.tileLightUrl;
        if (state.tileLayer && targetUrl) {
            state.tileLayer.setUrl(targetUrl);
        }

        if (state.tileMaptilerLayer) {
            const maptilerTarget = isDark ? state.tileMaptilerDarkUrl : state.tileMaptilerLightUrl;
            if (maptilerTarget) {
                state.tileMaptilerLayer.setUrl(maptilerTarget);
            }
        }
    }

    /**
     * Toggles DOM element styling and toggle button state for map theme.
     *
     * @param {boolean} isDark Dark mode flag.
     */
    function updateThemeDom(isDark) {
        const mapEl = document.getElementById("ammonly-map-canvas");
        if (mapEl) {
            mapEl.classList.toggle("ammonly-map-canvas--dark", isDark);
            mapEl.classList.toggle("ammonly-map--dark", isDark);
            const parent = mapEl.closest(".ammonly-map-container");
            if (parent) {
                parent.classList.toggle("ammonly-map-container--dark", isDark);
                parent.classList.toggle("ammonly-map-theme--dark", isDark);
            }
        }

        const iconEl = document.getElementById("map-theme-icon");
        const btnTheme = document.getElementById("btn-map-theme-toggle");
        if (iconEl) {
            iconEl.className = isDark ? "bi bi-sun-fill text-warning" : "bi bi-moon-stars text-primary";
        }
        if (btnTheme) {
            const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
            const title = isDark ? __t("Switch to light map theme") : __t("Switch to dark map theme");
            btnTheme.setAttribute("title", title);
            btnTheme.setAttribute("aria-label", title);
        }
    }

    /**
     * Toggles map tile layer between dark and light modes.
     *
     * @param {Object} state Map state reference.
     * @param {boolean} isDark Dark mode flag.
     * @param {boolean} persist Whether to persist choice to localStorage.
     */
    function setMapTheme(state, isDark, persist) {
        state.isDark = isDark;
        if (persist) {
            globalThis.localStorage.setItem("ammonly-map-theme", isDark ? "dark" : "light");
        }

        updateThemeLayers(state, isDark);
        updateThemeDom(isDark);
    }

    /**
     * Toggles global MapTiler fallback layer when navigating outside Poland bounds.
     *
     * @param {Object} state Map state reference.
     */
    function updateHybridTileLayer(state) {
        if (!state.map) {
            return;
        }

        const activeMaptilerUrl = state.isDark ? state.tileMaptilerDarkUrl : state.tileMaptilerLightUrl;
        if (!activeMaptilerUrl) {
            return;
        }

        const center = state.map.getCenter();
        const polandBounds = globalThis.L.latLngBounds(POLAND_BOUNDS);
        const isOutsidePoland = !polandBounds.contains(center) || state.map.getZoom() < 6;

        if (isOutsidePoland && !state.tileMaptilerLayer) {
            state.tileMaptilerLayer = globalThis.L.tileLayer(activeMaptilerUrl, {
                maxZoom: 18,
                minZoom: 2,
                updateWhenIdle: true,
                keepBuffer: 6,
            }).addTo(state.map);
            if (state.tileLayer) {
                state.tileMaptilerLayer.bringToBack();
            }
        } else if (!isOutsidePoland && state.tileMaptilerLayer) {
            state.map.removeLayer(state.tileMaptilerLayer);
            state.tileMaptilerLayer = null;
        }
    }

    /**
     * Initializes theme toggle button and synchronizes with Tabler layout theme.
     *
     * @param {Object} state Map state reference.
     */
    function initThemeToggle(state) {
        const btnTheme = document.getElementById("btn-map-theme-toggle");
        if (btnTheme) {
            setMapTheme(state, state.isDark, false);
            btnTheme.addEventListener("click", () => {
                setMapTheme(state, !state.isDark, true);
            });
        }

        state._themeObserver?.disconnect();
        const observer = new MutationObserver((mutations) => {
            mutations.forEach((m) => {
                if (m.type === "attributes" && m.attributeName === "data-bs-theme") {
                    const hasUserOverride = globalThis.localStorage.getItem("ammonly-map-theme") !== null;
                    if (!hasUserOverride) {
                        const isDocDark = document.documentElement.dataset.bsTheme === "dark";
                        setMapTheme(state, isDocDark, false);
                    }
                }
            });
        });
        observer.observe(document.documentElement, { attributes: true });
        state._themeObserver = observer;
        document.addEventListener?.("htmx:beforeCleanupElement", (event) => {
            const elt = event?.detail?.elt || event?.target;
            if (elt && (elt.classList?.contains("ammonly-map-layout") || elt.querySelector?.(".ammonly-map-layout"))) {
                observer.disconnect();
            }
        }, { once: true });
    }

    /**
     * Sets up custom map buttons (zoom in/out, fit bounds, sidebar toggle, fullscreen).
     *
     * @param {Object} state Map state reference.
     */
    function initMapControls(state) {
        const btnZoomIn = document.getElementById("btn-map-zoom-in");
        const btnZoomOut = document.getElementById("btn-map-zoom-out");
        const btnCenter = document.getElementById("btn-map-center-poland");
        const btnHeaderFit = document.getElementById("btn-header-fit-poland");
        const btnToggleSidebar = document.getElementById("btn-map-toggle-sidebar");
        const btnCollapseSidebar = document.getElementById("btn-collapse-sidebar");
        const btnFullscreen = document.getElementById("btn-map-fullscreen");
        const sidebar = document.getElementById("ammonly-map-sidebar");
        const layoutEl = document.querySelector(".ammonly-map-layout");

        function fitPolandView() {
            const polandBounds = globalThis.L.latLngBounds(POLAND_BOUNDS);
            state.map?.fitBounds(polandBounds, { padding: [20, 20] });
        }

        function syncOuterWorkspaceAside(sidebarEl, collapsed) {
            const shellAside = sidebarEl.closest?.(".ammonly-sidebar-right, .ammonly-workspace-left");
            if (!shellAside) {
                return;
            }
            shellAside.classList.toggle("is-aside-hidden", collapsed);
            shellAside.classList.remove("is-mobile-aside-open");
            const gridEl = shellAside.closest?.(".ammonly-workspace-grid");
            const isLeft = shellAside.classList.contains("ammonly-workspace-left");
            gridEl?.classList.toggle(isLeft ? "is-left-aside-hidden" : "is-right-aside-hidden", collapsed);
        }

        function updateMapSidebarToggleButton(btn, sidebarEl, collapsed) {
            if (!btn) {
                return;
            }
            const isLeft = sidebarEl?.dataset?.mapSidebarSide === "left";
            const openIcon = isLeft ? "bi bi-layout-sidebar-inset" : "bi bi-layout-sidebar-inset-reverse";
            const closedIcon = isLeft ? "bi bi-layout-sidebar" : "bi bi-layout-sidebar-reverse";
            const icon = btn.querySelector("i");
            if (icon) {
                icon.className = collapsed ? closedIcon : openIcon;
            }
            const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
            const label = collapsed ? __t("Show side panel") : __t("Hide side panel");
            btn.setAttribute("title", label);
            btn.setAttribute("aria-label", label);
        }

        function toggleSidebar(forceState) {
            if (!sidebar) {
                return;
            }
            const isCurrentlyCollapsed = sidebar.classList.contains("ammonly-map-sidebar--collapsed");
            const shouldCollapse = typeof forceState === "boolean" ? forceState : !isCurrentlyCollapsed;
            sidebar.classList.toggle("ammonly-map-sidebar--collapsed", shouldCollapse);
            syncOuterWorkspaceAside(sidebar, shouldCollapse);
            updateMapSidebarToggleButton(btnToggleSidebar, sidebar, shouldCollapse);

            globalThis.localStorage.setItem("ammonly-map-sidebar-collapsed", shouldCollapse ? "1" : "0");
            setTimeout(() => {
                state.map?.invalidateSize();
            }, 300);
        }

        if (btnZoomIn) {
            btnZoomIn.addEventListener("click", () => state.map?.zoomIn());
        }
        if (btnZoomOut) {
            btnZoomOut.addEventListener("click", () => state.map?.zoomOut());
        }
        if (btnCenter) {
            btnCenter.addEventListener("click", fitPolandView);
        }
        if (btnHeaderFit) {
            btnHeaderFit.addEventListener("click", fitPolandView);
        }
        if (btnToggleSidebar) {
            btnToggleSidebar.addEventListener("click", () => toggleSidebar());
        }
        if (btnCollapseSidebar) {
            btnCollapseSidebar.addEventListener("click", () => toggleSidebar(true));
        }

        const savedSidebar = globalThis.localStorage.getItem("ammonly-map-sidebar-collapsed");
        if (savedSidebar === "1" && sidebar) {
            toggleSidebar(true);
        }

        const fsTarget = sidebar?.closest?.(".ammonly-workspace-grid") || layoutEl;
        if (btnFullscreen && fsTarget) {
            setupFullscreenHandler(btnFullscreen, fsTarget, state);
        }
    }

    /**
     * Attaches fullscreen change listeners.
     *
     * @param {HTMLElement} btnFullscreen Fullscreen toggle button.
     * @param {HTMLElement} layoutEl Map container layout element.
     * @param {Object} state Map state reference.
     */
    function setupFullscreenHandler(btnFullscreen, layoutEl, state) {
        const onFullscreenError = (err) => {
            if (globalThis.console?.debug) {
                globalThis.console.debug("Fullscreen toggle rejected:", err);
            }
        };
        btnFullscreen.addEventListener("click", () => {
            if (!document.fullscreenElement) {
                layoutEl.requestFullscreen().catch(onFullscreenError);
            } else {
                document.exitFullscreen().catch(onFullscreenError);
            }
        });

        document.addEventListener("fullscreenchange", () => {
            const isFs = document.fullscreenElement === layoutEl;
            const fsIcon = btnFullscreen.querySelector("i");
            if (fsIcon) {
                fsIcon.className = isFs ? "bi bi-fullscreen-exit text-warning" : "bi bi-arrows-fullscreen";
            }
            const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
            const fsLabel = isFs ? __t("Exit fullscreen") : __t("Fullscreen");
            btnFullscreen.setAttribute("title", fsLabel);
            btnFullscreen.setAttribute("aria-label", fsLabel);
            setTimeout(() => {
                state.map?.invalidateSize();
            }, 150);
        });
    }

    /**
     * Switches active tab button and visible pane.
     *
     * @param {HTMLElement} btn Clicked button element.
     * @param {NodeList} tabBtns All tab button elements.
     * @param {NodeList} tabPanes All tab pane elements.
     */
    function switchSidebarTab(btn, tabBtns, tabPanes) {
        const targetId = btn.dataset.tabTarget;
        for (const b of tabBtns) {
            b.classList.remove("ammonly-map-sidebar__tab-btn--active");
        }
        for (const p of tabPanes) {
            p.classList.add("d-none");
        }
        btn.classList.add("ammonly-map-sidebar__tab-btn--active");
        const targetPane = document.getElementById(targetId);
        if (targetPane) {
            targetPane.classList.remove("d-none");
        }
    }

    /**
     * Initializes sidebar tab switching.
     */
    function initTabs() {
        const tabBtns = document.querySelectorAll(".ammonly-map-sidebar__tab-btn");
        const tabPanes = document.querySelectorAll(".ammonly-map-tab-pane");

        tabBtns.forEach((btn) => {
            btn.addEventListener("click", () => switchSidebarTab(btn, tabBtns, tabPanes));
        });
    }

    globalThis.AmmonlyMapControls = Object.freeze({
        POLAND_BOUNDS,
        POLAND_CENTER,
        setMapTheme,
        updateHybridTileLayer,
        initThemeToggle,
        initMapControls,
        initTabs,
    });
})();
