/**
 * Ammonly Grid Widget Builder - UI State & Visibility Synchronizer.
 *
 * Manages visibility toggles and conditional styling across the builder form:
 * chart type dependencies, 1D vs 2D comparisons, metric selections, and date intervals.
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
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#39;");
    /**
     * Updates dependent UI elements based on the currently chosen chart type.
     */
    function updateChartTypeDependentUI() {
        const chartTypeSelect = document.getElementById("widget-select-chart-type");
        const chartType = chartTypeSelect ? chartTypeSelect.value : "bar";
        const isProportional = ["pie", "doughnut", "polar_area"].includes(chartType);

        const seriesComparisonCard = document.getElementById("widget-chart-series-comparison-card");
        if (seriesComparisonCard) {
            seriesComparisonCard.classList.toggle("d-none", isProportional);
        }

        const groupLabel = document.querySelector('label[for="widget-select-group-field"]');
        if (groupLabel) {
            groupLabel.textContent = isProportional
                ? __t("Category / slice field")
                : __t("Group by field (X-Axis)");
        }
    }

    /**
     * Updates metric field visibility based on metric aggregation type.
     */
    function updateMetricDependentUI() {
        const metricTypeSelect = document.getElementById("widget-select-metric-type");
        const metricFieldCol = document.getElementById("widget-metric-field-col");
        if (metricTypeSelect && metricFieldCol) {
            const mType = metricTypeSelect.value;
            const needsField = mType !== "count";
            metricFieldCol.classList.toggle("d-none", !needsField);
            const labelEl = document.getElementById("widget-metric-field-label");
            if (labelEl) {
                labelEl.textContent = mType === "count_distinct"
                    ? __t("Field for unique values (COUNT DISTINCT)")
                    : __t("Numeric / currency value field");
            }
            if (needsField) {
                root.AmmonlyWidgetBuilderFields?.syncMetricFieldOptions?.(mType);
            }
        }
    }

    /**
     * Updates date field visibility based on time range selection.
     */
    function updateTimeRangeDependentUI() {
        const timeRangeSelect = document.getElementById("widget-select-time-range");
        const dateFieldRow = document.getElementById("widget-date-field-row");
        if (timeRangeSelect && dateFieldRow) {
            const needsDateField = timeRangeSelect.value !== "all";
            dateFieldRow.classList.toggle("d-none", !needsDateField);
        }
    }

    /**
     * Sets state when no source module is selected.
     */
    function setNoModuleState(dependentFields, placeholder, previewSection) {
        if (dependentFields) {
            dependentFields.classList.add("d-none");
        }
        if (placeholder) {
            placeholder.classList.remove("d-none");
        }
        if (previewSection) {
            previewSection.classList.add("d-none");
        }
    }

    /**
     * Sets default title from selected module label.
     *
     * @param {string} moduleName Selected module name.
     */
    function initDefaultWidgetTitle(moduleName) {
        const titleInput = document.getElementById("widget-input-title");
        const sourceSelect = document.getElementById("widget-select-source-module");
        if (titleInput && !titleInput.value.trim() && sourceSelect) {
            const modLabel = sourceSelect.options[sourceSelect.selectedIndex]?.textContent || moduleName;
            const selectedType = document.querySelector('input[name="widget_type_choice"]:checked')?.value || "";
            const suffixMap = { custom_list: "List", custom_kpi: "KPI", custom_map: "Map" };
            const suffix = __t(suffixMap[selectedType] || "Chart");
            titleInput.value = `${modLabel.trim()} - ${suffix}`;
        }
    }

    /**
     * Updates dependent UI elements when the primary group-by field changes.
     */
    function updateGroupFieldDependentUI() {
        const cachedData = root.AmmonlyWidgetBuilderFields?.getCachedFieldsData();
        if (!cachedData) {
            return;
        }

        const groupSelect = document.getElementById("widget-select-group-field");
        const selectedKey = groupSelect?.value || "";

        const allFields = (cachedData.categorical_fields || []).concat(
            cachedData.date_fields || []
        );
        const foundField = allFields.find((f) => (f.key || f.name) === selectedKey);

        const dateIntervalCol = document.getElementById("widget-group-date-interval-col");
        const isDate = (cachedData.date_fields || []).some((f) => (f.key || f.name) === selectedKey);
        if (dateIntervalCol) {
            dateIntervalCol.classList.toggle("d-none", !isDate);
        }

        renderPicklistOptions(foundField);
    }

    /**
     * Renders picklist options checkboxes for filtering.
     *
     * @param {object} foundField Field metadata descriptor.
     */
    function renderPicklistOptions(foundField) {
        const picklistWrap = document.getElementById("widget-picklist-values-wrapper");
        const picklistContainer = document.getElementById("widget-picklist-values-container");
        if (!picklistWrap || !picklistContainer) {
            return;
        }

        const options = foundField?.options;
        let entries = [];
        if (options && Array.isArray(options)) {
            entries = options.map((item) => {
                if (item && typeof item === "object") {
                    return [item.value ?? item.id ?? "", item.label ?? item.name ?? item.value ?? ""];
                }
                return [item, item];
            });
        } else if (options && typeof options === "object") {
            entries = Object.entries(options);
        }

        if (entries.length > 0) {
            clearDomNode(picklistContainer);
            entries.forEach(([optVal, optLabel]) => {
                const labelWrap = document.createElement("label");
                labelWrap.className = "form-check form-check-inline m-0";
                labelWrap.innerHTML = `
                    <input type="checkbox" class="form-check-input check-picklist-val"
                           value="${escapeHtml(optVal)}" checked>
                    <span class="form-check-label small">${escapeHtml(optLabel || optVal)}</span>
                `;
                labelWrap.querySelector("input")?.addEventListener("change", () => {
                    root.AmmonlyWidgetBuilderPreview?.triggerLivePreview();
                });
                picklistContainer.appendChild(labelWrap);
            });
            picklistWrap.classList.remove("d-none");
        } else {
            picklistWrap.classList.add("d-none");
            clearDomNode(picklistContainer);
        }
    }

    /**
     * Updates UI when comparison mode changes (sub-group vs multi-filter vs none).
     *
     * @param {string} mode Comparison mode string.
     */
    function onComparisonModeChanged(mode) {
        const splitCol = document.getElementById("widget-split-field-col");
        const layoutCol = document.getElementById("widget-split-layout-col");
        const splitDateRow = document.getElementById("widget-split-date-interval-row");
        const multiFilterContainer = document.getElementById("widget-multi-filter-container");

        const isSubGroup = (mode === "sub_group");
        const isMultiFilter = (mode === "multi_filter");

        if (splitCol) {
            splitCol.classList.toggle("d-none", !isSubGroup);
        }
        if (layoutCol) {
            layoutCol.classList.toggle("d-none", !isSubGroup);
        }
        if (multiFilterContainer) {
            multiFilterContainer.classList.toggle("d-none", !isMultiFilter);
        }

        if (splitDateRow) {
            const splitVal = document.getElementById("widget-select-split-field")?.value;
            const cachedData = root.AmmonlyWidgetBuilderFields?.getCachedFieldsData();
            const isSplitDate = cachedData?.date_fields?.some((f) => (f.key || f.name) === splitVal);
            splitDateRow.classList.toggle("d-none", !(isSubGroup && isSplitDate));
        }
    }

    /**
     * Updates visible form sections when widget type choice changes.
     *
     * @param {string} type Selected widget type.
     */
    function syncCustomTypePanels(type, hasSource) {
        const isKpi = type === "custom_kpi";
        const isChart = type === "custom_chart";
        document.getElementById("widget-section-chart-config")?.classList.toggle("d-none", !(isChart || isKpi));
        document.getElementById("widget-chart-series-comparison-card")?.classList.toggle("d-none", isKpi);
        document.getElementById("widget-palette-col")?.classList.toggle("d-none", isKpi);
        document.getElementById("widget-kpi-extra-row")?.classList.toggle("d-none", !isKpi);
        document.getElementById("widget-select-chart-type")?.closest(".col-12, .col-md-4")
            ?.classList.toggle("d-none", isKpi);
        document.getElementById("widget-select-group-field")?.closest(".col-12, .col-md-4")
            ?.classList.toggle("d-none", isKpi);
        document.getElementById("widget-section-list-config")?.classList.toggle("d-none", type !== "custom_list");
        document.getElementById("widget-section-map-config")?.classList.toggle("d-none", type !== "custom_map");
        if (isKpi) {
            const wSel = document.getElementById("widget-select-width");
            const hSel = document.getElementById("widget-select-height");
            if (wSel) wSel.value = "3";
            if (hSel) hSel.value = "3";
        }
        if (hasSource) {
            if (isChart) updateChartTypeDependentUI();
            root.AmmonlyWidgetBuilderPreview?.triggerLivePreview();
        }
    }

    function handleWidgetTypeChoiceChange(type) {
        const isCatalog = type === "catalog_widget";
        const isHidden = type === "hidden_widgets";
        const hasSource = Boolean(document.getElementById("widget-select-source-module")?.value);

        document.getElementById("widget-section-catalog-config")?.classList.toggle("d-none", !isCatalog);
        document.getElementById("widget-section-hidden-config")?.classList.toggle("d-none", !isHidden);
        document.getElementById("widget-builder-custom-fields")?.classList.toggle("d-none", isCatalog || isHidden);
        document.getElementById("widget-title-container")?.classList.toggle("d-none", isHidden);
        document.getElementById("widget-grid-size-section")?.classList.toggle("d-none", isHidden);
        document.getElementById("btn-widget-save-and-add")?.classList.toggle("d-none", isHidden);
        document.getElementById("widget-builder-preview-section")
            ?.classList.toggle("d-none", isCatalog || isHidden || !hasSource);

        const targetMod = root.AmmonlyGridWidgetBuilder?.getPageModuleName() || "dashboard";
        if (isCatalog) {
            root.AmmonlyWidgetBuilderCatalog?.loadCatalogWidgets(targetMod);
        } else if (isHidden) {
            root.AmmonlyWidgetBuilderCatalog?.loadHiddenWidgets(targetMod);
        } else {
            syncCustomTypePanels(type, hasSource);
        }
    }

    root.AmmonlyWidgetBuilderUiSync = Object.freeze({
        updateChartTypeDependentUI,
        updateMetricDependentUI,
        updateTimeRangeDependentUI,
        setNoModuleState,
        initDefaultWidgetTitle,
        updateGroupFieldDependentUI,
        onComparisonModeChanged,
        handleWidgetTypeChoiceChange,
    });
})(globalThis);
