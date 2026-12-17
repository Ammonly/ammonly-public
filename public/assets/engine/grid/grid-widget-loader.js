/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-widget-loader.js
 * @description Zero-GridStack 12-Column Bento CSS Grid widget loader, tile renderer, and span/order controller.
 * @module EngineGrid/WidgetLoader
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const BENTO_SPANS = [3, 4, 6, 8, 12];

    function resolveActiveTier() {
        const el = document.querySelector?.('.dashboard-section[data-tier], .engine-module-section[data-tier]');
        const domTier = el?.dataset?.tier || document.body?.dataset?.managedTier || '';
        return String(domTier).trim().toLowerCase();
    }

    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    function normalizeBentoSpan(rawWidth) {
        const w = Number.parseInt(String(rawWidth ?? 6), 10);
        if (Number.isNaN(w) || w <= 3) return 3;
        if (w <= 5) return 4;
        if (w <= 7) return 6;
        if (w <= 10) return 8;
        return 12;
    }

    function resolveHeightClass(rawHeight) {
        const h = Number.parseInt(String(rawHeight ?? 6), 10);
        if (!Number.isNaN(h) && h <= 3) return "bento-height-kpi";
        if (!Number.isNaN(h) && h > 7) return "bento-height-lg";
        return "bento-height-md";
    }

    function handleWidgetResize(el) {
        if (el && globalThis.AmmonlyChartWidgetEngine) {
            (el.querySelectorAll?.('.ammonly-chart-container, .ammonly-chart-canvas') || []).forEach((chartEl) => {
                const chart = globalThis.AmmonlyChartWidgetEngine.activeCharts?.get(chartEl.id);
                if (chart) {
                    try { chart.resize(); } catch (err) { globalThis.AmmonlyDebug?.(err); }
                }
            });
        }
        if (el && globalThis.AmmonlyMapWidgetEngine) {
            (el.querySelectorAll?.('.map-widget-container') || []).forEach((mapEl) => {
                globalThis.AmmonlyMapWidgetEngine.resizeMap(mapEl);
            });
        }
    }

    function buildBentoControlsBar(mgr, moduleName, relationId, activeSpan) {
        const bar = document.createElement("div");
        bar.className = "ammonly-bento-controls d-print-none";
        bar.setAttribute("role", "toolbar");
        bar.setAttribute("aria-label", __t("Tile size and order"));

        const mkBtn = (label, title, onClick, isActive = false) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = `ammonly-bento-ctrl-btn${isActive ? " is-active" : ""}`;
            btn.title = title;
            btn.setAttribute("aria-label", title);
            btn.textContent = label;
            btn.addEventListener("click", (e) => {
                e.preventDefault?.();
                e.stopPropagation?.();
                onClick();
            });
            return btn;
        };

        bar.appendChild(mkBtn("←", __t("Move earlier"), () => mgr.moveWidgetOrder(moduleName, relationId, -1)));
        BENTO_SPANS.forEach((sp) => {
            const onSpan = () => mgr.setWidgetSpan(moduleName, relationId, sp);
            const btn = mkBtn(`${sp}/12`, `${__t("Width")}: ${sp}/12`, onSpan, sp === activeSpan);
            btn.dataset.bentoSpanOption = String(sp);
            bar.appendChild(btn);
        });
        bar.appendChild(mkBtn("→", __t("Move later"), () => mgr.moveWidgetOrder(moduleName, relationId, 1)));
        return bar;
    }

    const bentoInstances = new Map();

    const AmmonlyWidgetManager = {
        bentoInstances,
        gridstackInstances: bentoInstances,
        showToast,
        normalizeBentoSpan,

        rebindWidgetDragHandle() {},

        /** Initializes or retrieves the Bento CSS Grid controller for a module container. */
        getBentoGrid(moduleName) {
            if (this.bentoInstances.has(moduleName)) return this.bentoInstances.get(moduleName);
            const element = document.getElementById(`gridstack-${moduleName}`);
            if (!element) return null;

            const instance = {
                el: element, moduleName, isBentoGrid: true, columns: 12, gapPx: 12,
                removeAll: () => (element.querySelectorAll?.('.ammonly-bento-item, .grid-stack-item') || [])
                    .forEach((el) => el.remove?.()),
                onParentResize: () => handleWidgetResize(element),
            };
            this.bentoInstances.set(moduleName, instance);
            return instance;
        },

        getGridStack(moduleName) { return this.getBentoGrid(moduleName); },

        getDeviceClass() {
            const width = globalThis.innerWidth || document.documentElement?.clientWidth || 1200;
            if (width < 768) return "mobile";
            return width < 1200 ? "tablet" : "desktop";
        },

        setWidgetSpan(moduleName, relationId, rawSpan) {
            const gridEl = document.getElementById(`gridstack-${moduleName}`);
            const tileEl = gridEl?.querySelector?.(`[data-bento-item="1"][gs-id="${relationId}"]`);
            if (!tileEl) return;
            const nextSpan = normalizeBentoSpan(rawSpan);
            BENTO_SPANS.forEach((sp) => tileEl.classList.toggle(`bento-span-${sp}`, sp === nextSpan));
            tileEl.dataset.bentoSpan = String(nextSpan);
            tileEl.setAttribute("gs-w", String(nextSpan));
            (tileEl.querySelectorAll?.("[data-bento-span-option]") || []).forEach((btn) => {
                btn.classList.toggle("is-active", Number.parseInt(btn.dataset.bentoSpanOption, 10) === nextSpan);
            });
            handleWidgetResize(tileEl);
            this.debounceSavePositions(moduleName);
        },

        moveWidgetOrder(moduleName, relationId, delta) {
            const gridEl = document.getElementById(`gridstack-${moduleName}`);
            if (!gridEl) return;
            const tiles = Array.from(gridEl.querySelectorAll?.('[data-bento-item="1"]') || []);
            const idx = tiles.findIndex((el) => el.getAttribute("gs-id") === String(relationId));
            const targetIdx = idx + delta;
            if (idx < 0 || targetIdx < 0 || targetIdx >= tiles.length) return;
            const moving = tiles[idx];
            const anchor = tiles[targetIdx];
            if (delta < 0) gridEl.insertBefore?.(moving, anchor);
            else gridEl.insertBefore?.(moving, anchor.nextSibling || null);
            this.debounceSavePositions(moduleName);
        },

        /** Renders ordered widget DOM tiles into the 12-column Bento CSS Grid container. */
        renderWidgetTiles(_grid, gridElement, widgets, moduleName = "") {
            const isMobile = this.getDeviceClass() === "mobile";
            const lazyTiles = [];
            const sorted = [...widgets].sort((a, b) => {
                const ay = Number(a.pos_y ?? 0);
                const by = Number(b.pos_y ?? 0);
                if (ay !== by) return ay - by;
                return Number(a.pos_x ?? 0) - Number(b.pos_x ?? 0);
            });

            sorted.forEach((item, index) => {
                const span = normalizeBentoSpan(item.column_span ?? item.width ?? item.w ?? 6);
                const rawH = Number.parseInt(String(item.height ?? item.h ?? 6), 10) || 6;
                const heightCls = resolveHeightClass(rawH);
                const widgetEl = document.createElement("div");
                widgetEl.className = `ammonly-bento-item bento-span-${span} ${heightCls}`;
                widgetEl.classList?.add?.("ammonly-bento-item", `bento-span-${span}`, heightCls);
                widgetEl.dataset.bentoItem = "1";
                widgetEl.dataset.bentoSpan = String(span);
                widgetEl.dataset.bentoHeight = String(rawH);
                widgetEl.dataset.bentoOrder = String(index);
                widgetEl.setAttribute("gs-id", String(item.relation_id));
                widgetEl.setAttribute("gs-w", String(span));
                widgetEl.setAttribute("gs-h", String(rawH));

                const contentEl = document.createElement("div");
                contentEl.className = "ammonly-bento-item__content h-100 overflow-hidden";
                contentEl.id = `widget-tile-content-${item.relation_id}`;

                const isLazy = Boolean(item.lazy) || !item.html;
                if (isLazy && globalThis.AmmonlyWidgetTileFetcher) {
                    contentEl.innerHTML = globalThis.AmmonlyWidgetTileFetcher.renderSkeleton(item.label || "");
                    lazyTiles.push({ relationId: item.relation_id, contentEl });
                } else {
                    contentEl.innerHTML = item.html || "";
                }

                widgetEl.appendChild(contentEl);
                const isLocked = item.is_locked === true || Number(item.is_locked) === 1;
                if (!isMobile && !isLocked) {
                    widgetEl.appendChild(buildBentoControlsBar(this, moduleName, item.relation_id, span));
                }
                gridElement.appendChild(widgetEl);
            });

            if (lazyTiles.length > 0 && globalThis.AmmonlyWidgetTileFetcher) {
                globalThis.AmmonlyWidgetTileFetcher.fetchTilesParallel(moduleName, lazyTiles);
            }
        },

        resolveEffectiveFilterId(moduleName, gridFilterId) {
            if (gridFilterId !== null) return gridFilterId;
            const activeTab = document.querySelector?.(
                `#filter-grid-tabs-${moduleName} .engine-filter-tab-link.active[data-grid-filter-id]`
            );
            if (activeTab?.dataset?.gridFilterId) {
                return Number.parseInt(activeTab.dataset.gridFilterId, 10);
            }
            const qf = new URLSearchParams(globalThis.location?.search || "").get("grid_filter");
            return qf ? Number.parseInt(qf, 10) : null;
        },

        resolveEffectiveTabId(moduleName, gridElement) {
            const domTab = gridElement?.dataset?.tabId
                || document.querySelector?.(
                    `#unified-dashboard-tabs .engine-filter-tab-link.active[data-tab-id], `
                    + `#unified-grid-tabs-${moduleName} .engine-filter-tab-link.active[data-tab-id]`
                )?.dataset?.tabId || "";
            if (domTab) {
                const parsed = Number.parseInt(domTab, 10);
                if (!Number.isNaN(parsed) && parsed > 0) return parsed;
            }
            const qs = new URLSearchParams(globalThis.location?.search || "");
            const rawTid = qs.get("tab_id") || (/^tab_(\d+)$/.exec(qs.get("tab") || "")?.[1] ?? "");
            const parsed = rawTid ? Number.parseInt(rawTid, 10) : Number.NaN;
            return !Number.isNaN(parsed) && parsed > 0 ? parsed : null;
        },

        updatePlaceholder(placeholder, hasWidgets) {
            placeholder?.classList?.toggle("d-none", Boolean(hasWidgets));
        },

        initEngines(gridElement) {
            globalThis.AmmonlyChartWidgetEngine?.initAllCharts?.(gridElement);
            globalThis.AmmonlyMapWidgetEngine?.initAllMaps?.(gridElement);
        },

        loadSeqByModule: new Map(),

        consumeInitialWidgets(gridElement, deviceClass, effectiveFilterId) {
            const raw = gridElement?.dataset?.initialWidgets;
            if (typeof raw !== "string" || raw === "") return null;
            const ssrDevice = gridElement.dataset.initialDevice || "desktop";
            delete gridElement.dataset.initialWidgets;
            delete gridElement.dataset.initialDevice;
            if (effectiveFilterId || deviceClass !== ssrDevice) return null;
            try {
                const parsed = JSON.parse(raw);
                return Array.isArray(parsed) ? parsed : null;
            } catch {
                return null;
            }
        },

        async loadGridWidgets(moduleName, gridFilterId = null) {
            const gridElement = document.getElementById(`gridstack-${moduleName}`);
            if (!gridElement) return;
            const grid = this.getBentoGrid(moduleName);
            if (!grid) return;

            const seq = (this.loadSeqByModule.get(moduleName) || 0) + 1;
            this.loadSeqByModule.set(moduleName, seq);
            globalThis.AmmonlyWidgetTileFetcher?.abortAll?.();

            const placeholder = document.getElementById(`gridstack-empty-${moduleName}`);
            this.updatePlaceholder(placeholder, true);
            grid.removeAll();
            (gridElement.querySelectorAll?.(".js-grid-tab-loading") || []).forEach((el) => el.remove?.());

            const deviceClass = this.getDeviceClass();
            const effectiveFilterId = this.resolveEffectiveFilterId(moduleName, gridFilterId);
            const ssrWidgets = this.consumeInitialWidgets(gridElement, deviceClass, effectiveFilterId);
            if (Array.isArray(ssrWidgets)) {
                const hasSsrWidgets = ssrWidgets.length > 0;
                this.updatePlaceholder(placeholder, hasSsrWidgets);
                if (hasSsrWidgets) {
                    this.renderWidgetTiles(grid, gridElement, ssrWidgets, moduleName);
                    this.initEngines(gridElement);
                }
                return;
            }

            const loadingEl = document.createElement("div");
            loadingEl.className = "js-grid-tab-loading bento-span-12 text-center py-5 text-muted w-100";
            const spinEl = document.createElement("span");
            spinEl.className = "spinner-border spinner-border-sm me-2";
            spinEl.setAttribute("role", "status");
            const txtEl = document.createElement("span");
            txtEl.textContent = __t("Loading...");
            loadingEl.appendChild(spinEl);
            loadingEl.appendChild(txtEl);
            gridElement.appendChild(loadingEl);

            const params = new URLSearchParams({ device_class: deviceClass, lazy: "1" });
            if (effectiveFilterId) params.set("filter_id", String(effectiveFilterId));
            const effectiveTabId = this.resolveEffectiveTabId(moduleName, gridElement);
            if (effectiveTabId) params.set("tab_id", String(effectiveTabId));
            const tier = resolveActiveTier();
            const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/grid?${params.toString()}`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;

            try {
                const csrfMeta = document.querySelector?.('meta[name="csrf-token"]');
                const csrfToken = csrfMeta ? csrfMeta.getAttribute?.("content") || "" : "";
                const response = await globalThis.AmmonlyApiClient.raw(url, {
                    ...(tier ? { tier } : {}),
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-CSRF-Token": csrfToken,
                    },
                    credentials: "same-origin",
                });
                if (this.loadSeqByModule.get(moduleName) !== seq) return;

                if (response.status === 401) {
                    const redirector = globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector;
                    const loginPath = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
                    redirector?.safeRedirect?.(loginPath, loginPath);
                    return;
                }
                if (!response.ok) throw new Error(`HTTP ${response.status}`);

                const result = await response.json();
                if (this.loadSeqByModule.get(moduleName) !== seq) return;
                loadingEl.remove?.();
                const widgets = result?.data?.widgets || [];
                grid.removeAll();

                const hasWidgets = widgets.length > 0;
                this.updatePlaceholder(placeholder, hasWidgets);
                if (!hasWidgets) return;

                this.renderWidgetTiles(grid, gridElement, widgets, moduleName);
                this.initEngines(gridElement);
            } catch (err) {
                console.error(`Failed loading widgets for ${moduleName}:`, err);
            } finally {
                if (this.loadSeqByModule.get(moduleName) === seq) loadingEl.remove?.();
            }
        },

        async refreshWidget(moduleName, relationId, forceRefresh = true) {
            const container = document.getElementById(`widget-tile-content-${relationId}`);
            if (!container) return;
            try {
                const tier = resolveActiveTier();
                const refreshParam = forceRefresh ? "?force_refresh=1" : "";
                const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/widget/`
                    + `${encodeURIComponent(relationId)}/render${refreshParam}`;
                const renderUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
                const response = await globalThis.AmmonlyApiClient.raw(renderUrl, {
                    ...(tier ? { tier } : {}),
                    credentials: "same-origin",
                    headers: { Accept: "text/html", "X-Requested-With": "XMLHttpRequest" },
                });
                if (response.status === 401) {
                    const redirector = globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector;
                    const loginPath = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
                    redirector?.safeRedirect?.(loginPath, loginPath);
                    return;
                }
                if (response.ok) {
                    const html = await response.text();
                    if (/<!DOCTYPE\s+html|<html[\s>]/i.test(html)) return;
                    container.innerHTML = html;
                    globalThis.AmmonlyChartWidgetEngine?.initAllCharts?.(container);
                    globalThis.AmmonlyMapWidgetEngine?.initAllMaps?.(container);
                }
            } catch (err) {
                console.error(`Failed refreshing widget ${relationId}:`, err);
            }
        },

        debounceSavePositions(mod) {
            if (this.getDeviceClass() === "mobile") return;
            globalThis.AmmonlyWidgetStorage?.debounceSavePositions(mod);
        },
        savePositions: (mod) => globalThis.AmmonlyWidgetStorage?.savePositions(mod),
        saveWidgetParams: (mod, rel, par) => globalThis.AmmonlyWidgetStorage?.saveWidgetParams(mod, rel, par),
        resetLayout: (mod, all) => globalThis.AmmonlyWidgetStorage?.resetLayout(mod, all),
        resetSingleWidget: (mod, rel) => globalThis.AmmonlyWidgetStorage?.resetSingleWidget(mod, rel),
        resetAllWidgetCache: () => globalThis.AmmonlyWidgetStorage?.resetAllWidgetCache(),
    };

    globalThis.AmmonlyWidgetManager = AmmonlyWidgetManager;
})();
