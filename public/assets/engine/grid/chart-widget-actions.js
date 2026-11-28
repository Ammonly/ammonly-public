/**
 * Ammonly Chart Widget Tile Actions and Event Management.
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const resolveActiveTier = () => {
        const m = /[?&](?:tier|level)=([^&#]+)/.exec(String(globalThis.location?.search || ""));
        const domTier = document.querySelector(
            ".dashboard-section[data-tier], .engine-module-section[data-tier]"
        )?.dataset?.tier || "";
        return (m?.[1] ? decodeURIComponent(m[1]) : domTier).trim().toLowerCase();
    };
    const withTierParam = (u) => {
        const t = resolveActiveTier();
        if (!t) return u;
        const sep = u.includes("?") ? "&" : "?";
        return `${u}${sep}tier=${encodeURIComponent(t)}`;
    };
    /** Refreshes chart data asynchronously via the REST API endpoint. */
    async function refreshChartData(relationId, tileElement, overrideRange = null) {
        if (!tileElement) return;
        const chartEl = tileElement.querySelector(".ammonly-chart-container, .ammonly-chart-canvas");
        if (!chartEl) return;
        const activeRange = overrideRange || chartEl.dataset.chartRange || "";
        const activeLabelMode = chartEl.dataset.labelMode || "";
        const refreshBtn = tileElement.querySelector(".btn-refresh-chart-widget");
        refreshBtn?.classList.add("disabled");
        try {
            const queryParams = new URLSearchParams();
            if (activeRange) queryParams.set("range", activeRange);
            if (activeLabelMode) queryParams.set("label_mode", activeLabelMode);
            const activeTier = resolveActiveTier();
            if (activeTier) queryParams.set("tier", activeTier);
            const qs = queryParams.toString();
            const queryUrl = qs
                ? `/api/v1/engine/widgets/${relationId}/data?${qs}`
                : `/api/v1/engine/widgets/${relationId}/data`;
            const response = await fetch(queryUrl, { headers: { Accept: "application/json" } });
            if (!response.ok) throw new Error(`HTTP error ${response.status}`);
            const json = await response.json();
            if (json.status && json.data) {
                const chartPayload = json.data.chart_data || json.data;
                const chartType = json.data.chart_type || chartEl.dataset.chartType || "bar";
                root.AmmonlyChartWidgetEngine?.renderChart(chartEl, chartPayload, chartType);
            }
        } catch (error) {
            console.error("[ChartEngine] Error refreshing chart widget data:", error);
        } finally {
            refreshBtn?.classList.remove("disabled");
        }
    }
    const RANGE_LABELS = {
        get "7d"() { return __t("7 days"); },
        get "14d"() { return __t("14 days"); },
        get "30d"() { return __t("30 days"); },
        get "60d"() { return __t("60 days"); },
        get "90d"() { return __t("90 days"); },
        get "180d"() { return __t("180 days"); },
        get "365d"() { return __t("1 year"); },
        get "all"() { return __t("All time"); },
    };
    const getCurrentUserId = () => document.body?.dataset?.userId || "1";
    function getStorageKey(relationId) {
        const tier = resolveActiveTier();
        const tierPrefix = tier ? `${tier}_` : "";
        return `ammonly_chart_pref_u${getCurrentUserId()}_${tierPrefix}rel${relationId}`;
    }
    function getDevicePreference(relationId) {
        try {
            const raw = globalThis.localStorage?.getItem(getStorageKey(relationId));
            return raw ? JSON.parse(raw) : {};
        } catch {
            return {};
        }
    }
    function saveDevicePreference(relationId, prefs) {
        try {
            const key = getStorageKey(relationId);
            const current = getDevicePreference(relationId);
            const merged = { ...current, ...prefs };
            globalThis.localStorage?.setItem(key, JSON.stringify(merged));
        } catch (err) {
            console.warn("[ChartEngine] Failed to save device preference:", err);
        }
    }
    function applyDevicePreferences(tileElement, relationId, cachedPrefs) {
        if (!tileElement || !relationId) return;
        const prefs = cachedPrefs || getDevicePreference(relationId);
        if (prefs.chartType) {
            tileElement.querySelectorAll(".btn-switch-chart-type").forEach((btn) => {
                const isMatch = btn.dataset.chartType === prefs.chartType;
                btn.classList.toggle("active", isMatch);
                btn.querySelector(".check-icon")?.classList.toggle("d-none", !isMatch);
            });
        }
        if (prefs.chartRange) {
            tileElement.querySelectorAll(".btn-switch-date-range").forEach((btn) => {
                const isMatch = btn.dataset.range === prefs.chartRange;
                btn.classList.toggle("active", isMatch);
                btn.querySelector(".check-icon")?.classList.toggle("d-none", !isMatch);
            });
            const badge = tileElement.querySelector(".widget-range-badge");
            if (badge && RANGE_LABELS[prefs.chartRange]) {
                badge.textContent = RANGE_LABELS[prefs.chartRange];
            }
        }
        if (prefs.labelMode) {
            tileElement.querySelectorAll(".btn-switch-label-mode").forEach((btn) => {
                const isMatch = btn.dataset.labelMode === prefs.labelMode;
                btn.classList.toggle("active", isMatch);
                btn.querySelector(".check-icon")?.classList.toggle("d-none", !isMatch);
            });
            const chartEl = tileElement.querySelector(".ammonly-chart-container, .ammonly-chart-canvas");
            if (chartEl) chartEl.dataset.labelMode = prefs.labelMode;
        }
    }
    /** Switches chart presentation type for a widget and persists user preference. */
    async function switchChartType(tileElement, relationId, newType) {
        if (!tileElement || !newType) return;
        const chartEl = tileElement.querySelector(".ammonly-chart-container, .ammonly-chart-canvas");
        if (!chartEl) return;

        let currentData = chartEl._ammonlyChartData;
        if (!currentData && chartEl.dataset.chartData) {
            try {
                currentData = JSON.parse(chartEl.dataset.chartData);
            } catch (err) {
                console.error("[ChartEngine] Failed parsing dataset chart data:", err);
            }
        }
        if (!currentData) return;

        chartEl.dataset.chartType = newType;
        chartEl._ammonlyChartType = newType;
        saveDevicePreference(relationId, { chartType: newType });
        root.AmmonlyChartWidgetEngine?.renderChart(chartEl, currentData, newType);

        tileElement.querySelectorAll(".btn-switch-chart-type").forEach((btn) => {
            const isMatch = btn.dataset.chartType === newType;
            btn.classList.toggle("active", isMatch);
            btn.querySelector(".check-icon")?.classList.toggle("d-none", !isMatch);
        });

        const gridStackEl = tileElement.closest(".grid-stack");
        const moduleName = gridStackEl?.dataset?.moduleName
            || document.querySelector("[data-module-name]")?.dataset?.moduleName
            || "dashboard";

        if (root.AmmonlyWidgetManager?.saveWidgetParams) {
            await root.AmmonlyWidgetManager.saveWidgetParams(moduleName, relationId, { chart_type: newType });
        }
    }

    /** Switches date range filter for a widget and updates chart visualization. */
    async function switchDateRange(tileElement, relationId, newRange) {
        if (!tileElement || !newRange) return;
        const chartEl = tileElement.querySelector(".ammonly-chart-container, .ammonly-chart-canvas");
        if (!chartEl) return;

        chartEl.dataset.chartRange = newRange;
        saveDevicePreference(relationId, { chartRange: newRange });

        const badge = tileElement.querySelector(".widget-range-badge");
        if (badge && RANGE_LABELS[newRange]) {
            badge.textContent = RANGE_LABELS[newRange];
        }

        tileElement.querySelectorAll(".btn-switch-date-range").forEach((btn) => {
            const isMatch = btn.dataset.range === newRange;
            btn.classList.toggle("active", isMatch);
            btn.querySelector(".check-icon")?.classList.toggle("d-none", !isMatch);
        });

        await refreshChartData(relationId, tileElement, newRange);

        const gridStackEl = tileElement.closest(".grid-stack");
        const moduleName = gridStackEl?.dataset?.moduleName
            || document.querySelector("[data-module-name]")?.dataset?.moduleName
            || "dashboard";

        if (root.AmmonlyWidgetManager?.saveWidgetParams) {
            await root.AmmonlyWidgetManager.saveWidgetParams(moduleName, relationId, { date_range: newRange });
        }
    }

    /** Switches user label presentation mode (full, avatar, initials) and persists preference. */
    async function switchLabelMode(tileElement, relationId, newMode) {
        if (!tileElement || !newMode) return;
        const chartEl = tileElement.querySelector(".ammonly-chart-container, .ammonly-chart-canvas");
        if (!chartEl) return;

        chartEl.dataset.labelMode = newMode;
        saveDevicePreference(relationId, { labelMode: newMode });

        tileElement.querySelectorAll(".btn-switch-label-mode").forEach((btn) => {
            const isMatch = btn.dataset.labelMode === newMode;
            btn.classList.toggle("active", isMatch);
            btn.querySelector(".check-icon")?.classList.toggle("d-none", !isMatch);
        });

        let currentData = chartEl._ammonlyChartData;
        if (!currentData && chartEl.dataset.chartData) {
            try {
                currentData = JSON.parse(chartEl.dataset.chartData);
            } catch (err) {
                console.error("[ChartEngine] Failed parsing dataset chart data:", err);
            }
        }

        if (currentData) {
            currentData.label_mode = newMode;
            const currentType = chartEl.dataset.chartType || "bar";
            root.AmmonlyChartWidgetEngine?.renderChart(chartEl, currentData, currentType);
        }

        await refreshChartData(relationId, tileElement);

        const gridStackEl = tileElement.closest(".grid-stack");
        const moduleName = gridStackEl?.dataset?.moduleName
            || document.querySelector("[data-module-name]")?.dataset?.moduleName
            || "dashboard";

        if (root.AmmonlyWidgetManager?.saveWidgetParams) {
            await root.AmmonlyWidgetManager.saveWidgetParams(moduleName, relationId, { label_mode: newMode });
        }
    }

    function removeTileFromGrid(tileElement) {
        if (!tileElement) return;
        const gridStackEl = tileElement.closest(".grid-stack");
        if (gridStackEl?.gridstack) {
            gridStackEl.gridstack.removeWidget(tileElement);
        } else {
            tileElement.remove();
        }
        const remaining = gridStackEl ? gridStackEl.querySelectorAll(".grid-stack-item") : [];
        if (gridStackEl && remaining.length === 0) {
            const modName = gridStackEl.dataset.moduleName || gridStackEl.id.replace("gridstack-", "");
            const placeholder = document.getElementById(`gridstack-empty-${modName}`);
            placeholder?.classList.remove("d-none");
        }
    }

    /** Hides a widget relation tile from the Gridstack layout (soft hide). */
    async function hideWidgetTile(relationId, tileElement) {
        const confirmMsg = "Are you sure you want to hide this widget? You can re-enable it in View Settings.";
        if (!globalThis.confirm(confirmMsg)) return;

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
            const response = await fetch(withTierParam(`/api/v1/engine/widgets/${relationId}/hide`), {
                method: "POST",
                headers: { "X-CSRF-Token": csrfToken, Accept: "application/json" },
            });
            if (!response.ok) throw new Error(`HTTP error ${response.status}`);
            removeTileFromGrid(tileElement);
        } catch (err) {
            console.error("[ChartEngine] Failed to hide widget tile:", err);
            const showFn = globalThis.AmmonlyUtils?.showToast || globalThis.showToast;
            showFn?.("danger", `Failed to hide widget: ${err.message}`);
        }
    }

    /** Deletes a widget relation and removes its tile from the Gridstack layout. */
    async function deleteWidgetTile(relationId, tileElement) {
        if (!globalThis.confirm("Are you sure you want to remove this widget from the grid?")) return;
        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
            const response = await fetch(withTierParam(`/api/v1/engine/widgets/${relationId}`), {
                method: "DELETE", headers: { "X-CSRF-Token": csrfToken, Accept: "application/json" },
            });
            if (!response.ok) throw new Error(`HTTP error ${response.status}`);
            removeTileFromGrid(tileElement);
        } catch (err) {
            console.error("[ChartEngine] Failed to delete widget tile:", err);
            const showFn = globalThis.AmmonlyUtils?.showToast || globalThis.showToast;
            showFn?.("danger", `Failed to remove widget: ${err.message}`);
        }
    }

    /** Resets a single widget tile to default positions and parameters. */
    async function resetSingleWidgetTile(relationId, tileElement) {
        if (!globalThis.confirm(__t("Are you sure you want to reset this widget to default settings?"))) return;

        const gridStackEl = tileElement.closest(".grid-stack");
        const moduleName = gridStackEl?.dataset?.moduleName
            || document.querySelector("[data-module-name]")?.dataset?.moduleName
            || "dashboard";

        if (root.AmmonlyWidgetManager?.resetSingleWidget) {
            await root.AmmonlyWidgetManager.resetSingleWidget(moduleName, relationId);
        }
    }

    function handleWidgetManagementAction(evt) {
        const resetBtn = evt.target.closest(".btn-reset-single-widget");
        if (resetBtn) {
            evt.preventDefault();
            const tile = resetBtn.closest(".grid-stack-item, .widget-chart-card, .card");
            if (resetBtn.dataset.relationId && tile) resetSingleWidgetTile(resetBtn.dataset.relationId, tile);
            return true;
        }

        const hideBtn = evt.target.closest(".btn-hide-grid-widget");
        if (hideBtn) {
            evt.preventDefault();
            const tile = hideBtn.closest(".grid-stack-item");
            if (hideBtn.dataset.relationId && tile) hideWidgetTile(hideBtn.dataset.relationId, tile);
            return true;
        }

        const deleteBtn = evt.target.closest(".btn-remove-grid-widget, .btn-delete-widget-tile");
        if (deleteBtn) {
            evt.preventDefault();
            const tile = deleteBtn.closest(".grid-stack-item");
            if (deleteBtn.dataset.relationId && tile) deleteWidgetTile(deleteBtn.dataset.relationId, tile);
            return true;
        }
        return false;
    }

    function handleChartSwitchAction(evt) {
        const btn = evt.target.closest(
            ".btn-switch-chart-type, .btn-switch-date-range, .btn-switch-label-mode"
        );
        if (!btn) {
            return false;
        }
        evt.preventDefault();
        const tile = btn.closest(".grid-stack-item, .widget-chart-card");
        const relId = btn.dataset.relationId;
        if (!tile || !relId) {
            return true;
        }
        if (btn.dataset.chartType) {
            switchChartType(tile, relId, btn.dataset.chartType);
        } else if (btn.dataset.range) {
            switchDateRange(tile, relId, btn.dataset.range);
        } else if (btn.dataset.labelMode) {
            switchLabelMode(tile, relId, btn.dataset.labelMode);
        }
        return true;
    }

    function handleTileActionClick(evt) {
        const refreshBtn = evt.target.closest(".btn-refresh-chart-widget");
        if (refreshBtn) {
            evt.preventDefault();
            const tile = refreshBtn.closest(".grid-stack-item");
            if (refreshBtn.dataset.relationId && tile) {
                refreshChartData(refreshBtn.dataset.relationId, tile);
            }
            return;
        }

        if (handleChartSwitchAction(evt)) {
            return;
        }

        handleWidgetManagementAction(evt);
    }

    /** Attaches event delegation for widget tile actions and window/grid resizing. */
    function attachTileEventListeners() {
        document.addEventListener("click", handleTileActionClick);

        const toggleDropdownZIndex = (evt, isOpen) => {
            const tile = evt.target.closest(".grid-stack-item");
            if (tile) {
                tile.classList.toggle("widget-dropdown-open", isOpen);
                tile.style.zIndex = isOpen ? "1050" : "";
            }
        };
        document.addEventListener("show.bs.dropdown", (e) => toggleDropdownZIndex(e, true));
        document.addEventListener("hidden.bs.dropdown", (e) => toggleDropdownZIndex(e, false));

        document.addEventListener("gridstack:resizestop", (evt) => {
            const item = evt.target;
            if (item) {
                const el = item.querySelector(".ammonly-chart-container, .ammonly-chart-canvas");
                if (el && root.AmmonlyChartWidgetEngine?.activeCharts.has(el.id)) {
                    root.AmmonlyChartWidgetEngine.activeCharts.get(el.id).resize();
                }
            }
        });
    }

    root.AmmonlyChartWidgetActions = {
        refreshChartData, switchChartType, switchDateRange, switchLabelMode,
        resetSingleWidgetTile, hideWidgetTile, deleteWidgetTile, attachTileEventListeners,
        getDevicePreference, saveDevicePreference, applyDevicePreferences, RANGE_LABELS,
    };
})(globalThis);
