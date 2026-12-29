/**
 * CRON Activity & Performance Chart Controller.
 *
 * Manages Apache ECharts rendering, date range filtering, chart type switching,
 * and live KPI metric updates for single-record CRON view.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

((root) => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Initializes all CRON activity chart canvases present in the DOM.
     */
    function initCronCharts() {
        const canvases = document.querySelectorAll(".js-cron-echarts-canvas");
        canvases.forEach((canvas) => {
            renderCanvas(canvas);
        });
    }

    /**
     * Renders or re-renders an ECharts instance on the target canvas element.
     *
     * @param {HTMLElement} canvas Container DOM element.
     */
    function renderCanvas(canvas) {
        if (!canvas || !root.echarts) {
            return;
        }

        let chartData = null;
        if (canvas.dataset.chartData) {
            try {
                chartData = JSON.parse(canvas.dataset.chartData);
            } catch (err) {
                console.warn("[CronActivityChart] Failed parsing chart data JSON:", err);
            }
        }

        if (!chartData?.datasets) {
            return;
        }

        const chartType = canvas.dataset.chartType || "bar";
        if (root.AmmonlyChartWidgetEngine?.renderChart) {
            root.AmmonlyChartWidgetEngine.renderChart(canvas, chartData, chartType);
        } else {
            fallbackRender(canvas, chartData, chartType);
        }

        if (!canvas.dataset.resizeObserved && globalThis.ResizeObserver !== undefined) {
            canvas.dataset.resizeObserved = "1";
            const ro = new ResizeObserver(() => {
                const instance = root.echarts?.getInstanceByDom(canvas);
                instance?.resize();
            });
            ro.observe(canvas);
            canvas._ammonlyResizeObserver = ro;
        }
    }

    if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
        document.addEventListener("htmx:beforeCleanupElement", (event) => {
            const target = event?.detail?.elt || event?.target;
            if (!target) return;
            const nodes = [
                ...(target.dataset?.resizeObserved ? [target] : []),
                ...(typeof target.querySelectorAll === "function"
                    ? target.querySelectorAll("[data-resize-observed]")
                    : []),
            ];
            for (const node of nodes) {
                node._ammonlyResizeObserver?.disconnect();
                delete node._ammonlyResizeObserver;
                delete node.dataset.resizeObserved;
            }
        });
    }

    /**
     * Fallback standalone ECharts rendering if AmmonlyChartWidgetEngine is not loaded.
     */
    function fallbackRender(canvas, chartData, chartType) {
        let instance = root.echarts.getInstanceByDom(canvas);
        if (!instance) {
            instance = root.echarts.init(canvas);
        }

        const isDark = (document.body?.dataset?.bsTheme || "light") === "dark";
        const textColor = isDark ? "#94a3b8" : "#64748b";
        const gridColor = isDark ? "rgba(255, 255, 255, 0.08)" : "rgba(0, 0, 0, 0.06)";

        const series = (chartData.datasets || []).map((ds) => {
            const isDuration = ds.yAxisIndex === 1 || ds.name === "Czas (ms)";
            let seriesType = "bar";
            if (isDuration || chartType === "area" || chartType === "line") {
                seriesType = "line";
            }
            const seriesStack = !isDuration && chartType === "stacked_bar" ? "runs" : undefined;
            return {
                name: ds.name || ds.label,
                type: seriesType,
                stack: seriesStack,
                data: ds.data || [],
                itemStyle: ds.itemStyle || { color: ds.backgroundColor },
                areaStyle: chartType === "area" && !isDuration ? { opacity: 0.25 } : undefined,
                yAxisIndex: isDuration ? 1 : 0,
                smooth: isDuration,
            };
        });

        const option = {
            tooltip: { trigger: "axis", axisPointer: { type: "shadow" } },
            legend: { textStyle: { color: textColor }, top: 0 },
            grid: { left: 45, right: 45, top: 35, bottom: 25 },
            xAxis: {
                type: "category",
                data: chartData.labels || [],
                axisLabel: { color: textColor, fontSize: 11 },
                axisLine: { lineStyle: { color: gridColor } },
            },
            yAxis: [
                {
                    type: "value",
                    name: __t("Calls"),
                    nameTextStyle: { color: textColor, fontSize: 10 },
                    axisLabel: { color: textColor, fontSize: 10 },
                    splitLine: { lineStyle: { color: gridColor } },
                },
                {
                    type: "value",
                    name: "Czas (ms)",
                    nameTextStyle: { color: textColor, fontSize: 10 },
                    axisLabel: { color: textColor, fontSize: 10 },
                    splitLine: { show: false },
                },
            ],
            series: series,
        };

        instance.setOption(option, true);
    }

    /**
     * Refreshes CRON activity chart data from REST API for a specific range.
     *
     * @param {number|string} jobId CRON task identifier.
     * @param {string} range Target time range filter.
     * @param {string} chartType Target presentation chart type.
     */
    async function fetchAndUpdate(jobId, range, chartType) {
        const card = document.getElementById(`widget-cron-activity-tile-${jobId}`);
        if (!card) {
            return;
        }

        const refreshBtn = card.querySelector(".js-refresh-cron-chart");
        refreshBtn?.classList.add("disabled");
        refreshBtn?.querySelector("i")?.classList.add("spin");

        try {
            const url = `/api/v1/cron/${encodeURIComponent(jobId)}/activity?range=${encodeURIComponent(range)}`
                + `&chart_type=${encodeURIComponent(chartType)}`;
            const response = await globalThis.AmmonlyApiClient.raw(url, { headers: { Accept: "application/json" } });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const json = await response.json();
            if (!json.status || !json.data) {
                return;
            }

            const data = json.data;
            updateCardMetrics(card, data);
            updateCanvasData(card, data, chartType, range);
        } catch (err) {
            console.error("[CronActivityChart] Refresh failed:", err);
        } finally {
            refreshBtn?.classList.remove("disabled");
            refreshBtn?.querySelector("i")?.classList.remove("spin");
        }
    }

    /**
     * Updates header badge and KPI summary widgets in card body.
     */
    function updateCardMetrics(card, data) {
        const rangeBadge = card.querySelector(".js-cron-range-badge");
        if (rangeBadge && data.range_label) {
            rangeBadge.textContent = data.range_label;
        }

        const summary = data.summary || {};
        const totalEl = card.querySelector(".js-kpi-total-runs");
        if (totalEl) totalEl.textContent = String(summary.total_runs ?? 0);

        const successEl = card.querySelector(".js-kpi-success-runs");
        if (successEl) successEl.textContent = String(summary.success_runs ?? 0);

        const failEl = card.querySelector(".js-kpi-fail-runs");
        if (failEl) {
            failEl.textContent = String(summary.fail_runs ?? 0);
            failEl.className = `fs-4 fw-bold js-kpi-fail-runs ${summary.fail_runs > 0 ? "text-danger" : "text-body"}`;
        }

        const avgEl = card.querySelector(".js-kpi-avg-duration");
        if (avgEl) {
            const dom = globalThis.AmmonlyDom;
            dom.setChildren(avgEl, [
                `${Number(summary.avg_duration_ms ?? 0)} `,
                dom.el("small", "fs-xs fw-normal", ["ms"]),
            ]);
        }
    }

    /**
     * Updates canvas datasets and triggers ECharts redraw.
     */
    function updateCanvasData(card, data, chartType, range) {
        const canvas = card.querySelector(".js-cron-echarts-canvas");
        if (!canvas) {
            return;
        }

        canvas.dataset.chartRange = range;
        canvas.dataset.chartType = chartType;
        canvas.dataset.chartData = JSON.stringify(data.chart_data || {});

        renderCanvas(canvas);
    }

    function handleRangeSwitch(rangeBtn) {
        const jobId = rangeBtn.dataset.cronId;
        const newRange = rangeBtn.dataset.range;
        const card = rangeBtn.closest(".cron-activity-card");
        const currentType = card?.querySelector(".js-cron-echarts-canvas")?.dataset.chartType || "bar";

        card?.querySelectorAll(".js-switch-cron-range").forEach((b) => {
            const match = b.dataset.range === newRange;
            b.classList.toggle("active", match);
            b.querySelector(".check-icon")?.classList.toggle("d-none", !match);
        });

        if (jobId && newRange) {
            fetchAndUpdate(jobId, newRange, currentType);
        }
    }

    function handleTypeSwitch(typeBtn) {
        const jobId = typeBtn.dataset.cronId;
        const newType = typeBtn.dataset.chartType;
        const card = typeBtn.closest(".cron-activity-card");
        const currentRange = card?.querySelector(".js-cron-echarts-canvas")?.dataset.chartRange || "24h";

        card?.querySelectorAll(".js-switch-cron-type").forEach((b) => {
            const match = b.dataset.chartType === newType;
            b.classList.toggle("active", match);
            b.querySelector(".check-icon")?.classList.toggle("d-none", !match);
        });

        if (jobId && newType) {
            fetchAndUpdate(jobId, currentRange, newType);
        }
    }

    /**
     * Event delegation click handler for CRON widget toolbar controls.
     */
    function handleToolbarClick(evt) {
        const rangeBtn = evt.target.closest(".js-switch-cron-range");
        if (rangeBtn) {
            evt.preventDefault();
            handleRangeSwitch(rangeBtn);
            return;
        }

        const typeBtn = evt.target.closest(".js-switch-cron-type");
        if (typeBtn) {
            evt.preventDefault();
            handleTypeSwitch(typeBtn);
            return;
        }

        const refreshBtn = evt.target.closest(".js-refresh-cron-chart");
        if (refreshBtn) {
            evt.preventDefault();
            const jobId = refreshBtn.dataset.cronId;
            const card = refreshBtn.closest(".cron-activity-card");
            const canvas = card?.querySelector(".js-cron-echarts-canvas");
            const range = canvas?.dataset.chartRange || "24h";
            const type = canvas?.dataset.chartType || "bar";
            if (jobId) {
                fetchAndUpdate(jobId, range, type);
            }
            return;
        }

        const hideBtn = evt.target.closest(".js-hide-cron-widget");
        if (hideBtn) {
            evt.preventDefault();
            const item = document.getElementById("item-widget-cron-activity");
            if (item) {
                item.classList.add("d-none");
                const grid = item.closest(".grid-stack")?.gridstack;
                if (grid) {
                    grid.removeWidget(item, false);
                }
            }
            document.querySelectorAll('[data-widget-id="widget-cron-activity"]').forEach((chk) => {
                chk.checked = false;
            });
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            initCronCharts();
            document.addEventListener("click", handleToolbarClick);
        });
    } else {
        initCronCharts();
        document.addEventListener("click", handleToolbarClick);
    }
})(globalThis);
