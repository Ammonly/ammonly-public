/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-widget-loader.js
 * @description GridStack widget catalog loader, dynamic tile renderer, and layout orchestrator.
 * @module EngineGrid/WidgetLoader
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? '')
        .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;').replaceAll("'", '&#39;');
    function resolveActiveTier() {
        const el = document.querySelector('.dashboard-section[data-tier], .engine-module-section[data-tier]');
        const domTier = el?.dataset?.tier || document.body?.dataset?.managedTier || '';
        return String(domTier).trim().toLowerCase();
    }
    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    function handleWidgetResize(el) {
        if (el && globalThis.AmmonlyChartWidgetEngine) {
            el.querySelectorAll('.ammonly-chart-container, .ammonly-chart-canvas').forEach((chartEl) => {
                const chart = globalThis.AmmonlyChartWidgetEngine.activeCharts?.get(chartEl.id);
                if (chart) { try { chart.resize(); } catch (err) { globalThis.AmmonlyDebug?.(err); } }
            });
        }
        if (el && globalThis.AmmonlyMapWidgetEngine) {
            el.querySelectorAll('.map-widget-container').forEach((mapEl) => {
                globalThis.AmmonlyMapWidgetEngine.resizeMap(mapEl);
            });
        }
    }

    const AmmonlyWidgetManager = {
        gridstackInstances: new Map(),
        showToast: showToast,

        rebindWidgetDragHandle(moduleName, targetEl) {
            const grid = this.gridstackInstances.get(moduleName);
            const widgetEl = targetEl?.closest?.('.grid-stack-item') || targetEl;
            if (!grid || !widgetEl || this.getDeviceClass() === 'mobile') return;
            if (widgetEl.getAttribute?.('gs-no-move') === 'true') return;
            if (typeof grid.movable === 'function') {
                grid.movable(widgetEl, false);
                grid.movable(widgetEl, true);
            }
        },

        /** Initializes or retrieves GridStack instance for the given module container. */
        getGridStack(moduleName) {
            if (this.gridstackInstances.has(moduleName)) return this.gridstackInstances.get(moduleName);
            const element = document.getElementById(`gridstack-${moduleName}`);
            if (!element || !globalThis.GridStack) return null;

            const isMobile = this.getDeviceClass() === 'mobile';
            const instance = globalThis.GridStack.init({
                column: isMobile ? 1 : 12, cellHeight: 70, margin: 8, animate: true, minRow: 1,
                disableOneColumnMode: false, disableResize: isMobile, disableDrag: isMobile, float: false,
                handle: '.card-header, .widget-drag-handle',
                draggable: {
                    handle: '.card-header, .widget-drag-handle',
                    cancel: 'button, .dropdown, .btn, input, textarea, select, a', scroll: true,
                },
                resizable: { handles: 'se' }, alwaysShowResizeHandle: 'mobile',
                print: { pageBreak: 'auto', hide: '.d-print-none, .widget-actions-toolbar, .ui-resizable-handle' },
            }, element);

            instance.on('change', () => this.debounceSavePositions(moduleName));
            instance.on('dragstop', () => this.debounceSavePositions(moduleName));
            instance.on('resizestart', (_event, el) => globalThis.AmmonlyGridResizeBadge?.show(el));
            instance.on('resize', (_event, el) => globalThis.AmmonlyGridResizeBadge?.show(el));
            instance.on('resizestop', (_event, el) => {
                globalThis.AmmonlyGridResizeBadge?.hide(el);
                this.debounceSavePositions(moduleName);
                handleWidgetResize(el);
            });
            element.addEventListener?.('ammonly:widget-rendered', (evt) => {
                this.rebindWidgetDragHandle(moduleName, evt?.target);
            });

            this.gridstackInstances.set(moduleName, instance);
            return instance;
        },

        getDeviceClass() {
            const width = globalThis.innerWidth || document.documentElement?.clientWidth || 1200;
            if (width < 768) return 'mobile';
            return width < 1200 ? 'tablet' : 'desktop';
        },

        /** Renders widget DOM tiles into the GridStack container. */
        renderWidgetTiles(grid, gridElement, widgets, moduleName = '') {
            const isMobile = this.getDeviceClass() === 'mobile';
            const lazyTiles = [];

            widgets.forEach((item) => {
                const widgetEl = document.createElement('div');
                widgetEl.className = 'grid-stack-item';
                widgetEl.setAttribute('gs-id', String(item.relation_id));
                widgetEl.setAttribute('gs-x', String(isMobile ? 0 : (item.pos_x ?? 0)));
                widgetEl.setAttribute('gs-y', String(item.pos_y ?? 0));
                widgetEl.setAttribute('gs-w', String(isMobile ? 1 : (item.width ?? 12)));
                widgetEl.setAttribute('gs-h', String(item.height ?? 6));
                const isLocked = item.is_locked === true || Number(item.is_locked) === 1;
                if (isMobile || isLocked) {
                    widgetEl.setAttribute('gs-no-move', 'true');
                    widgetEl.setAttribute('gs-no-resize', 'true');
                } else {
                    widgetEl.removeAttribute('gs-no-move');
                    widgetEl.removeAttribute('gs-no-resize');
                }

                const contentEl = document.createElement('div');
                contentEl.className = 'grid-stack-item-content h-100 overflow-hidden';
                contentEl.style.display = 'flex';
                contentEl.style.flexDirection = 'column';
                contentEl.id = `widget-tile-content-${item.relation_id}`;

                const isLazy = Boolean(item.lazy) || !item.html;
                if (isLazy && globalThis.AmmonlyWidgetTileFetcher) {
                    contentEl.innerHTML = globalThis.AmmonlyWidgetTileFetcher.renderSkeleton(item.label || '');
                    lazyTiles.push({ relationId: item.relation_id, contentEl });
                } else {
                    contentEl.innerHTML = item.html || '';
                }

                widgetEl.appendChild(contentEl);
                gridElement.appendChild(widgetEl);
                grid.makeWidget(widgetEl);
                if (!isMobile && !isLocked) {
                    grid.movable(widgetEl, true);
                    grid.resizable(widgetEl, true);
                }
            });

            if (lazyTiles.length > 0 && globalThis.AmmonlyWidgetTileFetcher) {
                globalThis.AmmonlyWidgetTileFetcher.fetchTilesParallel(moduleName, lazyTiles);
            }
        },

        /** Resolves the effective grid filter ID from parameter, active tab, or URL query. */
        resolveEffectiveFilterId(moduleName, gridFilterId) {
            if (gridFilterId !== null) return gridFilterId;
            const activeTab = document.querySelector(
                `#filter-grid-tabs-${moduleName} .engine-filter-tab-link.active[data-grid-filter-id]`
            );
            if (activeTab?.dataset?.gridFilterId) {
                return Number.parseInt(activeTab.dataset.gridFilterId, 10);
            }
            const qf = new URLSearchParams(globalThis.location.search).get('grid_filter');
            return qf ? Number.parseInt(qf, 10) : null;
        },

        resolveEffectiveTabId(moduleName, gridElement) {
            const domTab = gridElement?.dataset?.tabId
                || document.querySelector(
                    `#unified-dashboard-tabs .engine-filter-tab-link.active[data-tab-id], `
                    + `#unified-grid-tabs-${moduleName} .engine-filter-tab-link.active[data-tab-id]`
                )?.dataset?.tabId || '';
            if (domTab) {
                const parsed = Number.parseInt(domTab, 10);
                if (!Number.isNaN(parsed) && parsed > 0) return parsed;
            }
            const qs = new URLSearchParams(globalThis.location.search);
            const rawTid = qs.get('tab_id') || (/^tab_(\d+)$/.exec(qs.get('tab') || '')?.[1] ?? '');
            const parsed = rawTid ? Number.parseInt(rawTid, 10) : Number.NaN;
            return !Number.isNaN(parsed) && parsed > 0 ? parsed : null;
        },

        updatePlaceholder(placeholder, hasWidgets) {
            if (!placeholder) return;
            placeholder.classList.toggle('d-none', Boolean(hasWidgets));
        },

        /** Initializes downstream chart and map widget engines if available. */
        initEngines(gridElement) {
            if (typeof globalThis.AmmonlyChartWidgetEngine?.initAllCharts === 'function') {
                globalThis.AmmonlyChartWidgetEngine.initAllCharts(gridElement);
            }
            if (typeof globalThis.AmmonlyMapWidgetEngine?.initAllMaps === 'function') {
                globalThis.AmmonlyMapWidgetEngine.initAllMaps(gridElement);
            }
        },

        loadSeqByModule: new Map(),

        /** Consumes one-shot SSR widget descriptors when viewport device class matches SSR device class. */
        consumeInitialWidgets(gridElement, deviceClass, effectiveFilterId) {
            const raw = gridElement?.dataset?.initialWidgets;
            if (typeof raw !== 'string' || raw === '') {
                return null;
            }
            const ssrDevice = gridElement.dataset.initialDevice || 'desktop';
            delete gridElement.dataset.initialWidgets;
            delete gridElement.dataset.initialDevice;
            if (effectiveFilterId || deviceClass !== ssrDevice) {
                return null;
            }
            try {
                const parsed = JSON.parse(raw);
                return Array.isArray(parsed) ? parsed : null;
            } catch {
                return null;
            }
        },

        /** Loads all widgets for the given module and optional grid filter. */
        async loadGridWidgets(moduleName, gridFilterId = null, retryCount = 0) {
            const gridElement = document.getElementById(`gridstack-${moduleName}`);
            if (!gridElement) return;
            if (!globalThis.GridStack) {
                if (retryCount < 25) {
                    setTimeout(() => this.loadGridWidgets(moduleName, gridFilterId, retryCount + 1), 60);
                }
                return;
            }
            const grid = this.getGridStack(moduleName);
            if (!grid) return;

            const seq = (this.loadSeqByModule.get(moduleName) || 0) + 1;
            this.loadSeqByModule.set(moduleName, seq);
            globalThis.AmmonlyWidgetTileFetcher?.abortAll?.();

            const placeholder = document.getElementById(`gridstack-empty-${moduleName}`);
            this.updatePlaceholder(placeholder, true);
            grid.removeAll(true);
            gridElement.querySelectorAll('.grid-stack-item, .js-grid-tab-loading').forEach((el) => el.remove());

            const deviceClass = this.getDeviceClass();
            const effectiveFilterId = typeof this.resolveEffectiveFilterId === 'function'
                ? this.resolveEffectiveFilterId(moduleName, gridFilterId)
                : gridFilterId;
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

            const loadingEl = document.createElement('div');
            loadingEl.className = 'js-grid-tab-loading text-center py-5 text-muted w-100';
            loadingEl.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>'
                + escapeHtml(__t('Loading...'));
            gridElement.appendChild(loadingEl);
            const params = new URLSearchParams({ device_class: deviceClass, lazy: '1' });
            if (effectiveFilterId) {
                params.set('filter_id', String(effectiveFilterId));
            }
            const effectiveTabId = typeof this.resolveEffectiveTabId === 'function'
                ? this.resolveEffectiveTabId(moduleName, gridElement)
                : null;
            if (effectiveTabId) {
                params.set('tab_id', String(effectiveTabId));
            }
            const tier = typeof resolveActiveTier === 'function' ? resolveActiveTier() : '';
            const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/grid?${params.toString()}`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;

            try {
                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

                const response = await globalThis.AmmonlyApiClient.raw(url, {
                    ...(tier ? { tier } : {}),
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-Token': csrfToken
                    },
                    credentials: 'same-origin'
                });
                if (this.loadSeqByModule.get(moduleName) !== seq) {
                    return;
                }

                if (response.status === 401) {
                    const redirector = globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector;
                    if (redirector?.safeRedirect) {
                        const loginPath = globalThis.AmmonlyUtils?.prefixPath
                            ? globalThis.AmmonlyUtils.prefixPath('/login')
                            : '/login';
                        redirector.safeRedirect(loginPath, loginPath);
                        return;
                    }
                }
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const result = await response.json();
                if (this.loadSeqByModule.get(moduleName) !== seq) {
                    return;
                }
                loadingEl.remove();
                const widgets = result?.data?.widgets || [];

                grid.removeAll(true);
                gridElement.querySelectorAll('.grid-stack-item').forEach((el) => el.remove());

                const hasWidgets = widgets.length > 0;
                this.updatePlaceholder(placeholder, hasWidgets);
                if (!hasWidgets) {
                    return;
                }

                this.renderWidgetTiles(grid, gridElement, widgets, moduleName);
                this.initEngines(gridElement);
            } catch (err) {
                console.error(`Failed loading widgets for ${moduleName}:`, err);
            } finally {
                if (this.loadSeqByModule.get(moduleName) === seq) {
                    loadingEl.remove();
                }
            }
        },

        /** Re-renders single widget tile content (e.g. on SSE or button refresh). */
        async refreshWidget(moduleName, relationId, forceRefresh = true) {
            const container = document.getElementById(`widget-tile-content-${relationId}`);
            if (!container) return;
            try {
                const tier = resolveActiveTier();
                const refreshParam = forceRefresh ? '?force_refresh=1' : '';
                const rawRenderUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/widget/` +
                    `${encodeURIComponent(relationId)}/render${refreshParam}`;
                const renderUrl = globalThis.AmmonlyUtils?.prefixPath
                    ? globalThis.AmmonlyUtils.prefixPath(rawRenderUrl)
                    : rawRenderUrl;
                const response = await globalThis.AmmonlyApiClient.raw(renderUrl, {
                    ...(tier ? { tier } : {}),
                    credentials: 'same-origin',
                    headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (response.status === 401) {
                    const redirector = globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector;
                    const loginPath = globalThis.AmmonlyUtils?.prefixPath?.('/login') || '/login';
                    redirector?.safeRedirect?.(loginPath, loginPath);
                    return;
                }
                if (response.ok) {
                    const html = await response.text();
                    if (/<!DOCTYPE\s+html|<html[\s>]/i.test(html)) return;
                    container.innerHTML = html;
                    this.rebindWidgetDragHandle(moduleName, container);
                    globalThis.AmmonlyChartWidgetEngine?.initAllCharts?.(container);
                    globalThis.AmmonlyMapWidgetEngine?.initAllMaps?.(container);
                }
            } catch (err) {
                console.error(`Failed refreshing widget ${relationId}:`, err);
            }
        },

        debounceSavePositions(mod) {
            if (this.getDeviceClass() === 'mobile') return;
            globalThis.AmmonlyWidgetStorage?.debounceSavePositions(mod);
        },
        savePositions: (mod) => globalThis.AmmonlyWidgetStorage?.savePositions(mod),
        saveWidgetParams: (mod, rel, par) => globalThis.AmmonlyWidgetStorage?.saveWidgetParams(mod, rel, par),
        resetLayout: (mod, all) => globalThis.AmmonlyWidgetStorage?.resetLayout(mod, all),
        resetSingleWidget: (mod, rel) => globalThis.AmmonlyWidgetStorage?.resetSingleWidget(mod, rel),
        resetAllWidgetCache: () => globalThis.AmmonlyWidgetStorage?.resetAllWidgetCache()
    };

    globalThis.AmmonlyWidgetManager = AmmonlyWidgetManager;
})();
