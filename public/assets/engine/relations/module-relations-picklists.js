/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-relations-picklists.js
 * @description Module Relations: Picklists Tab manager, row rendering, filtering, and deletion.
 * @module EngineModuleRelations/Picklists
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
    let picklistsCache = [];
    let pendingDeletePicklistId = null;

    const activePicklistFilters = {
        label: '',
        name: '',
        values_count: '',
        is_active: '',
        is_system: ''
    };

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function matchesStringFilter(val, query) {
        return !query || String(val || '').toLowerCase().includes(query);
    }

    function matchesBooleanFilter(fieldVal, filterVal) {
        if (filterVal === '') {
            return true;
        }
        const isTrue = fieldVal === 1 || fieldVal === '1' || fieldVal === true;
        return (isTrue ? '1' : '0') === filterVal;
    }

    function matchesCountFilter(val, minQuery) {
        if (minQuery === '') {
            return true;
        }
        const count = Number.parseInt(val || 0, 10);
        const min = Number.parseInt(minQuery, 10);
        return Number.isNaN(min) || count >= min;
    }

    function bindPicklistColumnFilters() {
        const inputs = document.querySelectorAll('.module-picklist-col-filter');
        for (const input of inputs) {
            input.addEventListener('input', handlePicklistColFilterChange);
            input.addEventListener('change', handlePicklistColFilterChange);
        }

        const btnClear = document.getElementById('btn-clear-module-picklists-filters');
        if (btnClear) {
            btnClear.addEventListener('click', clearAllPicklistColFilters);
        }
    }

    function handlePicklistColFilterChange(e) {
        const key = e.target.dataset.filter;
        if (key && Object.hasOwn(activePicklistFilters, key)) {
            activePicklistFilters[key] = e.target.value.trim().toLowerCase();
        }
        applyPicklistColFilters();
    }

    function clearAllPicklistColFilters() {
        for (const k of Object.keys(activePicklistFilters)) {
            activePicklistFilters[k] = '';
        }
        const inputs = document.querySelectorAll('.module-picklist-col-filter');
        for (const input of inputs) {
            input.value = '';
        }
        applyPicklistColFilters();
    }

    function matchesPicklistItem(item) {
        if (!matchesStringFilter(item.label, activePicklistFilters.label)) {
            return false;
        }
        if (!matchesStringFilter(item.name, activePicklistFilters.name)) {
            return false;
        }
        if (!matchesCountFilter(item.values_count, activePicklistFilters.values_count)) {
            return false;
        }
        if (!matchesBooleanFilter(item.is_active, activePicklistFilters.is_active)) {
            return false;
        }
        return matchesBooleanFilter(item.is_system, activePicklistFilters.is_system);
    }

    function applyPicklistColFilters() {
        const hasActive = Object.values(activePicklistFilters).some(v => v !== '');
        const btnClear = document.getElementById('btn-clear-module-picklists-filters');
        if (btnClear) {
            btnClear.classList.toggle('d-none', !hasActive);
        }

        const filtered = picklistsCache.filter(matchesPicklistItem);
        renderPicklistRows(filtered);
    }

    async function loadModulePicklists(moduleId, getCsrfTokenFn) {
        const tbody = document.getElementById('module-picklists-tbody');
        if (!tbody || !moduleId) {
            return;
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_modules/${moduleId}/picklists`, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': getCsrfTokenFn ? getCsrfTokenFn() : ''
                }
            });
            const json = await response.json();
            if (json.success && Array.isArray(json.data)) {
                picklistsCache = json.data;
                applyPicklistColFilters();
            } else {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-danger">' +
                    __t("Failed to fetch picklist list.") + '</td></tr>';
            }
        } catch (err) {
            console.error('Failed to load module picklists:', err);
            tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-danger">' +
                __t("Server connection error.") + '</td></tr>';
        }
    }

    function formatPicklistCount(count) {
        if (count === 1) {
            return '1 picklist';
        }
        if (count >= 2 && count <= 4) {
            return `${count} picklists`;
        }
        return `${count} picklists`;
    }

    function createPicklistRowElement(item, moduleId, returnUrl) {
        const tr = document.createElement('tr');
        tr.className = 'align-middle';

        const encReturn = encodeURIComponent(returnUrl);
        const editUrl = `/system/picklists/${item.id}/edit?return_url=${encReturn}`;
        const detailUrl = `/system/picklists/${item.id}?return_url=${encReturn}`;
        const duplicateUrl = `/system/picklists/create?duplicate_from=${item.id}` +
            `&module_id=${moduleId}&return_url=${encReturn}`;
        const isSystem = item.is_system === 1 || item.is_system === '1' || item.is_system === true;
        const isActive = item.is_active === 1 || item.is_active === '1' || item.is_active === true;
        const valCount = Number.parseInt(item.values_count || 0, 10);

        const deleteItemHtml = !isSystem ? `
            <li><hr class="dropdown-divider my-1"></li>
            <li>
                <button type="button"
                        class="dropdown-item text-danger d-flex align-items-center gap-2 py-1 px-2 rounded
                               btn-del-picklist"
                        data-picklist-id="${escapeHtml(item.id)}"
                        data-picklist-label="${escapeHtml(item.label)}">
                    <i class="bi bi-trash"></i>
                    <span>Delete</span>
                </button>
            </li>` : '';

        const activeBadgeHtml = isActive
            ? '<span class="badge bg-success-subtle text-success fs-7">Active</span>'
            : '<span class="badge bg-secondary-subtle text-secondary fs-7">Inactive</span>';
        const systemBadgeHtml = isSystem
            ? '<span class="badge bg-secondary text-white fs-7">System</span>'
            : '<span class="badge bg-success-subtle text-success fs-7">Custom</span>';

        tr.innerHTML = `
            <td class="text-center py-2 px-1 engine-action-col position-relative" style="width: 50px;">
                <div class="dropdown d-inline-block">
                    <button type="button"
                            class="btn btn-icon btn-ghost-secondary btn-sm p-1 rounded"
                            data-bs-toggle="dropdown"
                            aria-expanded="false"
                            title="Actions"
                            aria-label="${__t("Actions for picklist")} ${escapeHtml(item.label)}">
                        <i class="bi bi-three-dots-vertical fs-5"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-start shadow-sm border-secondary-subtle p-1">
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                               href="${escapeHtml(detailUrl)}">
                                <i class="bi bi-list-ul text-primary"></i>
                                <span>Manage values</span>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                               href="${escapeHtml(editUrl)}">
                                <i class="bi bi-pencil text-secondary"></i>
                                <span>Edit</span>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                               href="${escapeHtml(duplicateUrl)}">
                                <i class="bi bi-files text-secondary"></i>
                                <span>${__t("Duplicate")}</span>
                            </a>
                        </li>
                        ${deleteItemHtml}
                    </ul>
                </div>
            </td>
            <td class="py-2">
                <a href="${escapeHtml(detailUrl)}"
                   class="fw-semibold text-body text-decoration-none hover-underline
                          d-inline-flex align-items-center gap-1.5"
                   title="Preview picklist">
                    <i class="bi bi-bookmark-star text-primary"></i>
                    <span>${escapeHtml(item.label)}</span>
                </a>
            </td>
            <td class="py-2 font-monospace small">
                <code class="text-primary">${escapeHtml(item.name)}</code>
            </td>
            <td class="py-2 text-center">
                <span class="badge bg-blue-lt font-monospace fs-7">
                    ${Number(valCount)} ${valCount === 1 ? 'value' : 'values'}
                </span>
            </td>
            <td class="py-2 text-center">
                ${activeBadgeHtml}
            </td>
            <td class="py-2 text-center">
                ${systemBadgeHtml}
            </td>
        `;

        return tr;
    }

    function renderPicklistRows(items) {
        const tbody = document.getElementById('module-picklists-tbody');
        const emptyState = document.getElementById('module-picklists-empty');
        const countText = document.getElementById('module-picklists-count-text');
        const card = document.getElementById('module-picklists-card');
        const moduleId = card ? Number.parseInt(card.dataset.moduleId, 10) : 0;
        const returnUrl = card ? card.dataset.returnUrl || globalThis.location.href : '';

        if (!tbody) {
            return;
        }

        if (countText) {
            countText.textContent = formatPicklistCount(items.length);
        }

        if (items.length === 0) {
            clearDomNode(tbody);
            emptyState?.classList.remove('d-none');
            return;
        }

        emptyState?.classList.add('d-none');
        const fragment = document.createDocumentFragment();

        for (const item of items) {
            fragment.appendChild(createPicklistRowElement(item, moduleId, returnUrl));
        }

        clearDomNode(tbody);
        tbody.appendChild(fragment);

        const deleteModalEl = document.getElementById('modal-module-picklist-delete');
        const deletePicklistModal = deleteModalEl && globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getOrCreateInstance(deleteModalEl)
            : null;

        const deleteButtons = tbody.querySelectorAll('.btn-del-picklist');
        for (const btn of deleteButtons) {
            btn.addEventListener('click', () => {
                pendingDeletePicklistId = Number.parseInt(btn.dataset.picklistId, 10);
                const nameEl = document.getElementById('del-module-picklist-name-text');
                if (nameEl) {
                    nameEl.textContent = btn.dataset.picklistLabel || `#${pendingDeletePicklistId}`;
                }
                deletePicklistModal?.show();
            });
        }
    }

    async function executeDeletePicklist(moduleId, getCsrfTokenFn) {
        if (!pendingDeletePicklistId || !moduleId) {
            return;
        }

        const deleteModalEl = document.getElementById('modal-module-picklist-delete');
        const deletePicklistModal = deleteModalEl && globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getInstance(deleteModalEl)
            : null;

        try {
            const deleteEndpoint = `/htmx/engine/system_modules/${moduleId}` +
                `/picklists/${pendingDeletePicklistId}`;
            const response = await globalThis.AmmonlyApiClient.raw(deleteEndpoint, {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': getCsrfTokenFn ? getCsrfTokenFn() : '',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            const json = await response.json();
            if (json.success) {
                deletePicklistModal?.hide();
                picklistsCache = picklistsCache.filter(p => p.id !== pendingDeletePicklistId);
                applyPicklistColFilters();
            } else {
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger',
                    json.error || __t("Error while deleting picklist.")
                );
            }
        } catch (err) {
            console.error('Failed to delete picklist:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                'danger',
                __t("An error occurred while deleting the picklist.")
            );
        }
    }

    globalThis.AmmonlyModuleRelationsPicklists = {
        bindPicklistColumnFilters,
        applyPicklistColFilters,
        loadModulePicklists,
        executeDeletePicklist,
    };
})();
