/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file picklist-values.js
 * @description Picklist Values Manager main entrypoint and event orchestrator.
 * @module EnginePicklist
 */

"use strict";

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let picklistId = null;
    let isSystem = false;
    let valuesCache = [];

    function getCsrfToken() {
        if (typeof globalThis.getCsrfToken === 'function') {
            const token = globalThis.getCsrfToken();
            if (token) {
                return token;
            }
        }
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function renderStatusRow(tbody, text, textClass, isHtml = false) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 7;
        td.className = `text-center py-4 ${textClass}`;
        if (isHtml) {
            td.innerHTML = text;
        } else {
            td.textContent = text;
        }
        tr.appendChild(td);
        tbody.replaceChildren(tr);
    }

    async function fetchPicklistJson(tbody) {
        try {
            const rawUrl = `/htmx/engine/system_picklists/${encodeURIComponent(picklistId)}/values`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const resp = await fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin'
            });

            if (resp.status === 401 || resp.redirected) {
                const loginUrl = globalThis.AmmonlyUtils?.prefixPath?.('/login') || '/login';
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 7;
                td.className = 'text-center py-4 text-warning';
                const icon = document.createElement('i');
                icon.className = 'bi bi-shield-exclamation me-1';
                icon.setAttribute('aria-hidden', 'true');
                const link = document.createElement('a');
                link.href = loginUrl;
                link.className = 'alert-link';
                link.textContent = __t('Log in again');
                td.append(icon, document.createTextNode(`${__t('Session expired.')} `), link, '.');
                tr.appendChild(td);
                tbody.replaceChildren(tr);
                return null;
            }

            if (!resp.ok) {
                renderStatusRow(tbody, `${__t('Server error')} (${resp.status}).`, 'text-danger');
                return null;
            }

            const contentType = resp.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                renderStatusRow(tbody, __t('Invalid server response format (expected JSON).'), 'text-danger');
                return null;
            }

            return await resp.json();
        } catch (fetchErr) {
            console.error('Failed to fetch picklist values from server:', fetchErr);
            const errDetail = fetchErr instanceof Error ? ` (${fetchErr.message})` : '';
            renderStatusRow(tbody, `${__t('Server connection error')}${errDetail}.`, 'text-danger');
            return null;
        }
    }

    async function loadPicklistValues() {
        const tbody = document.getElementById('picklist-values-tbody');
        if (!tbody) {
            return;
        }

        renderStatusRow(
            tbody,
            `<div class="spinner-border spinner-border-sm me-2"></div>${__t('Loading values...')}`,
            'text-secondary',
            true
        );

        const result = await fetchPicklistJson(tbody);
        if (!result) {
            return;
        }

        try {
            if (result?.success && Array.isArray(result.data)) {
                valuesCache = result.data;
                if (globalThis.AmmonlyPicklistTable) {
                    globalThis.AmmonlyPicklistTable.applyColumnFilters(valuesCache, isSystem);
                    if (!isSystem) {
                        globalThis.AmmonlyPicklistTable.initSortable(tbody, picklistId, getCsrfToken());
                    }
                }
            } else {
                renderStatusRow(tbody, result?.error || __t('Error while loading picklist values.'), 'text-danger');
            }
        } catch (renderErr) {
            console.error('Failed to render picklist values:', renderErr);
            renderStatusRow(tbody, __t('An error occurred while displaying picklist values.'), 'text-danger');
        }
    }

    function initPicklistManager() {
        const container = document.getElementById('picklist-values-card');
        if (!container) {
            return;
        }

        picklistId = Number.parseInt(container.dataset.picklistId, 10);
        if (!picklistId || Number.isNaN(picklistId)) {
            return;
        }

        isSystem = container.dataset.isSystem === '1' || container.dataset.isSystem === 'true';

        if (isSystem) {
            const btnAdd = document.getElementById('btn-add-picklist-val');
            if (btnAdd) {
                btnAdd.classList.add('d-none');
            }
        }

        if (globalThis.AmmonlyPicklistIconPicker) {
            globalThis.AmmonlyPicklistIconPicker.renderColorSwatches(
                globalThis.AmmonlyPicklistModal?.updateLivePreview
            );
        }

        bindEvents();

        if (globalThis.AmmonlyPicklistTable) {
            globalThis.AmmonlyPicklistTable.bindColumnFilters(() => {
                globalThis.AmmonlyPicklistTable.applyColumnFilters(valuesCache, isSystem);
            });
        }

        loadPicklistValues();
    }

    function bindEvents() {
        bindModalActionButtons();
        bindModalInputListeners();
        bindIconPickerButtons();
    }

    function bindModalActionButtons() {
        const btnAdd = document.getElementById('btn-add-picklist-val');
        btnAdd?.addEventListener('click', () => {
            globalThis.AmmonlyPicklistModal?.openValueModal(null, valuesCache);
        });

        const btnSave = document.getElementById('btn-save-picklist-val');
        btnSave?.addEventListener('click', () => {
            globalThis.AmmonlyPicklistModal?.handleSaveValue(picklistId, getCsrfToken(), loadPicklistValues);
        });

        const btnConfirmDelete = document.getElementById('btn-confirm-delete-picklist-val');
        btnConfirmDelete?.addEventListener('click', () => {
            globalThis.AmmonlyPicklistModal?.handleConfirmDelete(picklistId, getCsrfToken(), loadPicklistValues);
        });
    }

    function bindModalInputListeners() {
        const modal = globalThis.AmmonlyPicklistModal;
        if (!modal) {
            return;
        }
        document.getElementById('val-modal-label')?.addEventListener('input', modal.handleLabelInput);
        document.getElementById('val-modal-value')?.addEventListener('input', modal.updateLivePreview);
        document.getElementById('val-modal-default')?.addEventListener('change', modal.updateLivePreview);
        document.getElementById('val-modal-active')?.addEventListener('change', modal.updateLivePreview);
        document.getElementById('val-modal-editable')?.addEventListener('change', modal.updateLivePreview);
    }

    function bindIconPickerButtons() {
        const picker = globalThis.AmmonlyPicklistIconPicker;
        if (!picker) {
            return;
        }
        const livePreviewCb = globalThis.AmmonlyPicklistModal?.updateLivePreview;

        document.getElementById('btn-pick-val-icon')?.addEventListener('click', () => {
            picker.openIconPickerModal(livePreviewCb);
        });

        document.getElementById('btn-clear-val-icon')?.addEventListener('click', () => {
            picker.clearSelectedIcon(livePreviewCb);
        });

        document.getElementById('icon-picker-search')?.addEventListener('input', (e) => {
            picker.renderIconGrid(e.target.value, livePreviewCb);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPicklistManager);
    } else {
        initPicklistManager();
    }
})();
