/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-bulk-cache-action.js
 * @description Handles bulk cache reset action for user and administrator DataGrids.
 * @module EngineGrid/BulkCacheAction
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    /**
     * Resolves the current CSRF token from DOM meta tags.
     *
     * @returns {string} CSRF token value or empty string.
     */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Displays a toast notification using global toast service.
     *
     * @param {'success'|'danger'|'info'|'warning'} type Visual style.
     * @param {string} message Toast body text.
     * @param {string} title Optional title text.
     * @returns {void}
     */
    const showToast = (type, msg = "", title = "") =>
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast
            || globalThis.showToastNotification)?.(type, msg, title);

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

        if (!(await askConfirm(confirmMsg))) {
            return;
        }

        const originalText = button ? button.innerHTML : "";
        if (button) {
            button.disabled = true;
        }

        try {
            const resp = await globalThis.AmmonlyApiClient.raw("/api/v1/user/preferences/bulk-reset", {
                method: "POST",
                body: {
                    user_ids: selectedIds,
                },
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
