/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/users/user-access-matrix.js
 * @description User Access Matrix read-only controller for system_users record detail view.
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
                          title="Access granted">
                        <i class="bi bi-check-lg fw-bold" aria-hidden="true"></i>
                    </span>`;
        }
        return `<span class="badge bg-danger-subtle text-danger p-1 px-2 border border-danger-subtle opacity-75"
                      title="No access">
                    <i class="bi bi-x-lg fw-bold" aria-hidden="true"></i>
                </span>`;
    }

    /**
     * User Access Matrix Controller.
     */
    class UserAccessMatrixController {
        /**
         * @param {HTMLElement} container Root container element.
         */
        constructor(container) {
            this.container = container;
            this.userId = Number.parseInt(container.dataset.userId || "0", 10);
            this.tbody = container.querySelector("#user-access-matrix-tbody");
            this.search = container.querySelector("#user-access-modules-search");
            this.filterBtns = container.querySelectorAll(".user-access-filter-btn");
            this.activeFilter = "all";
            this.modules = [];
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

            for (const btn of this.filterBtns) {
                btn.addEventListener("click", () => {
                    for (const b of this.filterBtns) {
                        b.classList.remove("active");
                    }
                    btn.classList.add("active");
                    this.activeFilter = btn.dataset.filter || "all";
                    this.filter(this.search?.value || "");
                });
            }
        }

        /**
         * Loads precalculated access permissions once.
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
         * Loads precalculated access permissions from API.
         */
        async load() {
            if (!this.userId) {
                return;
            }

            try {
                const res = await globalThis.AmmonlyApiClient.get(
                    `/api/v1/users/${this.userId}/access-matrix`,
                    { Accept: "application/json" }
                );
                this.modules = res?.data?.modules || [];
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
         * Filters visible rows based on search input and active category.
         *
         * @param {string} query Search text.
         */
        filter(query) {
            const q = query.trim().toLowerCase();
            const rows = this.container.querySelectorAll(".user-access-row");

            for (const row of rows) {
                const name = (row.dataset.moduleName || "").toLowerCase();
                const label = (row.dataset.moduleLabel || "").toLowerCase();
                const isCrud = row.dataset.isCrud === "true";
                const hasRead = row.dataset.canRead === "true";

                let matchesFilter = true;
                if ((this.activeFilter === "crud" && !isCrud) || (this.activeFilter === "granted" && !hasRead)) {
                    matchesFilter = false;
                }

                const matchesQuery = q === "" || name.includes(q) || label.includes(q);
                row.classList.toggle("d-none", !matchesFilter || !matchesQuery);
            }
        }

        /**
         * Renders all module rows into tbody.
         */
        render() {
            if (!this.tbody) {
                return;
            }

            if (this.modules.length === 0) {
                globalThis.AmmonlyDom.emptyState(this.tbody, {
                    colSpan: 7,
                    className: "text-center py-4 text-secondary",
                    message: "No active modules found in system.",
                });
                return;
            }

            globalThis.AmmonlyDom.setSanitizedHtml(
                this.tbody,
                this.modules.map((mod) => this.renderModuleRow(mod)).join("")
            );
        }

        /**
         * Renders a single module row markup.
         *
         * @param {object} mod Module access descriptor.
         * @returns {string} HTML markup.
         */
        renderModuleRow(mod) {
            const isCrud = Boolean(mod.is_crud);
            const canRead = Boolean(mod.can_read);
            const typeBadge = isCrud
                ? `<span class="badge bg-primary-subtle text-primary border border-primary-subtle">CRUD</span>`
                : `<span class="badge bg-secondary-subtle text-secondary border">System</span>`;

            const modNameSafe = escapeHtml(mod.module_name);
            const modLabelSafe = escapeHtml(mod.label);
            const iconSafe = escapeHtml(mod.icon_class || 'bi bi-box');
            const levelSafe = escapeHtml(mod.level_label || mod.base_level || '');
            const scopeSafe = escapeHtml(mod.scope_label || 'No permissions');

            return `<tr class="user-access-row"
                        data-module-name="${modNameSafe}"
                        data-module-label="${modLabelSafe}"
                        data-is-crud="${isCrud}"
                        data-can-read="${canRead}">
                <td class="ps-3 align-middle">
                    <div class="d-flex align-items-center gap-2">
                        <i class="${iconSafe} fs-4 text-secondary" aria-hidden="true"></i>
                        <div>
                            <div class="fw-medium text-body">${modLabelSafe}</div>
                            <div class="small text-secondary font-monospace">${modNameSafe}</div>
                        </div>
                        <div class="ms-1">${typeBadge}</div>
                    </div>
                </td>
                <td class="text-center align-middle">
                    <span class="badge bg-body-tertiary text-body border">${levelSafe}</span>
                </td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_read)}</td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_create)}</td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_edit)}</td>
                <td class="text-center align-middle">${renderPermBadge(mod.can_delete)}</td>
                <td class="pe-3 align-middle">
                    <div class="d-flex align-items-center gap-1">
                        <i class="bi bi-diagram-2 text-primary opacity-75" aria-hidden="true"></i>
                        <span class="small text-secondary">${scopeSafe}</span>
                    </div>
                </td>
            </tr>`;
        }
    }

    // Auto-initialize on tab activation or DOM ready
    function initUserAccessMatrix() {
        const panels = document.querySelectorAll(".user-access-panel");
        for (const panel of panels) {
            let controller = panel._matrixController;
            if (!controller) {
                controller = new UserAccessMatrixController(panel);
                panel._matrixController = controller;
            }

            const tabPane = panel.closest(".tab-pane");
            const isVisible = !tabPane || tabPane.classList.contains("active");
            if (isVisible) {
                controller.loadOnce();
            }
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initUserAccessMatrix);
    } else {
        initUserAccessMatrix();
    }
    document.addEventListener?.("htmx:afterSwap", initUserAccessMatrix);

    globalThis.addEventListener("shown.bs.tab", (e) => {
        const targetSelector = e.target?.dataset?.bsTarget || e.target?.getAttribute("href");
        if (!targetSelector) {
            return;
        }
        const targetPane = document.querySelector(targetSelector);
        if (!targetPane) {
            return;
        }
        const panel = targetPane.querySelector(".user-access-panel");
        if (panel) {
            initUserAccessMatrix();
            panel._matrixController?.loadOnce();
        }
    });
    globalThis.AmmonlyUserAccessMatrix = {
        UserAccessMatrixController,
        escapeHtml,
        renderPermBadge,
    };
})();
