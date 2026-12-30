/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file access-manager.js
 * @description Interactive visual controller for record access definitions and module visibility matrix.
 * @module Modules/Access/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const getContainer = () => document.getElementById("view-tree-container-system_access")
        || document.getElementById("view-tree-container-access");

    function readRawTierHint() {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const scriptEl = document.querySelector('script[data-module="system_access"], script[data-module="access"]');
        const tierSelect = document.getElementById("access-manager-tier-filter");
        const selectVal = tierSelect instanceof HTMLSelectElement ? tierSelect.value : "";
        const ds = document.body?.dataset || {};
        const bodyTier = ds.managedTier || ds.activeTierId || ds.appTier || ds.tier || "";
        return (
            urlParams.get("tier") || urlParams.get("tier_id") || urlParams.get("level")
            || scriptEl?.dataset?.level || selectVal || bodyTier || ""
        ).toLowerCase();
    }

    function resolveInitialTierId() {
        const raw = readRawTierHint();
        if (globalThis.AmmonlyUtils?.resolveTierId) {
            return globalThis.AmmonlyUtils.resolveTierId(raw, "1");
        }
        const switcherOpt = Array.from(document.getElementById("sidebar-tier-switcher")?.options || [])
            .find((o) => o.value === raw || o.dataset?.tierId === raw);
        if (switcherOpt?.dataset?.tierId) { return switcherOpt.dataset.tierId; }
        return /^[1-9]\d*$/.test(raw) ? raw : "1";
    }

    function resolveTierCode(tierId) {
        const tierSelect = document.getElementById("access-manager-tier-filter");
        if (tierSelect instanceof HTMLSelectElement) {
            const opt = Array.from(tierSelect.options || []).find((o) => o.value === String(tierId));
            if (opt?.dataset?.tierCode) { return opt.dataset.tierCode; }
        }
        if (globalThis.AmmonlyUtils?.resolveTierSlug) {
            return globalThis.AmmonlyUtils.resolveTierSlug(tierId, "panel");
        }
        const switcherOpt = Array.from(document.getElementById("sidebar-tier-switcher")?.options || [])
            .find((o) => o.dataset?.tierId === String(tierId));
        return switcherOpt?.value || "panel";
    }

    let currentAccessId = 1;
    let currentAccessName = "";
    let currentTierId = resolveInitialTierId();
    let cachedMatrix = [];

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    const notifyToast = (type, message) => {
        if (typeof globalThis.showToast === "function") { globalThis.showToast(message, type); }
    };

    function showLoading(show) {
        document.getElementById("access-loading-spinner")?.classList.toggle("d-none", !show);
        document.getElementById("access-manager-table")?.classList.toggle("opacity-50", show);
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

    function resolveBoundRecordAccess(preferredId = 0) {
        const container = getContainer();
        if (container?.dataset?.recordViewMode !== "1") { return null; }
        const boundId = preferredId > 0 ? preferredId : Number.parseInt(container.dataset.recordId || "0", 10);
        if (boundId <= 0) { return null; }
        return {
            id: boundId,
            name: container.dataset.recordName || `${__t("ID:")} ${boundId}`,
        };
    }

    function resolveInitialAccessId() {
        const bound = resolveBoundRecordAccess();
        if (bound) { return bound.id; }
        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        const fallback = getContainer()?.dataset?.recordId || "0";
        const raw = Number.parseInt(urlParams.get("record_id") || urlParams.get("access_id") || fallback, 10);
        return Number.isNaN(raw) || raw <= 0 ? 0 : raw;
    }

    function updateHeaderRecordLink() {
        const btn = document.getElementById("btn-access-open-record");
        const container = getContainer();
        if (!btn || !container) { return; }
        const routeUrl = container.dataset.routeUrl || "/system/access";
        const hasId = currentAccessId > 0;
        if (hasId) {
            btn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(currentAccessId))}`);
        }
        btn.classList.toggle("d-none", !hasId);
        btn.classList.toggle("d-inline-flex", hasId);
    }

    function populateAccessSelectOptions(select, items, targetId) {
        select.replaceChildren();
        let matchedPrev = false;
        items.forEach((item) => {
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
        if (!matchedPrev && select.options.length > 0) { select.selectedIndex = 0; }
        currentAccessId = Number.parseInt(select.value, 10) || 1;
        currentAccessName = select.options[select.selectedIndex]?.textContent || "";
    }

    async function loadAccessDefinitionsList(preferredId = 0) {
        const bound = resolveBoundRecordAccess(preferredId);
        if (bound) {
            currentAccessId = bound.id;
            currentAccessName = bound.name;
            return;
        }
        const select = document.getElementById("access-manager-select");
        if (!(select instanceof HTMLSelectElement)) { return; }
        const targetId = preferredId > 0 ? preferredId : currentAccessId;
        const tierCode = resolveTierCode(currentTierId);
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/access-definitions", {
                headers: { "Accept": "application/json", ...(tierCode ? { "X-Admin-Tier": tierCode } : {}) },
            });
            const json = await res.json();
            if (json.success && Array.isArray(json.data) && json.data.length > 0) {
                populateAccessSelectOptions(select, json.data, targetId);
            } else {
                setFallbackAccessOption(select);
            }
        } catch (err) {
            console.warn("[AccessManager] Failed to load access definitions:", err);
            setFallbackAccessOption(select);
        }
        updateHeaderRecordLink();
    }

    async function fetchMatrixData() {
        showLoading(true);
        const tierCode = resolveTierCode(currentTierId);
        const headers = { "Accept": "application/json", ...(tierCode ? { "X-Admin-Tier": tierCode } : {}) };
        try {
            const [matrixRes, defModsRes, defRulesRes] = await Promise.all([
                globalThis.AmmonlyApiClient.raw("/api/v1/access/matrix", { headers }),
                globalThis.AmmonlyApiClient.raw(`/api/v1/access-definitions/${currentAccessId}/modules`, { headers }),
                globalThis.AmmonlyApiClient.raw(`/api/v1/access-definitions/${currentAccessId}/rules`, { headers }),
            ]);
            const [matrixJson, defModsJson, defRulesJson] = await Promise.all([
                matrixRes.json(),
                defModsRes.json().catch(() => ({ data: [] })),
                defRulesRes.json().catch(() => ({ data: [] })),
            ]);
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
        emptyState?.classList.toggle("d-none", filtered.length > 0);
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
        const radio = e.target instanceof Element ? e.target.closest(".access-manager-level-radio") : null;
        if (!(radio instanceof HTMLInputElement)) { return; }
        const moduleName = radio.dataset.module || "";
        const accessLevel = radio.value;
        if (!moduleName || !accessLevel) { return; }

        try {
            const json = await postModuleUpdate({ module_name: moduleName, access_level: accessLevel });
            if (!json.success) {
                const errMsg = globalThis.AmmonlyApiClient.extractError(json, __t("Error saving access level."));
                notifyToast("danger", errMsg);
                return;
            }
            const mod = cachedMatrix.find((item) => item.name === moduleName);
            const renderers = globalThis.AmmonlyAccessManagerRenderers;
            if (mod && renderers) {
                mod.access_level = accessLevel;
                const rowEl = document.getElementById(`row-access-module-${moduleName}`);
                const rulesCell = rowEl?.querySelector(".rules-cell");
                if (rulesCell) {
                    globalThis.AmmonlyDom.setSanitizedHtml(rulesCell, renderers.renderRulesCellContent(mod));
                }
            }
            notifyToast("success", `${__t("Updated access level for module:")} ${moduleName}.`);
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
                cachedMatrix.forEach((m) => { if (targets.includes(m.name)) { m.access_level = accessLevel; } });
                renderMatrixTable();
                notifyToast("success", __t("Updated access level for visible modules."));
            } else {
                const errMsg = globalThis.AmmonlyApiClient.extractError(json, __t("Error saving access level."));
                notifyToast("danger", errMsg);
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
                const fb = __t("Error recalculating permissions.");
                notifyToast("danger", globalThis.AmmonlyApiClient.extractError(json, fb));
            }
        } catch (err) {
            console.error("[AccessManager] Recompile error:", err);
            notifyToast("danger", __t("Connection error while recalculating permissions."));
        }
    }

    function syncTierSelectControl() {
        const tierSelect = document.getElementById("access-manager-tier-filter");
        if (!(tierSelect instanceof HTMLSelectElement)) { return; }
        if (Array.from(tierSelect.options || []).some((o) => o.value === String(currentTierId))) {
            tierSelect.value = String(currentTierId);
        }
    }

    function handleContainerClick(e) {
        const target = e.target;
        const bulkBtn = target instanceof Element ? target.closest(".btn-access-bulk-level") : null;
        if (bulkBtn instanceof HTMLElement) {
            handleBulkLevelChange(bulkBtn.dataset.level || "");
            return;
        }
        const rulesBtn = target instanceof Element ? target.closest(".btn-open-rules") : null;
        if (rulesBtn instanceof HTMLElement && rulesBtn.dataset.module) {
            globalThis.AmmonlyAccessRules?.openRulesModal?.(
                rulesBtn.dataset.module,
                rulesBtn.dataset.label || rulesBtn.dataset.module,
                currentAccessId
            );
        }
    }

    function initListeners() {
        const container = getContainer();
        if (!container || container.dataset.accessManagerBound === "1") { return; }
        container.dataset.accessManagerBound = "1";

        document.getElementById("access-manager-select")?.addEventListener("change", (e) => {
            if (e.target instanceof HTMLSelectElement) {
                currentAccessId = Number.parseInt(e.target.value, 10) || 1;
                currentAccessName = e.target.options[e.target.selectedIndex]?.textContent || "";
                updateHeaderRecordLink();
                fetchMatrixData();
            }
        });
        document.getElementById("access-manager-tier-filter")?.addEventListener("change", (e) => {
            if (e.target instanceof HTMLSelectElement && e.target.value) {
                currentTierId = e.target.value;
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
        container.addEventListener("click", handleContainerClick);
    }

    async function init() {
        currentTierId = resolveInitialTierId();
        syncTierSelectControl();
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

    function bootIfVisible() {
        const container = getContainer();
        if (container && !container.classList.contains("d-none")) { init(); }
    }

    document.addEventListener("amm:surfaceSwapped", bootIfVisible);
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", bootIfVisible);
    } else {
        bootIfVisible();
    }
})();
