/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-lockout-actions.js
 * @description Handles single, row-menu, widget, and bulk unlock actions plus monitoring drill-down
 *              for the Account Lockouts module (#270 `account_lockouts`).
 * @module EngineGrid/LockoutActions
 */

(function () {
    const MODULE_NAME = "account_lockouts";
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    const showToast = (type, msg = "", title = "") =>
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast
            || globalThis.showToastNotification)?.(type, msg, title);

    function resolveActiveTier(element) {
        if (element?.dataset?.tier) {
            return String(element.dataset.tier);
        }
        const scriptEl = document.querySelector(`script[data-module="${MODULE_NAME}"]`);
        if (scriptEl?.dataset?.level) {
            return String(scriptEl.dataset.level);
        }
        const search = String(globalThis.location?.search || "");
        const match = /[?&](?:tier|level)=([^&#]+)/.exec(search);

        return match ? decodeURIComponent(match[1]) : "";
    }

    function refreshLockoutViews() {
        const refreshBtn = document.getElementById(`btn-refresh-grid-${MODULE_NAME}`);
        if (refreshBtn) {
            globalThis.setTimeout(() => refreshBtn.click(), 200);
        }
        if (globalThis.AmmonlyWidgetManager?.loadGridWidgets) {
            const gridContainer = document.getElementById(`view-grid-container-${MODULE_NAME}`);
            if (gridContainer && !gridContainer.classList.contains("d-none")) {
                globalThis.AmmonlyWidgetManager.loadGridWidgets(MODULE_NAME);
            }
        }
    }

    async function postLockoutAction(endpointPath, button, payload = {}) {
        const tier = resolveActiveTier(button);
        const resp = await globalThis.AmmonlyApiClient.raw(endpointPath, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-CSRF-Token": getCsrfToken(),
                ...(tier ? { "X-Admin-Tier": tier } : {}),
            },
            body: JSON.stringify({ ...payload, tier: tier || undefined }),
        });

        const json = await resp.json();
        if (!resp.ok || (!json.status && !json.success)) {
            throw new Error(json.error || json.message || `HTTP ${resp.status}`);
        }
        return json;
    }

    async function executeSingleUnlock(recordId, button) {
        const confirmMsg = button?.dataset?.confirmMessage
            || __t("Are you sure you want to unlock this account immediately?");
        if (button?.dataset?.confirm !== "false" && !(await askConfirm(confirmMsg))) {
            return;
        }

        const originalHtml = button ? button.innerHTML : "";
        if (button) {
            button.disabled = true;
        }

        try {
            const json = await postLockoutAction(`/api/v1/security/lockouts/${recordId}/unlock`, button);
            showToast("success", json.message || __t("Account lockout unlocked successfully."), __t("Success"));
            refreshLockoutViews();
        } catch (err) {
            const errMsg = err instanceof Error ? err.message : String(err);
            showToast("danger", errMsg, __t("Unlock failed"));
        } finally {
            if (button) {
                button.disabled = false;
                button.innerHTML = originalHtml;
            }
        }
    }

    async function executeBulkUnlock(moduleName, button) {
        const selectedIds = await (globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName) || []);
        if (selectedIds.length === 0) {
            showToast("warning", __t("Select at least one lockout record."), __t("No selection"));
            return;
        }

        const confirmMsg = button?.dataset?.confirmMessage
            || `${__t("Are you sure you want to unlock selected lockouts")} (${selectedIds.length})?`;
        if (!(await askConfirm(confirmMsg))) {
            return;
        }

        const originalHtml = button ? button.innerHTML : "";
        if (button) {
            button.disabled = true;
        }

        try {
            const json = await postLockoutAction("/api/v1/security/lockouts/bulk-unlock", button, {
                ids: selectedIds,
            });
            globalThis.AmmonlyGridSelection?.clearSelection(moduleName);
            showToast("success", json.message || __t("Selected lockouts unlocked."), __t("Success"));
            refreshLockoutViews();
        } catch (err) {
            const errMsg = err instanceof Error ? err.message : String(err);
            showToast("danger", errMsg, __t("Bulk unlock failed"));
        } finally {
            if (button) {
                button.disabled = false;
                button.innerHTML = originalHtml;
            }
        }
    }

    function injectRowUnlockMenuItem(dropdownTrigger) {
        const tr = dropdownTrigger.closest("tr");
        const menu = dropdownTrigger.parentElement?.querySelector("ul.dropdown-menu");
        if (!tr || !menu || menu.querySelector(".js-unlock-lockout-btn")) {
            return;
        }
        const checkbox = tr.querySelector(".engine-select-row-checkbox");
        const recordId = Number.parseInt(checkbox?.dataset?.recordId || "0", 10);
        if (!recordId || Number.isNaN(recordId)) {
            return;
        }
        const statusBadge = tr.querySelector('[data-field-key="status"][data-raw-value]');
        const isActive = statusBadge
            ? statusBadge.getAttribute("data-raw-value") === "active"
            : Boolean(tr.querySelector('[data-raw-value="active"], .badge.bg-danger-lt'));
        if (!isActive) {
            return;
        }

        const li = document.createElement("li");
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded js-unlock-lockout-btn";
        btn.dataset.recordId = String(recordId);
        const icon = document.createElement("i");
        icon.className = "bi bi-unlock-fill text-success";
        icon.setAttribute("aria-hidden", "true");
        const span = document.createElement("span");
        span.textContent = __t("Unlock Account");
        btn.appendChild(icon);
        btn.appendChild(span);
        li.appendChild(btn);

        const firstDivider = menu.querySelector("hr.dropdown-divider")?.closest("li");
        if (firstDivider) {
            menu.insertBefore(li, firstDivider);
        } else {
            menu.appendChild(li);
        }
    }

    function handleDrilldownFilterClick(trigger) {
        const filterKey = trigger.dataset.filterKey || "";
        const listBtn = document.querySelector(
            `#view-mode-selector-${MODULE_NAME} .engine-btn-view-mode[data-view-mode="list"]`
        );
        if (listBtn instanceof HTMLElement) {
            listBtn.click();
        }
        if (filterKey) {
            const tabLink = document.querySelector(
                `#filter-tabs-${MODULE_NAME} .engine-filter-tab-link[data-filter-key="${filterKey}"]`
            );
            if (tabLink instanceof HTMLElement) {
                globalThis.setTimeout(() => tabLink.click(), 80);
            }
        }
    }

    function initListeners() {
        document.addEventListener("show.bs.dropdown", (event) => {
            const target = event.target;
            if (target instanceof HTMLElement && target.closest(`#grid-table-${MODULE_NAME}`)) {
                injectRowUnlockMenuItem(target);
            }
        });

        document.addEventListener("click", (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }

            const bulkBtn = target.closest(
                '.btn-trigger-engine-bulk-unlock-lockouts, [data-handler-key="engine-bulk-unlock-lockouts"]'
            );
            if (bulkBtn instanceof HTMLButtonElement) {
                event.preventDefault();
                const modName = bulkBtn.dataset.module
                    || bulkBtn.closest("[data-module]")?.dataset?.module
                    || MODULE_NAME;
                executeBulkUnlock(modName, bulkBtn).catch(() => {
                    showToast("danger", __t("An unexpected error occurred."), __t("Error"));
                });
                return;
            }

            const singleBtn = target.closest(".js-unlock-lockout-btn");
            if (singleBtn instanceof HTMLButtonElement) {
                event.preventDefault();
                const recordId = Number.parseInt(singleBtn.dataset.recordId || "0", 10);
                if (recordId > 0) {
                    executeSingleUnlock(recordId, singleBtn).catch(() => {
                        showToast("danger", __t("An unexpected error occurred."), __t("Error"));
                    });
                }
                return;
            }

            const drillBtn = target.closest(".js-lockout-drilldown-filter");
            if (drillBtn instanceof HTMLElement) {
                event.preventDefault();
                handleDrilldownFilterClick(drillBtn);
            }
        });
    }

    globalThis.AmmonlyGridLockoutActions = {
        executeSingleUnlock,
        executeBulkUnlock,
        injectRowUnlockMenuItem,
        handleDrilldownFilterClick,
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initListeners);
    } else {
        initListeners();
    }
})();
