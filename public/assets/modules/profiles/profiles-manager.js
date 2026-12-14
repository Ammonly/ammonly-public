/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file profiles-manager.js
 * @description Interactive visual controller for security profiles and permission matrix management.
 * @module Modules/Profiles/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function resolveInitialTierId() {
        const p = new URLSearchParams(globalThis.location.search);
        const raw = (p.get("tier") || p.get("tier_id") || document.body?.dataset?.activeTierId || "").toLowerCase();
        if (globalThis.AmmonlyUtils?.resolveTierId) { return globalThis.AmmonlyUtils.resolveTierId(raw, "1"); }
        if (/^\d+$/.test(raw)) { return raw; }
        return ({ shop: "4", crm: "3", user: "3", helpdesk: "2", tenant: "2" })[raw] || "1";
    }

    let currentProfileId = 1;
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
        if (globalThis.AmmonlyProfilesRenderers?.notifyToast) {
            globalThis.AmmonlyProfilesRenderers.notifyToast(type, message);
            return;
        }
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(message, type);
        }
    }

    function resolveInitialProfileId() {
        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        const raw = Number.parseInt(urlParams.get("record_id") || urlParams.get("profile_id") || "0", 10);
        return Number.isNaN(raw) || raw <= 0 ? 0 : raw;
    }

    function updateHeaderRecordLink() {
        const btn = document.getElementById("btn-profiles-open-record");
        const container = document.getElementById("view-tree-container-system_profiles");
        if (!btn || !container) { return; }
        const routeUrl = container.dataset.routeUrl || "/system/profiles";
        const hasId = currentProfileId > 0;
        if (hasId) {
            btn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(currentProfileId))}`);
        }
        btn.classList.toggle("d-none", !hasId);
        btn.classList.toggle("d-inline-flex", hasId);
    }

    async function loadProfilesList(preferredId = 0) {
        const select = document.getElementById("profiles-manager-select");
        if (!(select instanceof HTMLSelectElement)) { return; }
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/profiles", {
                headers: { "Accept": "application/json" },
            });
            const json = await res.json();
            if (!json.success || !Array.isArray(json.data) || json.data.length === 0) {
                select.innerHTML = '<option value="1">Administrator</option>';
                currentProfileId = 1;
                updateHeaderRecordLink();
                return;
            }
            select.innerHTML = "";
            json.data.forEach((p) => {
                const opt = document.createElement("option");
                opt.value = String(p.id);
                opt.textContent = `${p.name} (${p.code || "ID: " + p.id})`;
                select.appendChild(opt);
            });
            const hasPreferred = preferredId > 0 && json.data.some((p) => Number(p.id) === preferredId);
            if (hasPreferred) {
                select.value = String(preferredId);
            }
            currentProfileId = Number.parseInt(select.value, 10) || 1;
        } catch {
            select.innerHTML = '<option value="1">Administrator</option>';
            currentProfileId = 1;
        }
        updateHeaderRecordLink();
    }

    async function fetchMatrixData() {
        showLoading(true);
        try {
            const url = `/api/v1/profiles/${currentProfileId}/matrix?scope=all`;
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
            const json = await res.json();
            if (json.success && json.data && Array.isArray(json.data.modules)) {
                cachedMatrix = json.data.modules;
                globalThis.AmmonlyProfilesRenderers?.updateTierCounts(cachedMatrix);
                renderMatrixTable();
            } else {
                notifyToast("danger", json.error || __t("Failed to load permissions."));
            }
        } catch {
            notifyToast("danger", __t("Server connection error while fetching matrix."));
        } finally {
            showLoading(false);
        }
    }

    function showLoading(show) {
        const spinner = document.getElementById("profiles-loading-spinner");
        const table = document.getElementById("profiles-matrix-table");
        if (spinner) { spinner.classList.toggle("d-none", !show); }
        if (table) { table.classList.toggle("opacity-50", show); }
    }

    function renderMatrixTable() {
        const tbody = document.getElementById("profiles-matrix-tbody");
        const emptyState = document.getElementById("profiles-empty-state");
        if (!tbody) { return; }
        tbody.innerHTML = "";

        const searchInput = document.getElementById("profiles-manager-search");
        const query = (searchInput instanceof HTMLInputElement ? searchInput.value : "").toLowerCase().trim();
        const filtered = cachedMatrix.filter((m) => {
            const matchesTier = (currentTierId === "all" || String(m.tier_id) === currentTierId);
            const matchesQuery = query === "" || m.label.toLowerCase().includes(query)
                || m.name.toLowerCase().includes(query);
            return matchesTier && matchesQuery;
        });

        if (filtered.length === 0) {
            emptyState?.classList.remove("d-none");
            return;
        }
        emptyState?.classList.add("d-none");

        filtered.forEach((m) => {
            if (globalThis.AmmonlyProfilesRenderers) {
                tbody.appendChild(globalThis.AmmonlyProfilesRenderers.buildModuleRow(m));
                if (m.is_crud && Array.isArray(m.fields) && m.fields.length > 0) {
                    tbody.appendChild(globalThis.AmmonlyProfilesRenderers.buildFieldsSubRow(m));
                }
                if (Array.isArray(m.actions) && m.actions.length > 0
                    && typeof globalThis.AmmonlyProfilesRenderers.buildActionsSubRow === "function") {
                    tbody.appendChild(globalThis.AmmonlyProfilesRenderers.buildActionsSubRow(m));
                }
            }
        });
    }

    async function postProfileMutation(suffix, payload, okMsg, errMsg, connErrMsg) {
        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/profiles/${currentProfileId}/${suffix}`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const json = await res.json();
            if (json.success) {
                notifyToast("success", okMsg);
                return true;
            }
            notifyToast("danger", json.error || errMsg);
        } catch {
            notifyToast("danger", connErrMsg);
        }
        return false;
    }

    function syncShieldBtnDom(btn, isActive) {
        btn.dataset.mfaActive = isActive ? "1" : "0";
        btn.classList.toggle("btn-warning", isActive);
        btn.classList.toggle("btn-ghost-secondary", !isActive);
        const icon = btn.querySelector("i.bi");
        if (icon) {
            icon.classList.toggle("bi-shield-lock-fill", isActive);
            icon.classList.toggle("bi-shield-lock", !isActive);
        }
    }

    async function saveModuleRow(row, moduleName) {
        const isChecked = (act) => Boolean(row.querySelector(`[data-action="${act}"]`)?.checked);
        const isMfa = (op) => row.querySelector(`[data-mfa-op="${op}"]`)?.dataset?.mfaActive === "1";
        const payload = {
            module_name: moduleName,
            can_view: isChecked("can_view"),
            can_create: isChecked("can_create"),
            can_edit: isChecked("can_edit"),
            can_delete: isChecked("can_delete"),
            mfa_create: isMfa("mfa_create"),
            mfa_edit: isMfa("mfa_edit"),
            mfa_delete: isMfa("mfa_delete"),
        };
        const cached = cachedMatrix.find((m) => m.name === moduleName);
        if (cached) Object.assign(cached, payload);
        const ok = await postProfileMutation(
            "module",
            payload,
            `${__t("Updated permission for module:")} ${moduleName}.`,
            __t("Error saving permissions."),
            __t("Connection error while saving.")
        );
        if (ok) {
            row.classList.add("profiles-row-success-flash");
            setTimeout(() => row.classList.remove("profiles-row-success-flash"), 1200);
        }
    }

    async function handleModuleSwitchChange(e) {
        const sw = e.target instanceof Element ? e.target.closest(".profiles-perm-switch") : null;
        if (!(sw instanceof HTMLElement)) { return; }
        const moduleName = sw.dataset.module || "";
        const row = document.getElementById(`row-module-${moduleName}`);
        if (row && moduleName) await saveModuleRow(row, moduleName);
    }

    async function handleFieldRadioChange(e) {
        const radio = e.target instanceof Element ? e.target.closest(".field-perm-radio") : null;
        if (!(radio instanceof HTMLInputElement)) { return; }
        const fieldKey = radio.dataset.field;
        const permission = radio.value;
        await postProfileMutation(
            "field",
            { module_name: radio.dataset.module, field_key: fieldKey, permission: permission },
            `${__t("Updated field:")} ${fieldKey} (${permission}).`,
            __t("Error saving field."),
            __t("Connection error while saving field.")
        );
    }

    async function saveActionRow(moduleName, actionName, isPermitted, requireMfa) {
        const cachedMod = cachedMatrix.find((m) => m.name === moduleName);
        const cachedAct = (cachedMod?.actions || []).find((a) => (a.action_name || a.name) === actionName);
        if (cachedAct) {
            cachedAct.is_permitted = isPermitted;
            cachedAct.require_mfa = requireMfa;
        }
        await postProfileMutation(
            "action",
            { module_name: moduleName, action_name: actionName, is_permitted: isPermitted, require_mfa: requireMfa },
            `${__t("Updated action:")} ${actionName}.`,
            __t("Error saving action."),
            __t("Connection error while saving action.")
        );
    }

    async function handleActionSwitchChange(e) {
        const sw = e.target instanceof Element ? e.target.closest(".action-perm-switch") : null;
        if (!(sw instanceof HTMLInputElement)) { return; }
        const actionName = sw.dataset.actionName || "";
        if (!actionName) { return; }
        const mfaBtn = sw.closest("td")?.querySelector(".action-mfa-toggle");
        await saveActionRow(sw.dataset.module || null, actionName, sw.checked, mfaBtn?.dataset?.mfaActive === "1");
    }

    async function handleMfaButtonClick(e) {
        const modBtn = e.target instanceof Element ? e.target.closest(".profiles-mfa-toggle") : null;
        if (modBtn instanceof HTMLElement) {
            syncShieldBtnDom(modBtn, modBtn.dataset.mfaActive !== "1");
            const modName = modBtn.dataset.module || "";
            const row = document.getElementById(`row-module-${modName}`);
            if (row && modName) await saveModuleRow(row, modName);
            return true;
        }
        const actBtn = e.target instanceof Element ? e.target.closest(".action-mfa-toggle") : null;
        if (actBtn instanceof HTMLElement) {
            const nextMfa = actBtn.dataset.mfaActive !== "1";
            syncShieldBtnDom(actBtn, nextMfa);
            const sw = actBtn.closest("td")?.querySelector(".action-perm-switch");
            const actionName = actBtn.dataset.actionName || "";
            if (actionName) {
                await saveActionRow(actBtn.dataset.module || null, actionName, Boolean(sw?.checked), nextMfa);
            }
            return true;
        }
        return false;
    }

    async function handleBulkModuleClick(e) {
        const btn = e.target instanceof Element ? e.target.closest(".btn-profiles-bulk") : null;
        if (!(btn instanceof HTMLElement)) { return; }
        const action = btn.dataset.action;
        const currentVal = btn.dataset.state !== "1";
        btn.dataset.state = currentVal ? "1" : "0";
        const ok = await postProfileMutation(
            "bulk-module",
            { action: action, value: currentVal },
            `${__t("Bulk updated permission:")} ${action}.`,
            __t("Bulk operation error."),
            __t("Connection error during bulk operation.")
        );
        if (ok) await fetchMatrixData();
    }

    function initListeners() {
        if (isInitialized) { return; }
        isInitialized = true;
        const container = document.getElementById("view-tree-container-system_profiles");
        if (!container) { return; }

        document.getElementById("profiles-manager-select")?.addEventListener("change", (e) => {
            const target = e.target;
            if (target instanceof HTMLSelectElement) {
                currentProfileId = Number.parseInt(target.value, 10) || 1;
                updateHeaderRecordLink();
                fetchMatrixData();
            }
        });

        container.querySelectorAll(".profiles-manager-tier-btn").forEach((btn) => {
            if (!(btn instanceof HTMLElement)) { return; }
            btn.addEventListener("click", () => {
                container.querySelectorAll(".profiles-manager-tier-btn").forEach((b) => {
                    b.classList.remove("active");
                    b.setAttribute("aria-selected", "false");
                });
                btn.classList.add("active");
                btn.setAttribute("aria-selected", "true");
                currentTierId = btn.dataset.tierId || "1";
                renderMatrixTable();
            });
        });

        document.getElementById("profiles-manager-search")?.addEventListener("input", renderMatrixTable);
        document.getElementById("btn-profiles-refresh")?.addEventListener("click", fetchMatrixData);

        let allExpanded = false;
        document.getElementById("btn-profiles-expand-all")?.addEventListener("click", () => {
            allExpanded = !allExpanded;
            container.querySelectorAll(".profiles-field-subrow").forEach((sr) => {
                sr.classList.toggle("d-none", !allExpanded);
            });
        });

        let allActionsExpanded = false;
        document.getElementById("btn-profiles-expand-all-actions")?.addEventListener("click", () => {
            allActionsExpanded = !allActionsExpanded;
            container.querySelectorAll(".profiles-action-subrow").forEach((sr) => {
                sr.classList.toggle("d-none", !allActionsExpanded);
            });
        });

        container.addEventListener("click", async (e) => {
            if (await handleMfaButtonClick(e)) { return; }
            const target = e.target;
            const toggleBtn = target instanceof Element
                ? target.closest(".btn-toggle-fields, .btn-toggle-actions")
                : null;
            if (toggleBtn instanceof HTMLElement) {
                const targetId = toggleBtn.dataset.target;
                const subRow = targetId ? document.getElementById(targetId) : null;
                if (subRow) {
                    subRow.classList.toggle("d-none");
                    const icon = toggleBtn.querySelector("i.bi-chevron-down, i.bi-chevron-up");
                    if (icon) {
                        icon.classList.toggle("bi-chevron-down", subRow.classList.contains("d-none"));
                        icon.classList.toggle("bi-chevron-up", !subRow.classList.contains("d-none"));
                    }
                }
                return;
            }
            handleBulkModuleClick(e);
        });

        container.addEventListener("change", (e) => {
            handleModuleSwitchChange(e);
            handleFieldRadioChange(e);
            handleActionSwitchChange(e);
        });
    }

    async function init() {
        initListeners();
        await loadProfilesList(resolveInitialProfileId());
        await fetchMatrixData();
    }

    globalThis.AmmonlyProfilesManager = { init };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            if (document.getElementById("view-tree-container-system_profiles")) {
                init();
            }
        });
    } else if (document.getElementById("view-tree-container-system_profiles")) {
        init();
    }
})();
