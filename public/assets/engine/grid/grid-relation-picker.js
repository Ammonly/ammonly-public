/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-relation-picker.js
 * @description Modal picker for 1:N relations and picklist associations in DateGrid and Engine forms.
 * @module EngineGrid/RelationPicker
 */

"use strict";

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Safely escapes HTML string.
     *
     * @param {string} str Raw string.
     * @returns {string} Escaped string.
     */
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    /**
     * Handles clicking the relation pick button.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleRelationPickClick(event) {
        const btn = event.target.closest('.btn-relation-pick');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const group = btn.closest('.relation-1m-picklist-group');
        if (group) {
            openPicklistPickerModal(group);
        }
    }

    /**
     * Handles clearing chosen relation value.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleRelationClearClick(event) {
        const btn = event.target.closest('.btn-relation-clear');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const group = btn.closest('.relation-1m-picklist-group');
        if (group) {
            const hiddenInput = group.querySelector('input[type="hidden"]');
            const displayInput = group.querySelector('.relation-1m-display-input');
            if (hiddenInput) {
                hiddenInput.value = '';
                hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (displayInput) {
                displayInput.value = '';
            }
        }
    }

    /**
     * Creates a table row element for a picklist item in the picker modal.
     *
     * @param {Object} item Picklist item data.
     * @param {Function} onPick Selection callback.
     * @returns {HTMLTableRowElement} Row element.
     */
    function createPicklistTableRow(item, onPick) {
        const id = item.id;
        const name = item.name || '';
        const label = item.label || '';
        const modLabel = item.module_id_label || item.module_name || item.module_label
            || `Module #${item.module_id || ''}`;
        const isActive = item.is_active === 1 || item.is_active === true || item.is_active === '1';
        const valuesCount = item.values_count !== undefined ? item.values_count : '-';

        const tr = document.createElement('tr');
        tr.className = 'cursor-pointer';
        const statusBadgeClass = isActive ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger';
        tr.innerHTML = `
            <td>
                <span class="badge bg-secondary-subtle text-secondary fw-normal fs-7">
                    ${escapeHtml(modLabel)}
                </span>
            </td>
            <td class="fw-medium text-body">${escapeHtml(label)}</td>
            <td><code class="text-primary small">${escapeHtml(name)}</code></td>
            <td class="text-center"><span class="badge bg-light text-dark">${escapeHtml(valuesCount)}</span></td>
            <td class="text-center">
                <span class="badge ${statusBadgeClass} fs-7">
                    ${isActive ? 'Active' : 'Inactive'}
                </span>
            </td>
            <td class="text-end">
                <button type="button" class="btn btn-primary btn-sm py-0.5 px-2 btn-pick-this-picklist">
                    Select
                </button>
            </td>
        `;

        tr.addEventListener('click', () => onPick(id, name, label));
        return tr;
    }

    /**
     * Opens picklist picker modal window.
     *
     * @param {HTMLElement} group Relation input group container.
     * @returns {void}
     */
    function openPicklistPickerModal(group) {
        const hiddenInput = group.querySelector('input[type="hidden"]');
        const displayInput = group.querySelector('.relation-1m-display-input');

        let modalEl = document.getElementById('engine-picklist-picker-modal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.id = 'engine-picklist-picker-modal';
            modalEl.className = 'modal fade';
            modalEl.setAttribute('tabindex', '-1');
            modalEl.setAttribute('aria-hidden', 'true');
            modalEl.innerHTML = `
                <div class="modal-dialog modal-dialog-centered modal-lg">
                    <div class="modal-content shadow-lg border-0">
                        <div class="modal-header bg-primary text-white py-2.5 px-3">
                            <h5 class="modal-title fs-5 d-flex align-items-center gap-2">
                                <i class="bi bi-list-nested"></i>
                                <span>Select picklist (Picklist)</span>
                            </h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body p-3">
                            <div class="input-group mb-3">
                                <span class="input-group-text bg-body-tertiary"><i class="bi bi-search"></i></span>
                                <input type="text" id="picklist-picker-search" class="form-control"
                                       placeholder="Search by picklist name or label...">
                            </div>
                            <div id="picklist-picker-loading" class="text-center py-4 text-secondary">
                                <div class="spinner-border spinner-border-sm me-2" role="status"></div>
                                <span>Loading picklists...</span>
                            </div>
                            <div id="picklist-picker-table-wrapper" class="table-responsive d-none"
                                 style="max-height: 380px;">
                                <table class="table table-hover table-vcenter card-table table-sm">
                                    <thead class="table-light sticky-top">
                                        <tr>
                                            <th>Module</th>
                                            <th>${__t("Label")}</th>
                                            <th>Key system</th>
                                            <th class="text-center">Values</th>
                                            <th class="text-center">Status</th>
                                            <th class="text-end">${__t("Action")}</th>
                                        </tr>
                                    </thead>
                                    <tbody id="picklist-picker-tbody"></tbody>
                                </table>
                            </div>
                            <div id="picklist-picker-empty" class="text-center py-4 text-secondary d-none">
                                <i class="bi bi-inbox fs-2 d-block mb-1 opacity-50"></i>
                                <span>${__t("No picklists found matching your search.")}</span>
                            </div>
                        </div>
                        <div class="modal-footer bg-body-tertiary border-top py-2 px-3">
                            <button type="button"
                                    class="btn btn-secondary btn-sm"
                                    data-bs-dismiss="modal">
                                Cancel
                            </button>
                        </div>
                    </div>
                </div>
            `;
            document.body.appendChild(modalEl);
        }

        const loadingEl = modalEl.querySelector('#picklist-picker-loading');
        const tableWrapEl = modalEl.querySelector('#picklist-picker-table-wrapper');
        const tbodyEl = modalEl.querySelector('#picklist-picker-tbody');
        const emptyEl = modalEl.querySelector('#picklist-picker-empty');
        const searchInput = modalEl.querySelector('#picklist-picker-search');

        loadingEl.classList.remove('d-none');
        tableWrapEl.classList.add('d-none');
        emptyEl.classList.add('d-none');
        searchInput.value = '';

        const modalInstance = globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getOrCreateInstance(modalEl)
            : null;
        if (modalInstance) {
            modalInstance.show();
        } else {
            modalEl.classList.add('show');
            modalEl.style.display = 'block';
        }

        const onPickItem = (id, name, label) => {
            if (hiddenInput) {
                hiddenInput.value = String(id);
                hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (displayInput) {
                displayInput.value = `${label} (${name})`;
            }
            if (modalInstance) {
                modalInstance.hide();
            } else {
                modalEl.classList.remove('show');
                modalEl.style.display = 'none';
            }
        };

        fetchPicklistItems(loadingEl, tableWrapEl, tbodyEl, emptyEl, searchInput, onPickItem);
    }

    /**
     * Fetches picklist items from API and initializes search filter.
     *
     * @param {HTMLElement} loadingEl Loading element.
     * @param {HTMLElement} tableWrapEl Table wrapper element.
     * @param {HTMLElement} tbodyEl Table body element.
     * @param {HTMLElement} emptyEl Empty state element.
     * @param {HTMLInputElement} searchInput Search input.
     * @param {Function} onPickItem Item pick callback.
     * @returns {Promise<void>}
     */
    async function fetchPicklistItems(loadingEl, tableWrapEl, tbodyEl, emptyEl, searchInput, onPickItem) {
        try {
            const res = await globalThis.AmmonlyApiClient.raw('/api/v1/engine/system_picklists/list?limit=200', {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            });
            const json = await res.json();
            const items = json?.data?.items || json?.data || [];

            loadingEl.classList.add('d-none');
            tableWrapEl.classList.remove('d-none');

            const renderRows = (filterText) => {
                const term = (filterText || '').trim().toLowerCase();
                clearDomNode(tbodyEl);
                let matchCount = 0;

                for (const item of items) {
                    const name = item.name || '';
                    const label = item.label || '';
                    const modLabel = item.module_id_label || item.module_name || item.module_label || '';
                    if (term && !`${name} ${label} ${modLabel}`.toLowerCase().includes(term)) {
                        continue;
                    }
                    matchCount++;
                    tbodyEl.appendChild(createPicklistTableRow(item, onPickItem));
                }

                if (matchCount === 0) {
                    tableWrapEl.classList.add('d-none');
                    emptyEl.classList.remove('d-none');
                } else {
                    tableWrapEl.classList.remove('d-none');
                    emptyEl.classList.add('d-none');
                }
            };

            renderRows('');
            searchInput.oninput = (e) => renderRows(e.target.value);
            searchInput.focus();
        } catch (err) {
            console.error('Failed to load picklists:', err);
            loadingEl.innerHTML = '<span class="text-danger small">Error loading picklists.</span>';
        }
    }

    globalThis.AmmonlyGridRelationPicker = {
        handleRelationPickClick,
        handleRelationClearClick,
        createPicklistTableRow,
        openPicklistPickerModal,
        fetchPicklistItems,
    };
})();
