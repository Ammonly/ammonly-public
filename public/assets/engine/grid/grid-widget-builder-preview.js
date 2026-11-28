/**
 * Ammonly Grid Widget Builder - Live Preview & Configuration Collector.
 *
 * Collects form configuration parameters, communicates with the preview REST endpoint,
 * and renders live charts, mini-lists, and map previews.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function withTierParam(url) {
        const m = /[?&](?:tier|level)=([^&#]+)/.exec(String(globalThis.location?.search || ""));
        const domTier = document.querySelector(
            ".dashboard-section[data-tier], .engine-module-section[data-tier]"
        )?.dataset?.tier || "";
        const tier = (m?.[1] ? decodeURIComponent(m[1]) : domTier).trim().toLowerCase();
        if (!tier) return url;
        const sep = url.includes("?") ? "&" : "?";
        return `${url}${sep}tier=${encodeURIComponent(tier)}`;
    }
    let debounceTimer = null;

    /**
     * Retrieves CSRF token from document meta tag.
     * @returns {string} CSRF token.
     */
    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    }

    function getSelectVal(id, fallback = "") {
        const el = document.getElementById(id);
        return el ? el.value : fallback;
    }

    function getNullableIntVal(id) {
        const el = document.getElementById(id);
        if (!el?.value) {
            return null;
        }
        const parsed = Number.parseInt(el.value, 10);
        return Number.isNaN(parsed) ? null : parsed;
    }

    function getCheckedValues(selector) {
        return Array.from(document.querySelectorAll(selector)).map((cb) => cb.value);
    }

    function resolveWidgetLimit(typeChoice) {
        if (typeChoice === "custom_map") {
            const mapLimitSelect = document.getElementById("widget-select-map-limit");
            return mapLimitSelect ? Number.parseInt(mapLimitSelect.value, 10) : 250;
        }
        const listLimitSelect = document.getElementById("widget-select-list-limit");
        return listLimitSelect ? Number.parseInt(listLimitSelect.value, 10) : 10;
    }

    function extractCombineFilters() {
        const compModeSelect = document.getElementById("widget-select-comparison-mode");
        if (compModeSelect?.value !== "multi_filter") {
            return [];
        }
        const selected = [];
        document.querySelectorAll(".check-combine-filter:checked").forEach((cb) => {
            const parsedId = Number.parseInt(cb.value, 10);
            if (!Number.isNaN(parsedId)) {
                selected.push(parsedId);
            }
        });
        return selected;
    }

    function resolveComparisonSettings(chartType, compModeSelect, splitSelect) {
        const isProportional = ["pie", "doughnut", "polar_area"].includes(chartType || "bar");
        if (isProportional) {
            return { compMode: "none", splitField: "" };
        }
        const compMode = compModeSelect ? compModeSelect.value : "none";
        let splitField = "";
        if (compMode === "sub_group" && splitSelect) {
            splitField = splitSelect.value;
        }
        return { compMode, splitField };
    }

    /**
     * Collects all current wizard form inputs into a unified parameters object.
     * @returns {object} Widget configuration parameters.
     */
    function collectFormConfig() {
        const typeChoice = document.querySelector('input[name="widget_type_choice"]:checked')?.value
            || "custom_chart";
        const catalogId = getNullableIntVal("widget-input-catalog-id");
        const titleInput = document.getElementById("widget-input-title");
        const sourceFilterVal = getNullableIntVal("widget-select-filter");
        const multiFilters = extractCombineFilters();

        const compModeSelect = document.getElementById("widget-select-comparison-mode");
        const splitSelect = document.getElementById("widget-select-split-field");
        const chartType = getSelectVal("widget-select-chart-type", "bar");
        const comparison = resolveComparisonSettings(chartType, compModeSelect, splitSelect);
        const mapZoomSelect = document.getElementById("widget-select-map-zoom");
        const colFiltersEl = document.getElementById("widget-input-column-filters-json");
        let parsedColumnFilters = {};
        if (colFiltersEl?.value) {
            try {
                const decoded = JSON.parse(colFiltersEl.value);
                if (decoded && typeof decoded === "object" && !Array.isArray(decoded)) {
                    parsedColumnFilters = decoded;
                }
            } catch {
                parsedColumnFilters = {};
            }
        }

        const timeRange = getSelectVal("widget-select-time-range", "all");
        const kpiUnit = document.getElementById("widget-input-kpi-unit")?.value?.trim() || "";
        const kpiInvert = Boolean(document.getElementById("widget-check-kpi-invert-delta")?.checked);

        return {
            widget_type: typeChoice,
            catalog_widget_id: catalogId,
            title: titleInput ? titleInput.value.trim() : "",
            source_module: getSelectVal("widget-select-source-module"),
            source_filter_id: sourceFilterVal,
            column_filters: parsedColumnFilters,
            time_range: timeRange,
            date_range: timeRange,
            user_scope: getSelectVal("widget-select-user-scope", "all"),
            date_field: getSelectVal("widget-select-date-field") || null,
            chart_type: chartType,
            group_by_field: getSelectVal("widget-select-group-field"),
            metric_type: getSelectVal("widget-select-metric-type", "count"),
            metric_field: getSelectVal("widget-select-metric-field"),
            unit: kpiUnit,
            invert_delta: kpiInvert,
            palette: getSelectVal("widget-select-palette", "default"),
            comparison_mode: comparison.compMode,
            split_by_field: comparison.splitField,
            split_layout: getSelectVal("widget-select-split-layout", "stacked"),
            date_interval: getSelectVal("widget-select-date-interval", "month"),
            split_date_interval: getSelectVal("widget-select-split-date-interval", "month"),
            selected_picklist_values: getCheckedValues(".check-picklist-val:checked"),
            multi_filter_combine: multiFilters,
            combine_filters: multiFilters,
            limit: resolveWidgetLimit(typeChoice),
            columns: getCheckedValues(".check-list-column:checked"),
            geo_source: getSelectVal("widget-select-geo-source", "direct"),
            title_field: getSelectVal("widget-select-map-title-field"),
            initial_zoom: mapZoomSelect ? Number.parseInt(mapZoomSelect.value, 10) : 0,
        };
    }

    function escapeHtml(val) {
        if (globalThis.AmmonlyUtils?.escapeHtml) {
            return globalThis.AmmonlyUtils.escapeHtml(val);
        }
        return String(val ?? "")
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    /**
     * Renders a lightweight preview table for mini-list records.
     *
     * @param {HTMLElement} container Container DOM element.
     * @param {object} listData Returned list data payload.
     */
    function renderListPreviewTable(container, listData) {
        const records = listData.records || [];
        const columns = listData.columns || [];

        if (records.length === 0) {
            container.innerHTML = '<div class="text-muted small text-center py-3">'
                + escapeHtml(__t("No records for the selected criteria.")) + "</div>";
            return;
        }

        let html = '<table class="table table-sm table-vcenter table-bordered mb-0"><thead><tr>';
        columns.forEach((c) => {
            const colLabel = escapeHtml(c.label || c.name || "");
            html += `<th class="small text-secondary py-1 px-2">${colLabel}</th>`;
        });
        html += "</tr></thead><tbody>";

        records.slice(0, 5).forEach((row) => {
            html += "<tr>";
            columns.forEach((c) => {
                const rawCell = row[c.name] !== undefined && row[c.name] !== null ? String(row[c.name]) : "—";
                const safeCell = escapeHtml(rawCell);
                html += `<td class="small py-1 px-2 text-truncate">${safeCell}</td>`;
            });
            html += "</tr>";
        });
        html += "</tbody></table>";

        container.innerHTML = html;
    }

    function renderKpiPreviewCard(container, kpiData, title) {
        const formatted = escapeHtml(kpiData.formatted_value ?? String(kpiData.value ?? 0));
        const rangeLabel = escapeHtml(kpiData.range_label || "");
        const deltaPct = kpiData.delta_pct;
        const sign = deltaPct > 0 ? "+" : "";
        const badgeCls = "badge bg-secondary-subtle text-secondary-emphasis ms-2";
        const deltaHtml = deltaPct !== null && deltaPct !== undefined
            ? `<span class="${badgeCls}">${sign}${escapeHtml(deltaPct)}%</span>`
            : "";
        const headingText = escapeHtml(title || __t("KPI Preview"));
        container.innerHTML = `
            <div class="card border-secondary-subtle shadow-sm mx-auto col-12 col-md-8">
                <div class="card-body p-3">
                    <div class="text-body-secondary small fw-semibold mb-1">${headingText}</div>
                    <div class="h1 fw-bold m-0 font-monospace">${formatted}${deltaHtml}</div>
                    ${rangeLabel ? `<div class="text-secondary small mt-1">${rangeLabel}</div>` : ""}
                </div>
            </div>
        `;
    }

    /**
     * Updates preview DOM depending on widget type.
     *
     * @param {object} config Widget config.
     * @param {object} data Preview data payload.
     */
    function displayPreviewContent(config, data) {
        const previewChartWrapper = document.getElementById("widget-preview-chart-wrapper");
        const previewListWrapper = document.getElementById("widget-preview-list-wrapper");
        const previewKpiWrapper = document.getElementById("widget-preview-kpi-wrapper");
        const previewMapWrapper = document.getElementById("widget-preview-map-wrapper");
        const previewCanvas = document.getElementById("widget-preview-canvas");
        const previewMapCanvas = document.getElementById("widget-preview-map-canvas");

        const isChart = config.widget_type === "custom_chart";
        const isList = config.widget_type === "custom_list";
        const isKpi = config.widget_type === "custom_kpi";
        const isMap = config.widget_type === "custom_map";

        previewChartWrapper?.classList.toggle("d-none", !isChart);
        previewListWrapper?.classList.toggle("d-none", !isList);
        previewKpiWrapper?.classList.toggle("d-none", !isKpi);
        previewMapWrapper?.classList.toggle("d-none", !isMap);

        if (isChart && previewCanvas && root.AmmonlyChartWidgetEngine) {
            const chartData = data.chart_data || data;
            root.AmmonlyChartWidgetEngine.renderChart(previewCanvas, chartData, config.chart_type);
        } else if (isList && previewListWrapper) {
            const listData = data.list_data || data;
            renderListPreviewTable(previewListWrapper, listData);
        } else if (isKpi && previewKpiWrapper) {
            renderKpiPreviewCard(previewKpiWrapper, data.kpi_data || data, config.title);
        } else if (isMap && previewMapCanvas && root.AmmonlyMapWidgetEngine) {
            const mapData = data.map_data || data;
            root.AmmonlyMapWidgetEngine.renderPreviewMap(previewMapCanvas, mapData);
        }
    }

    /**
     * Executes Live Preview generation via REST API and updates canvas/table.
     */
    async function executeLivePreview() {
        const config = collectFormConfig();
        if (!config.source_module) {
            return;
        }

        const previewLoading = document.getElementById("widget-preview-loading");
        previewLoading?.classList.remove("d-none");

        try {
            const response = await fetch(withTierParam("/api/v1/engine/widgets/preview"), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    Accept: "application/json",
                },
                body: JSON.stringify(config),
            });

            if (!response.ok) {
                return;
            }

            const json = await response.json();
            if (json.status && json.data) {
                displayPreviewContent(config, json.data);
            }
        } catch (err) {
            console.error("[WidgetBuilderPreview] Live preview error:", err);
        } finally {
            previewLoading?.classList.add("d-none");
        }
    }

    /**
     * Triggers debounced live preview calculation.
     */
    function triggerLivePreview() {
        if (debounceTimer) {
            clearTimeout(debounceTimer);
        }
        debounceTimer = setTimeout(() => {
            executeLivePreview();
        }, 250);
    }

    root.AmmonlyWidgetBuilderPreview = Object.freeze({
        collectFormConfig,
        executeLivePreview,
        triggerLivePreview,
        renderListPreviewTable,
    });
})(globalThis);
