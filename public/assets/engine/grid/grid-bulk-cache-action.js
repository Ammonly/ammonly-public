/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-bulk-cache-action.js
 * @description Handles bulk cache reset action for user and administrator DataGrids.
 * @module EngineGrid/BulkCacheAction
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Resolves the current CSRF token from DOM meta tags.
     *
     * @returns {string} CSRF token value or empty string.
     */
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute("content") || "" : "";
    }

    /**
     * Displays a toast notification using global toast service.
     *
     * @param {'success'|'danger'|'info'|'warning'} type Visual style.
     * @param {string} message Toast body text.
     * @param {string} title Optional title text.
     * @returns {void}
     */
    function showToast(type, message, title = "") {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message, title);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message, title);
        } else if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification(type, message, title);
        }
    }

    /**
     * Executes bulk cache reset for selected users/administrators.
     *
     * @param {string} moduleName Machine name of current module.
     * @param {HTMLButtonElement} button Clicked action trigger element.
     * @returns {Promise<void>}
     */
    async function executeBulkClearCache(moduleName, button) {
        const selectedIds = await (globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName) || []);
        if (selectedIds.length === 0) {
            showToast("warning", __t("Select at least one user."), __t("No selection"));
            return;
        }

        const confirmMsg = button?.dataset?.confirmMessage
            || `${__t("Are you sure you want to clear the cache for the selected (")}` +
                `${selectedIds.length}${__t(") users?")}`;

        if (!globalThis.confirm(confirmMsg)) {
            return;
        }

        const originalText = button ? button.innerHTML : "";
        if (button) {
            button.disabled = true;
        }

        try {
            const resp = await fetch("/api/v1/user/preferences/bulk-reset", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    user_ids: selectedIds,
                }),
            });

            const json = await resp.json();
            if (!resp.ok || !json.status) {
                throw new Error(json.message || `HTTP ${resp.status}`);
            }

            globalThis.AmmonlyGridSelection?.clearSelection(moduleName);
            showToast("success", json.message || __t("Cache reset successfully."), __t("Success"));

            const refreshBtn = document.getElementById(`btn-refresh-grid-${moduleName}`);
            if (refreshBtn) {
                setTimeout(() => refreshBtn.click(), 300);
            }
        } catch (err) {
            const errMsg = err instanceof Error ? err.message : String(err);
            showToast("danger", `${__t("Error:")} ${errMsg}`, __t("Cache reset error"));
        } finally {
            if (button) {
                button.disabled = false;
                button.innerHTML = originalText;
            }
        }
    }

    /**
     * Initializes click delegation for bulk cache clear buttons.
     *
     * @returns {void}
     */
    function initListeners() {
        document.addEventListener("click", (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }

            const btn = target.closest(
                '.btn-trigger-engine-bulk-clear-cache, [data-handler-key="engine-bulk-clear-cache"]'
            );
            if (!btn || !(btn instanceof HTMLButtonElement)) {
                return;
            }

            event.preventDefault();
            const moduleName = btn.dataset.module
                || btn.closest("[data-module]")?.dataset?.module
                || "";

            if (moduleName) {
                executeBulkClearCache(moduleName, btn).catch(() => {
                    showToast("danger", __t("An unexpected error occurred."), __t("Error"));
                });
            }
        });
    }

    globalThis.AmmonlyGridBulkCacheAction = {
        executeBulkClearCache,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initListeners);
    } else {
        initListeners();
    }
})();
