/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Interactive Gantt Chart Engine
 * Lightweight, accessible SVG timeline chart with hierarchical tree and dependencies.
 */
(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ROW_HEIGHT = 38;
    const COLUMN_WIDTH_DAY = 36;
    const COLUMN_WIDTH_WEEK = 64;
    const COLUMN_WIDTH_MONTH = 120;

    /**
     * Initializes all Gantt workspaces on the page.
     */
    function initAllGanttCharts() {
        const containers = document.querySelectorAll(".ammonly-gantt-workspace");
        containers.forEach((c) => initGanttWorkspace(c));
    }

    /**
     * Initializes a single Gantt chart workspace.
     *
     * @param {HTMLElement} container Workspace element.
     */
    function initGanttWorkspace(container) {
        if (container.dataset.ganttInitialized === "true") {
            return;
        }
        container.dataset.ganttInitialized = "true";

        const state = {
            scale: "Day",
            collapsedNodes: new Set(),
            items: [],
            startDate: new Date(),
            endDate: new Date(),
            dayCount: 30,
        };

        const wrapper = container.closest(".card") || container.parentElement;
        initToolbarControls(wrapper, state, container);
        loadGanttDate(container, state);
    }

    /**
     * Handles scale button click events.
     */
    function handleScaleButtonClick(btn, wrapper, state, container) {
        const scaleButtons = wrapper.querySelectorAll(".btn-gantt-scale");
        scaleButtons.forEach((b) => b.classList.remove("active"));
        btn.classList.add("active");
        state.scale = btn.dataset.scale || "Day";
        renderGantt(container, state);
    }

    /**
     * Sets up event listeners for toolbar actions (scale, expand/collapse, refresh).
     */
    function initToolbarControls(wrapper, state, container) {
        if (!wrapper) {
            return;
        }

        wrapper.querySelectorAll(".btn-gantt-scale").forEach((btn) => {
            btn.addEventListener("click", () => handleScaleButtonClick(btn, wrapper, state, container));
        });

        const btnExpand = wrapper.querySelector(".btn-gantt-expand-all");
        if (btnExpand) {
            btnExpand.addEventListener("click", () => {
                state.collapsedNodes.clear();
                renderGantt(container, state);
            });
        }

        const btnCollapse = wrapper.querySelector(".btn-gantt-collapse-all");
        if (btnCollapse) {
            btnCollapse.addEventListener("click", () => {
                state.items.forEach((item) => {
                    if (item.type === "project" || item.type === "stage") {
                        state.collapsedNodes.add(String(item.id));
                    }
                });
                renderGantt(container, state);
            });
        }

        const btnRefresh = wrapper.querySelector(".btn-gantt-refresh");
        if (btnRefresh) {
            btnRefresh.addEventListener("click", () => loadGanttDate(container, state));
        }

        const btnFullscreen = wrapper.querySelector(".btn-gantt-fullscreen");
        if (btnFullscreen) {
            btnFullscreen.addEventListener("click", () => toggleFullscreen(wrapper, btnFullscreen));
        }

        const btnPopout = wrapper.querySelector(".btn-gantt-popout");
        if (btnPopout) {
            btnPopout.addEventListener("click", () => openPopoutWindow(container));
        }
    }

    /**
     * Fetches Gantt dataset via REST API.
     */
    function loadGanttDate(container, state) {
        const endpoint = container.dataset.apiEndpoint;
        if (!endpoint) {
            return;
        }

        const loader = container.parentElement?.querySelector(".gantt-loading-overlay");
        loader?.classList.remove("d-none");

        globalThis.AmmonlyApiClient.raw(endpoint, {
            headers: { Accept: "application/json" },
        })
            .then((r) => r.json())
            .then((res) => {
                loader?.classList.add("d-none");
                const data = res.data || res;
                state.items = data.items || [];
                calculateDateRange(state);
                renderGantt(container, state);
            })
            .catch(() => {
                loader?.classList.add("d-none");
                globalThis.AmmonlyDom.emptyState(container, {
                    variant: "danger",
                    message: __t("Error loading Gantt data."),
                    className: "m-3",
                });
            });
    }

    /**
     * Computes timeline bounding dates.
     */
    function calculateDateRange(state) {
        if (state.items.length === 0) {
            state.startDate = new Date();
            state.endDate = new Date(Date.now() + 30 * 86400000);
            state.dayCount = 30;
            return;
        }

        let minTs = Infinity;
        let maxTs = -Infinity;

        state.items.forEach((item) => {
            const s = new Date(item.start).getTime();
            const e = new Date(item.end).getTime();
            if (!Number.isNaN(s) && s < minTs) {
                minTs = s;
            }
            if (!Number.isNaN(e) && e > maxTs) {
                maxTs = e;
            }
        });

        if (minTs === Infinity || maxTs === -Infinity || maxTs <= minTs) {
            minTs = Date.now();
            maxTs = Date.now() + 30 * 86400000;
        }

        // Add padding (3 days before, 7 days after)
        state.startDate = new Date(minTs - 3 * 86400000);
        state.endDate = new Date(maxTs + 7 * 86400000);
        state.dayCount = Math.max(7, Math.ceil((state.endDate - state.startDate) / 86400000));
    }

    /**
     * Filters visible items respecting tree collapse state.
     */
    function getVisibleItems(state) {
        const visible = [];
        const byId = new Map();
        state.items.forEach((it) => byId.set(String(it.id), it));
        const hasCollapsedAncestor = (item) => {
            const seen = new Set();
            let pid = item.parent_id;
            while (pid !== null && pid !== undefined && pid !== "") {
                const key = String(pid);
                if (state.collapsedNodes.has(key)) {
                    return true;
                }
                if (seen.has(key)) {
                    break;
                }
                seen.add(key);
                pid = byId.get(key)?.parent_id;
            }
            return false;
        };

        state.items.forEach((item) => {
            if (!hasCollapsedAncestor(item)) {
                visible.push(item);
            }
        });

        return visible;
    }

    function getColumnWidth(scale) {
        if (scale === "Month") {
            return COLUMN_WIDTH_MONTH;
        }
        if (scale === "Week") {
            return COLUMN_WIDTH_WEEK;
        }
        return COLUMN_WIDTH_DAY;
    }

    /**
     * Main render procedure for Gantt chart.
     */
    function renderGantt(container, state) {
        const visibleItems = getVisibleItems(state);
        const colWidth = getColumnWidth(state.scale);
        const totalWidth = state.dayCount * colWidth;
        const totalHeight = visibleItems.length * ROW_HEIGHT;

        clearDomNode(container);
        const layout = document.createElement("div");
        layout.className = "ammonly-gantt-layout";

        const onToggle = (nid) => {
            const key = String(nid);
            if (state.collapsedNodes.has(key)) {
                state.collapsedNodes.delete(key);
            } else {
                state.collapsedNodes.add(key);
            }
            renderGantt(container, state);
        };

        const renderers = globalThis.AmmonlyGanttRenderers;
        if (!renderers) {
            return;
        }

        const treePane = renderers.buildTreePane(visibleItems, state, container, onToggle);
        layout.appendChild(treePane);

        const timelinePane = renderers.buildTimelinePane(visibleItems, state, colWidth, totalWidth, totalHeight);
        layout.appendChild(timelinePane);

        container.appendChild(layout);
        renderers.syncScroll(treePane, timelinePane);
    }

    /**
     * Fallback CSS fullscreen toggle when native API is unavailable.
     */
    function fallbackFullscreen(card, icon) {
        const isFull = card.classList.toggle("is-gantt-fullscreen");
        if (icon) {
            icon.className = isFull ? "bi bi-fullscreen-exit fs-5" : "bi bi-arrows-fullscreen fs-5";
        }
    }

    function exitActiveFullscreen(card, icon) {
        if (document.exitFullscreen) {
            document.exitFullscreen().catch((err) => globalThis.AmmonlyDebug?.(err));
        }
        card.classList.remove("is-gantt-fullscreen");
        if (icon) {
            icon.className = "bi bi-arrows-fullscreen fs-5";
        }
    }

    /**
     * Toggles fullscreen display mode for Gantt chart container.
     */
    function toggleFullscreen(wrapper, btn) {
        const card = wrapper.closest(".card") || wrapper;
        const icon = btn.querySelector("i");

        if (document.fullscreenElement) {
            exitActiveFullscreen(card, icon);
            return;
        }

        if (!card.requestFullscreen) {
            fallbackFullscreen(card, icon);
            return;
        }

        card.requestFullscreen()
            .then(() => {
                if (icon) {
                    icon.className = "bi bi-fullscreen-exit fs-5";
                }
            })
            .catch(() => {
                fallbackFullscreen(card, icon);
            });
    }

    /**
     * Opens Gantt chart in a dedicated standalone popout window.
     */
    function openPopoutWindow(container) {
        const currentUrl = new URL(globalThis.location.href);
        currentUrl.searchParams.set("gantt_popup", "1");

        const tabPane = container.closest(".tab-pane");
        if (tabPane?.id) {
            currentUrl.hash = `#${tabPane.id}`;
        }

        const popout = globalThis.open(
            currentUrl.toString(),
            "AmmonlyGanttPopout",
            "width=1500,height=900,menubar=no,toolbar=no,location=no,status=no,resizable=yes,scrollbars=yes"
        );
        if (popout) {
            popout.focus();
        }
    }

    /**
     * Configures page layout if loaded inside a standalone popout window.
     */
    function checkPopoutMode() {
        const params = new URLSearchParams(globalThis.location.search);
        if (params.get("gantt_popup") !== "1") {
            return;
        }

        document.body.classList.add("is-gantt-popup-window");

        if (globalThis.location.hash) {
            const hash = globalThis.location.hash;
            if (/^#[a-zA-Z0-9_-]+$/.test(hash)) {
                const btn = document.querySelector(`.nav-tabs [data-bs-target="${hash}"]`) ||
                    document.querySelector(`.nav-tabs a[href="${hash}"]`);
                if (btn) {
                    btn.click();
                }
            }
        }
    }

    // Synchronize fullscreen icons on native fullscreen change
    document.addEventListener("fullscreenchange", () => {
        if (!document.fullscreenElement) {
            document.querySelectorAll(".is-gantt-fullscreen").forEach((el) => {
                el.classList.remove("is-gantt-fullscreen");
            });
            document.querySelectorAll(".btn-gantt-fullscreen i").forEach((icon) => {
                icon.className = "bi bi-arrows-fullscreen fs-5";
            });
        }
    });

    // Auto-boot on DOM ready
    function bootstrap() {
        checkPopoutMode();
        initAllGanttCharts();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", bootstrap);
    } else {
        bootstrap();
    }

    globalThis.AmmonlyGantt = {
        initAllGanttCharts,
        initGanttWorkspace,
    };
})();
