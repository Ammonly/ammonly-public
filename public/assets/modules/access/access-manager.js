/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file access-manager.js
 * @description Interactive visual controller for record access definitions and module visibility matrix.
 * @module Modules/Access/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function resolveInitialTierId() {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const scriptEl = document.querySelector('script[data-module="system_access"], script[data-module="access"]');
        const bodyTier = document.body?.dataset?.activeTierId
            || document.body?.dataset?.appTier || document.body?.dataset?.tier || "";
        const raw = (urlParams.get("tier") || urlParams.get("tier_id") || urlParams.get("level")
            || scriptEl?.dataset?.level || bodyTier || "").toLowerCase();
        if (globalThis.AmmonlyUtils?.resolveTierId) {
            return globalThis.AmmonlyUtils.resolveTierId(raw, "1");
        }
        const switcherOpt = Array.from(document.getElementById("sidebar-tier-switcher")?.options || [])
            .find((o) => o.value === raw || o.dataset?.tierId === raw);
        if (switcherOpt?.dataset?.tierId) { return switcherOpt.dataset.tierId; }
        if (/^\d+$/.test(raw) && Number.parseInt(raw, 10) >= 1) { return raw; }
        if (raw === "shop") { return "4"; }
        if (raw === "crm" || raw === "user") { return "3"; }
        if (raw === "helpdesk" || raw === "tenant") { return "2"; }
        return "1";
    }

    function resolveTierCode(tierId) {
        if (globalThis.AmmonlyUtils?.resolveTierSlug) {
            return globalThis.AmmonlyUtils.resolveTierSlug(tierId, "panel");
        }
        const switcherOpt = Array.from(document.getElementById("sidebar-tier-switcher")?.options || [])
            .find((o) => o.dataset?.tierId === String(tierId));
        if (switcherOpt?.value) { return switcherOpt.value; }
        return { "4": "shop", "3": "crm", "2": "helpdesk" }[String(tierId)] || "panel";
    }

    let currentAccessId = 1;
    let currentAccessName = "";
    let currentTierId = resolveInitialTierId();
    let cachedMatrix = [];
    let isInitialized = false;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function notifyToast(type, message) {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(message, type);
        }
    }

    function showLoading(show) {
        const spinner = document.getElementById("access-loading-spinner");
        const table = document.getElementById("access-manager-table");
        if (spinner) { spinner.classList.toggle("d-none", !show); }
        if (table) { table.classList.toggle("opacity-50", show); }
    }

    function setFallbackAccessOption(select) {
        select.replaceChildren();
        const opt = document.createElement("option");
        opt.value = "1";
        opt.textContent = __t("Full Access (ID: 1)");
        select.appendChild(opt);
        currentAccessId = 1;
        currentAccessName = opt.textContent;
    }

    function resolveInitialAccessId() {
        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        const raw = Number.parseInt(urlParams.get("record_id") || urlParams.get("access_id") || "0", 10);
        return Number.isNaN(raw) || raw <= 0 ? 0 : raw;
    }

    function updateHeaderRecordLink() {
        const btn = document.getElementById("btn-access-open-record");
        const container = document.getElementById("view-tree-container-system_access")
            || document.getElementById("view-tree-container-access");
        if (!btn || !container) { return; }
        const routeUrl = container.dataset.routeUrl || "/system/access";
        const hasId = currentAccessId > 0;
        if (hasId) {
            btn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(currentAccessId))}`);
        }
        btn.classList.toggle("d-none", !hasId);
        btn.classList.toggle("d-inline-flex", hasId);
    }

    async function loadAccessDefinitionsList(preferredId = 0) {
        const select = document.getElementById("access-manager-select");
        if (!(select instanceof HTMLSelectElement)) { return; }
        const targetId = preferredId > 0 ? preferredId : currentAccessId;
        const tierCode = resolveTierCode(currentTierId);
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/access-definitions", {
                headers: {
                    "Accept": "application/json",
                    ...(tierCode ? { "X-Admin-Tier": tierCode } : {}),
                }
            });
            const json = await res.json();
            if (!json.success || !Array.isArray(json.data) || json.data.length === 0) {
                setFallbackAccessOption(select);
                updateHeaderRecordLink();
                return;
            }
            select.replaceChildren();
            let matchedPrev = false;
            json.data.forEach((item) => {
                const opt = document.createElement("option");
                opt.value = String(item.id);
                const codeLabel = item.code || `${__t("ID:")} ${item.id}`;
                opt.textContent = `${item.name} (${codeLabel})`;
                if (Number(item.id) === targetId) {
                    opt.selected = true;
                    matchedPrev = true;
                }
                select.appendChild(opt);
            });
            if (!matchedPrev && select.options.length > 0) {
                select.selectedIndex = 0;
            }
            currentAccessId = Number.parseInt(select.value, 10) || 1;
            currentAccessName = select.options[select.selectedIndex]?.textContent || "";
        } catch (err) {
            console.warn("[AccessManager] Failed to load access definitions:", err);
            setFallbackAccessOption(select);
        }
        updateHeaderRecordLink();
    }

    async function fetchMatrixData() {
        showLoading(true);
        const tierCode = resolveTierCode(currentTierId);
        try {
            const tierHdr = tierCode ? { "X-Admin-Tier": tierCode } : {};
            const [matrixRes, defModsRes, defRulesRes] = await Promise.all([
                globalThis.AmmonlyApiClient.raw("/api/v1/access/matrix", {
                    headers: { "Accept": "application/json", ...tierHdr }
                }),
                globalThis.AmmonlyApiClient.raw(`/api/v1/access-definitions/${currentAccessId}/modules`, {
                    headers: { "Accept": "application/json", ...tierHdr }
                }),
                globalThis.AmmonlyApiClient.raw(`/api/v1/access-definitions/${currentAccessId}/rules`, {
                    headers: { "Accept": "application/json", ...tierHdr }
                }),
            ]);

            const matrixJson = await matrixRes.json();
            const defModsJson = await defModsRes.json().catch(() => ({ data: [] }));
            const defRulesJson = await defRulesRes.json().catch(() => ({ data: [] }));

            const levelOverrides = {};
            (Array.isArray(defModsJson.data) ? defModsJson.data : []).forEach((m) => {
                if (m.module_name && m.access_level) { levelOverrides[m.module_name] = m.access_level; }
            });

            const rulesCounts = {};
            (Array.isArray(defRulesJson.data) ? defRulesJson.data : []).forEach((r) => {
                if (r.module_name) { rulesCounts[r.module_name] = (rulesCounts[r.module_name] || 0) + 1; }
            });

            const baseRows = Array.isArray(matrixJson.data) ? matrixJson.data : [];
            cachedMatrix = baseRows.map((m) => ({
                ...m,
                access_level: levelOverrides[m.name]
                    || (currentAccessId === 1 ? (m.access_level || "public_read") : "private"),
                rules_count: rulesCounts[m.name] ?? 0,
            }));

            renderMatrixTable();
        } catch (err) {
            console.error("[AccessManager] Matrix fetch error:", err);
            notifyToast("danger", __t("Connection error while fetching access matrix."));
        } finally {
            showLoading(false);
        }
    }

    function getFilteredMatrix() {
        const searchInput = document.getElementById("access-manager-search");
        const typeSelect = document.getElementById("access-manager-type-filter");
        const query = (searchInput instanceof HTMLInputElement ? searchInput.value : "").toLowerCase().trim();
        const typeFilter = typeSelect instanceof HTMLSelectElement ? typeSelect.value : "all";

        return cachedMatrix.filter((m) => {
            const matchesTier = currentTierId === "all" || String(m.tier_id || "1") === currentTierId;
            const matchesType = typeFilter === "all" || String(m.type || "") === typeFilter;
            const matchesQuery = query === ""
                || String(m.label || "").toLowerCase().includes(query)
                || String(m.name || "").toLowerCase().includes(query);
            return matchesTier && matchesType && matchesQuery;
        });
    }

    function renderMatrixTable() {
        const tbody = document.getElementById("access-manager-tbody");
        const emptyState = document.getElementById("access-empty-state");
        const renderers = globalThis.AmmonlyAccessManagerRenderers;
        if (!tbody || !renderers) { return; }
        tbody.replaceChildren();

        const filtered = getFilteredMatrix();
        if (filtered.length === 0) {
            emptyState?.classList.remove("d-none");
            return;
        }
        emptyState?.classList.add("d-none");

        filtered.forEach((m) => tbody.appendChild(renderers.buildModuleRow(m)));
    }

    async function postModuleUpdate(payload) {
        const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/access-definitions/${currentAccessId}/module`, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: JSON.stringify({ ...payload, tier: resolveTierCode(currentTierId) }),
        });
        return res.json();
    }

    async function handleLevelRadioChange(e) {
        const target = e.target;
        const radio = target instanceof Element ? target.closest(".access-manager-level-radio") : null;
        if (!(radio instanceof HTMLInputElement)) { return; }

        const moduleName = radio.dataset.module || "";
        const accessLevel = radio.value;
        if (!moduleName || !accessLevel) { return; }

        try {
            const json = await postModuleUpdate({ module_name: moduleName, access_level: accessLevel });
            if (json.success) {
                const mod = cachedMatrix.find((item) => item.name === moduleName);
                const renderers = globalThis.AmmonlyAccessManagerRenderers;
                if (mod && renderers) {
                    mod.access_level = accessLevel;
                    const rowEl = document.getElementById(`row-access-module-${moduleName}`);
                    const rulesCell = rowEl?.querySelector(".rules-cell");
                    if (rulesCell) { rulesCell.innerHTML = renderers.renderRulesCellContent(mod); }
                }
                notifyToast("success", `${__t("Updated access level for module:")} ${moduleName}.`);
            } else {
                notifyToast("danger", json.error || __t("Error saving access level."));
            }
        } catch (err) {
            console.error("[AccessManager] Module level update error:", err);
            notifyToast("danger", __t("Connection error while saving access level."));
        }
    }

    async function handleBulkLevelChange(accessLevel) {
        if (!accessLevel) { return; }
        const isCrudOnly = accessLevel === "public_edit" || accessLevel === "public_delete";
        const targets = getFilteredMatrix()
            .filter((m) => !isCrudOnly || Boolean(m.is_crud ?? (m.type === "crud")))
            .map((m) => m.name);
        if (targets.length === 0) { return; }

        try {
            const json = await postModuleUpdate({ modules: targets, access_level: accessLevel });
            if (json.success) {
                cachedMatrix.forEach((m) => {
                    if (targets.includes(m.name)) { m.access_level = accessLevel; }
                });
                renderMatrixTable();
                notifyToast("success", __t("Updated access level for visible modules."));
            } else {
                notifyToast("danger", json.error || __t("Error saving access level."));
            }
        } catch (err) {
            console.error("[AccessManager] Bulk level update error:", err);
            notifyToast("danger", __t("Connection error while saving access level."));
        }
    }

    async function handleRecompile() {
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/access/recompile", {
                method: "POST",
                headers: { "Accept": "application/json", "X-CSRF-Token": getCsrfToken() },
            });
            const json = await res.json();
            if (json.success) {
                notifyToast("success", json.message || __t("Permission matrix recalculated."));
            } else {
                notifyToast("danger", json.error || __t("Error recalculating permissions."));
            }
        } catch (err) {
            console.error("[AccessManager] Recompile error:", err);
            notifyToast("danger", __t("Connection error while recalculating permissions."));
        }
    }

    function initListeners() {
        if (isInitialized) { return; }
        isInitialized = true;
        const container = document.getElementById("view-tree-container-system_access")
            || document.getElementById("view-tree-container-access");
        if (!container) { return; }

        document.getElementById("access-manager-select")?.addEventListener("change", (e) => {
            const target = e.target;
            if (target instanceof HTMLSelectElement) {
                currentAccessId = Number.parseInt(target.value, 10) || 1;
                currentAccessName = target.options[target.selectedIndex]?.textContent || "";
                updateHeaderRecordLink();
                fetchMatrixData();
            }
        });

        document.getElementById("access-manager-search")?.addEventListener("input", renderMatrixTable);
        document.getElementById("access-manager-type-filter")?.addEventListener("change", renderMatrixTable);
        document.getElementById("btn-access-refresh")?.addEventListener("click", async () => {
            await loadAccessDefinitionsList();
            await fetchMatrixData();
        });
        document.getElementById("btn-access-recompile")?.addEventListener("click", handleRecompile);

        container.addEventListener("change", handleLevelRadioChange);
        container.addEventListener("click", (e) => {
            const target = e.target;
            const bulkBtn = target instanceof Element ? target.closest(".btn-access-bulk-level") : null;
            if (bulkBtn instanceof HTMLElement) {
                handleBulkLevelChange(bulkBtn.dataset.level || "");
                return;
            }
            const rulesBtn = target instanceof Element ? target.closest(".btn-open-rules") : null;
            if (rulesBtn instanceof HTMLElement) {
                const modName = rulesBtn.dataset.module || "";
                const modLabel = rulesBtn.dataset.label || modName;
                if (modName && globalThis.AmmonlyAccessRules?.openRulesModal) {
                    globalThis.AmmonlyAccessRules.openRulesModal(modName, modLabel, currentAccessId);
                }
            }
        });
    }

    async function init() {
        currentTierId = resolveInitialTierId();
        initListeners();
        await loadAccessDefinitionsList(resolveInitialAccessId());
        await fetchMatrixData();
    }

    globalThis.AmmonlyAccessManager = {
        init,
        refreshMatrix: fetchMatrixData,
        getCurrentAccessId: () => currentAccessId,
        getCurrentAccessName: () => currentAccessName,
        getCurrentTierCode: () => resolveTierCode(currentTierId),
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            if (document.getElementById("view-tree-container-system_access")
                || document.getElementById("view-tree-container-access")) {
                init();
            }
        });
    } else if (document.getElementById("view-tree-container-system_access")
        || document.getElementById("view-tree-container-access")) {
        init();
    }
})();
