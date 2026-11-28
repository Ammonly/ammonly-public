/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file profile-matrix-actions.js
 * @description Permission hierarchy calculation, bulk mutations, and action delegates for profile matrix.
 * @module ProfileMatrix/Actions
 */

(function () {
    function setAllFieldsPermission(mod, perm) {
        for (const f of (mod.fields || [])) {
            f.permission = perm;
        }
    }

    function revokeAllModulePermissions(mod, container) {
        mod.can_view = false;
        mod.can_create = false;
        mod.can_edit = false;
        mod.can_delete = false;
        setAllFieldsPermission(mod, "hide");
        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.updateModuleFieldsDom(container, mod);
        }
    }

    function downgradeEditModulePermissions(mod, container) {
        mod.can_edit = false;
        mod.can_delete = false;
        for (const f of (mod.fields || [])) {
            if (f.permission === "edit") {
                f.permission = "view";
            }
        }
        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.updateModuleFieldsDom(container, mod);
        }
    }

    function applyActionHierarchy(mod, action, isChecked, container) {
        if (action === "can_delete" && isChecked) {
            mod.can_delete = true;
            mod.can_edit = true;
            mod.can_view = true;
            return;
        }
        if (action === "can_edit" && isChecked) {
            mod.can_edit = true;
            mod.can_view = true;
            return;
        }
        if (action === "can_view" && !isChecked) {
            revokeAllModulePermissions(mod, container);
            return;
        }
        if (action === "can_edit" && !isChecked) {
            downgradeEditModulePermissions(mod, container);
            return;
        }
        mod[action] = isChecked;
    }

    function handleModuleActionChange(modules, cb, container) {
        const moduleName = cb.dataset.module;
        const action = cb.dataset.action;
        const isChecked = cb.checked;
        const mod = modules.find((m) => m.module_name === moduleName);
        if (!mod) return;

        applyActionHierarchy(mod, action, isChecked, container);
        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.updateModuleRowDom(container, mod);
            globalThis.AmmonlyProfileMatrixSync.syncGlobalStates(container, modules);
        }
    }

    function applyBulkHierarchy(mod, action, isChecked, container) {
        if (action === "delete" && isChecked) {
            mod.can_delete = true;
            mod.can_edit = true;
            mod.can_view = true;
            setAllFieldsPermission(mod, "edit");
            return;
        }
        if (action === "edit" && isChecked) {
            mod.can_edit = true;
            mod.can_view = true;
            setAllFieldsPermission(mod, "edit");
            return;
        }
        if (action === "edit" && !isChecked) {
            mod.can_edit = false;
            mod.can_delete = false;
            downgradeEditModulePermissions(mod, container);
            return;
        }
        if (action === "view" && !isChecked) {
            revokeAllModulePermissions(mod, container);
            return;
        }
        mod["can_" + action] = isChecked;
    }

    function handleHeaderBulkChange(modules, headerCb, container) {
        const action = headerCb.dataset.bulkAction;
        const isChecked = headerCb.checked;

        for (const mod of modules) {
            applyBulkHierarchy(mod, action, isChecked, container);
            if (container && globalThis.AmmonlyProfileMatrixSync) {
                globalThis.AmmonlyProfileMatrixSync.updateModuleRowDom(container, mod);
                globalThis.AmmonlyProfileMatrixSync.updateModuleFieldsDom(container, mod);
            }
        }

        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.syncGlobalStates(container, modules);
        }
    }

    function handleSwitchClick(modules, btn, container) {
        const switchEl = btn.closest(".profiles-switch");
        if (!switchEl) return;

        const moduleName = switchEl.dataset.module;
        const fieldKey = switchEl.dataset.field;
        const perm = btn.dataset.value;

        const mod = modules.find((m) => m.module_name === moduleName);
        if (mod) {
            const f = (mod.fields || []).find((fld) => fld.field_key === fieldKey);
            if (f) f.permission = perm;

            if (perm === "edit") {
                mod.can_edit = true;
                mod.can_view = true;
            } else if (perm === "view") {
                mod.can_view = true;
            }

            if (container && globalThis.AmmonlyProfileMatrixSync) {
                globalThis.AmmonlyProfileMatrixSync.updateModuleRowDom(container, mod);
            }
        }

        if (globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.updateGlider(switchEl, btn, perm);
            if (container) {
                globalThis.AmmonlyProfileMatrixSync.syncGlobalStates(container, modules);
            }
        }
    }

    function handleBulkFieldClick(modules, btn, container) {
        const moduleName = btn.dataset.module;
        const perm = btn.dataset.perm;
        const mod = modules.find((m) => m.module_name === moduleName);
        if (mod) {
            for (const f of (mod.fields || [])) {
                f.permission = perm;
            }

            if (perm === "edit") {
                mod.can_edit = true;
                mod.can_view = true;
            } else if (perm === "view") {
                mod.can_view = true;
                mod.can_edit = false;
                mod.can_delete = false;
            } else if (perm === "hide") {
                mod.can_view = false;
                mod.can_create = false;
                mod.can_edit = false;
                mod.can_delete = false;
            }

            if (container && globalThis.AmmonlyProfileMatrixSync) {
                globalThis.AmmonlyProfileMatrixSync.updateModuleRowDom(container, mod);
                globalThis.AmmonlyProfileMatrixSync.updateModuleFieldsDom(container, mod);
            }
        }

        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.syncGlobalStates(container, modules);
        }
    }

    function handleSectionDisable(modules, scope, container) {
        const targetModules = modules.filter((m) => {
            const modScope = m.scope || (m.is_client ? "client" : "admin");
            return modScope === scope;
        });

        for (const mod of targetModules) {
            revokeAllModulePermissions(mod, container);
            if (container && globalThis.AmmonlyProfileMatrixSync) {
                globalThis.AmmonlyProfileMatrixSync.updateModuleRowDom(container, mod);
                globalThis.AmmonlyProfileMatrixSync.updateModuleFieldsDom(container, mod);
            }
        }

        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.syncGlobalStates(container, modules);
        }
    }

    function handleSectionEnable(modules, scope, container) {
        const targetModules = modules.filter((m) => {
            const modScope = m.scope || (m.is_client ? "client" : "admin");
            return modScope === scope;
        });

        for (const mod of targetModules) {
            mod.can_view = true;
            mod.can_create = true;
            mod.can_edit = true;
            mod.can_delete = true;
            setAllFieldsPermission(mod, "edit");
            if (container && globalThis.AmmonlyProfileMatrixSync) {
                globalThis.AmmonlyProfileMatrixSync.updateModuleRowDom(container, mod);
                globalThis.AmmonlyProfileMatrixSync.updateModuleFieldsDom(container, mod);
            }
        }

        if (container && globalThis.AmmonlyProfileMatrixSync) {
            globalThis.AmmonlyProfileMatrixSync.syncGlobalStates(container, modules);
        }
    }

    function applyToggleToActionList(actions, actionName, isChecked) {
        if (!Array.isArray(actions)) {
            return;
        }
        const act = actions.find((a) => a.action_name === actionName);
        if (act) {
            act.is_granted = isChecked;
            act.is_permitted = isChecked;
        }
    }

    function handleActionToggle(modules, otherActions, toggleEl, webmailActions) {
        const moduleName = toggleEl.dataset.module;
        const sectionKey = toggleEl.dataset.section;
        const actionName = toggleEl.dataset.actionName;
        const isChecked = toggleEl.checked;

        if ((sectionKey === "webmail" || moduleName === "webmail") && Array.isArray(webmailActions)) {
            applyToggleToActionList(webmailActions, actionName, isChecked);
            return;
        }
        if (moduleName) {
            const mod = modules.find((m) => m.module_name === moduleName);
            applyToggleToActionList(mod?.actions, actionName, isChecked);
            return;
        }
        applyToggleToActionList(otherActions, actionName, isChecked);
    }

    function syncMfaButtonDom(btn, isActive) {
        btn.dataset.mfaActive = isActive ? "1" : "0";
        btn.classList.toggle("btn-warning", isActive);
        btn.classList.toggle("btn-ghost-secondary", !isActive);
        const icon = btn.querySelector("i.bi");
        if (icon) {
            icon.classList.toggle("bi-shield-lock-fill", isActive);
            icon.classList.toggle("bi-shield-lock", !isActive);
        }
    }

    function handleModuleMfaToggle(modules, btn) {
        const moduleName = btn.dataset.module;
        const mfaKey = btn.dataset.mfaKey;
        if (!mfaKey || !["mfa_create", "mfa_edit", "mfa_delete"].includes(mfaKey)) {
            return;
        }
        const mod = modules.find((m) => m.module_name === moduleName);
        if (!mod) {
            return;
        }
        const nextVal = !Boolean(mod[mfaKey]);
        mod[mfaKey] = nextVal;
        syncMfaButtonDom(btn, nextVal);
    }

    function applyMfaToActionList(actions, actionName, btn) {
        if (!Array.isArray(actions)) {
            return;
        }
        const act = actions.find((a) => a.action_name === actionName);
        if (act) {
            const nextVal = !Boolean(act.require_mfa);
            act.require_mfa = nextVal;
            syncMfaButtonDom(btn, nextVal);
        }
    }

    function handleActionMfaToggle(modules, otherActions, btn, webmailActions) {
        const moduleName = btn.dataset.module;
        const sectionKey = btn.dataset.section;
        const actionName = btn.dataset.actionName;
        if ((sectionKey === "webmail" || moduleName === "webmail") && Array.isArray(webmailActions)) {
            applyMfaToActionList(webmailActions, actionName, btn);
            return;
        }
        if (moduleName) {
            const mod = modules.find((m) => m.module_name === moduleName);
            applyMfaToActionList(mod?.actions, actionName, btn);
            return;
        }
        applyMfaToActionList(otherActions, actionName, btn);
    }

    globalThis.AmmonlyProfileMatrixActions = {
        applyActionHierarchy,
        handleModuleActionChange,
        handleModuleMfaToggle,
        handleHeaderBulkChange,
        handleSwitchClick,
        handleBulkFieldClick,
        handleSectionDisable,
        handleSectionEnable,
        handleActionToggle,
        handleActionMfaToggle
    };
})();
