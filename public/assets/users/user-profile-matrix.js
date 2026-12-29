/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/users/user-profile-matrix.js
 * @description User Profile Matrix read-only controller for system_users record detail view.
 */
(() => {
    /**
     * Sanitizes string for safe HTML insertion.
     *
     * @param {string} str Raw string.
     * @returns {string} Escaped HTML string.
     */
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    /**
     * Renders badge for boolean permission flag.
     *
     * @param {boolean} granted Permission granted status.
     * @returns {string} HTML markup.
     */
    function renderPermBadge(granted) {
        if (granted) {
            return `<span class="badge bg-success-subtle text-success p-1 px-2 border border-success-subtle"
                          title="Permission granted">
                        <i class="bi bi-check-lg fw-bold" aria-hidden="true"></i>
                    </span>`;
        }
        return `<span class="badge bg-danger-subtle text-danger p-1 px-2 border border-danger-subtle opacity-75"
                      title="Permission denied">
                    <i class="bi bi-x-lg fw-bold" aria-hidden="true"></i>
                </span>`;
    }

    /**
     * Renders badge for field-level permission.
     *
     * @param {string} perm Permission level ('edit'/'read_write', 'view'/'read_only', 'hide'/'no_access').
     * @returns {string} HTML markup.
     */
    function renderFieldBadge(perm) {
        if (perm === "read_write" || perm === "edit") {
            return `<span class="badge bg-success-subtle text-success border border-success-subtle">
                        <i class="bi bi-pencil-fill me-1" aria-hidden="true"></i>Read / Write
                    </span>`;
        }
        if (perm === "read_only" || perm === "view") {
            return `<span class="badge bg-info-subtle text-info border border-info-subtle">
                        <i class="bi bi-eye-fill me-1" aria-hidden="true"></i>Read Only
                    </span>`;
        }
        return `<span class="badge bg-danger-subtle text-danger border border-danger-subtle">
                    <i class="bi bi-slash-circle me-1" aria-hidden="true"></i>No Access
                </span>`;
    }

    /**
     * User Profile Permissions Matrix Controller.
     */
    class UserProfileMatrixController {
        /**
         * @param {HTMLElement} container Root container element.
         */
        constructor(container) {
            this.container = container;
            this.userId = Number.parseInt(container.dataset.userId || "0", 10);
            this.tbody = container.querySelector("#user-profile-matrix-tbody");
            this.search = container.querySelector("#user-profile-modules-search");
            this.btnExpandAll = container.querySelector("#btn-user-profile-expand-all");
            this.profileBadge = container.querySelector("#user-profile-name-badge");
            this.modules = [];
            this.allExpanded = false;
            this.loaded = false;
            this.isLoading = false;

            this.bindEvents();
        }

        /**
         * Binds user interaction events.
         */
        bindEvents() {
            if (this.search) {
                this.search.addEventListener("input", (e) => this.filter(e.target.value));
            }

            if (this.btnExpandAll) {
                this.btnExpandAll.addEventListener("click", () => this.toggleAllAccordions());
            }

            this.container.addEventListener("click", (e) => {
                const btn = e.target.closest(".btn-toggle-module-fields");
                if (btn) {
                    const modName = btn.dataset.module;
                    this.toggleModuleAccordion(modName, btn);
                }
            });
        }

        /**
         * Loads profile matrix data once if not already loaded.
         */
        async loadOnce() {
            if (this.loaded || this.isLoading) {
                return;
            }
            this.isLoading = true;
            try {
                await this.load();
                this.loaded = true;
            } finally {
                this.isLoading = false;
            }
        }

        /**
         * Loads profile matrix data from API.
         */
        async load() {
            if (!this.userId) {
                return;
            }

            try {
                const res = await globalThis.AmmonlyApiClient.get(
                    `/api/v1/users/${this.userId}/profile-matrix`,
                    { Accept: "application/json" }
                );
                const data = res?.data || {};
                this.modules = data.modules || [];

                if (this.profileBadge) {
                    const profileName = data.profile_name || "Default";
                    const isFullAccess = Boolean(data.has_full_access || profileName.includes("Full Access"));
                    if (isFullAccess) {
                        this.profileBadge.className =
                            "badge bg-warning-subtle text-warning border border-warning-subtle";
                        globalThis.AmmonlyDom.setChildren(this.profileBadge, [
                            globalThis.AmmonlyDom.icon("bi bi-shield-fill-check me-1"),
                            profileName,
                        ]);
                    } else {
                        this.profileBadge.className =
                            "badge bg-primary-subtle text-primary border border-primary-subtle";
                        globalThis.AmmonlyDom.setChildren(this.profileBadge, [
                            globalThis.AmmonlyDom.icon("bi bi-person-badge me-1"),
                            `Profile: ${profileName}`,
                        ]);
                    }
                }

                this.render();
            } catch (err) {
                if (this.tbody) {
                    globalThis.AmmonlyDom.emptyState(this.tbody, {
                        colSpan: 7,
                        className: "text-center py-4 text-danger",
                        icon: "bi bi-exclamation-triangle me-1",
                        message: `Loading error: ${err.message}`,
                    });
                }
            }
        }

        /**
         * Toggles single module accordion state.
         *
         * @param {string} modName Module machine name.
         * @param {HTMLElement} btn Toggle button.
         */
        toggleModuleAccordion(modName, btn) {
            const row = this.container.querySelector(`.user-fields-row[data-module="${modName}"]`);
            if (!row) {
                return;
            }
            const isHidden = row.classList.contains("d-none");
            row.classList.toggle("d-none", !isHidden);
            const icon = btn.querySelector("i");
            if (icon) {
                icon.className = isHidden ? "bi bi-chevron-up" : "bi bi-chevron-down";
            }
        }

        /**
         * Expands or collapses all module field accordions.
         */
        toggleAllAccordions() {
            this.allExpanded = !this.allExpanded;
            const fieldRows = this.container.querySelectorAll(".user-fields-row");
            const toggleBtns = this.container.querySelectorAll(".btn-toggle-module-fields i");

            for (const row of fieldRows) {
                row.classList.toggle("d-none", !this.allExpanded);
            }
            for (const icon of toggleBtns) {
                icon.className = this.allExpanded ? "bi bi-chevron-up" : "bi bi-chevron-down";
            }
            if (this.btnExpandAll) {
                const icon = this.btnExpandAll.querySelector("i");
                if (icon) {
                    icon.className = this.allExpanded ? "bi bi-arrows-collapse fs-4" : "bi bi-arrows-expand fs-4";
                }
            }
        }

        /**
         * Filters modules based on query.
         *
         * @param {string} query Search text.
         */
        filter(query) {
            const q = query.trim().toLowerCase();
            const rows = this.container.querySelectorAll(".user-profile-mod-row");

            for (const row of rows) {
                const modName = row.dataset.moduleName || "";
                const label = (row.dataset.moduleLabel || "").toLowerCase();
                const matches = q === "" || modName.toLowerCase().includes(q) || label.includes(q);
                row.classList.toggle("d-none", !matches);

                const fieldsRow = this.container.querySelector(`.user-fields-row[data-module="${modName}"]`);
                if (fieldsRow && !matches) {
                    fieldsRow.classList.add("d-none");
                }
            }
        }

        /**
         * Renders all modules and expandable field tables.
         */
        render() {
            if (!this.tbody) {
                return;
            }
            if (this.modules.length === 0) {
                globalThis.AmmonlyDom.emptyState(this.tbody, {
                    colSpan: 7,
                    className: "text-center py-4 text-secondary",
                    message: "No modules assigned to this profile.",
                });
                return;
            }

            globalThis.AmmonlyDom.setSanitizedHtml(
                this.tbody,
                this.modules.map((mod) => this.renderModuleBlock(mod)).join("")
            );
        }

        /**
         * Renders single module row and its hidden fields accordion.
         *
         * @param {object} mod Module descriptor.
         * @returns {string} HTML markup.
         */
        renderModuleBlock(mod) {
            const fields = mod.fields || [];
            const fieldsCount = fields.length;

            const modNameSafe = escapeHtml(mod.name);
            const modLabelSafe = escapeHtml(mod.label);
            const iconSafe = escapeHtml(mod.icon_class || 'bi bi-box');

            const modRow = `<tr class="user-profile-mod-row"
                                data-module-name="${modNameSafe}"
                                data-module-label="${modLabelSafe}">
                <td class="ps-3 align-middle">
                    <div class="d-flex align-items-center gap-2">
                        <i class="${iconSafe} fs-4 text-secondary" aria-hidden="true"></i>
                        <div>
                            <div class="fw-medium text-body">${modLabelSafe}</div>
                            <div class="small text-secondary font-monospace">${modNameSafe}</div>
                        </div>
                    </div>
                </td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_view)}</td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_create)}</td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_edit)}</td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_delete)}</td>
                <td class="text-center align-middle">
                    <span class="badge bg-secondary-subtle text-secondary">${fieldsCount} fields</span>
                </td>
                <td class="pe-3 text-end align-middle">
                    ${fieldsCount > 0 ? `
                        <button type="button"
                                class="btn btn-sm btn-ghost-secondary p-1 border-0 btn-toggle-module-fields"
                                data-module="${modNameSafe}"
                                title="Toggle field permissions"
                                aria-label="Toggle fields">
                            <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </button>
                    ` : ''}
                </td>
            </tr>`;

            const fieldsList = fields.map((f) => {
                const fLabelSafe = escapeHtml(f.label);
                const fKeySafe = escapeHtml(f.field_key);
                return `
                <div class="col-md-6 col-lg-4">
                    <div class="p-2 border rounded bg-body d-flex align-items-center justify-content-between gap-2">
                        <div class="text-truncate">
                            <div class="small fw-medium text-body text-truncate">${fLabelSafe}</div>
                            <div class="small text-secondary font-monospace">${fKeySafe}</div>
                        </div>
                        <div class="flex-shrink-0">${renderFieldBadge(f.permission)}</div>
                    </div>
                </div>`;
            }).join("");

            const fieldsRow = `<tr class="user-fields-row bg-body-tertiary d-none" data-module="${modNameSafe}">
                <td colspan="7" class="p-3">
                    <div class="small fw-semibold text-secondary mb-2">
                        <i class="bi bi-input-cursor-text me-1"></i>Field Permissions (${modLabelSafe}):
                    </div>
                    <div class="row g-2">${fieldsList}</div>
                </td>
            </tr>`;

            return modRow + fieldsRow;
        }
    }

    // Auto-initialize on tab activation or DOM ready
    function initUserProfileMatrix() {
        const panels = document.querySelectorAll(".user-profile-panel");
        for (const panel of panels) {
            let controller = panel._profileMatrixController;
            if (!controller) {
                controller = new UserProfileMatrixController(panel);
                panel._profileMatrixController = controller;
            }

            const tabPane = panel.closest(".tab-pane");
            const isVisible = !tabPane || tabPane.classList.contains("active");
            if (isVisible) {
                controller.loadOnce();
            }
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initUserProfileMatrix);
    } else {
        initUserProfileMatrix();
    }
    document.addEventListener?.("htmx:afterSwap", initUserProfileMatrix);

    globalThis.addEventListener("shown.bs.tab", (e) => {
        const targetSelector = e.target?.dataset?.bsTarget || e.target?.getAttribute("href");
        if (!targetSelector) {
            return;
        }
        const targetPane = document.querySelector(targetSelector);
        if (!targetPane) {
            return;
        }
        const panel = targetPane.querySelector(".user-profile-panel");
        if (panel) {
            initUserProfileMatrix();
            panel._profileMatrixController?.loadOnce();
        }
    });
    globalThis.AmmonlyUserProfileMatrix = Object.freeze({
        UserProfileMatrixController,
        initUserProfileMatrix,
    });
})();
