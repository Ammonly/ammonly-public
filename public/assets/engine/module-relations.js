/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-relations.js
 * @description Module Relations Manager entrypoint orchestrating Filters and Picklists tabs.
 * @module EngineModuleRelations
 */

"use strict";

(function () {
    let moduleId = null;
    let returnUrl = '';

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function getModuleId() {
        if (moduleId) {
            return moduleId;
        }
        const card = document.getElementById('module-filters-card')
            || document.getElementById('module-picklists-card')
            || document.getElementById('module-fields-card');
        if (card?.dataset.moduleId) {
            moduleId = Number.parseInt(card.dataset.moduleId, 10);
        }
        return moduleId;
    }

    function getReturnUrl() {
        if (returnUrl) {
            return returnUrl;
        }
        const card = document.getElementById('module-filters-card')
            || document.getElementById('module-picklists-card')
            || document.getElementById('module-fields-card');
        returnUrl = card?.dataset.returnUrl || globalThis.location.href;
        return returnUrl;
    }

    function init() {
        const id = getModuleId();
        if (!id) {
            return;
        }

        bindTabSwitching();
        bindAddButtons();
        initModals();

        globalThis.AmmonlyModuleRelationsFilters?.bindFilterColumnFilters();
        globalThis.AmmonlyModuleRelationsFilters?.loadModuleFilters(id, getCsrfToken);

        globalThis.AmmonlyModuleRelationsPicklists?.bindPicklistColumnFilters();
        globalThis.AmmonlyModuleRelationsPicklists?.loadModulePicklists(id, getCsrfToken);
    }

    function bindTabSwitching() {
        document.addEventListener('extension-tab:shown', (e) => {
            const targetId = e.detail?.targetId;
            if (targetId === 'filters') {
                globalThis.AmmonlyModuleRelationsFilters?.loadModuleFilters(getModuleId(), getCsrfToken);
            } else if (targetId === 'picklists') {
                globalThis.AmmonlyModuleRelationsPicklists?.loadModulePicklists(getModuleId(), getCsrfToken);
            }
        });
    }

    function initModals() {
        const confirmDelFilter = document.getElementById('btn-confirm-delete-module-filter');
        confirmDelFilter?.addEventListener('click', () => {
            globalThis.AmmonlyModuleRelationsFilters?.executeDeleteFilter(getModuleId(), getCsrfToken);
        });

        const confirmDelPicklist = document.getElementById('btn-confirm-delete-module-picklist');
        confirmDelPicklist?.addEventListener('click', () => {
            globalThis.AmmonlyModuleRelationsPicklists?.executeDeletePicklist(getModuleId(), getCsrfToken);
        });
    }

    function bindAddButtons() {
        const btnAddFilter = document.getElementById('btn-add-filters');
        if (btnAddFilter) {
            btnAddFilter.addEventListener('click', () => {
                const modId = getModuleId();
                const ret = getReturnUrl();
                const encReturn = encodeURIComponent(ret);
                const target = `/system/filters/create?module_id=${modId}&return_url=${encReturn}`;
                globalThis.AmmonlySafeRedirector?.safeRedirect(target, '/system/filters');
            });
        }

        const btnAddPicklist = document.getElementById('btn-add-picklists');
        if (btnAddPicklist) {
            btnAddPicklist.addEventListener('click', () => {
                const modId = getModuleId();
                const ret = getReturnUrl();
                const encReturn = encodeURIComponent(ret);
                const target = `/system/picklists/create?module_id=${modId}&return_url=${encReturn}`;
                globalThis.AmmonlySafeRedirector?.safeRedirect(target, '/system/picklists');
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
