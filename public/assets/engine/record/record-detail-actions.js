/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-detail-actions.js
 * @description Handles record detail actions dropdown execution (e.g. clear cache, custom procedures).
 * @module EngineRecordDetailActions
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
     * Dispatches toast notification using global helper.
     *
     * @param {string} type Notification type ('success', 'warning', 'danger').
     * @param {string} message Message text.
     * @returns {void}
     */
    function notify(type, message) {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        } else if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification(type, message);
        }
    }

    async function handleClearCache(recordId, button) {
        const originalText = button.innerHTML;
        button.disabled = true;
        try {
            const response = await globalThis.AmmonlyApiClient.raw(
                prefixTierPath(`/api/v1/user/preferences/${recordId}/reset`), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            const result = await response.json();
            if (response.ok && result.status) notify("success", result.message || __t("Cache has been cleared."));
            else notify("danger", result.message || __t("Failed to clear cache."));
        } catch {
            notify("danger", __t("An error occurred while communicating with the server."));
        } finally {
            button.disabled = false;
            button.innerHTML = originalText;
        }
    }

    function resolveActiveTier(button) {
        if (button?.dataset?.tier) return String(button.dataset.tier);
        return String(document.body?.dataset?.managedTier || "");
    }

    async function handleUnlockLockout(recordId, button) {
        const originalHtml = button.innerHTML;
        button.disabled = true;
        try {
            const tier = resolveActiveTier(button);
            const response = await globalThis.AmmonlyApiClient.raw(
                prefixTierPath(`/api/v1/security/lockouts/${recordId}/unlock`),
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json", "Accept": "application/json",
                        "X-CSRF-Token": getCsrfToken(), "X-Requested-With": "XMLHttpRequest",
                        ...(tier ? { "X-Admin-Tier": tier } : {}),
                    },
                    body: JSON.stringify({ tier: tier || undefined }),
                }
            );
            const result = await response.json();
            if (response.ok && (result.status || result.success)) {
                notify("success", result.message || __t("Account lockout unlocked successfully."));
                globalThis.setTimeout(() => globalThis.location?.reload(), 400);
            } else {
                notify("danger", result.error || result.message || __t("Failed to unlock account lockout."));
            }
        } catch {
            notify("danger", __t("An error occurred while communicating with the server."));
        } finally {
            button.disabled = false;
            button.innerHTML = originalHtml;
        }
    }

    async function handleQuickStatusTransition(button) {
        const moduleName = (button.dataset.module || "").trim();
        const recordId = Number.parseInt(button.dataset.recordId || "0", 10);
        const fieldKey = (button.dataset.fieldKey || "").trim();
        const statusValue = button.dataset.statusValue ?? "";
        if (!moduleName || recordId <= 0 || !fieldKey || button.dataset.isCurrent === "1") return;

        const originalHtml = button.innerHTML;
        button.disabled = true;
        try {
            const tier = resolveActiveTier(button);
            const url = prefixTierPath(
                `/api/v1/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}`
            );
            const response = await globalThis.AmmonlyApiClient.raw(url, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json", "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(), "X-Requested-With": "XMLHttpRequest",
                    ...(tier ? { "X-Admin-Tier": tier } : {}),
                },
                body: JSON.stringify({ [fieldKey]: statusValue }),
            });
            const result = await response.json().catch(() => null);
            if (response.ok && result?.success !== false && result?.status !== false) {
                notify("success", result?.message || __t("Status updated successfully."));
                globalThis.setTimeout?.(() => globalThis.location?.reload?.(), 250);
            } else {
                notify("danger", result?.error || result?.message || __t("Failed to update status."));
            }
        } catch {
            notify("danger", __t("An error occurred while communicating with the server."));
        } finally {
            button.disabled = false;
            button.innerHTML = originalHtml;
        }
    }

    async function handleManualWorkflowExecution(button) {
        const workflowId = Number.parseInt(button.dataset.workflowId || "0", 10);
        const recordId = Number.parseInt(button.dataset.recordId || "0", 10);
        if (workflowId <= 0 || recordId <= 0) return;

        const originalHtml = button.innerHTML;
        button.disabled = true;
        try {
            const url = prefixTierPath(`/api/v1/workflows/${encodeURIComponent(workflowId)}/execute-manual`);
            const response = await globalThis.AmmonlyApiClient.raw(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json", "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(), "X-Requested-With": "XMLHttpRequest",
                },
                body: JSON.stringify({ record_id: recordId }),
            });
            const result = await response.json().catch(() => null);
            if (response.ok && result?.status !== false && result?.success !== false) {
                notify("success", result?.message || __t("Workflow executed successfully."));
                globalThis.setTimeout?.(() => globalThis.location?.reload?.(), 350);
            } else {
                notify("danger", result?.error || result?.message || __t("Failed to execute workflow."));
            }
        } catch {
            notify("danger", __t("An error occurred while communicating with the server."));
        } finally {
            button.disabled = false;
            button.innerHTML = originalHtml;
        }
    }

    /**
     * Dispatches action execution to matching handler.
     *
     * @param {HTMLButtonElement} button Clicked action element.
     * @returns {Promise<void>}
     */
    const prefixTierPath = (rawPath) => {
        if (globalThis.AmmonlyUtils?.prefixPath) {
            return globalThis.AmmonlyUtils.prefixPath(rawPath);
        }
        const base = document.body?.dataset?.basePath || "";
        return base && !rawPath.startsWith(`${base}/`) ? `${base}${rawPath}` : rawPath;
    };

    const SALES_CONVERSION_ROUTES = {
        "inquiry-convert-to-opportunity": (id) => prefixTierPath(`/inquiries/${id}/convert-to-opportunity`),
        "cart-convert-to-opportunity": (id) => prefixTierPath(`/carts/${id}/convert/opportunity`),
        "cart-convert-to-quote": (id) => prefixTierPath(`/carts/${id}/convert/quote`),
        "cart-convert-to-order": (id) => prefixTierPath(`/carts/${id}/convert/order`),
    };

    /**
     * Executes an Inquiries or Carts conversion action and safely redirects to the created record.
     *
     * @param {string} endpoint Target conversion POST endpoint.
     * @param {HTMLButtonElement} button Clicked action button.
     * @returns {Promise<void>}
     */
    async function handleSalesConversion(endpoint, button) {
        const originalHtml = button.innerHTML;
        button.disabled = true;

        try {
            const response = await globalThis.AmmonlyApiClient.raw(endpoint, {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest",
                },
                body: JSON.stringify({}),
            });

            const result = await response.json().catch(() => null);
            const redirectUrl = result?.redirect_url || response.headers?.get?.("HX-Redirect") || "";
            if (response.ok && (result?.status || redirectUrl)) {
                if (redirectUrl && globalThis.AmmonlySafeRedirector?.safeRedirect) {
                    globalThis.AmmonlySafeRedirector.safeRedirect(redirectUrl, prefixTierPath("/"));
                } else {
                    notify("success", __t("Conversion completed successfully."));
                }
            } else {
                notify("danger", result?.error || result?.message || __t("Record conversion failed."));
            }
        } catch {
            notify("danger", __t("An error occurred while communicating with the server."));
        } finally {
            button.disabled = false;
            button.innerHTML = originalHtml;
        }
    }

    async function dispatchBuiltinHandler(handlerKey, recordId, button) {
        if (handlerKey === "quick-status-transition") { await handleQuickStatusTransition(button); return true; }
        if (handlerKey === "execute-manual-workflow") { await handleManualWorkflowExecution(button); return true; }
        if (handlerKey === "engine-action-clear-cache" && recordId > 0) {
            await handleClearCache(recordId, button); return true;
        }
        if (handlerKey === "engine-action-unlock-lockout" && recordId > 0) {
            await handleUnlockLockout(recordId, button); return true;
        }
        const routeBuilder = SALES_CONVERSION_ROUTES[handlerKey];
        if (typeof routeBuilder === "function" && recordId > 0) {
            await handleSalesConversion(routeBuilder(recordId), button); return true;
        }
        return false;
    }

    async function executeAction(button) {
        const handlerKey = button.dataset.handlerKey || button.dataset.action || "";
        const recordId = Number.parseInt(button.dataset.recordId || "0", 10);
        const confirmationRequired = button.dataset.confirm === "true";
        const confirmationMessage = button.dataset.confirmMessage ||
            __t("Are you sure you want to perform this action?");

        if (confirmationRequired && !(await askConfirm(confirmationMessage))) {
            return;
        }
        if (await dispatchBuiltinHandler(handlerKey, recordId, button)) {
            return;
        }

        const customEvent = new CustomEvent("ammonly:record-action", {
            bubbles: true,
            cancelable: true,
            detail: {
                actionName: button.dataset.actionName,
                handlerKey,
                recordId,
                module: button.dataset.module,
            },
        });
        button.dispatchEvent(customEvent);
    }

    let isInitialized = false;

    /** Initializes global click delegation for record detail action buttons. */
    function init() {
        if (isInitialized) {
            return;
        }
        isInitialized = true;
        document.addEventListener("click", (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }
            const actionBtn = target.closest(
                ".btn-record-detail-action, .js-record-quick-status-btn, .js-record-manual-workflow-btn"
            );
            if (actionBtn instanceof HTMLButtonElement) {
                event.preventDefault();
                executeAction(actionBtn).catch(() => {
                    notify("danger", __t("An unexpected error occurred while performing the action."));
                });
            }
        });
    }

    globalThis.AmmonlyRecordDetailActions = {
        init,
        executeAction,
        handleQuickStatusTransition,
        handleManualWorkflowExecution,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
