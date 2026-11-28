/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file module-fields.js
 * @description Module Fields Manager main entrypoint and orchestrator.
 * @module EngineModuleFields
 */

"use strict";

(function () {
    let moduleId = null;
    let returnUrl = '';
    let isReadonly = false;
    let fieldsCache = [];
    let sectionsCache = [];

    function renderTableMessage(tbody, message) {
        tbody.replaceChildren();
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 8;
        td.className = 'text-center py-4 text-danger';
        td.textContent = message;
        tr.appendChild(td);
        tbody.appendChild(tr);
    }

    function getCsrfToken() {
        if (typeof globalThis.getCsrfToken === 'function') {
            const token = globalThis.getCsrfToken();
            if (token) {
                return token;
            }
        }
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function updateFieldsCachePositions(items) {
        if (!Array.isArray(items)) {
            return;
        }
        for (const it of items) {
            const found = fieldsCache.find(f => f.id === it.id);
            if (found) {
                found.section_id = it.section_id;
                found.sort_order = it.sort_order;
            }
        }
    }

    async function loadModuleFields() {
        const tbody = document.getElementById('module-fields-tbody');
        if (!tbody) {
            return;
        }

        try {
            const response = await fetch(`/htmx/engine/system_modules/${moduleId}/fields`, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            const json = await response.json();
            if (json.success && Array.isArray(json.data)) {
                fieldsCache = json.data;
                sectionsCache = Array.isArray(json.sections) ? json.sections : [];

                if (globalThis.AmmonlyModuleFieldsTable) {
                    globalThis.AmmonlyModuleFieldsTable.applyColumnFilters(
                        fieldsCache,
                        moduleId,
                        returnUrl,
                        sectionsCache,
                        isReadonly
                    );
                    if (!isReadonly) {
                        globalThis.AmmonlyModuleFieldsTable.initSortable(
                            tbody,
                            moduleId,
                            getCsrfToken,
                            updateFieldsCachePositions
                        );
                    }
                }
            } else if (tbody) {
                renderTableMessage(tbody, 'Failed to fetch fields list.');
            }
        } catch (err) {
            console.error('Failed to fetch module fields:', err);
            if (tbody) {
                renderTableMessage(tbody, 'Server connection error while fetching fields.');
            }
        }
    }

    function initModuleFieldsManager() {
        const container = document.getElementById('module-fields-card');
        if (!container) {
            return;
        }

        moduleId = Number.parseInt(container.dataset.moduleId, 10);
        if (!moduleId || Number.isNaN(moduleId)) {
            return;
        }

        isReadonly = container.dataset.readonly === '1'
            || container.dataset.viewMode === 'detail';

        returnUrl = container.dataset.returnUrl || globalThis.location.href;

        if (!isReadonly && globalThis.AmmonlyModuleFieldsModal) {
            globalThis.AmmonlyModuleFieldsModal.bindAddButton(
                moduleId,
                returnUrl,
                () => sectionsCache,
                () => loadModuleFields(),
                () => fieldsCache
            );
            globalThis.AmmonlyModuleFieldsModal.bindDeleteModal(moduleId, getCsrfToken, (deletedId) => {
                fieldsCache = fieldsCache.filter(item => item.id !== deletedId);
                if (globalThis.AmmonlyModuleFieldsTable) {
                    globalThis.AmmonlyModuleFieldsTable.applyColumnFilters(
                        fieldsCache,
                        moduleId,
                        returnUrl,
                        sectionsCache,
                        isReadonly
                    );
                }
            });
        }

        if (globalThis.AmmonlyModuleFieldsTable) {
            globalThis.AmmonlyModuleFieldsTable.bindColumnFilters(() => {
                globalThis.AmmonlyModuleFieldsTable.applyColumnFilters(
                    fieldsCache,
                    moduleId,
                    returnUrl,
                    sectionsCache,
                    isReadonly
                );
            });
        }

        loadModuleFields();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initModuleFieldsManager);
    } else {
        initModuleFieldsManager();
    }
})();
