/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-tabs-manager.js
 * @description Manages user-defined Grid & Dashboard tabs (create, rename, delete) and moving widgets across tabs.
 * @module EngineGrid/TabsManager
 */
(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const notify = (type, msg) =>
        (globalThis.AmmonlyUtils?.showToast || globalThis.AmmonlyWidgetManager?.showToast || globalThis.showToast)?.(
            type === "danger" ? msg : type,
            type
        );

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function withTierParam(url) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(url) : url;
    }

    function safeNavigate(url) {
        if (!url) {
            globalThis.location.reload();
            return;
        }
        if (typeof globalThis.AmmonlySafeRedirector?.redirect === "function") {
            globalThis.AmmonlySafeRedirector.redirect(url);
            return;
        }
        if (typeof globalThis.AmmonlySafeRedirector?.safeRedirect === "function") {
            globalThis.AmmonlySafeRedirector.safeRedirect(url, "/");
            return;
        }
        globalThis.location.reload();
    }

    function resolveActiveModuleName(triggerEl) {
        if (triggerEl?.dataset?.module) {
            return triggerEl.dataset.module;
        }
        const section = document.querySelector(".engine-module-section[data-module-name]");
        if (section?.dataset?.moduleName) {
            return section.dataset.moduleName;
        }
        return "dashboard";
    }

    function showBootstrapModal(id) {
        const el = document.getElementById(id);
        if (!el || !root.bootstrap?.Modal) return null;
        const modal = root.bootstrap.Modal.getOrCreateInstance(el);
        modal.show();
        return modal;
    }

    function hideBootstrapModal(id) {
        const el = document.getElementById(id);
        if (el && root.bootstrap?.Modal) {
            root.bootstrap.Modal.getInstance(el)?.hide();
        }
    }

    function openCreateTabModal(triggerEl) {
        const moduleName = resolveActiveModuleName(triggerEl);
        const titleEl = document.getElementById("modal-grid-tab-editor-title");
        const idInput = document.getElementById("grid-tab-editor-id");
        const modInput = document.getElementById("grid-tab-editor-module");
        const labelInput = document.getElementById("grid-tab-editor-label");
        const iconSelect = document.getElementById("grid-tab-editor-icon");
        const sharedCheck = document.getElementById("grid-tab-editor-shared");

        if (titleEl) titleEl.textContent = __t("Add Grid Tab");
        if (idInput) idInput.value = "";
        if (modInput) modInput.value = moduleName;
        if (labelInput) labelInput.value = "";
        if (iconSelect) iconSelect.value = "bi bi-grid-1x2";
        if (sharedCheck) sharedCheck.checked = false;
        showBootstrapModal("modal-grid-tab-editor");
        setTimeout(() => labelInput?.focus(), 120);
    }

    function openRenameTabModal(triggerEl) {
        const tabId = triggerEl?.dataset?.tabId || "";
        if (!tabId) return;
        const titleEl = document.getElementById("modal-grid-tab-editor-title");
        const idInput = document.getElementById("grid-tab-editor-id");
        const modInput = document.getElementById("grid-tab-editor-module");
        const labelInput = document.getElementById("grid-tab-editor-label");
        const iconSelect = document.getElementById("grid-tab-editor-icon");
        const sharedCheck = document.getElementById("grid-tab-editor-shared");

        if (titleEl) titleEl.textContent = __t("Rename Grid Tab");
        if (idInput) idInput.value = String(tabId);
        if (modInput) modInput.value = resolveActiveModuleName(triggerEl);
        if (labelInput) labelInput.value = triggerEl.dataset.tabLabel || "";
        if (iconSelect && triggerEl.dataset.tabIcon) iconSelect.value = triggerEl.dataset.tabIcon;
        if (sharedCheck) sharedCheck.checked = triggerEl.dataset.tabShared === "1";
        showBootstrapModal("modal-grid-tab-editor");
        setTimeout(() => labelInput?.focus(), 120);
    }

    function buildSaveTabSpec(idVal, moduleName, label, iconClass, isShared) {
        const isUpdate = idVal !== "";
        const endpoint = isUpdate
            ? `/api/v1/engine/grid-tabs/${encodeURIComponent(idVal)}`
            : "/api/v1/engine/grid-tabs";
        const method = isUpdate ? "PUT" : "POST";
        const payload = isUpdate
            ? { label, icon_class: iconClass, is_shared: isShared }
            : { module: moduleName, label, icon_class: iconClass, is_shared: isShared };
        return { isUpdate, endpoint, method, payload };
    }

    function navigateAfterCreateTab(moduleName, createdId) {
        const targetUrl = moduleName === "dashboard"
            ? withTierParam(`/dashboard?tab=tab_${encodeURIComponent(createdId)}`)
            : `${globalThis.location.pathname}?tab_id=${encodeURIComponent(createdId)}`;
        safeNavigate(targetUrl);
    }

    async function submitSaveGridTab() {
        const idVal = document.getElementById("grid-tab-editor-id")?.value || "";
        const moduleName = document.getElementById("grid-tab-editor-module")?.value || "dashboard";
        const labelInput = document.getElementById("grid-tab-editor-label");
        const label = (labelInput?.value || "").trim();
        const iconClass = document.getElementById("grid-tab-editor-icon")?.value || "bi bi-grid-1x2";
        const isShared = Boolean(document.getElementById("grid-tab-editor-shared")?.checked);
        const saveBtn = document.getElementById("btn-save-grid-tab");
        if (!label) {
            labelInput?.focus();
            return;
        }

        const spec = buildSaveTabSpec(idVal, moduleName, label, iconClass, isShared);
        if (saveBtn) saveBtn.disabled = true;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(withTierParam(spec.endpoint), {
                method: spec.method,
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify(spec.payload),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(json.error || json.message || `HTTP ${res.status}`);
            hideBootstrapModal("modal-grid-tab-editor");
            const createdId = json?.data?.id || idVal;
            if (!spec.isUpdate && createdId) {
                navigateAfterCreateTab(moduleName, createdId);
                return;
            }
            globalThis.location.reload();
        } catch (err) {
            notify("danger", err.message || __t("Failed to save grid tab."));
        } finally {
            if (saveBtn) saveBtn.disabled = false;
        }
    }

    async function handleDeleteGridTab(triggerEl) {
        const tabId = triggerEl?.dataset?.tabId || "";
        if (!tabId) return;
        const confirmed = await askConfirm(__t("Delete this tab? Placed widgets will return to the Primary tab."));
        if (!confirmed) return;

        try {
            const res = await globalThis.AmmonlyApiClient.raw(
                withTierParam(`/api/v1/engine/grid-tabs/${encodeURIComponent(tabId)}`), {
                method: "DELETE",
                headers: { Accept: "application/json", "X-CSRF-Token": getCsrfToken() },
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(json.error || json.message || `HTTP ${res.status}`);
            }
            const moduleName = resolveActiveModuleName(triggerEl);
            const fallbackUrl = moduleName === "dashboard"
                ? withTierParam("/dashboard")
                : globalThis.location.pathname;
            safeNavigate(fallbackUrl);
        } catch (err) {
            notify("danger", err.message || __t("Failed to delete grid tab."));
        }
    }

    function collectAvailableTabsFromDom() {
        const links = document.querySelectorAll(
            "#unified-dashboard-tabs .engine-filter-tab-link, [id^='unified-grid-tabs-'] .engine-filter-tab-link"
        );
        const items = [];
        links.forEach((link) => {
            const rawId = link.dataset.tabId || "";
            const label = (link.dataset.tabLabel || link.textContent || "").trim() || __t("Primary");
            const isActive = link.classList.contains("active");
            items.push({ id: rawId !== "" ? Number.parseInt(rawId, 10) : null, label, isActive });
        });
        if (items.length === 0) {
            items.push({ id: null, label: __t("Primary"), isActive: true });
        }
        return items;
    }

    function openMoveWidgetModal(triggerEl) {
        const relationId = triggerEl?.dataset?.relationId || "";
        const relInput = document.getElementById("move-widget-relation-id");
        const selectEl = document.getElementById("move-widget-target-tab-select");
        if (!relationId || !relInput || !selectEl) return;

        relInput.value = String(relationId);
        clearDomNode(selectEl);
        const tabs = collectAvailableTabsFromDom();
        tabs.forEach((t) => {
            const opt = document.createElement("option");
            opt.value = t.id !== null && !Number.isNaN(t.id) ? String(t.id) : "";
            opt.textContent = t.label;
            if (!t.isActive && selectEl.options.length === 0) {
                opt.selected = true;
            }
            selectEl.appendChild(opt);
        });
        showBootstrapModal("modal-move-widget-tab");
    }

    async function submitMoveWidgetTab() {
        const relationId = document.getElementById("move-widget-relation-id")?.value || "";
        const rawTab = document.getElementById("move-widget-target-tab-select")?.value || "";
        const confirmBtn = document.getElementById("btn-confirm-move-widget-tab");
        if (!relationId) return;

        const tabId = rawTab !== "" ? Number.parseInt(rawTab, 10) : null;
        if (confirmBtn) confirmBtn.disabled = true;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(
                withTierParam(`/api/v1/engine/widgets/${encodeURIComponent(relationId)}/tab`), {
                method: "PATCH",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ tab_id: Number.isNaN(tabId) ? null : tabId }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(json.error || json.message || `HTTP ${res.status}`);
            }
            hideBootstrapModal("modal-move-widget-tab");
            const activeMod = resolveActiveModuleName(null);
            if (root.AmmonlyWidgetManager?.loadGridWidgets) {
                await root.AmmonlyWidgetManager.loadGridWidgets(activeMod);
            } else {
                globalThis.location.reload();
            }
        } catch (err) {
            notify("danger", err.message || __t("Failed to move widget to tab."));
        } finally {
            if (confirmBtn) confirmBtn.disabled = false;
        }
    }

    function initGridTabsManager() {
        document.addEventListener("click", (e) => {
            const addBtn = e.target.closest(".btn-add-grid-tab");
            if (addBtn) {
                e.preventDefault();
                openCreateTabModal(addBtn);
                return;
            }
            const renameBtn = e.target.closest(".btn-rename-grid-tab");
            if (renameBtn) {
                e.preventDefault();
                openRenameTabModal(renameBtn);
                return;
            }
            const delBtn = e.target.closest(".btn-delete-grid-tab");
            if (delBtn) {
                e.preventDefault();
                handleDeleteGridTab(delBtn);
                return;
            }
            const moveBtn = e.target.closest(".btn-move-widget-tab");
            if (moveBtn) {
                e.preventDefault();
                openMoveWidgetModal(moveBtn);
            }
        });

        document.getElementById("btn-save-grid-tab")?.addEventListener("click", submitSaveGridTab);
        document.getElementById("form-grid-tab-editor")?.addEventListener("submit", (e) => {
            e.preventDefault();
            submitSaveGridTab();
        });
        document.getElementById("btn-confirm-move-widget-tab")?.addEventListener("click", submitMoveWidgetTab);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initGridTabsManager);
    } else {
        initGridTabsManager();
    }

    root.AmmonlyGridTabsManager = Object.freeze({
        openCreateTabModal,
        openRenameTabModal,
        submitSaveGridTab,
        handleDeleteGridTab,
        openMoveWidgetModal,
        submitMoveWidgetTab,
        collectAvailableTabsFromDom,
    });
})(globalThis);
