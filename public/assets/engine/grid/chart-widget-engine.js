/**
 * Ammonly Chart Widget Engine (Apache ECharts).
 *
 * Manages Apache ECharts analytical visualizations rendered inside Gridstack grid tiles.
 * Supports dynamic resizing, Tabler dark/light theme awareness, smooth animations, and live data refreshes.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;").replaceAll("'", "&#39;");

    /**
     * Map of active Apache ECharts instances keyed by container element ID.
     * @type {Map<string, object>}
     */
    const activeCharts = new Map();

    /**
     * Map of ResizeObserver instances keyed by container element ID.
     * @type {Map<string, ResizeObserver>}
     */
    const resizeObservers = new Map();

    function disposeExistingChart(containerId) {
        const chartInstance = activeCharts.get(containerId);
        if (chartInstance) {
            try {
                chartInstance.dispose();
            } catch (err) {
                console.warn("[ChartEngine] Error disposing existing chart:", err);
            }
            activeCharts.delete(containerId);
        }

        const prevRo = resizeObservers.get(containerId);
        if (prevRo) {
            prevRo.disconnect();
            resizeObservers.delete(containerId);
        }
    }

    function resolveDrilldownFromEvent(evt, actualData) {
        if (!evt) {
            return null;
        }
        const sIdx = Number.isInteger(evt.seriesIndex) ? evt.seriesIndex : 0;
        const dIdx = Number.isInteger(evt.dataIndex) ? evt.dataIndex : 0;
        const ds = actualData.datasets ? actualData.datasets[sIdx] : null;
        return ds && Array.isArray(ds.drilldown) ? ds.drilldown[dIdx] : null;
    }

    function bindChartDrilldownEvents(chartInstance, container, actualData) {
        chartInstance.on("click", (evt) => {
            const drilldown = resolveDrilldownFromEvent(evt, actualData);
            if (drilldown?.url && root.AmmonlySafeRedirector?.safeRedirect) {
                root.AmmonlySafeRedirector.safeRedirect(drilldown.url, "/");
            }
        });

        chartInstance.on("mouseover", (evt) => {
            const drilldown = resolveDrilldownFromEvent(evt, actualData);
            if (drilldown?.url) {
                container.style.cursor = "pointer";
            }
        });

        chartInstance.on("mouseout", () => {
            container.style.cursor = "default";
        });
    }

    function attachChartResizeObserver(containerId, container, chartInstance) {
        if (globalThis.ResizeObserver) {
            const ro = new ResizeObserver(() => {
                const inst = activeCharts.get(containerId);
                if (inst) {
                    try {
                        inst.resize();
                    } catch (err) {
                        globalThis.AmmonlyDebug?.(err);
                    }
                }
            });
            ro.observe(container);
            resizeObservers.set(containerId, ro);
        }

        if (globalThis.requestAnimationFrame) {
            globalThis.requestAnimationFrame(() => {
                try {
                    chartInstance.resize();
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            });
        }
    }

    function resolveActualChartInputs(container, chartData, chartType) {
        const actualData = chartData?.chart_data || chartData || { labels: [], datasets: [] };
        const actualType = chartType || chartData?.chart_type || container.dataset?.chartType || "bar";
        if (!actualData.label_mode && container.dataset?.labelMode) {
            actualData.label_mode = container.dataset.labelMode;
        }
        return { actualData, actualType };
    }

    function hasChartData(actualData) {
        const labels = actualData?.labels;
        const datasets = actualData?.datasets;
        if (!Array.isArray(labels) || labels.length === 0 || !Array.isArray(datasets) || datasets.length === 0) {
            return false;
        }
        return datasets.some((ds) => Array.isArray(ds?.data) && ds.data.length > 0);
    }

    function renderEmptyState(container) {
        container.dataset.chartEmpty = "1";
        container.innerHTML = `
            <div class="ammonly-chart-empty-state d-flex flex-column align-items-center justify-content-center
                        text-center text-secondary h-100 w-100 p-3" role="status" aria-live="polite">
                <i class="bi bi-bar-chart-line fs-2 opacity-50 mb-2" aria-hidden="true"></i>
                <span class="small fw-medium">${escapeHtml(__t("No data for the selected period"))}</span>
            </div>
        `;
    }

    /**
     * Instantiates or re-instantiates an Apache ECharts instance on the target container.
     *
     * @param {HTMLElement} container DOM element.
     * @param {object} chartData Chart data object {labels, datasets}.
     * @param {string} chartType Type of chart (bar, line, pie, etc.).
     * @returns {object|null} Created ECharts instance.
     */
    function renderChart(container, chartData, chartType) {
        if (!container) {
            return null;
        }

        const containerId = container.id || `chart-${globalThis.crypto.randomUUID().substring(0, 8)}`;
        container.id = containerId;

        if (!container.style.minHeight) {
            container.style.minHeight = "160px";
        }

        disposeExistingChart(containerId);

        const { actualData, actualType } = resolveActualChartInputs(container, chartData, chartType);
        container._ammonlyChartData = actualData;
        container._ammonlyChartType = actualType;

        if (!hasChartData(actualData)) {
            renderEmptyState(container);
            return null;
        }

        delete container.dataset.chartEmpty;
        if (typeof container.querySelector === "function" && container.querySelector(".ammonly-chart-empty-state")) {
            clearDomNode(container);
        }

        if (root.echarts === undefined) {
            return null;
        }

        try {
            const initialTheme = resolveChartTheme();
            const chartInstance = root.echarts.init(container, initialTheme, { renderer: "svg" });
            const option = root.AmmonlyChartOptions?.buildEChartsOption(actualData, actualType);
            if (option) {
                chartInstance.setOption(option);
            }

            bindChartDrilldownEvents(chartInstance, container, actualData);
            activeCharts.set(containerId, chartInstance);
            attachChartResizeObserver(containerId, container, chartInstance);
            return chartInstance;
        } catch (error) {
            console.error("[ChartEngine] Failed to initialize Apache ECharts:", error);
            return null;
        }
    }

    function parseChartDataAndType(el, prefs) {
        const rawConfig = el.dataset.chartConfig;
        const rawData = el.dataset.chartData;
        let chartData = { labels: [], datasets: [] };
        let chartType = prefs.chartType || el.dataset.chartType || "bar";
        el.dataset.chartType = chartType;
        const labelMode = prefs.labelMode || el.dataset.labelMode || "full";
        el.dataset.labelMode = labelMode;

        if (rawConfig) {
            try {
                const parsed = JSON.parse(rawConfig);
                chartData = parsed.data || chartData;
                if (!prefs.chartType && parsed.type) {
                    chartType = parsed.type;
                }
            } catch (err) {
                console.error("[ChartEngine] Failed to parse data-chart-config:", err);
            }
        } else if (rawData) {
            try {
                chartData = JSON.parse(rawData);
            } catch (err) {
                console.error("[ChartEngine] Failed to parse data-chart-data:", err);
            }
        }

        chartData.label_mode = chartData.label_mode || labelMode;

        return { chartData, chartType };
    }

    function initSingleChart(el) {
        const relId = el.dataset.relationId;
        const tile = el.closest(".grid-stack-item, .widget-chart-card");
        let prefs = {};
        if (relId && root.AmmonlyChartWidgetActions?.getDevicePreference) {
            prefs = root.AmmonlyChartWidgetActions.getDevicePreference(relId);
            if (tile && root.AmmonlyChartWidgetActions.applyDevicePreferences) {
                root.AmmonlyChartWidgetActions.applyDevicePreferences(tile, relId, prefs);
            }
        }

        const { chartData, chartType } = parseChartDataAndType(el, prefs);
        renderChart(el, chartData, chartType);

        if (prefs.chartRange && prefs.chartRange !== el.dataset.chartRange && tile) {
            root.AmmonlyChartWidgetActions?.refreshChartData(relId, tile, prefs.chartRange);
        }
    }

    /**
     * Initializes all chart containers present in the DOM within a container.
     *
     * @param {HTMLElement|Document} container Context DOM container.
     */
    function initAllCharts(container = document) {
        const elements = container.querySelectorAll(".ammonly-chart-canvas, .ammonly-chart-container");
        elements.forEach(initSingleChart);
    }

    function resolveChartTheme() {
        return root.AmmonlyChartOptions?.isDarkMode?.() ? "dark" : null;
    }

    /**
     * Applies ECharts 6.1 dynamic theme switching (`setTheme`) in-place without disposing DOM canvases.
     */
    function applyThemeInPlace() {
        const nextTheme = resolveChartTheme();
        activeCharts.forEach((instance, containerId) => {
            try {
                if (typeof instance.setTheme === "function") {
                    instance.setTheme(nextTheme);
                }
                const el = document.getElementById(containerId);
                if (el?._ammonlyChartData && root.AmmonlyChartOptions?.buildEChartsOption) {
                    const option = root.AmmonlyChartOptions.buildEChartsOption(
                        el._ammonlyChartData,
                        el._ammonlyChartType || "bar"
                    );
                    instance.setOption(option, { replaceMerge: ["series"] });
                }
            } catch (err) {
                console.warn("[ChartEngine] Theme switch fallback:", err);
            }
        });
    }

    function initThemeObserver() {
        if (globalThis.MutationObserver) {
            const watchedAttrs = ["data-bs-theme", "data-theme", "data-wcag-contrast", "class"];
            const themeObserver = new MutationObserver((mutations) => {
                const changed = mutations.some((m) => watchedAttrs.includes(m.attributeName));
                if (changed) {
                    applyThemeInPlace();
                }
            });
            if (document.documentElement) {
                themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: watchedAttrs });
            }
            if (document.body) {
                themeObserver.observe(document.body, { attributes: true, attributeFilter: watchedAttrs });
            }
        }

        globalThis.addEventListener("resize", () => {
            activeCharts.forEach((instance) => {
                try {
                    instance.resize();
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            });
        });
    }

    // Auto-initialize when DOM is ready
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            initAllCharts();
            root.AmmonlyChartWidgetActions?.attachTileEventListeners();
            initThemeObserver();
        });
    } else {
        initAllCharts();
        root.AmmonlyChartWidgetActions?.attachTileEventListeners();
        initThemeObserver();
    }

    // Expose API on global namespace
    root.AmmonlyChartWidgetEngine = {
        initAllCharts,
        renderChart,
        applyThemeInPlace,
        refreshChartData: (relId, tile) => root.AmmonlyChartWidgetActions?.refreshChartData(relId, tile),
        deleteWidgetTile: (relId, tile) => root.AmmonlyChartWidgetActions?.deleteWidgetTile(relId, tile),
        switchChartType: (tile, relId, type) => root.AmmonlyChartWidgetActions?.switchChartType(tile, relId, type),
        activeCharts,
    };
})(globalThis);
