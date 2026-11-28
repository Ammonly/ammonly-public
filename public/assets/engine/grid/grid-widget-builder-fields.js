/**
 * Ammonly Grid Widget Builder - Fields & Filters Metadata Loader.
 *
 * Fetches available source modules, module fields, picklist options, and custom filters
 * for configuring charts, lists, and geographic map widgets.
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
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#39;");
    let cachedFieldsData = null;

    /**
     * Loads list of available source modules into the select element.
     *
     * @param {HTMLSelectElement} selectEl Select element to populate.
     * @param {string} preselectedModule Module to select by default.
     */
    async function loadAvailableSources(selectEl, preselectedModule) {
        try {
            const response = await fetch(withTierParam("/api/v1/engine/widgets/available-sources"), {
                headers: { Accept: "application/json" },
            });
            if (!response.ok) {
                return;
            }

            const json = await response.json();
            if (!json.status || !Array.isArray(json.data.sources)) {
                return;
            }

            selectEl.innerHTML = '<option value="">' + __t("-- Select source module --") + '</option>';
            json.data.sources.forEach((src) => {
                const opt = document.createElement("option");
                opt.value = src.name;
                opt.textContent = src.label;
                if (src.name === preselectedModule) {
                    opt.selected = true;
                }
                selectEl.appendChild(opt);
            });

            const isLocked = Boolean(preselectedModule && preselectedModule !== "dashboard");
            if (isLocked) {
                if (preselectedModule && !Array.from(selectEl.options).some((o) => o.value === preselectedModule)) {
                    const fallbackOpt = document.createElement("option");
                    fallbackOpt.value = preselectedModule;
                    fallbackOpt.textContent = preselectedModule;
                    fallbackOpt.selected = true;
                    selectEl.appendChild(fallbackOpt);
                }
                selectEl.value = preselectedModule;
                selectEl.disabled = true;
                selectEl.setAttribute("aria-readonly", "true");
                selectEl.classList.add("bg-body-secondary");
            } else {
                selectEl.disabled = false;
                selectEl.removeAttribute("aria-readonly");
                selectEl.classList.remove("bg-body-secondary");
            }

            const lockedHint = document.getElementById("widget-source-module-locked-hint");
            if (lockedHint) {
                lockedHint.classList.toggle("d-none", !isLocked);
            }

            if (selectEl.value) {
                onSourceModuleChanged(selectEl.value);
            }
        } catch (err) {
            console.error("[WidgetBuilderFields] Failed to load available sources:", err);
        }
    }

    /**
     * Handles source module change: loads available fields and filters for configuration.
     *
     * @param {string} moduleName Selected source module name.
     */
    async function onSourceModuleChanged(moduleName) {
        const uiSync = root.AmmonlyWidgetBuilderUiSync;
        const dependentFields = document.getElementById("widget-module-dependent-fields");
        const placeholder = document.getElementById("widget-no-module-placeholder");
        const previewSection = document.getElementById("widget-builder-preview-section");

        if (!moduleName) {
            uiSync?.setNoModuleState(dependentFields, placeholder, previewSection);
            cachedFieldsData = null;
            return;
        }

        try {
            const url = withTierParam(
                `/api/v1/engine/widgets/fields-and-filters?module=${encodeURIComponent(moduleName)}`
            );
            const response = await fetch(url, { headers: { Accept: "application/json" } });
            if (!response.ok) {
                return;
            }

            const json = await response.json();
            if (!json.status || !json.data) {
                return;
            }

            populateFieldsAndFilters(json.data);

            placeholder?.classList.add("d-none");
            dependentFields?.classList.remove("d-none");
            previewSection?.classList.remove("d-none");

            uiSync?.initDefaultWidgetTitle(moduleName);
            uiSync?.updateChartTypeDependentUI();
            uiSync?.updateMetricDependentUI();
            uiSync?.updateTimeRangeDependentUI();
            uiSync?.updateGroupFieldDependentUI();

            const compModeSelect = document.getElementById("widget-select-comparison-mode");
            uiSync?.onComparisonModeChanged(compModeSelect ? compModeSelect.value : "none");
            root.AmmonlyWidgetBuilderPreview?.triggerLivePreview();
        } catch (err) {
            console.error("[WidgetBuilderFields] Failed to load fields and filters:", err);
        }
    }

    function populateFilterSelect(filterSelect, filters) {
        if (!filterSelect) {
            return;
        }
        filterSelect.innerHTML = '<option value="">' + __t("All records (unfiltered)") + '</option>';
        for (const f of (filters || [])) {
            const opt = document.createElement("option");
            opt.value = f.id;
            opt.textContent = f.label;
            filterSelect.appendChild(opt);
        }
    }

    function appendGroupingFieldOptions(selectEl, data, selectFirstCategorical) {
        (data.categorical_fields || []).forEach((f, idx) => {
            const opt = document.createElement("option");
            const k = f.key || f.name;
            opt.value = k;
            opt.textContent = `${f.label} [${k}]`;
            if (selectFirstCategorical && idx === 0) {
                opt.selected = true;
            }
            selectEl.appendChild(opt);
        });
        for (const f of (data.date_fields || [])) {
            const opt = document.createElement("option");
            const k = f.key || f.name;
            opt.value = k;
            opt.textContent = `${f.label} (${__t("Date")}) [${k}]`;
            selectEl.appendChild(opt);
        }
    }

    function populateGroupingSelects(groupSelect, splitSelect, data) {
        if (groupSelect) {
            groupSelect.innerHTML = "";
            appendGroupingFieldOptions(groupSelect, data, true);
        }
        if (splitSelect) {
            splitSelect.innerHTML = '<option value="">' + __t("-- Select series field --") + '</option>';
            appendGroupingFieldOptions(splitSelect, data, false);
        }
    }

    function buildDistinctEligibleFields(data) {
        const seen = new Set();
        const combined = [{ key: "id", label: "ID" }]
            .concat(data?.categorical_fields || [])
            .concat(data?.numeric_fields || []);
        return combined.filter((f) => {
            const k = String(f.key || f.name || "");
            if (!k || k.startsWith("rel:") || seen.has(k)) {
                return false;
            }
            seen.add(k);
            return true;
        });
    }

    function syncMetricFieldOptions(metricType) {
        const metricFieldSelect = document.getElementById("widget-select-metric-field");
        if (!metricFieldSelect || !cachedFieldsData) {
            return;
        }
        const prevVal = metricFieldSelect.value;
        const candidates = metricType === "count_distinct"
            ? buildDistinctEligibleFields(cachedFieldsData)
            : (cachedFieldsData.numeric_fields || []);
        metricFieldSelect.innerHTML = "";
        candidates.forEach((f, idx) => {
            const opt = document.createElement("option");
            const k = f.key || f.name;
            opt.value = k;
            opt.textContent = `${f.label} [${k}]`;
            if (prevVal ? k === prevVal : idx === 0) {
                opt.selected = true;
            }
            metricFieldSelect.appendChild(opt);
        });
    }

    function populateMetricAndDateSelects(metricFieldSelect, dateSelect, data) {
        if (metricFieldSelect) {
            const metricType = document.getElementById("widget-select-metric-type")?.value || "count";
            syncMetricFieldOptions(metricType);
        }

        if (dateSelect) {
            dateSelect.innerHTML = "";
            (data.date_fields || []).forEach((f, idx) => {
                const opt = document.createElement("option");
                const k = f.key || f.name;
                opt.value = k;
                opt.textContent = `${f.label} [${k}]`;
                if (idx === 0) {
                    opt.selected = true;
                }
                dateSelect.appendChild(opt);
            });
        }
    }

    function populateCombineFilterCheckboxes(combineContainer, filters) {
        if (!combineContainer) {
            return;
        }
        combineContainer.innerHTML = "";
        const filterList = filters || [];
        if (filterList.length === 0) {
            combineContainer.innerHTML = '<span class="text-muted small">' + __t("No filters in this module.") +
                '</span>';
            return;
        }
        for (const f of filterList) {
            const wrap = document.createElement("label");
            wrap.className = "form-check form-check-inline m-0";
            wrap.innerHTML = `
                <input type="checkbox" class="form-check-input check-combine-filter" value="${escapeHtml(f.id)}">
                <span class="form-check-label small">${escapeHtml(f.label)}</span>
            `;
            wrap.querySelector("input")?.addEventListener("change", () => {
                root.AmmonlyWidgetBuilderPreview?.triggerLivePreview();
            });
            combineContainer.appendChild(wrap);
        }
    }

    function populateListColumns(columnsContainer, data) {
        if (!columnsContainer) {
            return;
        }
        columnsContainer.innerHTML = "";
        const allFields = (data.categorical_fields || []).concat(data.numeric_fields || []);
        allFields.forEach((f, idx) => {
            const col = document.createElement("div");
            const k = f.key || f.name;
            col.className = "col-6 col-md-4";
            col.innerHTML = `
                <label class="form-check m-0">
                    <input type="checkbox"
                           class="form-check-input check-list-column"
                           value="${escapeHtml(k)}"
                           ${idx < 4 ? "checked" : ""}>
                    <span class="form-check-label small text-truncate" title="${escapeHtml(f.label)}">
                        ${escapeHtml(f.label)}
                    </span>
                </label>
            `;
            columnsContainer.appendChild(col);
        });
    }

    function populateGeoSourceDropdown(geoSourceSelect, geoSourceHint, geoSources) {
        geoSourceSelect.innerHTML = "";
        if (geoSources.length === 0) {
            geoSourceSelect.innerHTML = '<option value="">' + __t("-- No geo sources in this module --") + '</option>';
            if (geoSourceHint) {
                geoSourceHint.textContent =
                    __t("Neither this module nor its related modules have GPS coordinates.");
                geoSourceHint.classList.add("text-danger");
            }
            return;
        }
        geoSources.forEach((gs, idx) => {
            const opt = document.createElement("option");
            opt.value = gs.key;
            opt.textContent = gs.label;
            if (idx === 0) {
                opt.selected = true;
            }
            geoSourceSelect.appendChild(opt);
        });
        if (geoSourceHint) {
            geoSourceHint.textContent = __t("Supports modules with an address and related modules.");
            geoSourceHint.classList.remove("text-danger");
        }
    }

    function populateGeoSelects(data) {
        const geoSourceSelect = document.getElementById("widget-select-geo-source");
        const geoSourceHint = document.getElementById("widget-geo-source-hint");
        const mapTitleSelect = document.getElementById("widget-select-map-title-field");

        if (geoSourceSelect) {
            populateGeoSourceDropdown(geoSourceSelect, geoSourceHint, data.geo_sources || []);
        }

        if (mapTitleSelect) {
            mapTitleSelect.innerHTML = '<option value="">' + __t("-- Default record name field --") + '</option>';
            for (const f of (data.categorical_fields || [])) {
                const opt = document.createElement("option");
                const k = f.key || f.name;
                opt.value = k;
                opt.textContent = `${f.label} [${k}]`;
                mapTitleSelect.appendChild(opt);
            }
        }
    }

    /**
     * Populates form select elements with fields and filters metadata.
     *
     * @param {object} data Fields and filters data object.
     */
    function populateFieldsAndFilters(data) {
        cachedFieldsData = data;
        populateFilterSelect(document.getElementById("widget-select-filter"), data.filters);
        populateGroupingSelects(
            document.getElementById("widget-select-group-field"),
            document.getElementById("widget-select-split-field"),
            data
        );
        populateMetricAndDateSelects(
            document.getElementById("widget-select-metric-field"),
            document.getElementById("widget-select-date-field"),
            data
        );
        populateCombineFilterCheckboxes(
            document.getElementById("widget-combine-filters-container"),
            data.filters
        );
        populateListColumns(document.getElementById("widget-list-columns-container"), data);
        populateGeoSelects(data);
        root.AmmonlyWidgetBuilderUiSync?.updateGroupFieldDependentUI();
    }

    root.AmmonlyWidgetBuilderFields = Object.freeze({
        loadAvailableSources,
        onSourceModuleChanged,
        populateFieldsAndFilters,
        syncMetricFieldOptions,
        getCachedFieldsData: () => cachedFieldsData,
    });
})(globalThis);
