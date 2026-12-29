/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/cron/cron-manager.js
 * @description Full-width Configuration & Telemetry (`tree`) controller for module `automation_cron` (`#7`).
 *              Manages task selection, deep-linking (`?record_id=`), ECharts telemetry rendering,
 *              KPI summary updates, and recent execution logs inspection.
 * @module Modules/Cron/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);

    let currentJobId = 0;
    let cachedJobs = [];
    let chartInstance = null;
    let resizeBound = false;

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function getContainer() {
        return byId("view-tree-container-automation_cron") || byId("view-tree-container-cron");
    }

    function resolveInitialJobId() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const id = Number.parseInt(params.get("record_id") || params.get("job_id") || "0", 10);
        return Number.isNaN(id) || id <= 0 ? 0 : id;
    }

    function extractRecords(json) {
        if (Array.isArray(json?.data?.records)) {
            return json.data.records;
        }
        return Array.isArray(json?.data) ? json.data : [];
    }

    function updateHeaderBadgesAndLink(job) {
        const statusBadge = byId("cron-manager-status-badge");
        const exprBadge = byId("cron-manager-expr-badge");
        const openBtn = byId("btn-cron-open-record");
        const container = getContainer();

        if (statusBadge) {
            const isActive = Number(job?.is_active ?? job?.special_access ?? 1) === 1;
            statusBadge.className = isActive
                ? "badge bg-success-lt text-success"
                : "badge bg-secondary-lt text-secondary";
            statusBadge.textContent = isActive ? __t("Active") : __t("Inactive");
            statusBadge.classList.toggle("d-none", !job);
        }
        if (exprBadge) {
            const expr = String(job?.cron_expr || job?.schedule || "").trim();
            exprBadge.textContent = expr;
            exprBadge.classList.toggle("d-none", expr === "");
        }
        if (openBtn && container) {
            const routeUrl = container.dataset.routeUrl || "/automation/cron";
            const hasId = Boolean(job?.id);
            if (hasId) {
                openBtn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(job.id))}`);
            }
            openBtn.classList.toggle("d-none", !hasId);
            openBtn.classList.toggle("d-inline-flex", hasId);
        }
    }

    function syncUrlRecordId() {
        try {
            const url = new URL(globalThis.location.href);
            if (currentJobId > 0) {
                url.searchParams.set("record_id", String(currentJobId));
            }
            globalThis.history?.replaceState?.(null, "", url.toString());
        } catch (err) {
            globalThis.console?.debug?.("Cron URL sync skipped:", err);
        }
    }

    function renderKpis(summary, rangeLabel) {
        const setTxt = (id, val) => {
            const el = byId(id);
            if (el) { el.textContent = String(val); }
        };
        setTxt("cron-kpi-total", Number(summary?.total_runs || 0));
        setTxt("cron-kpi-success", Number(summary?.success_runs || 0));
        setTxt("cron-kpi-fail", Number(summary?.fail_runs || 0));
        setTxt("cron-kpi-duration", `${Number(summary?.avg_duration_ms || 0)} ms`);
        if (rangeLabel) {
            setTxt("cron-range-badge", rangeLabel);
        }
    }

    function buildEChartsSeries(datasets, chartType) {
        const isLine = chartType === "line" || chartType === "area";
        const stackMode = chartType === "stacked_bar" ? "total" : undefined;
        const areaCfg = chartType === "area" ? { opacity: 0.2 } : undefined;
        return datasets.map((ds) => ({
            name: ds.label || "",
            type: isLine ? "line" : "bar",
            stack: stackMode,
            areaStyle: areaCfg,
            data: Array.isArray(ds.data) ? ds.data : [],
        }));
    }

    function renderTelemetryChart(chartData, chartType) {
        const canvas = byId("cron-manager-echarts");
        if (!canvas) {
            return;
        }
        if (globalThis.AmmonlyChartWidgetEngine?.renderChart) {
            globalThis.AmmonlyChartWidgetEngine.renderChart(canvas, chartData || {}, chartType);
            return;
        }
        if (!globalThis.echarts?.init) {
            return;
        }
        if (!chartInstance) {
            chartInstance = globalThis.echarts.init(canvas);
        }
        const labels = Array.isArray(chartData?.labels) ? chartData.labels : [];
        const datasets = Array.isArray(chartData?.datasets) ? chartData.datasets : [];
        chartInstance.setOption({
            tooltip: { trigger: "axis" },
            legend: { bottom: 0 },
            grid: { top: 16, left: 40, right: 16, bottom: 32 },
            xAxis: { type: "category", data: labels },
            yAxis: { type: "value", minInterval: 1 },
            series: buildEChartsSeries(datasets, chartType),
        }, true);
    }

    function renderLogsTable(logs) {
        const tbody = byId("cron-logs-tbody");
        if (!tbody) {
            return;
        }
        if (!Array.isArray(logs) || logs.length === 0) {
            globalThis.AmmonlyDom.emptyState(tbody, {
                colSpan: 5,
                className: "text-center py-4 text-secondary",
                icon: "bi bi-inbox fs-3 d-block mb-1 opacity-50",
                message: __t("No execution logs recorded in the selected range."),
            });
            return;
        }
        const rowsHtml = logs.map((row) => {
            const status = String(row.status || "success").toLowerCase();
            const isOk = status === "success" || status === "ok" || status === "completed";
            const badgeCls = isOk
                ? "bg-success-subtle text-success border-success-subtle"
                : "bg-danger-subtle text-danger border-danger-subtle";
            const started = escapeHtml(row.started_at || row.executed_at || "—");
            const finished = escapeHtml(row.finished_at || "—");
            const duration = Number(row.duration_ms ?? 0);
            const message = escapeHtml(row.message || row.output || "—");
            return `<tr>
                <td class="ps-3 py-2 font-monospace small">${started}</td>
                <td class="py-2 font-monospace small text-secondary">${finished}</td>
                <td class="py-2 text-end font-monospace small">${duration} ms</td>
                <td class="py-2 text-center">
                    <span class="badge ${badgeCls} border text-uppercase">${escapeHtml(status)}</span>
                </td>
                <td class="pe-3 py-2 small text-secondary text-break">${message}</td>
            </tr>`;
        }).join("");
        globalThis.AmmonlyDom.setSanitizedHtml(tbody, rowsHtml);
    }

    async function fetchActivityTelemetry() {
        if (currentJobId <= 0) {
            return;
        }
        const range = byId("cron-manager-range")?.value || "24h";
        const chartType = byId("cron-manager-chart-type")?.value || "bar";
        const spinner = byId("cron-loading-spinner");
        spinner?.classList.remove("d-none");

        try {
            const url = `/api/v1/cron/${currentJobId}/activity?range=${encodeURIComponent(range)}`
                + `&chart_type=${encodeURIComponent(chartType)}`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { Accept: "application/json" },
            });
            const json = await res.json();
            const payload = json?.data || {};
            renderKpis(payload.summary || {}, payload.range_label || range);
            renderTelemetryChart(payload.chart_data || {}, chartType);
            renderLogsTable(payload.recent_logs || []);
        } catch (err) {
            globalThis.console?.warn?.("[CronManager] Activity telemetry error:", err);
            renderLogsTable([]);
        } finally {
            spinner?.classList.add("d-none");
        }
    }

    async function selectJob(jobId) {
        const id = Number.parseInt(String(jobId || "0"), 10);
        if (Number.isNaN(id) || id <= 0) {
            updateHeaderBadgesAndLink(null);
            return;
        }
        currentJobId = id;
        const select = byId("cron-manager-select");
        if (select && select.value !== String(id)) {
            select.value = String(id);
        }
        const matched = cachedJobs.find((j) => Number(j.id) === id) || { id };
        updateHeaderBadgesAndLink(matched);
        syncUrlRecordId();
        await fetchActivityTelemetry();
    }

    async function loadJobsCatalog(preferredId = 0) {
        const select = byId("cron-manager-select");
        const container = getContainer();
        if (!select || !container) {
            return;
        }
        const modName = container.dataset.moduleName || "automation_cron";
        try {
            const res = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/engine/${encodeURIComponent(modName)}?limit=200`, {
                headers: { Accept: "application/json" },
            });
            const json = await res.json();
            cachedJobs = extractRecords(json);
            select.replaceChildren();
            if (cachedJobs.length === 0) {
                const emptyOpt = document.createElement("option");
                emptyOpt.value = "";
                emptyOpt.textContent = __t("No CRON tasks found");
                select.appendChild(emptyOpt);
                updateHeaderBadgesAndLink(null);
                renderLogsTable([]);
                return;
            }
            cachedJobs.forEach((job) => {
                const opt = document.createElement("option");
                opt.value = String(job.id);
                const title = job.label || job.name || `Task #${job.id}`;
                opt.textContent = `#${job.id} ${title}`;
                select.appendChild(opt);
            });
            const hasPref = preferredId > 0 && cachedJobs.some((j) => Number(j.id) === preferredId);
            const chosenId = hasPref ? preferredId : Number(cachedJobs[0].id);
            await selectJob(chosenId);
        } catch (err) {
            globalThis.console?.warn?.("[CronManager] Catalog load error:", err);
        }
    }

    function bindEvents() {
        byId("cron-manager-select")?.addEventListener("change", (e) => {
            selectJob(e.target.value);
        });
        byId("cron-manager-range")?.addEventListener("change", fetchActivityTelemetry);
        byId("cron-manager-chart-type")?.addEventListener("change", fetchActivityTelemetry);
        byId("btn-cron-refresh")?.addEventListener("click", fetchActivityTelemetry);
        if (!resizeBound) {
            resizeBound = true;
            globalThis.addEventListener?.("resize", () => chartInstance?.resize?.());
        }
    }

    async function init() {
        const container = getContainer();
        if (!container) {
            return;
        }
        const preferredId = resolveInitialJobId();
        if (container.dataset.bound !== "1") {
            container.dataset.bound = "1";
            chartInstance = null;
            bindEvents();
            await loadJobsCatalog(preferredId);
            return;
        }
        if (preferredId > 0 && preferredId !== currentJobId) {
            await selectJob(preferredId);
        }
    }

    function autoInitVisibleContainer() {
        const c = getContainer();
        if (c && !c.classList.contains("d-none")) {
            init();
        }
    }

    globalThis.AmmonlyCronManager = { init, selectJob, reload: fetchActivityTelemetry };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", autoInitVisibleContainer);
    } else {
        autoInitVisibleContainer();
    }
    document.addEventListener("htmx:afterSwap", autoInitVisibleContainer);
})();
