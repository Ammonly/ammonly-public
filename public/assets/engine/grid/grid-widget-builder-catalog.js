/**
 * Ammonly Grid Widget Builder - Predefined Widget Library & Hidden Widgets Manager.
 *
 * Renders searchable, module-grouped predefined widget library cards, handles catalog selection,
 * and manages hidden widget restoration.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const notifyToast = (type, msg) => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);

    let currentCatalogWidgets = [];
    let activeGroupFilter = "all";
    let activeSearchQuery = "";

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

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    }

    function escapeHtml(str) {
        if (!str) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function resolveCategoryBadgeLabel(category) {
        const clean = String(category || "chart").toLowerCase();
        if (clean === "kpi") return __t("KPI");
        if (clean === "list") return __t("List");
        if (clean === "map") return __t("Map");
        return __t("Chart");
    }

    function selectCatalogWidget(cardEl, widget) {
        if (!widget) return;

        document.querySelectorAll(".widget-catalog-card").forEach((c) => {
            c.classList.remove("widget-catalog-card--selected");
        });
        document.querySelectorAll(".widget-catalog-check i").forEach((icon) => {
            icon.className = "bi bi-circle text-muted fs-4";
        });

        const targetCard = cardEl || document.querySelector(
            `.widget-catalog-select-item[data-widget-id="${widget.id}"] .widget-catalog-card`
        );
        if (targetCard) {
            targetCard.classList.add("widget-catalog-card--selected");
            const icon = targetCard.querySelector(".widget-catalog-check i");
            if (icon) {
                icon.className = "bi bi-check-circle-fill text-primary fs-4";
            }
            const radio = targetCard.closest(".widget-catalog-select-item")?.querySelector(".widget-catalog-radio");
            if (radio) {
                radio.checked = true;
            }
        }

        const hiddenInput = document.getElementById("widget-input-catalog-id");
        if (hiddenInput) hiddenInput.value = String(widget.id);

        const titleInput = document.getElementById("widget-input-title");
        if (titleInput) titleInput.value = widget.label || "";

        const widthSelect = document.getElementById("widget-select-width");
        if (widthSelect && widget.default_w) widthSelect.value = String(widget.default_w);

        const heightSelect = document.getElementById("widget-select-height");
        if (heightSelect && widget.default_h) heightSelect.value = String(widget.default_h);
    }

    function buildCatalogWidgetCardColumn(w, currentCatId) {
        const col = document.createElement("div");
        col.className = "col-12 col-md-6";
        const isSelected = String(w.id) === String(currentCatId || "");
        const activeCardClass = isSelected ? "widget-catalog-card--selected" : "";
        const checkIconCls = isSelected ? "bi-check-circle-fill text-primary" : "bi-circle text-muted";
        const srcBadge = w.source_module_label || w.source_module || "";
        const catBadge = resolveCategoryBadgeLabel(w.category);

        const srcBadgeHtml = srcBadge
            ? `<span class="badge bg-primary-subtle text-primary-emphasis small">${escapeHtml(srcBadge)}</span>`
            : "";
        const sizeBadge = `${Number(w.default_w || 4)}x${Number(w.default_h || 4)}`;

        col.innerHTML = `
            <label class="form-selectgroup-item w-100 h-100 widget-catalog-select-item"
                   data-widget-id="${escapeHtml(w.id)}">
                <input type="radio"
                       name="catalog_widget_selection"
                       value="${escapeHtml(w.id)}"
                       class="form-selectgroup-input widget-catalog-radio"
                       ${isSelected ? "checked" : ""}>
                <div class="form-selectgroup-label widget-catalog-card d-flex align-items-center gap-2
                            p-2.5 text-start h-100 ${activeCardClass}">
                    <div class="avatar avatar-sm bg-body-secondary rounded-2 flex-shrink-0">
                        <i class="${escapeHtml(w.icon || "bi bi-collection-fill")} fs-4" aria-hidden="true"></i>
                    </div>
                    <div class="min-w-0 flex-fill">
                        <div class="fw-semibold small text-truncate text-body">${escapeHtml(w.label)}</div>
                        <div class="text-body-secondary small text-truncate">
                            ${escapeHtml(w.description || catBadge)}
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
                            ${srcBadgeHtml}
                            <span class="badge bg-secondary-subtle text-secondary-emphasis small">
                                ${escapeHtml(catBadge)}
                            </span>
                            <span class="badge bg-body-secondary text-body-secondary small">${sizeBadge}</span>
                        </div>
                    </div>
                    <div class="widget-catalog-check flex-shrink-0">
                        <i class="bi ${checkIconCls} fs-4"></i>
                    </div>
                </div>
            </label>
        `;

        return col;
    }

    function renderGroupFilterPills(widgets) {
        const pillsEl = document.getElementById("widget-catalog-group-pills");
        if (!pillsEl) return;
        pillsEl.innerHTML = "";
        if (!Array.isArray(widgets) || widgets.length <= 1) return;

        const groups = new Map([["all", __t("All")]]);
        widgets.forEach((w) => {
            const key = String(w.source_module || "general");
            const label = String(w.source_module_label || key);
            if (!groups.has(key)) {
                groups.set(key, label);
            }
        });
        if (groups.size <= 2) return;

        groups.forEach((label, key) => {
            const btn = document.createElement("button");
            btn.type = "button";
            const isActive = activeGroupFilter === key;
            const activeCls = isActive ? "btn-primary" : "btn-outline-secondary";
            btn.className = `btn btn-sm rounded-pill py-0.5 px-2.5 ${activeCls}`;
            btn.dataset.catalogGroup = key;
            btn.textContent = label;
            btn.addEventListener("click", () => {
                activeGroupFilter = key;
                renderGroupFilterPills(currentCatalogWidgets);
                renderFilteredCatalogCards();
            });
            pillsEl.appendChild(btn);
        });
    }

    function filterCatalogList(widgets) {
        const q = activeSearchQuery.trim().toLowerCase();
        return widgets.filter((w) => {
            if (activeGroupFilter !== "all" && String(w.source_module || "general") !== activeGroupFilter) {
                return false;
            }
            if (!q) return true;
            const hay = `${w.label || ""} ${w.description || ""} ${w.source_module_label || ""} ${w.category || ""}`
                .toLowerCase();
            return hay.includes(q);
        });
    }

    function renderFilteredCatalogCards() {
        const container = document.getElementById("widget-catalog-cards-container");
        if (!container) return;

        const filtered = filterCatalogList(currentCatalogWidgets);
        container.innerHTML = "";
        if (filtered.length === 0) {
            const emptyCol = document.createElement("div");
            emptyCol.className = "col-12 text-center text-body-secondary small py-3";
            emptyCol.textContent = __t("No predefined widgets match your filter.");
            container.appendChild(emptyCol);
            return;
        }

        let currentCatId = document.getElementById("widget-input-catalog-id")?.value || "";
        if (!currentCatId || !filtered.some((w) => String(w.id) === String(currentCatId))) {
            currentCatId = String(filtered[0].id);
            selectCatalogWidget(null, filtered[0]);
        }
        filtered.forEach((w) => container.appendChild(buildCatalogWidgetCardColumn(w, currentCatId)));
    }

    function bindCatalogSearchInput() {
        const searchInput = document.getElementById("widget-catalog-search-input");
        if (!searchInput || searchInput.dataset.bound === "1") return;
        searchInput.dataset.bound = "1";
        searchInput.addEventListener("input", () => {
            activeSearchQuery = searchInput.value || "";
            renderFilteredCatalogCards();
        });
    }

    async function loadCatalogWidgets(targetMod = null) {
        const container = document.getElementById("widget-catalog-cards-container");
        if (!container) return;
        bindCatalogSearchInput();

        const effectiveMod = targetMod || root.AmmonlyGridWidgetBuilder?.getPageModuleName() || "dashboard";
        const baseUrl = effectiveMod !== "dashboard"
            ? `/api/v1/engine/widgets/catalog?module=${encodeURIComponent(effectiveMod)}`
            : "/api/v1/engine/widgets/catalog";
        const url = withTierParam(baseUrl);

        try {
            const response = await fetch(url, { headers: { Accept: "application/json" } });
            if (!response.ok) {
                container.innerHTML = '<div class="col-12 text-center text-muted small py-3">'
                    + escapeHtml(__t("Failed to fetch widget catalog.")) + "</div>";
                return;
            }

            const json = await response.json();
            const widgets = json.data?.widgets || [];
            currentCatalogWidgets = widgets;
            activeGroupFilter = "all";
            const choiceCol = document.getElementById("widget-choice-catalog-col");
            if (widgets.length === 0) {
                const emptyText = effectiveMod !== "dashboard"
                    ? __t("No predefined widgets in the catalog for this module.")
                    : __t("No widgets available in the catalog.");
                container.innerHTML = '<div class="col-12 text-center text-muted small py-3">'
                    + `${escapeHtml(emptyText)}</div>`;
                renderGroupFilterPills([]);
                return;
            }

            choiceCol?.classList.remove("d-none");
            renderGroupFilterPills(widgets);
            renderFilteredCatalogCards();
        } catch (err) {
            console.error("[WidgetBuilderCatalog] Failed to load catalog widgets:", err);
            container.innerHTML = '<div class="col-12 text-center text-danger small py-3">'
                + escapeHtml(__t("An error occurred while loading the catalog.")) + "</div>";
        }
    }

    async function loadHiddenWidgets(targetMod) {
        const container = document.getElementById("widget-hidden-cards-container");
        const countBadge = document.getElementById("widget-hidden-count-badge");
        if (!container) return;

        container.innerHTML = `
            <div class="col-12 text-center py-4 text-secondary" id="widget-hidden-loading">
                <span class="spinner-border spinner-border-sm me-1" role="status"></span>
                <span class="small">${escapeHtml(__t("Fetching hidden widgets..."))}</span>
            </div>
        `;

        try {
            const url = withTierParam(`/api/v1/engine/widgets/hidden?module=${encodeURIComponent(targetMod)}`);
            const response = await fetch(url, { headers: { Accept: "application/json" } });
            if (!response.ok) {
                container.innerHTML = '<div class="col-12 text-center text-muted small py-3">'
                    + escapeHtml(__t("Failed to fetch hidden widgets.")) + "</div>";
                return;
            }

            const json = await response.json();
            const widgets = json.data?.widgets || [];
            if (countBadge) countBadge.textContent = String(widgets.length);

            if (widgets.length === 0) {
                container.innerHTML = `
                    <div class="col-12 text-center text-secondary py-4 my-2">
                        <div class="avatar avatar-md bg-secondary-subtle text-secondary rounded-circle mb-2 mx-auto">
                            <i class="bi bi-eye-slash fs-2" aria-hidden="true"></i>
                        </div>
                        <div class="fw-semibold">${escapeHtml(__t("No hidden widgets"))}</div>
                        <div class="small text-secondary mt-1">
                            ${escapeHtml(__t('Hidden widgets appear here after choosing "Hide widget".'))}
                        </div>
                    </div>
                `;
                return;
            }

            container.innerHTML = "";
            widgets.forEach((w) => {
                const col = document.createElement("div");
                col.className = "col-12 col-md-6";
                col.id = `hidden-widget-card-${w.id}`;
                col.innerHTML = `
                    <div class="card border-secondary-subtle widget-hidden-card h-100 shadow-sm">
                        <div class="card-body p-3 d-flex align-items-center gap-3">
                            <div class="avatar avatar-md bg-body-secondary text-primary rounded-2 flex-shrink-0">
                                <i class="bi ${escapeHtml(w.icon || "bi-collection")} fs-3" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0 flex-fill">
                                <div class="fw-semibold text-truncate text-body mb-0.5">${escapeHtml(w.label)}</div>
                                <div class="text-secondary small text-truncate">
                                    ${escapeHtml(w.description || w.category_label || "")}
                                </div>
                                <div class="d-flex align-items-center gap-2 mt-1">
                                    <span class="badge bg-secondary-subtle text-secondary small">
                                        ${Number(w.width || 0)}x${Number(w.height || 0)}
                                    </span>
                                    <span class="badge bg-light text-secondary border small">
                                        ${escapeHtml(w.category_label)}
                                    </span>
                                </div>
                            </div>
                            <button type="button"
                                    class="btn btn-sm btn-primary flex-shrink-0 btn-restore-hidden-widget shadow-sm"
                                    data-relation-id="${escapeHtml(w.id)}">
                                <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>
                                ${escapeHtml(__t("Restore"))}
                            </button>
                        </div>
                    </div>
                `;
                container.appendChild(col);
            });
        } catch (err) {
            console.error("[WidgetBuilderCatalog] Failed to load hidden widgets:", err);
            container.innerHTML = '<div class="col-12 text-center text-danger small py-3">'
                + escapeHtml(__t("An error occurred while loading hidden widgets.")) + "</div>";
        }
    }

    async function restoreHiddenWidget(relationId, buttonEl, targetMod) {
        if (!relationId) return;
        const originalHtml = buttonEl ? buttonEl.innerHTML : "";
        if (buttonEl) {
            buttonEl.disabled = true;
            buttonEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> '
                + escapeHtml(__t("Restoring..."));
        }
        try {
            const response = await fetch(withTierParam(`/api/v1/engine/widgets/${relationId}/restore`), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    Accept: "application/json",
                },
            });
            if (!response.ok) {
                const errJson = await response.json().catch(() => ({}));
                throw new Error(errJson.message || `HTTP ${response.status}`);
            }
            const json = await response.json();
            root.AmmonlyGridWidgetBuilder?.closeModal();
            if (root.AmmonlyWidgetManager && typeof root.AmmonlyWidgetManager.loadGridWidgets === "function") {
                await root.AmmonlyWidgetManager.loadGridWidgets(targetMod);
            } else if (json?.data?.tile_html) {
                root.AmmonlyGridWidgetBuilder?.insertTileIntoGrid(
                    json.data.tile_html,
                    json.data.width || 6,
                    json.data.height || 4,
                    json.data.relation_id
                );
            }
        } catch (err) {
            console.error("[WidgetBuilderCatalog] Failed to restore widget:", err);
            notifyToast("danger", `${__t("Error while restoring widget:")} ${err.message}`);
            if (buttonEl) {
                buttonEl.disabled = false;
                buttonEl.innerHTML = originalHtml;
            }
        }
    }

    root.AmmonlyWidgetBuilderCatalog = Object.freeze({
        loadCatalogWidgets,
        selectCatalogWidget,
        loadHiddenWidgets,
        restoreHiddenWidget,
        getCurrentCatalogWidgets: () => currentCatalogWidgets,
    });
})(globalThis);
