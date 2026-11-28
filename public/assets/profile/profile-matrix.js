/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file profile-matrix.js
 * @description Main controller for Profile Permissions Matrix, saving, filtering, and form synchronization.
 * @module ProfileMatrix
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils?.escapeHtml?.(s) ?? String(s ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;").replaceAll('"', "&quot;");
    const cssEsc = (v) => (globalThis.CSS?.escape ? globalThis.CSS.escape(String(v)) : String(v));

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    }

    function showStatus(indicator, text, tone = "success") {
        if (!indicator) return;
        indicator.className = `badge bg-${tone}-subtle text-${tone} ms-2`;
        indicator.textContent = text;
        indicator.classList.remove("d-none");

        if (tone === "success" || tone === "secondary") {
            setTimeout(() => {
                if (indicator.textContent === text) {
                    indicator.classList.add("d-none");
                }
            }, 2500);
        }
    }

    async function apiRequest(url, method = "GET", body = null) {
        const headers = {
            "Accept": "application/json",
            "X-CSRF-Token": getCsrfToken(),
            "X-Requested-With": "XMLHttpRequest",
        };
        const options = { method, headers, credentials: "same-origin" };

        if (body !== null) {
            headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(body);
        }

        const res = await fetch(url, options);
        if (!res.ok) {
            const err = await res.json().catch(() => ({ error: "Request failed" }));
            throw new Error(err.error || `HTTP ${res.status}`);
        }
        return res.json();
    }

    class ProfileseMatrixManager {
        constructor(container) {
            this.container = container;
            this.profileId = Number.parseInt(container.dataset.profileId || container.dataset.profilesId || "0", 10);
            this.tbody = container.querySelector("#profiles-matrix-tbody");
            this.search = container.querySelector("#profiles-modules-search");
            this.status = container.querySelector("#profiles-save-indicator");
            this.btnExpandAll = container.querySelector("#btn-profiles-expand-all");
            this.btnSave = container.querySelector("#btn-profiles-save");
            this.btnCancel = container.querySelector("#btn-profiles-cancel");
            this.scopeButtons = container.querySelectorAll(".profiles-matrix__scope-btn");
            this.modules = [];
            this.otherActions = [];
            this.webmailActions = [];
            this.originalSnapshot = this.snapshot();
            this.isDirty = false;
            this.activeScope = "all";

            this.bindEvents();
            this.bindRecordFormSync();
        }

        bindEvents() {
            this.search?.addEventListener("input", () => this.filter());
            this.btnExpandAll?.addEventListener("click", () => this.toggleAllAccordions());
            this.btnSave?.addEventListener("click", () => this.handleSave());
            this.btnCancel?.addEventListener("click", () => this.handleCancel());
            for (const btn of this.scopeButtons) {
                btn.addEventListener("click", (e) => this.handleScopeFilterClick(e.currentTarget));
            }
            this.container.addEventListener("click", (e) => this.handleContainerClick(e));

            const bulkHeaderCheckboxes = this.container.querySelectorAll(".profiles-matrix__bulk-checkbox");
            for (const cb of bulkHeaderCheckboxes) {
                cb.addEventListener("change", (e) => {
                    globalThis.AmmonlyProfileMatrixActions?.handleHeaderBulkChange(
                        this.modules,
                        e.target,
                        this.container
                    );
                    this.setDirty(true);
                });
            }
        }

        bindRecordFormSync() {
            const recordForm = document.getElementById("record-form");
            if (!recordForm) return;

            recordForm.addEventListener("submit", () => {
                if (recordForm.dataset.submittingMatrix === "1") return;
                const setVal = (name, val) => {
                    const inp = recordForm.querySelector(`input[name="${name}"]`);
                    if (inp) inp.value = val;
                };
                setVal("_matrix_dirty", this.isDirty ? "1" : "0");
                if (this.isDirty) {
                    setVal("_matrix_modules", JSON.stringify(this.getModulesPayload()));
                    setVal("_matrix_fields", JSON.stringify(this.getFieldsPayload()));
                    setVal("_matrix_actions", JSON.stringify(this.getActionsPayload()));
                }
            });
        }

        setDirty(dirty) {
            this.isDirty = dirty;
            if (this.btnSave) this.btnSave.classList.toggle("disabled", !dirty);
            if (this.btnCancel) this.btnCancel.classList.toggle("disabled", !dirty);
            if (dirty) showStatus(this.status, __t("Unsaved changes"), "warning");
        }

        async load() {
            if (!this.tbody) return;
            const endpoint = this.profileId > 0
                ? `/api/v1/profiles/${this.profileId}/matrix`
                : "/api/v1/profiles/0/matrix?default=1";
            try {
                const res = await apiRequest(endpoint);
                const data = res.data || res;
                this.modules = data.modules || [];
                this.otherActions = data.other_actions || [];
                this.webmailActions = data.webmail_actions || [];
                this.originalSnapshot = this.snapshot();
                this.render();
            } catch (err) {
                this.tbody.innerHTML = `
                    <tr><td colspan="6" class="text-center py-4 text-danger">
                        <i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>
                        Failed to load permissions: ${escapeHtml(err.message)}
                    </td></tr>`;
            }
        }

        renderScopedGroup(renderer, scopeKey, moduleList, onToggle) {
            if (moduleList.length === 0) return;
            renderer.renderSectionHeader(this.tbody, scopeKey, moduleList.length);
            for (const mod of moduleList) renderer.renderModuleRow(this.tbody, mod, onToggle);
        }

        render() {
            if (!this.tbody) return;
            this.tbody.innerHTML = "";
            const clientModules = this.modules.filter((m) => (m.scope === "client" || m.is_client));
            const adminModules = this.modules.filter((m) => (m.scope !== "client" && !m.is_client));
            const sync = globalThis.AmmonlyProfileMatrixSync;
            const renderer = globalThis.AmmonlyProfileMatrixRenderer;

            sync?.updateScopeIndicator(this.container, clientModules.length, adminModules.length);
            sync?.updateScopeCounters(this.container, this.modules.length, clientModules.length, adminModules.length);

            if (renderer) {
                const onToggle = () => sync?.updateExpandAllIcon(this.btnExpandAll, this.container);
                this.renderScopedGroup(renderer, "client", clientModules, onToggle);
                this.renderScopedGroup(renderer, "admin", adminModules, onToggle);
                if (this.webmailActions.length > 0) {
                    renderer.renderWebmailActionsSection(this.tbody, this.webmailActions);
                }
                if (this.otherActions.length > 0) {
                    renderer.renderOtherActionsSection(this.tbody, this.otherActions);
                }
            }

            requestAnimationFrame(() => {
                sync?.realignAllGliders(this.container);
                sync?.syncGlobalStates(this.container, this.modules);
                sync?.updateExpandAllIcon(this.btnExpandAll, this.container);
                this.applyCombinedFilter();
            });
        }

        handleContainerClick(e) {
            const tabBtn = e.target.closest(".profiles-matrix__accordion-btn[data-open-tab]");
            if (tabBtn) {
                const modName = tabBtn.dataset.module || "";
                const openTab = tabBtn.dataset.openTab || "";
                const navBtn = this.container.querySelector(`#tab-${cssEsc(openTab)}-${cssEsc(modName)}`);
                if (navBtn && globalThis.bootstrap?.Tab) {
                    globalThis.bootstrap.Tab.getOrCreateInstance(navBtn).show();
                } else if (navBtn) {
                    navBtn.click();
                }
            }

            const actions = globalThis.AmmonlyProfileMatrixActions;
            if (!actions) return;

            const handlers = [
                [".profiles-matrix__mfa-btn", (el) =>
                    actions.handleModuleMfaToggle(this.modules, el)],
                [".profiles-matrix__action-mfa-btn", (el) =>
                    actions.handleActionMfaToggle(this.modules, this.otherActions, el, this.webmailActions)],
                [".profiles-matrix__action-toggle", (el) =>
                    actions.handleActionToggle(this.modules, this.otherActions, el, this.webmailActions)],
                [".profiles-switch__btn:not(.btn-bulk-field)", (el) =>
                    actions.handleSwitchClick(this.modules, el, this.container)],
                [".profiles-matrix__btn-section-disable", (el) =>
                    actions.handleSectionDisable(this.modules, el.dataset.scope, this.container)],
                [".profiles-matrix__btn-section-enable", (el) =>
                    actions.handleSectionEnable(this.modules, el.dataset.scope, this.container)],
                [".btn-bulk-field", (el) =>
                    actions.handleBulkFieldClick(this.modules, el, this.container)],
                [".profiles-matrix__action-checkbox", (el) =>
                    actions.handleModuleActionChange(this.modules, el, this.container)],
            ];

            for (const [selector, handler] of handlers) {
                const matched = e.target.closest(selector);
                if (matched) {
                    handler(matched);
                    this.setDirty(true);
                    return;
                }
            }
        }

        getModulesPayload() {
            return this.modules.map((mod) => {
                const isCrud = Boolean(mod.is_crud ?? (mod.type === "crud"));
                return {
                    module_name: mod.module_name,
                    is_crud: isCrud,
                    can_view: Boolean(mod.can_view),
                    can_create: isCrud ? Boolean(mod.can_create) : false,
                    can_edit: isCrud ? Boolean(mod.can_edit) : false,
                    can_delete: isCrud ? Boolean(mod.can_delete) : false,
                    mfa_create: isCrud ? Boolean(mod.mfa_create) : false,
                    mfa_edit: isCrud ? Boolean(mod.mfa_edit) : false,
                    mfa_delete: isCrud ? Boolean(mod.mfa_delete) : false,
                };
            });
        }

        getFieldsPayload() {
            return this.modules.flatMap((mod) =>
                (mod.fields || []).map((f) => ({
                    module_name: mod.module_name,
                    field_key: f.field_key,
                    permission: f.permission || "edit",
                }))
            );
        }

        snapshot() {
            return {
                modules: structuredClone(this.modules),
                otherActions: structuredClone(this.otherActions),
                webmailActions: structuredClone(this.webmailActions),
            };
        }

        restoreSnapshot() {
            this.modules = structuredClone(this.originalSnapshot.modules);
            this.otherActions = structuredClone(this.originalSnapshot.otherActions);
            this.webmailActions = structuredClone(this.originalSnapshot.webmailActions);
        }

        getActionsPayload() {
            const mapAct = (act, module_name) => {
                const granted = Boolean(act.is_granted ?? act.is_permitted);
                return {
                    action_name: act.action_name,
                    module_name,
                    is_granted: granted,
                    is_permitted: granted,
                    require_mfa: Boolean(act.require_mfa),
                };
            };
            return [
                ...this.modules.flatMap((mod) => (mod.actions || []).map((act) => mapAct(act, mod.module_name))),
                ...(this.webmailActions || []).map((act) => mapAct(act, null)),
                ...(this.otherActions || []).map((act) => mapAct(act, null)),
            ];
        }

        submitRecordForm() {
            const recordForm = document.getElementById("record-form");
            const submitBtn = document.getElementById("btn-submit-record")
                || recordForm?.querySelector('button[type="submit"]');
            submitBtn?.click();
        }

        async handleSave() {
            if (!this.isDirty && this.profileId > 0) return;
            if (!this.profileId || this.profileId <= 0 || Number.isNaN(this.profileId)) {
                this.submitRecordForm();
                return;
            }

            showStatus(this.status, "Saving...", "warning");
            if (this.btnSave) this.btnSave.classList.add("disabled");

            try {
                await apiRequest(`/api/v1/profiles/${this.profileId}/matrix`, "POST", {
                    modules: this.getModulesPayload(),
                    fields: this.getFieldsPayload(),
                    actions: this.getActionsPayload(),
                });

                this.originalSnapshot = this.snapshot();
                this.setDirty(false);
                showStatus(this.status, "Saved successfully", "success");

                const recordForm = document.getElementById("record-form");
                if (recordForm?.dataset?.isDirty === "1") {
                    this.submitRecordForm();
                }
            } catch (err) {
                if (this.btnSave) this.btnSave.classList.remove("disabled");
                showStatus(this.status, `Save error: ${err.message}`, "danger");
            }
        }

        handleCancel() {
            if (!this.isDirty) return;
            this.restoreSnapshot();
            this.render();
            this.setDirty(false);
            showStatus(this.status, "Changes reverted", "secondary");
        }

        handleScopeFilterClick(btn) {
            globalThis.AmmonlyProfileMatrixFilter?.handleScopeFilterClick(this.container, btn, (scope) => {
                this.activeScope = scope;
                this.applyCombinedFilter();
            });
        }

        applyCombinedFilter() {
            const searchVal = this.search?.value || "";
            globalThis.AmmonlyProfileMatrixFilter?.applyCombinedFilter(this.container, searchVal, this.activeScope);
        }

        filter() { this.applyCombinedFilter(); }
        realignAllGliders() { globalThis.AmmonlyProfileMatrixSync?.realignAllGliders(this.container); }
        toggleAllAccordions() {
            globalThis.AmmonlyProfileMatrixFilter?.toggleAllAccordions(this.container, this.btnExpandAll);
        }
    }

    function initProfilePanels() {
        const panels = document.querySelectorAll(".profiles-panel[data-profile-id], .profiles-panel[data-profiles-id]");
        for (const p of panels) {
            if (!p._profileMatrixManager) {
                p._profileMatrixManager = new ProfileseMatrixManager(p);
                p._profileMatrixManager.load();
            } else {
                p._profileMatrixManager.realignAllGliders();
            }
        }
    }

    document.readyState === "loading"
        ? document.addEventListener("DOMContentLoaded", initProfilePanels)
        : initProfilePanels();

    globalThis.addEventListener("shown.bs.tab", (e) => {
        const sel = e.target?.dataset?.bsTarget || e.target?.getAttribute("href");
        const panel = sel ? document.querySelector(sel)?.querySelector(".profiles-panel") : null;
        if (panel) {
            initProfilePanels();
            panel._profileMatrixManager?.realignAllGliders();
        }
    });

    document.addEventListener("htmx:afterOnLoad", initProfilePanels);
    document.addEventListener("htmx:afterSwap", initProfilePanels);
})();
