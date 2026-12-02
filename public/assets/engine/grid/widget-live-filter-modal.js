/**
 * Ammonly Widget Live Column-Filter Configurator & List-to-Widget Bridge.
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const notify = (type, msg) => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);

    const modalState = {
        relationId: 0, gridModule: "dashboard", sourceModule: "", apiEndpoint: "", routeUrl: "",
        columns: [], filters: {}, focusedField: "", debounceTimer: null, tileElement: null,
    };

    function resolveActiveTier() {
        const m = /[?&](?:tier|level)=([^&#]+)/.exec(String(globalThis.location?.search || ""));
        const domTier = document.querySelector(".dashboard-section[data-tier], .engine-module-section[data-tier]")
            ?.dataset?.tier || "";
        return (m?.[1] ? decodeURIComponent(m[1]) : domTier).trim().toLowerCase();
    }
    const withTierParam = (u) => {
        const t = resolveActiveTier();
        if (!t) return u;
        const sep = u.includes("?") ? "&" : "?";
        return `${u}${sep}tier=${encodeURIComponent(t)}`;
    };
    const prefixAppUrl = (u) => (!u ? "" : (globalThis.AmmonlyUtils?.prefixPath?.(u) ?? u));
    function parseJsonSafe(raw, fallback = {}) {
        try { return raw ? (JSON.parse(raw) || fallback) : fallback; } catch { return fallback; }
    }

    function normalizeFilterMap(rawMap) {
        const clean = {};
        if (!rawMap || typeof rawMap !== "object") return clean;
        for (const [k, v] of Object.entries(rawMap)) {
            const val = String(v ?? "").trim();
            if (k && !k.startsWith("_") && val !== "") clean[k] = val;
        }
        return clean;
    }

    function buildFullListUrl() {
        const base = modalState.routeUrl || `/${modalState.sourceModule.replaceAll("_", "-")}`;
        const params = new URLSearchParams();
        for (const [col, val] of Object.entries(modalState.filters)) {
            if (val.trim() !== "") params.set(`filter[${col}]`, val.trim());
        }
        const qs = params.toString();
        return prefixAppUrl(qs ? `${base}?${qs}` : base);
    }

    function syncOpenFullListLink() {
        const link = document.getElementById("btn-widget-live-open-full-list");
        if (!link) return;
        const url = buildFullListUrl();
        link.classList.toggle("d-none", !url);
        link.setAttribute("href", url || "#");
    }

    function createFilterControl(col) {
        const currentVal = modalState.filters[col.key] || "";
        const opts = col.options && typeof col.options === "object" ? Object.entries(col.options) : [];
        if (opts.length > 0 && opts.length <= 40) {
            const sel = Object.assign(document.createElement("select"), {
                className: "form-select form-select-sm widget-live-col-input",
            });
            sel.dataset.field = col.key;
            sel.appendChild(Object.assign(document.createElement("option"), {
                value: "", textContent: `-- ${__t("All")} --`,
            }));
            for (const [optVal, optLabel] of opts) {
                sel.appendChild(Object.assign(document.createElement("option"), {
                    value: String(optVal), textContent: String(optLabel), selected: String(optVal) === currentVal,
                }));
            }
            return sel;
        }
        const input = Object.assign(document.createElement("input"), {
            type: "search", className: "form-control form-control-sm widget-live-col-input",
            placeholder: `${col.label || col.key}...`, value: currentVal, autocomplete: "off",
        });
        input.dataset.field = col.key;
        return input;
    }

    function renderLiveTableHeader() {
        const thead = document.getElementById("widget-live-filter-thead");
        if (!thead) return;
        const titleRow = document.createElement("tr");
        const filterRow = Object.assign(document.createElement("tr"), { className: "bg-body-tertiary" });
        for (const col of modalState.columns) {
            titleRow.appendChild(Object.assign(document.createElement("th"), {
                className: "py-2 px-2.5 small fw-semibold text-nowrap", textContent: col.label || col.key,
            }));
            const thFilter = Object.assign(document.createElement("th"), { className: "py-1.5 px-2 border-bottom-0" });
            if (col.is_filterable !== false) thFilter.appendChild(createFilterControl(col));
            filterRow.appendChild(thFilter);
        }
        thead.replaceChildren(titleRow, filterRow);
        if (modalState.columns.length > 0 && !modalState.focusedField) {
            modalState.focusedField = modalState.columns[0].key;
        }
    }

    function renderLiveTableRows(records) {
        const tbody = document.getElementById("widget-live-filter-tbody");
        if (!tbody) return;
        if (!Array.isArray(records) || records.length === 0) {
            const tr = document.createElement("tr");
            tr.appendChild(Object.assign(document.createElement("td"), {
                colSpan: Math.max(1, modalState.columns.length),
                className: "text-center text-body-secondary py-4 small",
                textContent: __t("No matching records for active column filters."),
            }));
            tbody.replaceChildren(tr);
            return;
        }
        tbody.replaceChildren(...records.map((rec) => {
            const tr = document.createElement("tr");
            for (const col of modalState.columns) {
                const rawVal = rec[col.key] ?? rec[col.column] ?? "—";
                const text = typeof rawVal === "object" && rawVal !== null
                    ? String(rawVal.label ?? rawVal.value ?? JSON.stringify(rawVal)) : String(rawVal);
                tr.appendChild(Object.assign(document.createElement("td"), {
                    className: "py-1.5 px-2.5 small text-truncate", textContent: text,
                }));
            }
            return tr;
        }));
    }

    async function fetchLiveMatchingRows() {
        syncOpenFullListLink();
        const tbody = document.getElementById("widget-live-filter-tbody");
        const badge = document.getElementById("widget-live-filter-total-badge");
        if (!tbody || !modalState.apiEndpoint) return;
        const params = new URLSearchParams({ page: "1", limit: "12", sort: "id", dir: "DESC" });
        const activeTier = resolveActiveTier();
        if (activeTier) params.set("level", activeTier);
        for (const [k, v] of Object.entries(modalState.filters)) {
            if (v.trim() !== "") params.set(`filter[${k}]`, v.trim());
        }
        try {
            const res = await fetch(`${prefixAppUrl(modalState.apiEndpoint)}?${params.toString()}`, {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const json = await res.json();
            const records = json?.data?.records || [];
            if (badge) badge.textContent = `${Number(json?.data?.total ?? records.length)} ${__t("records")}`;
            renderLiveTableRows(records);
        } catch (err) { console.warn("[WidgetLiveFilter] Failed fetching preview rows:", err); }
    }

    function hydrateLiveFilterSchema(sourceModule, data) {
        const meta = data?.module_meta || {};
        modalState.apiEndpoint = meta.api_endpoint || `/api/v1/engine/${sourceModule}`;
        modalState.routeUrl = meta.route_url || `/${sourceModule.replaceAll("_", "-")}`;
        modalState.columns = [
            ...(data?.categorical_fields || []), ...(data?.numeric_fields || []), ...(data?.date_fields || []),
        ].filter((f) => !String(f.key || "").startsWith("rel:")).slice(0, 8);
    }

    async function openWidgetLiveFilterModal(btn) {
        const modalEl = document.getElementById("modal-widget-live-filter");
        const relationId = Number.parseInt(btn?.dataset?.relationId || "0", 10);
        const sourceModule = (btn?.dataset?.sourceModule || "").trim();
        if (!modalEl || !relationId || !sourceModule) return;

        const widgetParams = parseJsonSafe(btn.dataset.widgetParams, {});
        modalState.relationId = relationId;
        modalState.tileElement = btn.closest(".grid-stack-item, .card");
        modalState.gridModule = btn.closest(".grid-stack")?.dataset?.moduleName
            || document.querySelector(".engine-module-section")?.dataset?.moduleName || "dashboard";
        modalState.sourceModule = sourceModule;
        modalState.filters = normalizeFilterMap(widgetParams.column_filters || {});
        modalState.focusedField = "";
        const modBadge = document.getElementById("widget-live-filter-module-badge");
        if (modBadge) modBadge.textContent = sourceModule;

        try {
            const metaUrl = prefixAppUrl(withTierParam(
                `/api/v1/engine/widgets/fields-and-filters?module=${encodeURIComponent(sourceModule)}`
            ));
            const res = await fetch(metaUrl, { headers: { Accept: "application/json" } });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            hydrateLiveFilterSchema(sourceModule, (await res.json())?.data || {});
            renderLiveTableHeader();
            root.bootstrap?.Modal?.getOrCreateInstance(modalEl)?.show();
            await fetchLiveMatchingRows();
        } catch (err) {
            console.error("[WidgetLiveFilter] Failed opening configurator:", err);
            notify("danger", `${__t("Failed to load module fields:")} ${err.message}`);
        }
    }

    async function applyLiveFiltersToWidget() {
        const applyBtn = document.getElementById("btn-apply-widget-live-filters");
        if (!modalState.relationId) return;
        if (applyBtn) applyBtn.disabled = true;
        try {
            const cleanFilters = normalizeFilterMap(modalState.filters);
            if (root.AmmonlyWidgetManager?.saveWidgetParams) {
                await root.AmmonlyWidgetManager.saveWidgetParams(
                    modalState.gridModule, modalState.relationId, { column_filters: cleanFilters }
                );
            }
            const cfgBtn = modalState.tileElement?.querySelector(".btn-configure-widget-filters");
            if (cfgBtn) {
                const prevParams = parseJsonSafe(cfgBtn.dataset.widgetParams, {});
                prevParams.column_filters = cleanFilters;
                cfgBtn.dataset.widgetParams = JSON.stringify(prevParams);
            }
            if (modalState.tileElement && root.AmmonlyChartWidgetActions?.refreshChartData) {
                await root.AmmonlyChartWidgetActions.refreshChartData(modalState.relationId, modalState.tileElement);
            }
            if (root.AmmonlyWidgetManager?.refreshWidget) {
                await root.AmmonlyWidgetManager.refreshWidget(modalState.gridModule, modalState.relationId, true);
            } else {
                modalState.tileElement?.querySelector(".btn-refresh-map-widget")?.click();
            }
            const modalEl = document.getElementById("modal-widget-live-filter");
            root.bootstrap?.Modal?.getInstance(modalEl)?.hide();
            notify("success", __t("Widget column filters updated."));
        } catch (err) {
            console.error("[WidgetLiveFilter] Failed saving widget filters:", err);
            notify("danger", `${__t("Failed to update widget filters:")} ${err.message}`);
        } finally { if (applyBtn) applyBtn.disabled = false; }
    }

    function handleCreateWidgetFromListClick(btn) {
        const state = root.AmmonlyGridCore?.getCurrentState?.();
        const modName = btn.dataset.module || state?.module || "";
        const cleanFilters = normalizeFilterMap(state?.filters || {});
        const hiddenInput = document.getElementById("widget-input-column-filters-json");
        if (hiddenInput) hiddenInput.value = JSON.stringify(cleanFilters);

        const modalEl = document.getElementById("modal-add-widget");
        if (!modalEl || !root.bootstrap?.Modal) return;
        modalEl.dataset.prefillTargetModule = "dashboard";
        modalEl.dataset.prefillSourceModule = modName;
        const srcSelect = document.getElementById("widget-select-source-module");
        if (srcSelect && modName) {
            if (!Array.from(srcSelect.options || []).some((o) => o.value === modName)) {
                srcSelect.appendChild(Object.assign(document.createElement("option"), {
                    value: modName, textContent: modName, selected: true,
                }));
            }
            srcSelect.value = modName;
        }
        const chartRadio = modalEl.querySelector('input[name="widget_type_choice"][value="custom_chart"]');
        if (chartRadio) {
            chartRadio.checked = true;
            chartRadio.dispatchEvent(new Event("change", { bubbles: true }));
        }
        root.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function handleSaveActiveColumnFilterClick(btn) {
        const state = root.AmmonlyGridCore?.getCurrentState?.();
        const modName = btn.dataset.module || state?.module || "";
        const cleanFilters = normalizeFilterMap(state?.filters || {});
        const modalEl = document.getElementById("modal-save-column-filter");
        if (!modalEl || !modName || Object.keys(cleanFilters).length === 0) return;

        const modInput = document.getElementById("save-column-filter-module");
        const labelInput = document.getElementById("save-column-filter-label");
        const summaryEl = document.getElementById("save-column-filter-preview-summary");
        if (modInput) modInput.value = modName;
        if (labelInput) labelInput.value = "";
        if (summaryEl) {
            summaryEl.textContent = Object.entries(cleanFilters).map(([k, v]) => `${k}: ${v}`).join(" • ");
        }
        root.bootstrap?.Modal?.getOrCreateInstance(modalEl)?.show();
        setTimeout(() => labelInput?.focus(), 150);
    }

    function buildSaveColumnFilterPayload(state) {
        return {
            modName: (document.getElementById("save-column-filter-module")?.value || state?.module || "").trim(),
            label: (document.getElementById("save-column-filter-label")?.value || "").trim(),
            isShared: Boolean(document.getElementById("save-column-filter-shared")?.checked),
            cleanFilters: normalizeFilterMap(state?.filters || {}),
            sourceFilterId: state?.filterId || null,
            sortBy: state?.sortBy || "id", sortOrder: state?.sortOrder || "DESC",
        };
    }

    async function submitSaveColumnFilterModal(formEl) {
        const p = buildSaveColumnFilterPayload(root.AmmonlyGridCore?.getCurrentState?.());
        if (!p.modName || !p.label || Object.keys(p.cleanFilters).length === 0) return;
        const submitBtn = document.getElementById("btn-submit-save-column-filter");
        if (submitBtn) submitBtn.disabled = true;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content")
            || formEl?.querySelector('input[name="_csrf"]')?.value || "";
        const url = prefixAppUrl(
            withTierParam(`/api/v1/engine/${encodeURIComponent(p.modName)}/filters/save-from-columns`)
        );
        try {
            const res = await fetch(url, {
                method: "POST", credentials: "same-origin",
                headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrf },
                body: JSON.stringify({
                    label: p.label, column_filters: p.cleanFilters, source_filter_id: p.sourceFilterId,
                    is_shared: p.isShared, sort_by: p.sortBy, sort_order: p.sortOrder,
                }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok || !json?.data?.id) throw new Error(json?.error || `HTTP ${res.status}`);
            root.bootstrap?.Modal?.getInstance(document.getElementById("modal-save-column-filter"))?.hide();
            const basePath = globalThis.location?.pathname || "/";
            root.AmmonlySafeRedirector?.safeRedirect?.(`${basePath}?filter=${encodeURIComponent(json.data.id)}`, "/");
        } catch (err) {
            notify("danger", `${__t("Failed to save filter:")} ${err.message}`);
        } finally { if (submitBtn) submitBtn.disabled = false; }
    }

    function applyTokenChip(tokenBtn) {
        const field = modalState.focusedField || modalState.columns[0]?.key || "";
        if (!field) return;
        const token = tokenBtn.dataset.token || "";
        modalState.filters[field] = token;
        const inp = document.querySelector(`#widget-live-filter-thead .widget-live-col-input[data-field="${field}"]`);
        if (inp) inp.value = token;
        fetchLiveMatchingRows();
    }

    function attachListeners() {
        document.addEventListener("click", (evt) => {
            const cfgBtn = evt.target.closest(".btn-configure-widget-filters");
            if (cfgBtn) { evt.preventDefault(); openWidgetLiveFilterModal(cfgBtn); return; }
            const tokenBtn = evt.target.closest(".btn-widget-live-token");
            if (tokenBtn) { evt.preventDefault(); applyTokenChip(tokenBtn); return; }
            if (evt.target.closest("#btn-clear-widget-live-filters")) {
                evt.preventDefault(); modalState.filters = {};
                document.querySelectorAll("#widget-live-filter-thead .widget-live-col-input")
                    .forEach((el) => { el.value = ""; });
                fetchLiveMatchingRows(); return;
            }
            if (evt.target.closest("#btn-apply-widget-live-filters")) {
                evt.preventDefault(); applyLiveFiltersToWidget(); return;
            }
            const createWdgBtn = evt.target.closest(".btn-create-widget-from-list");
            if (createWdgBtn) { evt.preventDefault(); handleCreateWidgetFromListClick(createWdgBtn); return; }
            const saveFltBtn = evt.target.closest(".btn-save-active-column-filter");
            if (saveFltBtn) { evt.preventDefault(); handleSaveActiveColumnFilterClick(saveFltBtn); }
        });
        document.addEventListener("focusin", (evt) => {
            const inp = evt.target.closest(".widget-live-col-input");
            if (inp?.dataset?.field) modalState.focusedField = inp.dataset.field;
        });
        const handleLiveInput = (evt) => {
            const inp = evt.target.closest(".widget-live-col-input");
            if (!inp?.dataset?.field) return;
            const val = String(inp.value || "").trim();
            if (val === "") delete modalState.filters[inp.dataset.field];
            else modalState.filters[inp.dataset.field] = val;
            clearTimeout(modalState.debounceTimer);
            modalState.debounceTimer = setTimeout(fetchLiveMatchingRows, 300);
        };
        document.addEventListener("input", handleLiveInput);
        document.addEventListener("change", handleLiveInput);
        document.addEventListener("hidden.bs.modal", (evt) => {
            if (evt.target?.id === "modal-add-widget") {
                const hiddenInput = document.getElementById("widget-input-column-filters-json");
                if (hiddenInput) hiddenInput.value = "";
            }
        });
        document.addEventListener("submit", (evt) => {
            const saveForm = evt.target.closest("#form-save-column-filter");
            if (saveForm) { evt.preventDefault(); submitSaveColumnFilterModal(saveForm); }
        });
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", attachListeners);
    else attachListeners();

    root.AmmonlyWidgetLiveFilterModal = Object.freeze({
        openWidgetLiveFilterModal, applyLiveFiltersToWidget, normalizeFilterMap,
        handleCreateWidgetFromListClick, handleSaveActiveColumnFilterClick, submitSaveColumnFilterModal,
    });
})(globalThis);
