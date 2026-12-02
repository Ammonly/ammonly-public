/**
 * Ammonly Grid Widget Builder Wizard.
 * Client-side wizard coordinating adding interactive charts, mini-lists, and maps to Gridstack layouts.
 * Connects to the widget management REST API endpoints with full live preview support.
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
        const prefixed = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(url) : url;
        if (!tier) return prefixed;
        return `${prefixed}${prefixed.includes("?") ? "&" : "?"}tier=${encodeURIComponent(tier)}`;
    }
    const getCsrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";

    function getPageModuleName() {
        const modal = document.getElementById("modal-add-widget");
        if (modal?.dataset?.targetModule) return modal.dataset.targetModule;
        return document.querySelector(".engine-module-section")?.dataset?.moduleName || "dashboard";
    }

    function closeModal() {
        const modalEl = document.getElementById("modal-add-widget");
        if (modalEl && root.bootstrap?.Modal) root.bootstrap.Modal.getInstance(modalEl)?.hide();
    }

    /**
     * Inserts new tile HTML into the Gridstack container.
     * @param {string} tileHtml Rendered HTML of the tile.
     * @param {number} width Grid width.
     * @param {number} height Grid height.
     * @param {number|null} [relationId=null] Relation ID.
     */
    function insertTileIntoGrid(tileHtml, width, height, relationId = null) {
        const targetMod = getPageModuleName();
        const gridContainer = document.getElementById(`gridstack-${targetMod}`) ||
            document.querySelector(".grid-stack");
        if (!gridContainer) {
            globalThis.location.reload();
            return;
        }

        const emptyBanner = gridContainer.querySelector(".gridstack-placeholder-banner") ||
            document.getElementById(`gridstack-empty-${targetMod}`);
        if (emptyBanner) {
            emptyBanner.remove();
        }

        const isMobile = (globalThis.innerWidth || 1200) < 768;
        const tileW = isMobile ? 12 : width;
        const widgetEl = document.createElement("div");
        widgetEl.className = "grid-stack-item";
        if (relationId) {
            widgetEl.setAttribute("gs-id", String(relationId));
        }
        widgetEl.setAttribute("gs-w", String(tileW));
        widgetEl.setAttribute("gs-h", String(height));
        if (isMobile) {
            widgetEl.setAttribute("gs-no-move", "true");
            widgetEl.setAttribute("gs-no-resize", "true");
        }

        const contentEl = document.createElement("div");
        contentEl.className = "grid-stack-item-content h-100 overflow-hidden d-flex flex-column";
        if (relationId) {
            contentEl.id = `widget-tile-content-${relationId}`;
        }
        contentEl.innerHTML = tileHtml.trim();
        widgetEl.appendChild(contentEl);

        const gs = root.AmmonlyWidgetManager?.getGridStack(targetMod) || gridContainer.gridstack;
        if (gs && typeof gs.addWidget === "function") {
            gs.addWidget(widgetEl, { w: tileW, h: height, autoPosition: true });
        } else {
            gridContainer.appendChild(widgetEl);
        }

        if (root.AmmonlyChartWidgetEngine) {
            globalThis.requestAnimationFrame(() => {
                root.AmmonlyChartWidgetEngine.initAllCharts(widgetEl);
            });
        }
        if (root.AmmonlyMapWidgetEngine) {
            globalThis.requestAnimationFrame(() => {
                root.AmmonlyMapWidgetEngine.initAllMaps(widgetEl);
            });
        }
    }

    function resolveActiveTabId() {
        const modal = document.getElementById("modal-add-widget");
        if (modal?.dataset?.tabId) {
            const parsed = Number.parseInt(modal.dataset.tabId, 10);
            return !Number.isNaN(parsed) && parsed > 0 ? parsed : null;
        }
        const activeLink = document.querySelector(
            "#unified-dashboard-tabs .engine-filter-tab-link.active[data-tab-id], "
            + "[id^='unified-grid-tabs-'] .engine-filter-tab-link.active[data-tab-id]"
        );
        const raw = activeLink?.dataset?.tabId || "";
        const parsed = raw ? Number.parseInt(raw, 10) : Number.NaN;
        return !Number.isNaN(parsed) && parsed > 0 ? parsed : null;
    }

    function notifyWidgetBuilder(type, message) {
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, message);
    }

    function validateAndBuildPayload(config, tileWidth, tileHeight) {
        const tabId = resolveActiveTabId();
        if (config.widget_type === "catalog_widget") {
            if (!config.catalog_widget_id) {
                notifyWidgetBuilder("warning", __t("Please select a widget from the system catalog."));
                return null;
            }
            return {
                target_module: getPageModuleName(), widget_type: "catalog_widget", tab_id: tabId,
                catalog_widget_id: config.catalog_widget_id, title: config.title || "",
                tile_width: tileWidth, tile_height: tileHeight, widget_params: {},
            };
        }
        if (!config.title) {
            notifyWidgetBuilder("warning", __t("Please enter a widget title."));
            const titleInput = document.getElementById("widget-input-title");
            titleInput?.focus();
            titleInput?.scrollIntoView({ behavior: "smooth", block: "center" });
            return null;
        }
        if (!config.source_module) {
            notifyWidgetBuilder("warning", __t("Please select a source module."));
            return null;
        }
        if (config.widget_type === "custom_chart" && !config.group_by_field) {
            notifyWidgetBuilder("warning", __t("Please select a grouping field (X-Axis) for the chart."));
            return null;
        }
        if (config.widget_type === "custom_map" && !config.geo_source) {
            notifyWidgetBuilder("warning", __t("Please select a location source for the map."));
            return null;
        }
        return {
            target_module: getPageModuleName(), widget_type: config.widget_type, tab_id: tabId, title: config.title,
            tile_width: tileWidth, tile_height: tileHeight, widget_params: config,
        };
    }

    function setWidgetSaveButtonBusy(saveBtn, isBusy) {
        if (!saveBtn) return;
        saveBtn.disabled = isBusy;
        if (!isBusy) {
            saveBtn.innerHTML = '<i class="bi bi-plus-lg me-1"></i> ' + __t("Add widget to grid");
            return;
        }
        const savingLabel = globalThis.__t ? globalThis.__t("common.saving", "Saving...") : "Saving...";
        saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ';
        saveBtn.appendChild(document.createTextNode(savingLabel));
    }

    /** Submits the widget creation request to the API and adds tile to Gridstack. */
    async function submitAddWidget() {
        const saveBtn = document.getElementById("btn-widget-save-and-add");
        const config = root.AmmonlyWidgetBuilderPreview?.collectFormConfig();
        if (!config) return;

        const widthSelect = document.getElementById("widget-select-width");
        const heightSelect = document.getElementById("widget-select-height");
        const tileWidth = widthSelect ? Number.parseInt(widthSelect.value, 10) : 4;
        const tileHeight = heightSelect ? Number.parseInt(heightSelect.value, 10) : 4;

        const payload = validateAndBuildPayload(config, tileWidth, tileHeight);
        if (!payload) return;

        setWidgetSaveButtonBusy(saveBtn, true);
        try {
            const response = await fetch(withTierParam("/api/v1/engine/widgets/create"), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    Accept: "application/json",
                },
                body: JSON.stringify(payload),
            });

            if (!response.ok) {
                const errJson = await response.json().catch(() => ({}));
                throw new Error(errJson.message || `HTTP ${response.status}`);
            }

            const json = await response.json();
            const targetMod = getPageModuleName();
            closeModal();
            const targetGridEl = document.getElementById(`gridstack-${targetMod}`);
            if (targetGridEl && typeof root.AmmonlyWidgetManager?.loadGridWidgets === "function") {
                await root.AmmonlyWidgetManager.loadGridWidgets(targetMod);
                notifyWidgetBuilder("success", __t("Widget added to grid."));
            } else if (targetGridEl && json?.data?.tile_html) {
                insertTileIntoGrid(json.data.tile_html, tileWidth, tileHeight, json?.data?.relation_id);
                notifyWidgetBuilder("success", __t("Widget added to grid."));
            } else {
                notifyWidgetBuilder("success", __t("Widget added to dashboard."));
            }
        } catch (err) {
            console.error("[WidgetBuilder] Failed to create widget:", err);
            notifyWidgetBuilder("danger", `${__t("Error while adding widget:")} ${err.message}`);
        } finally {
            setWidgetSaveButtonBusy(saveBtn, false);
        }
    }

    function handleModalShow(event, modalEl) {
        const button = event.relatedTarget;
        const prefillTarget = (modalEl.dataset.prefillTargetModule || "").trim();
        const prefillSource = (modalEl.dataset.prefillSourceModule || "").trim();
        delete modalEl.dataset.prefillTargetModule;
        delete modalEl.dataset.prefillSourceModule;

        const rawMod = prefillTarget || button?.dataset?.module || getPageModuleName();
        const targetMod = /^tab_\d+$/.test(rawMod) ? "dashboard" : rawMod;
        modalEl.dataset.targetModule = targetMod;
        modalEl.dataset.tabId = button?.dataset?.tabId || "";
        const sourceSelect = document.getElementById("widget-select-source-module");
        if (sourceSelect) {
            const lockToTarget = targetMod !== "dashboard";
            root.AmmonlyWidgetBuilderFields?.loadAvailableSources(
                sourceSelect, prefillSource || targetMod, lockToTarget
            );
        }

        const typeRadio = document.querySelector('input[name="widget_type_choice"]:checked');
        const activeType = typeRadio?.value || "catalog_widget";
        const uiSync = root.AmmonlyWidgetBuilderUiSync;
        uiSync?.handleWidgetTypeChoiceChange(activeType);
        uiSync?.updateChartTypeDependentUI();
        uiSync?.updateMetricDependentUI();
        uiSync?.updateTimeRangeDependentUI();
        const compModeSelect = document.getElementById("widget-select-comparison-mode");
        uiSync?.onComparisonModeChanged(compModeSelect ? compModeSelect.value : "none");
    }

    function attachFieldChangeListeners(modalEl) {
        const uiSync = root.AmmonlyWidgetBuilderUiSync;
        const preview = root.AmmonlyWidgetBuilderPreview;

        document.querySelectorAll('input[name="widget_type_choice"]').forEach((r) => {
            r.addEventListener("change", (e) => uiSync?.handleWidgetTypeChoiceChange(e.target.value));
        });

        document.getElementById("widget-select-source-module")?.addEventListener("change", (e) => {
            root.AmmonlyWidgetBuilderFields?.onSourceModuleChanged(e.target.value);
        });

        document.getElementById("widget-select-chart-type")?.addEventListener("change", () => {
            uiSync?.updateChartTypeDependentUI();
            preview?.triggerLivePreview();
        });

        document.getElementById("widget-select-metric-type")?.addEventListener("change", () => {
            uiSync?.updateMetricDependentUI();
            preview?.triggerLivePreview();
        });

        document.getElementById("widget-select-time-range")?.addEventListener("change", () => {
            uiSync?.updateTimeRangeDependentUI();
            preview?.triggerLivePreview();
        });

        modalEl.addEventListener("change", (e) => {
            if (e.target.closest("form") && !e.target.classList.contains("form-control")) {
                preview?.triggerLivePreview();
            }
        });

        document.getElementById("widget-select-group-field")?.addEventListener("change", () => {
            uiSync?.updateGroupFieldDependentUI();
            preview?.triggerLivePreview();
        });

        const compModeSelect = document.getElementById("widget-select-comparison-mode");
        compModeSelect?.addEventListener("change", (e) => {
            uiSync?.onComparisonModeChanged(e.target.value);
            preview?.triggerLivePreview();
        });

        document.getElementById("widget-select-split-field")?.addEventListener("change", () => {
            uiSync?.onComparisonModeChanged(compModeSelect ? compModeSelect.value : "none");
            preview?.triggerLivePreview();
        });

        document.getElementById("btn-widget-refresh-preview")?.addEventListener("click", () => {
            preview?.executeLivePreview();
        });
    }

    function selectCatalogCardById(item, widgetId) {
        if (!item) return;
        const card = item.querySelector(".widget-catalog-card");
        const catalogWidgets = root.AmmonlyWidgetBuilderCatalog?.getCurrentCatalogWidgets() || [];
        const w = catalogWidgets.find((x) => String(x.id) === String(widgetId));
        if (w) root.AmmonlyWidgetBuilderCatalog?.selectCatalogWidget(card, w);
    }

    function attachDelegationListeners() {
        const catalogContainer = document.getElementById("widget-catalog-cards-container");
        if (catalogContainer) {
            catalogContainer.addEventListener("change", (evt) => {
                const radio = evt.target.closest(".widget-catalog-radio");
                if (radio?.checked) selectCatalogCardById(radio.closest(".widget-catalog-select-item"), radio.value);
            });
            catalogContainer.addEventListener("click", (evt) => {
                const item = evt.target.closest(".widget-catalog-select-item");
                if (item) selectCatalogCardById(item, item.dataset.widgetId);
            });
        }

        const hiddenContainer = document.getElementById("widget-hidden-cards-container");
        hiddenContainer?.addEventListener("click", (evt) => {
            const btn = evt.target.closest(".btn-restore-hidden-widget");
            const relationId = btn ? Number.parseInt(btn.dataset.relationId, 10) : Number.NaN;
            if (!Number.isNaN(relationId)) {
                root.AmmonlyWidgetBuilderCatalog?.restoreHiddenWidget(relationId, btn, getPageModuleName());
            }
        });
    }

    /** Initializes UI event listeners for the wizard form. */
    function initFormEvents() {
        const modalEl = document.getElementById("modal-add-widget");
        if (!modalEl) {
            return;
        }

        modalEl.addEventListener("show.bs.modal", (event) => handleModalShow(event, modalEl));
        attachFieldChangeListeners(modalEl);
        attachDelegationListeners();

        modalEl.addEventListener("hide.bs.modal", () => {
            if (document.activeElement && modalEl.contains(document.activeElement)) {
                document.activeElement.blur();
            }
        });
        modalEl.addEventListener("hidden.bs.modal", () => {
            const hiddenFiltersInput = document.getElementById("widget-input-column-filters-json");
            if (hiddenFiltersInput) hiddenFiltersInput.value = "";
        });

        document.getElementById("btn-widget-save-and-add")?.addEventListener("click", submitAddWidget);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initFormEvents);
    } else {
        initFormEvents();
    }

    root.AmmonlyGridWidgetBuilder = Object.freeze({
        initFormEvents,
        executeLivePreview: () => root.AmmonlyWidgetBuilderPreview?.executeLivePreview(),
        submitAddWidget,
        getPageModuleName,
        closeModal,
        insertTileIntoGrid,
    });
})(globalThis);
