/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file sharing-manager.js
 * @description Interactive controller for the Sharing & Ownership Governance matrix (#245 /system/sharing).
 * @module Modules/Security/SharingManager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const BASELINE_TIERS = new Set(["panel", "helpdesk", "crm", "shop"]);
    const FIELD_PROP_MAP = {
        owner: "enable_owner",
        co_owners: "enable_co_owners",
        shared_with: "enable_shared_with",
    };

    let currentTier = "panel";
    let cachedModules = [];
    let isInitialized = false;

    function isAcceptedTierSlug(slug) {
        if (!slug || !/^[a-z][a-z0-9_-]{1,31}$/.test(slug)) { return false; }
        if (BASELINE_TIERS.has(slug)) { return true; }
        if (globalThis.AmmonlyUtils?.isValidTierSlug?.(slug)) { return true; }
        const switcher = document.getElementById("sidebar-tier-switcher");
        return Array.from(switcher?.options || []).some((o) => o.value === slug);
    }

    function resolveInitialTier() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const boardTier = document.getElementById("view-tree-container-system_sharing")?.dataset?.tier || "";
        const raw = (params.get("tier") || params.get("tier_id") || params.get("level")
            || boardTier || document.body?.dataset?.appTier || "").toLowerCase();
        const mapped = globalThis.AmmonlyUtils?.resolveTierSlug
            ? globalThis.AmmonlyUtils.resolveTierSlug(raw, "panel")
            : ({ "4": "shop", "3": "crm", "2": "helpdesk", "1": "panel" }[raw] || raw);
        return isAcceptedTierSlug(mapped) ? mapped : "panel";
    }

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
        const spinner = document.getElementById("sharing-loading-spinner");
        const table = document.getElementById("sharing-manager-table");
        if (spinner) { spinner.classList.toggle("d-none", !show); }
        if (table) { table.classList.toggle("opacity-50", show); }
    }

    function getFilteredModules() {
        const searchEl = document.getElementById("sharing-manager-search");
        const needle = (searchEl?.value || "").trim().toLowerCase();
        if (!needle) { return cachedModules; }
        return cachedModules.filter((m) => {
            const label = String(__t(m.label || m.name)).toLowerCase();
            const code = String(m.name || "").toLowerCase();
            return label.includes(needle) || code.includes(needle);
        });
    }

    function syncHeaderBulkCheckboxes(visibleModules) {
        const table = document.getElementById("sharing-manager-table");
        if (!table) { return; }
        Object.entries(FIELD_PROP_MAP).forEach(([field, prop]) => {
            const box = table.querySelector(`.sharing-bulk-toggle[data-field="${field}"]`);
            if (!(box instanceof HTMLInputElement)) { return; }
            if (visibleModules.length === 0) {
                box.checked = false;
                box.indeterminate = false;
                box.disabled = true;
                return;
            }
            box.disabled = false;
            const enabledCount = visibleModules.filter((m) => Boolean(m[prop])).length;
            box.checked = enabledCount === visibleModules.length;
            box.indeterminate = enabledCount > 0 && enabledCount < visibleModules.length;
        });
    }

    function createToggleCell(mod, field, checked) {
        const td = document.createElement("td");
        td.className = "text-center";
        const wrap = document.createElement("div");
        wrap.className = "form-check form-switch d-inline-flex justify-content-center m-0";
        const input = document.createElement("input");
        input.type = "checkbox";
        input.className = "form-check-input sharing-module-toggle";
        input.checked = Boolean(checked);
        input.dataset.moduleName = String(mod.name);
        input.dataset.moduleId = String(mod.id || 0);
        input.dataset.field = field;
        input.setAttribute("aria-label", `${__t(mod.label || mod.name)} — ${__t(field)}`);
        wrap.appendChild(input);
        td.appendChild(wrap);
        return td;
    }

    function renderMatrixTable() {
        const tbody = document.getElementById("sharing-manager-tbody");
        if (!tbody) { return; }
        tbody.replaceChildren();
        const visible = getFilteredModules();
        syncHeaderBulkCheckboxes(visible);

        if (visible.length === 0) {
            const tr = document.createElement("tr");
            const td = document.createElement("td");
            td.colSpan = 4;
            td.className = "text-center text-secondary py-4 small";
            td.textContent = __t("No matching modules found.");
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }

        visible.forEach((mod) => {
            const tr = document.createElement("tr");
            const tdMod = document.createElement("td");
            tdMod.className = "ps-3";

            const rowFlex = document.createElement("div");
            rowFlex.className = "d-flex align-items-center gap-2";
            const icon = document.createElement("i");
            const safeIcon = /^[a-z0-9\s-]+$/i.test(String(mod.icon_class || ""))
                ? String(mod.icon_class)
                : "bi bi-box";
            icon.className = `${safeIcon} text-secondary`;
            icon.setAttribute("aria-hidden", "true");

            const metaWrap = document.createElement("div");
            const title = document.createElement("div");
            title.className = "fw-medium";
            title.textContent = __t(mod.label || mod.name);
            const code = document.createElement("div");
            code.className = "text-secondary small font-monospace";
            code.textContent = String(mod.name);

            metaWrap.append(title, code);
            rowFlex.append(icon, metaWrap);
            tdMod.appendChild(rowFlex);

            tr.append(
                tdMod,
                createToggleCell(mod, "owner", mod.enable_owner),
                createToggleCell(mod, "co_owners", mod.enable_co_owners),
                createToggleCell(mod, "shared_with", mod.enable_shared_with)
            );
            tbody.appendChild(tr);
        });
    }

    async function fetchMatrixData() {
        showLoading(true);
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/security/sharing-policies", {
                headers: {
                    Accept: "application/json",
                    ...(currentTier ? { "X-Admin-Tier": currentTier } : {}),
                },
            });
            const json = await res.json();
            if (json?.success && Array.isArray(json.data?.modules)) {
                cachedModules = json.data.modules;
            } else {
                cachedModules = [];
            }
            renderMatrixTable();
        } catch (err) {
            console.error("[SharingManager] Failed to load sharing matrix:", err);
            notifyToast("danger", __t("Connection error while loading sharing policies."));
        } finally {
            showLoading(false);
        }
    }

    async function handleSingleToggle(input) {
        const moduleName = input.dataset.moduleName || "";
        const moduleId = Number.parseInt(input.dataset.moduleId || "0", 10) || 0;
        const field = input.dataset.field || "";
        const prop = FIELD_PROP_MAP[field];
        if (!moduleName || !prop) { return; }

        const enabled = input.checked;
        input.disabled = true;
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/security/sharing-policies", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    tier: currentTier,
                    module_name: moduleName,
                    module_id: moduleId,
                    field,
                    enabled,
                }),
            });
            const json = await res.json();
            if (json?.success) {
                const target = cachedModules.find((m) => m.name === moduleName);
                if (target) { target[prop] = enabled; }
                syncHeaderBulkCheckboxes(getFilteredModules());
                notifyToast("success", __t("sharing_saved_toast"));
            } else {
                input.checked = !enabled;
                notifyToast("danger", json?.error?.message || __t("Error saving sharing policy."));
            }
        } catch (err) {
            input.checked = !enabled;
            console.error("[SharingManager] Toggle update failed:", err);
            notifyToast("danger", __t("Connection error while saving sharing policy."));
        } finally {
            input.disabled = false;
        }
    }

    async function handleBulkToggle(input) {
        const field = input.dataset.field || "";
        const prop = FIELD_PROP_MAP[field];
        if (!prop) { return; }
        const visible = getFilteredModules();
        const targets = visible.map((m) => m.name);
        if (targets.length === 0) { return; }

        const enabled = input.checked;
        input.disabled = true;
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/security/sharing-policies/bulk", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ tier: currentTier, field, enabled, modules: targets }),
            });
            const json = await res.json();
            if (json?.success) {
                cachedModules.forEach((m) => {
                    if (targets.includes(m.name)) { m[prop] = enabled; }
                });
                renderMatrixTable();
                notifyToast("success", __t("sharing_saved_toast"));
            } else {
                syncHeaderBulkCheckboxes(visible);
                notifyToast("danger", json?.error?.message || __t("Error saving sharing policy."));
            }
        } catch (err) {
            syncHeaderBulkCheckboxes(visible);
            console.error("[SharingManager] Bulk toggle failed:", err);
            notifyToast("danger", __t("Connection error while saving sharing policy."));
        } finally {
            input.disabled = false;
        }
    }

    function setTier(nextTier) {
        const slug = String(nextTier || "").toLowerCase();
        if (!isAcceptedTierSlug(slug) || slug === currentTier) { return; }
        currentTier = slug;
        fetchMatrixData();
    }

    function initListeners() {
        if (isInitialized) { return; }
        const container = document.getElementById("view-tree-container-system_sharing");
        if (!container) { return; }
        isInitialized = true;

        document.getElementById("sharing-manager-search")?.addEventListener("input", renderMatrixTable);
        document.getElementById("btn-sharing-refresh")?.addEventListener("click", fetchMatrixData);

        container.addEventListener("change", (e) => {
            const el = e.target;
            if (!(el instanceof HTMLInputElement)) { return; }
            if (el.classList.contains("sharing-module-toggle")) {
                handleSingleToggle(el);
            } else if (el.classList.contains("sharing-bulk-toggle")) {
                handleBulkToggle(el);
            }
        });
    }

    async function init() {
        currentTier = resolveInitialTier();
        initListeners();
        await fetchMatrixData();
    }

    globalThis.AmmonlySharingManager = {
        init,
        setTier,
        refreshMatrix: fetchMatrixData,
        getCurrentTier: () => currentTier,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            if (document.getElementById("view-tree-container-system_sharing")) { init(); }
        });
    } else if (document.getElementById("view-tree-container-system_sharing")) {
        init();
    }
})();
