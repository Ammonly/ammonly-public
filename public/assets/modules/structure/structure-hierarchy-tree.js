/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * Ammonly Structure Module - Interactive ECharts Organizational Hierarchy Tree
 *
 * Implements the vertical (`orient: 'TB'`, ECharts `tree-vertical`) and horizontal (`orient: 'LR'`)
 * organizational hierarchy tree backed by `/api/v1/structure/tree`.
 */
(function () {
    "use strict";

    /** @type {Object<string, {bg: string, border: string}>} */
    const TYPE_PALETTE = {
        headquarters: { bg: "#0054a6", border: "#003d7a" },
        branch:       { bg: "#0ca678", border: "#087f5b" },
        affiliate:    { bg: "#1098ad", border: "#0b7285" },
        division:     { bg: "#4263eb", border: "#364fc7" },
        department:   { bg: "#7048e8", border: "#5f3dc4" },
        team:         { bg: "#f59f00", border: "#e67700" }
    };

    const state = {
        moduleName: "system_structure", chart: null, rawRoots: [], totalUnits: 0,
        orient: "TB", defaultDepth: 3, searchQuery: "", initialized: false, resizeBound: false,
        resizeObs: null, themeObs: null,
        i18n: { type: "Type", city: "City", users: "Users", group: "Ammonly Group", open_hint: "", types: {} }
    };

    function loadI18nFromDom() {
        const container = document.getElementById(`view-tree-container-${state.moduleName}`)
            || document.querySelector(".engine-view-tree-card[data-i18n]");
        const raw = container?.dataset?.i18n;
        if (!raw) return;
        try {
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === "object") state.i18n = { ...state.i18n, ...parsed };
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function translateText(rawVal) {
        const key = String(rawVal || "");
        return globalThis.AmmonlyUtils?.t?.(key) || key;
    }

    function translateType(typeKey, fallbackLabel) {
        const normKey = String(typeKey || "").toLowerCase();
        if (state.i18n.types?.[normKey]) return state.i18n.types[normKey];
        const fb = String(fallbackLabel || typeKey || "");
        return globalThis.AmmonlyUtils?.t?.(fb) || fb;
    }

    function isDarkMode() {
        return document.documentElement.getAttribute("data-bs-theme") === "dark";
    }

    function isWcagMode() {
        return document.documentElement.getAttribute("data-theme") === "wcag"
            || Boolean(document.body?.classList?.contains("theme-wcag"));
    }

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function resolveActiveTier() {
        const tierSelect = document.querySelector(".engine-tier-selector, [data-tier-selector]");
        if (tierSelect && typeof tierSelect.value === "string" && tierSelect.value !== "") return tierSelect.value;
        const fromUrl = new URLSearchParams(globalThis.location?.search || "").get("tier");
        if (fromUrl) return fromUrl;
        const card = document.getElementById(`view-tree-container-${state.moduleName}`)
            || document.querySelector(".engine-view-tree-card[data-active-tier]");
        return card?.dataset?.activeTier || "";
    }

    function countTreeNodes(nodes) {
        if (!Array.isArray(nodes)) return 0;
        return nodes.reduce((sum, node) => sum + 1 + countTreeNodes(node.children || []), 0);
    }

    function matchesHierarchyQuery(node, locName, locCity, q) {
        if (q === "") return false;
        const code = String(node.code || "").toLowerCase();
        return locName.toLowerCase().includes(q) || locCity.toLowerCase().includes(q) || code.includes(q);
    }

    function isHierarchyNodeCollapsed(q, isDirectMatch, hasMatchingChild, depth, maxExpandedDepth, hasChildren) {
        if (!hasChildren) return false;
        return q !== "" ? !(isDirectMatch || hasMatchingChild) : depth >= maxExpandedDepth;
    }

    function resolveNodeSymbolSize(isDirectMatch, depth, hasChildren) {
        if (isDirectMatch) return 20;
        if (depth === 0) return [22, 22];
        return hasChildren ? 16 : 12;
    }

    function toEChartsNode(node, depth, maxExpandedDepth) {
        const typeKey = String(node.structure_type || "department").toLowerCase();
        const palette = TYPE_PALETTE[typeKey] || TYPE_PALETTE.department;
        const children = Array.isArray(node.children)
            ? node.children.map((child) => toEChartsNode(child, depth + 1, maxExpandedDepth))
            : [];
        const locName = translateText(node.name || "Unit");
        const locCity = translateText(node.address_city || "");
        const q = state.searchQuery.trim().toLowerCase();
        const isDirectMatch = matchesHierarchyQuery(node, locName, locCity, q);
        const hasMatchingChild = children.some((c) => c.isMatch || c.hasMatchingChild);
        const hasChildren = children.length > 0;

        return {
            name: locName, value: Number(node.id || 0), unitData: node, childCount: children.length,
            isMatch: isDirectMatch, hasMatchingChild,
            collapsed: isHierarchyNodeCollapsed(
                q, isDirectMatch, hasMatchingChild, depth, maxExpandedDepth, hasChildren
            ),
            symbol: depth === 0 ? "roundRect" : "circle",
            symbolSize: resolveNodeSymbolSize(isDirectMatch, depth, hasChildren),
            itemStyle: {
                color: isDirectMatch ? "#f59f00" : palette.bg,
                borderColor: isDirectMatch ? "#d9480f" : palette.border,
                borderWidth: isDirectMatch ? 3 : 2
            },
            children
        };
    }

    function buildSeriesData(roots, maxExpandedDepth) {
        if (!Array.isArray(roots) || roots.length === 0) return [];
        if (roots.length === 1) return [toEChartsNode(roots[0], 0, maxExpandedDepth)];
        const groupTitle = state.i18n.group || "Ammonly Group";
        return [{
            name: groupTitle, value: 0, collapsed: false, symbol: "roundRect", symbolSize: [24, 24],
            unitData: {
                id: 0, name: groupTitle, code: "GROUP", structure_type: "headquarters",
                structure_type_label: translateType("headquarters", "Headquarters"), assigned_users_count: 0
            },
            itemStyle: {
                color: TYPE_PALETTE.headquarters.bg, borderColor: TYPE_PALETTE.headquarters.border, borderWidth: 2
            },
            children: roots.map((r) => toEChartsNode(r, 1, maxExpandedDepth))
        }];
    }

    function formatNodeLabel(params) {
        const u = params.data?.unitData || {};
        const name = translateText(u.name || params.name || "");
        const shortName = name.length > 30 ? name.slice(0, 28) + "…" : name;
        const childCount = Number(params.data?.childCount || 0);
        const subBadge = childCount > 0 ? `{code|+${childCount}} ` : "";
        const typeLabel = translateType(u.structure_type, u.structure_type_label);
        const city = u.address_city ? ` · ${translateText(u.address_city)}` : "";
        const titleTag = params.data?.isMatch ? "matchTitle" : "title";
        return `{${titleTag}|${shortName}}\n${subBadge}{meta|${typeLabel}${city}}`;
    }

    const THEME_VARIANTS = {
        wcagLight: {
            title: "#000000", match: "#9a3412", bg: "#ffffff", border: "#000000",
            meta: "#000000", line: "#000000", borderWidth: 2, radius: 2
        },
        wcagDark: {
            title: "#ffffff", match: "#fde047", bg: "#000000", border: "#ffffff",
            meta: "#ffffff", line: "#ffffff", borderWidth: 2, radius: 2
        },
        stdLight: {
            title: "#0f172a", match: "#b45309", bg: "#ffffff", border: "#94a3b8",
            meta: "#475569", line: "#64748b", borderWidth: 1, radius: 6
        },
        stdDark: {
            title: "#f8fafc", match: "#fb923c", bg: "#1e293b", border: "#475569",
            meta: "#cbd5e1", line: "#64748b", borderWidth: 1, radius: 6
        }
    };

    function resolveThemeColors(dark, wcag) {
        if (wcag) return dark ? THEME_VARIANTS.wcagDark : THEME_VARIANTS.wcagLight;
        return dark ? THEME_VARIANTS.stdDark : THEME_VARIANTS.stdLight;
    }

    function buildLabelConfig(dark, isVertical, theme) {
        return {
            position: isVertical ? "top" : "left", verticalAlign: "middle",
            align: isVertical ? "center" : "right", distance: 8,
            backgroundColor: theme.bg, borderColor: theme.border,
            borderWidth: theme.borderWidth, borderRadius: theme.radius,
            padding: [6, 10], formatter: formatNodeLabel,
            rich: {
                title: { fontSize: 12, fontWeight: 600, color: theme.title, lineHeight: 18, align: "center" },
                matchTitle: { fontSize: 12, fontWeight: 700, color: theme.match, lineHeight: 18, align: "center" },
                code: {
                    fontSize: 10, fontWeight: 700, color: dark ? "#93c5fd" : "#0054a6",
                    backgroundColor: dark ? "#0f172a" : "#f1f5f9", borderRadius: 3, padding: [1, 4], lineHeight: 16
                },
                meta: { fontSize: 10, color: theme.meta, lineHeight: 16 }
            }
        };
    }

    function formatHierarchyTooltip(params) {
        const u = params.data?.unitData || {};
        const title = escapeHtml(translateText(u.name || params.name));
        const codeHtml = u.code
            ? `<span class="badge bg-primary-subtle text-primary">${escapeHtml(u.code)}</span>`
            : "";
        const typeLbl = escapeHtml(translateType(u.structure_type, u.structure_type_label || "-"));
        const city = escapeHtml(u.address_city ? translateText(u.address_city) : "-");
        const users = Number(u.assigned_users_count || 0);
        const hint = Number(u.id || 0) > 0 && state.i18n.open_hint
            ? `<div class="extra-small text-muted mt-1">${escapeHtml(state.i18n.open_hint)}</div>` : "";
        return [
            `<div class="fw-bold mb-1">${title} ${codeHtml}</div>`,
            `<div class="small">${escapeHtml(state.i18n.type)}: <strong>${typeLbl}</strong></div>`,
            `<div class="small">${escapeHtml(state.i18n.city)}: <strong>${city}</strong></div>`,
            `<div class="small">${escapeHtml(state.i18n.users)}: <strong>${users}</strong></div>`,
            hint
        ].join("");
    }

    function buildTreeChartOption(seriesData, effectiveDepth, dark, isVertical) {
        const theme = resolveThemeColors(dark, isWcagMode());
        const labelConfig = buildLabelConfig(dark, isVertical, theme);
        const leavesLabelConfig = {
            ...labelConfig,
            position: isVertical ? "bottom" : "right", align: isVertical ? "center" : "left",
        };
        return {
            tooltip: {
                trigger: "item", triggerOn: "mousemove", confine: true,
                backgroundColor: dark ? "#0f172a" : "#ffffff", borderColor: dark ? "#475569" : "#94a3b8",
                textStyle: { color: dark ? "#f8fafc" : "#0f172a", fontSize: 12 }, formatter: formatHierarchyTooltip
            },
            series: [{
                type: "tree", data: seriesData, orient: state.orient, roam: true,
                top: isVertical ? "10%" : "6%", bottom: isVertical ? "16%" : "6%",
                left: isVertical ? "4%" : "12%", right: isVertical ? "4%" : "18%",
                symbolSize: 14, edgeShape: "curve", edgeForkPosition: "50%",
                initialTreeDepth: effectiveDepth, expandAndCollapse: true,
                animationDuration: 350, animationDurationUpdate: 450,
                lineStyle: { color: theme.line, width: 2, curveness: 0.5 },
                label: labelConfig, leaves: { label: leavesLabelConfig }, emphasis: { focus: "descendant" }
            }]
        };
    }

    function openStructureNodeDetail(params) {
        const id = Number(params?.data?.unitData?.id || 0);
        if (id <= 0) return;
        const routeSlug = state.moduleName === "system_structure" ? "structure" : state.moduleName;
        const rawTarget = `/${routeSlug}/${id}`;
        const target = globalThis.AmmonlyUtils?.prefixPath?.(rawTarget) || rawTarget;
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(target, target);
    }

    function renderChart(maxDepth) {
        const canvas = document.getElementById("structure-echarts-canvas");
        if (!canvas || !globalThis.echarts) return;
        const effectiveDepth = typeof maxDepth === "number" ? maxDepth : state.defaultDepth;
        const seriesData = buildSeriesData(state.rawRoots, effectiveDepth);
        if (seriesData.length === 0) {
            state.chart?.clear?.();
            return;
        }
        if (state.chart && typeof state.chart.getDom === "function" && state.chart.getDom() !== canvas) {
            state.chart.dispose?.();
            state.chart = null;
        }
        if (!state.chart) {
            state.chart = globalThis.echarts.init(canvas);
            state.chart.on?.("dblclick", openStructureNodeDetail);
        }
        const option = buildTreeChartOption(seriesData, effectiveDepth, isDarkMode(), state.orient === "TB");
        state.chart.setOption(option, true);
        state.chart.resize();
    }

    async function loadHierarchyData() {
        const loadingEl = document.getElementById("structure-tree-loading");
        const emptyEl = document.getElementById("structure-tree-empty");
        const countBadge = document.getElementById("structure-hierarchy-count-badge");

        loadingEl?.classList.remove("d-none");
        emptyEl?.classList.add("d-none");

        try {
            const tier = resolveActiveTier();
            const rawUrl = "/api/v1/structure/tree";
            const url = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
            const response = await globalThis.AmmonlyApiClient.raw(url, {
                accept: "application/json", tier,
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const payload = await response.json();
            const roots = Array.isArray(payload?.data) ? payload.data : [];
            state.rawRoots = roots;
            state.totalUnits = countTreeNodes(roots);
            if (countBadge) countBadge.textContent = String(state.totalUnits);
            loadingEl?.classList.add("d-none");
            if (roots.length === 0) {
                state.chart?.clear?.();
                emptyEl?.classList.remove("d-none");
                emptyEl?.classList.add("d-flex");
                return;
            }
            renderChart(state.defaultDepth);
        } catch (err) {
            loadingEl?.classList.add("d-none");
            emptyEl?.classList.remove("d-none");
            emptyEl?.classList.add("d-flex");
            console.warn("Failed to load organizational structure tree:", err);
        }
    }

    function triggerHierarchyReload() {
        loadHierarchyData()?.catch?.((err) => globalThis.AmmonlyDebug?.(err));
    }

    function setOrientation(orient, activeBtn, otherBtn) {
        state.orient = orient;
        activeBtn?.classList.add("active");
        otherBtn?.classList.remove("active");
        renderChart(state.defaultDepth);
    }

    function bindToolbarEvents() {
        const btnTb = document.getElementById("btn-structure-orient-tb");
        const btnLr = document.getElementById("btn-structure-orient-lr");
        const searchInput = document.getElementById("structure-hierarchy-search-input");
        searchInput?.addEventListener("input", () => {
            state.searchQuery = searchInput.value || "";
            renderChart(state.searchQuery.trim() !== "" ? 10 : state.defaultDepth);
        });
        btnTb?.addEventListener("click", () => setOrientation("TB", btnTb, btnLr));
        btnLr?.addEventListener("click", () => setOrientation("LR", btnLr, btnTb));
        document.getElementById("btn-structure-expand-all")?.addEventListener("click", () => renderChart(10));
        document.getElementById("btn-structure-collapse-branches")?.addEventListener("click", () => renderChart(1));
        document.getElementById("btn-structure-zoom-reset")
            ?.addEventListener("click", () => renderChart(state.defaultDepth));
        document.getElementById("btn-structure-tree-refresh")?.addEventListener("click", triggerHierarchyReload);
        if (!state.resizeBound) {
            state.resizeBound = true;
            globalThis.addEventListener("resize", () => state.chart?.resize());
            const canvas = document.getElementById("structure-echarts-canvas");
            if (canvas && typeof ResizeObserver === "function") {
                state.resizeObs?.disconnect();
                state.resizeObs = new ResizeObserver(() => state.chart?.resize());
                state.resizeObs.observe(canvas);
            }
            if (typeof MutationObserver === "function" && document.documentElement) {
                state.themeObs?.disconnect();
                state.themeObs = new MutationObserver(() => {
                    if (state.rawRoots.length > 0) renderChart(state.defaultDepth);
                });
                state.themeObs.observe(document.documentElement, {
                    attributes: true, attributeFilter: ["data-bs-theme", "data-theme"]
                });
            }
        }
    }

    document.addEventListener?.("htmx:beforeCleanupElement", (event) => {
        const elt = event?.detail?.elt || event?.target;
        if (elt && (elt.id === "structure-echarts-canvas" || elt.querySelector?.("#structure-echarts-canvas"))) {
            state.resizeObs?.disconnect();
            state.themeObs?.disconnect();
            state.resizeObs = null;
            state.themeObs = null;
            state.resizeBound = false;
            state.initialized = false;
        }
    });

    function init(moduleName) {
        if (moduleName) state.moduleName = moduleName;
        loadI18nFromDom();
        if (!state.initialized) { state.initialized = true; bindToolbarEvents(); }
        triggerHierarchyReload();
    }

    globalThis.AmmonlyStructureHierarchy = { init, reload: loadHierarchyData };
})();
