/**
 * Ammonly Chart Widget Options Generator (Apache ECharts).
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const CHART_ICONS = {
        bar: "bi bi-bar-chart-line-fill", horizontal_bar: "bi bi-bar-chart-steps",
        stacked_bar: "bi bi-stack", line: "bi bi-graph-up", area: "bi bi-activity",
        step: "bi bi-bezier2", scatter: "bi bi-distribute-horizontal", pie: "bi bi-pie-chart-fill",
        doughnut: "bi bi-circle-square", polar_area: "bi bi-radar", funnel: "bi bi-funnel-fill",
    };
    const PALETTES = {
        default: ["#206bc4", "#4299e1", "#2fb344", "#f76707", "#d63939", "#ae3ec9", "#17a2b8", "#f59f00"],
        emerald: ["#2fb344", "#20c997", "#10b981", "#059669", "#34d399", "#4299e1"],
        neon: ["#ae3ec9", "#d63384", "#6f42c1", "#7952b3", "#9b5de5", "#f15bb5"],
        sunset: ["#f76707", "#d63939", "#f59f00", "#fb8500", "#ffb703", "#e63946"],
        monochrome: ["#475569", "#64748b", "#94a3b8", "#cbd5e1", "#334155", "#1e293b"],
        wcag: ["#004499", "#006622", "#992600", "#800000", "#590080", "#005566"],
    };
    const isDarkMode = () => (document.body?.dataset?.bsTheme || document.documentElement?.dataset?.bsTheme) === "dark";
    const isWcagMode = () => document.documentElement?.dataset?.theme === "wcag"
        || document.documentElement?.dataset?.wcagContrast === "high"
        || Boolean(document.body?.classList?.contains?.("theme-wcag"))
        || document.body?.id === "wcag-app";
    const isPolishLocale = () => (document.documentElement?.lang || "pl").toLowerCase().startsWith("pl");
    function getGridColor() {
        if (isWcagMode()) {
            return isDarkMode() ? "rgba(255, 255, 255, 0.35)" : "rgba(0, 0, 0, 0.3)";
        }
        return isDarkMode() ? "rgba(255, 255, 255, 0.08)" : "rgba(0, 0, 0, 0.06)";
    }
    function getTextColor() {
        if (isWcagMode()) {
            return isDarkMode() ? "#ffffff" : "#000000";
        }
        return isDarkMode() ? "#94a3b8" : "#64748b";
    }
    function getTooltipBg() {
        if (isWcagMode()) return "#000000";
        return isDarkMode() ? "#1e293b" : "#0f172a";
    }
    function resolvePalette(name) {
        if (isWcagMode() && (!name || name === "default")) return PALETTES.wcag;
        return PALETTES[name] || PALETTES.default;
    }
    const buildSharedTooltip = (trigger, formatter, axisPointer) => ({
        trigger, backgroundColor: getTooltipBg(), borderColor: isDarkMode() ? "#334155" : "#1e293b",
        textStyle: { color: "#f8fafc", fontSize: 11 }, padding: [6, 10], borderRadius: 6, confine: true,
        ...(axisPointer ? { axisPointer } : {}), formatter,
    });
    function getDrilldownHint(type) {
        const isSlice = ["pie", "doughnut", "polar_area", "funnel"].includes(type);
        if (isPolishLocale()) {
            return isSlice
                ? __t("Click a slice to view the record list")
                : __t("Click a bar to view the record list");
        }
        return isSlice ? "Click slice to drill down to record list" : "Click bar to drill down to record list";
    }
    function escapeHtml(val) {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        return String(val ?? "")
            .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;").replaceAll("'", "&#039;");
    }
    function sanitizeAvatarUrl(rawUrl) {
        if (typeof rawUrl !== "string") return "";
        const u = rawUrl.trim();
        if (u === "" || /[\u0000-\u001F\u007F"'<>]/.test(u)) return "";
        if (u.startsWith("/") && !u.startsWith("//") && !u.startsWith("/\\")) return u;
        if (/^https:\/\/[^\s"'<>]+$/i.test(u)) return u;
        if (/^data:image\/(?:png|jpeg|jpg|webp|gif);base64,[a-z0-9+/=]+$/i.test(u)) return u;
        return "";
    }
    function sanitizeMarkerHtml(marker) {
        if (!marker) return "";
        const s = String(marker);
        return /^<span style="[a-z0-9:;.#%() ,-]+"><\/span>$/i.test(s) ? s : escapeHtml(s);
    }
    function buildUserBadgeHtml(avatarUrl, initials) {
        const safeAvatar = sanitizeAvatarUrl(avatarUrl);
        if (safeAvatar) {
            return `<img src="${escapeHtml(safeAvatar)}" style="width:18px;height:18px;border-radius:50%;`
                + `object-fit:cover;vertical-align:middle;margin-right:6px;border:1px solid rgba(255,255,255,0.4);">`;
        }
        if (initials) {
            return `<span style="display:inline-block;width:18px;height:18px;border-radius:50%;`
                + `background:#3b82f6;color:#fff;font-size:9px;font-weight:bold;line-height:18px;`
                + `text-align:center;margin-right:6px;">${escapeHtml(initials)}</span>`;
        }
        return "";
    }
    function formatCartesianTooltip(params, chartData) {
        if (!params) return "";
        const items = Array.isArray(params) ? params : [params];
        if (items.length === 0) return "";
        const dataIdx = items[0].dataIndex;
        const fullTitle = escapeHtml(
            chartData?.full_labels?.[dataIdx] || items[0].axisValueLabel || items[0].name || ""
        );
        const avatarUrl = chartData?.avatars?.[dataIdx] || "";
        const initials = chartData?.initials?.[dataIdx] || "";
        const badgeHtml = buildUserBadgeHtml(avatarUrl, initials);
        let out = `<div style="font-weight:600;margin-bottom:4px;display:flex;align-items:center;">`
            + `${badgeHtml}<span>${fullTitle}</span></div>`;
        for (const it of items) {
            const v = escapeHtml(it.value !== undefined ? it.value : "");
            const markerHtml = sanitizeMarkerHtml(it.marker);
            const seriesLabel = escapeHtml(it.seriesName || "");
            out += `<div style="display:flex;justify-content:space-between;gap:12px;">`
                + `<span>${markerHtml} ${seriesLabel}</span><strong>${v}</strong></div>`;
        }
        out += `<div style="margin-top:6px;font-size:10px;color:#94a3b8;border-top:`
            + `1px solid rgba(255,255,255,0.1);padding-top:3px;">`
            + `${escapeHtml(getDrilldownHint("bar"))}</div>`;
        return out;
    }
    function formatPieTooltip(param, chartData) {
        if (!param) return "";
        const val = escapeHtml(param.value !== undefined ? param.value : 0);
        const pct = escapeHtml(param.percent !== undefined ? param.percent : 0);
        const valText = escapeHtml(isPolishLocale() ? __t("Value") : "Value");
        const dataIdx = param.dataIndex;
        const fullTitle = escapeHtml(chartData?.full_labels?.[dataIdx] || param.name || "");
        const avatarUrl = param.data?.avatar || chartData?.avatars?.[dataIdx] || "";
        const initials = chartData?.initials?.[dataIdx] || "";
        const badgeHtml = buildUserBadgeHtml(avatarUrl, initials);
        const markerHtml = sanitizeMarkerHtml(param.marker);
        return `<div style="font-weight:600;margin-bottom:4px;display:flex;align-items:center;">`
            + `${badgeHtml}<span>${fullTitle}</span></div>`
            + `<div style="display:flex;justify-content:space-between;gap:12px;">`
            + `<span>${markerHtml} ${valText}</span><strong>${val} (${pct}%)</strong></div>`
            + `<div style="margin-top:6px;font-size:10px;color:#94a3b8;border-top:`
            + `1px solid rgba(255,255,255,0.1);padding-top:3px;">`
            + `${escapeHtml(getDrilldownHint("pie"))}</div>`;
    }
    function resolveCartesianLegend(datasets) {
        if (datasets.length <= 1) return { show: false };
        return {
            top: 0, right: 10, itemWidth: 10, itemHeight: 10,
            textStyle: { color: getTextColor(), fontSize: 10 },
        };
    }
    function buildAvatarRichStyles(labels, chartData) {
        const rich = {};
        const dark = isDarkMode();
        labels.forEach((_, idx) => {
            const rawAv = chartData?.avatars?.[idx];
            const av = rawAv ? sanitizeAvatarUrl(rawAv) : "";
            if (av) {
                rich[`av_${idx}`] = {
                    backgroundColor: { image: av }, height: 22, width: 22, borderRadius: 11, align: "center",
                };
            } else {
                rich[`av_${idx}`] = {
                    backgroundColor: dark ? "#334155" : "#cbd5e1", color: dark ? "#f8fafc" : "#0f172a",
                    height: 20, width: 20, borderRadius: 10, align: "center",
                    fontWeight: "bold", fontSize: 9, lineHeight: 20,
                };
            }
        });
        return rich;
    }
    function formatAvatarAxisLabel(val, index, labels, chartData) {
        const idx = Number.isInteger(index) ? index : labels.indexOf(val);
        if (chartData?.avatars?.[idx]) return `{av_${idx}|}`;
        const fallback = val && val.length > 2 ? val.substring(0, 2) : val;
        const ini = chartData?.initials?.[idx] || fallback;
        return `{av_${idx}|${ini}}`;
    }
    function buildCategoryAxis(labels, chartData) {
        const hasInitials = Array.isArray(chartData?.initials) && chartData.initials.length > 0;
        const labelMode = chartData?.label_mode || (hasInitials ? "initials" : "full");
        const axisLabel = { color: getTextColor(), fontSize: 10, hideOverlap: true };

        if (labelMode === "avatar") {
            axisLabel.interval = 0;
            axisLabel.rich = buildAvatarRichStyles(labels, chartData);
            axisLabel.formatter = (val, index) => formatAvatarAxisLabel(val, index, labels, chartData);
        } else if (labelMode === "initials") {
            axisLabel.interval = 0;
            axisLabel.formatter = (val, index) => {
                const idx = Number.isInteger(index) ? index : labels.indexOf(val);
                return chartData?.initials?.[idx] || val;
            };
        }

        return {
            type: "category", data: labels, axisLine: { lineStyle: { color: getGridColor() } }, axisLabel,
        };
    }

    function buildCartesianOption(chartData, chartType, paletteName) {
        const labels = Array.isArray(chartData.labels) ? chartData.labels : [];
        const datasets = Array.isArray(chartData.datasets) ? chartData.datasets : [];
        const colorList = resolvePalette(paletteName);
        const isHorizontal = chartType === "horizontal_bar";
        const isStacked = chartType === "stacked_bar";
        const isArea = chartType === "area";
        const isStep = chartType === "step";
        const isScatter = chartType === "scatter";
        const isLine = chartType === "line" || isArea || isStep;

        const categoryAxis = buildCategoryAxis(labels, chartData);
        const valueAxis = {
            type: "value",
            splitLine: { lineStyle: { color: getGridColor() } },
            axisLabel: { color: getTextColor(), fontSize: 10 },
        };

        let seriesType = "bar";
        if (isScatter) {
            seriesType = "scatter";
        } else if (isLine) {
            seriesType = "line";
        }

        let symbolSize;
        if (isScatter) {
            symbolSize = 12;
        } else if (isLine) {
            symbolSize = 6;
        }

        const seriesList = datasets.map((ds) => {
            const seriesDef = {
                name: ds.label || "Value",
                type: seriesType,
                data: ds.data || [],
                smooth: isLine && !isStep,
                symbolSize,
            };
            if (isStep) seriesDef.step = "middle";
            if (isStacked) seriesDef.stack = "total";
            if (isArea) seriesDef.areaStyle = { opacity: 0.85 };
            if (!isLine) {
                seriesDef.itemStyle = {
                    borderRadius: isHorizontal ? [0, 4, 4, 0] : [4, 4, 0, 0],
                    color: (params) => {
                        if (Array.isArray(ds.backgroundColor) && ds.backgroundColor.length > 0) {
                            return ds.backgroundColor[params.dataIndex % ds.backgroundColor.length];
                        }
                        return colorList[params.seriesIndex % colorList.length];
                    },
                };
            }
            return seriesDef;
        });

        return {
            color: colorList,
            backgroundColor: "transparent",
            animationDuration: 600,
            textStyle: { fontFamily: "inherit", fontSize: 11, color: getTextColor() },
            grid: { top: 25, right: 20, bottom: 25, left: 45, containLabel: true },
            tooltip: buildSharedTooltip(
                "axis",
                (params) => formatCartesianTooltip(params, chartData),
                { type: isLine ? "line" : "shadow" }
            ),
            legend: resolveCartesianLegend(datasets),
            xAxis: isHorizontal ? valueAxis : categoryAxis,
            yAxis: isHorizontal ? categoryAxis : valueAxis,
            series: seriesList,
        };
    }

    const PIE_RADII = { doughnut: ["42%", "70%"], polar_area: ["15%", "75%"] };
    const resolvePieRadius = (type) => PIE_RADII[type] || ["0%", "65%"];


    function buildPieOption(chartData, chartType, paletteName) {
        const labels = Array.isArray(chartData.labels) ? chartData.labels : [];
        const datasets = Array.isArray(chartData.datasets) ? chartData.datasets : [];
        const colorList = resolvePalette(paletteName);
        const isDoughnut = chartType === "doughnut";
        const isPolar = chartType === "polar_area";
        const primaryData = datasets[0]?.data || [];
        const bgColors = datasets[0]?.backgroundColor;
        const labelMode = chartData.label_mode || "full";

        const pieItems = labels.map((label, idx) => {
            let val = 0;
            if (datasets.length <= 1) {
                val = Number(primaryData[idx]) || 0;
            } else {
                for (const ds of datasets) {
                    val += Number(ds?.data?.[idx]) || 0;
                }
            }
            const isInitialsMode = labelMode === "initials"
                || (!chartData?.label_mode && Boolean(chartData?.initials?.[idx]));
            const displayName = isInitialsMode && chartData?.initials?.[idx]
                ? chartData.initials[idx]
                : label;
            const item = {
                name: displayName,
                value: Math.max(0, val),
                avatar: chartData.avatars?.[idx] || "",
            };
            if (Array.isArray(bgColors) && bgColors[idx]) {
                item.itemStyle = { color: bgColors[idx] };
            }
            return item;
        });

        let pieBorderRadius = 0;
        if (chartType === "doughnut") {
            pieBorderRadius = 5;
        } else if (chartType === "polar_area") {
            pieBorderRadius = 4;
        }

        const pieSeries = {
            name: datasets[0]?.label || "Share", type: "pie", radius: resolvePieRadius(chartType),
            center: ["50%", isPolar || isDoughnut ? "46%" : "48%"], roseType: isPolar ? "area" : undefined,
            avoidLabelOverlap: true,
            itemStyle: {
                borderRadius: pieBorderRadius, borderColor: isDarkMode() ? "#1a2234" : "#ffffff", borderWidth: 2,
            },
            label: { show: false, position: "center" },
            emphasis: {
                label: { show: isDoughnut, fontSize: 12, fontWeight: "bold", color: getTextColor() },
                itemStyle: { shadowBlur: 10, shadowOffsetX: 0, shadowColor: "rgba(0, 0, 0, 0.4)" },
            },
            data: pieItems,
        };

        return {
            color: colorList, backgroundColor: "transparent", animationDuration: 600,
            textStyle: { fontFamily: "inherit", fontSize: 11, color: getTextColor() },
            tooltip: buildSharedTooltip("item", (param) => formatPieTooltip(param, chartData)),
            legend: {
                orient: "horizontal", bottom: 4, left: "center", itemWidth: 10, itemHeight: 10,
                textStyle: { color: getTextColor(), fontSize: 10 },
            },
            series: [pieSeries],
        };
    }

    function buildFunnelOption(chartData, paletteName) {
        const labels = Array.isArray(chartData.labels) ? chartData.labels : [];
        const datasets = Array.isArray(chartData.datasets) ? chartData.datasets : [];
        const colorList = resolvePalette(paletteName);
        const primaryData = datasets[0]?.data || [];
        const bgColors = datasets[0]?.backgroundColor;

        const items = labels.map((label, idx) => {
            const val = Number(primaryData[idx]) || 0;
            const item = { name: label, value: Math.max(0, val) };
            if (Array.isArray(bgColors) && bgColors[idx]) item.itemStyle = { color: bgColors[idx] };
            return item;
        });

        return {
            color: colorList, backgroundColor: "transparent", animationDuration: 600,
            textStyle: { fontFamily: "inherit", fontSize: 11, color: getTextColor() },
            tooltip: buildSharedTooltip("item", (param) => formatPieTooltip(param, chartData)),
            legend: {
                orient: "horizontal", bottom: 4, left: "center", itemWidth: 10, itemHeight: 10,
                textStyle: { color: getTextColor(), fontSize: 10 },
            },
            series: [{
                name: datasets[0]?.label || "Funnel", type: "funnel",
                left: "10%", top: 20, bottom: 30, width: "80%",
                min: 0, minSize: "0%", maxSize: "100%", sort: "descending", gap: 2,
                label: { show: true, position: "inside", fontSize: 10 },
                itemStyle: { borderColor: isDarkMode() ? "#1a2234" : "#ffffff", borderWidth: 1 },
                data: items,
            }],
        };
    }

    function buildEChartsOption(chartData, chartType, paletteName = "default") {
        if (chartType === "funnel") return buildFunnelOption(chartData, paletteName);
        const isCartesian = [
            "bar", "grouped_bar", "horizontal_bar", "stacked_bar", "line", "area", "step", "scatter"
        ].includes(chartType);
        return isCartesian
            ? buildCartesianOption(chartData, chartType, paletteName)
            : buildPieOption(chartData, chartType, paletteName);
    }

    root.AmmonlyChartOptions = {
        CHART_ICONS, PALETTES, buildEChartsOption, buildUserBadgeHtml, isDarkMode, isWcagMode,
    };
})(globalThis);
