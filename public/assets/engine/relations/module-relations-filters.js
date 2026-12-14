/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-relations-filters.js
 * @description Module Relations: Filters Tab manager, row rendering, filtering, and deletion.
 * @module EngineModuleRelations/Filters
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
    let filtersCache = [];
    let pendingDeleteFilterId = null;

    const activeFilterFilters = {
        label: '',
        name: '',
        scope: '',
        is_default: '',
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

    function bindFilterColumnFilters() {
        const inputs = document.querySelectorAll('.module-filter-col-filter');
        for (const input of inputs) {
            input.addEventListener('input', handleFilterColFilterChange);
            input.addEventListener('change', handleFilterColFilterChange);
        }

        const btnClear = document.getElementById('btn-clear-module-filters-filters');
        if (btnClear) {
            btnClear.addEventListener('click', clearAllFilterColFilters);
        }
    }

    function handleFilterColFilterChange(e) {
        const key = e.target.dataset.filter;
        if (key && Object.hasOwn(activeFilterFilters, key)) {
            activeFilterFilters[key] = e.target.value.trim().toLowerCase();
        }
        applyFilterColFilters();
    }

    function clearAllFilterColFilters() {
        for (const k of Object.keys(activeFilterFilters)) {
            activeFilterFilters[k] = '';
        }
        const inputs = document.querySelectorAll('.module-filter-col-filter');
        for (const input of inputs) {
            input.value = '';
        }
        applyFilterColFilters();
    }

    function matchesFilterItem(item) {
        if (!matchesStringFilter(item.label, activeFilterFilters.label)) {
            return false;
        }
        if (!matchesStringFilter(item.name, activeFilterFilters.name)) {
            return false;
        }
        if (activeFilterFilters.scope && String(item.scope || '').toLowerCase() !== activeFilterFilters.scope) {
            return false;
        }
        if (!matchesBooleanFilter(item.is_default, activeFilterFilters.is_default)) {
            return false;
        }
        return matchesBooleanFilter(item.is_system, activeFilterFilters.is_system);
    }

    function applyFilterColFilters() {
        const hasActive = Object.values(activeFilterFilters).some(v => v !== '');
        const btnClear = document.getElementById('btn-clear-module-filters-filters');
        if (btnClear) {
            btnClear.classList.toggle('d-none', !hasActive);
        }

        const filtered = filtersCache.filter(matchesFilterItem);
        renderFilterRows(filtered);
    }

    async function loadModuleFilters(moduleId, getCsrfTokenFn) {
        const tbody = document.getElementById('module-filters-tbody');
        if (!tbody || !moduleId) {
            return;
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/system_modules/${moduleId}/filters`, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': getCsrfTokenFn ? getCsrfTokenFn() : ''
                }
            });
            const json = await response.json();
            if (json.success && Array.isArray(json.data)) {
                filtersCache = json.data;
                applyFilterColFilters();
            } else {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-danger">' +
                    __t("Failed to fetch filter list.") + '</td></tr>';
            }
        } catch (err) {
            console.error('Failed to load module filters:', err);
            tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-danger">' +
                __t("Server connection error.") + '</td></tr>';
        }
    }

    function formatFilterCount(count) {
        if (count === 1) {
            return `1 ${__t("filter")}`;
        }
        return `${count} ${__t("filters")}`;
    }

    function createFilterRowElement(item, moduleId, returnUrl) {
        const tr = document.createElement('tr');
        tr.className = 'align-middle';

        const encReturn = encodeURIComponent(returnUrl);
        const editUrl = `/system/filters/${item.id}/edit?return_url=${encReturn}`;
        const duplicateUrl = `/system/filters/create?duplicate_from=${item.id}` +
            `&module_id=${moduleId}&return_url=${encReturn}`;
        const isSystem = item.is_system === 1 || item.is_system === '1' || item.is_system === true;
        const isDefault = item.is_default === 1 || item.is_default === '1' || item.is_default === true;

        const deleteItemHtml = !isSystem ? `
            <li><hr class="dropdown-divider my-1"></li>
            <li>
                <button type="button"
                        class="dropdown-item text-danger d-flex align-items-center gap-2 py-1 px-2 rounded
                               btn-del-filter"
                        data-filter-id="${escapeHtml(item.id)}"
                        data-filter-label="${escapeHtml(item.label)}">
                    <i class="bi bi-trash"></i>
                    <span>Delete</span>
                </button>
            </li>` : '';

        const scopeBadgeClass = item.scope === 'public'
            ? 'bg-primary-subtle text-primary'
            : 'bg-secondary-subtle text-secondary';
        const defaultBadgeHtml = isDefault
            ? '<span class="badge bg-success-subtle text-success fs-7">Default</span>'
            : '<span class="text-secondary opacity-50">-</span>';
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
                            aria-label="${__t("Actions for filter")} ${escapeHtml(item.label)}">
                        <i class="bi bi-three-dots-vertical fs-5"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-start shadow-sm border-secondary-subtle p-1">
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded"
                               href="${escapeHtml(editUrl)}">
                                <i class="bi bi-pencil text-primary"></i>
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
                <a href="${escapeHtml(editUrl)}"
                   class="fw-semibold text-body text-decoration-none hover-underline"
                   title="${__t("Edit filter")}">
                    <span>${escapeHtml(item.label)}</span>
                </a>
            </td>
            <td class="py-2 font-monospace small">
                <code class="text-primary">${escapeHtml(item.name)}</code>
            </td>
            <td class="py-2 text-center">
                <span class="badge ${scopeBadgeClass} fs-7">
                    ${escapeHtml(item.scope || 'private')}
                </span>
            </td>
            <td class="py-2 text-center">
                ${defaultBadgeHtml}
            </td>
            <td class="py-2 text-center">
                ${systemBadgeHtml}
            </td>
        `;

        return tr;
    }

    function renderFilterRows(items) {
        const tbody = document.getElementById('module-filters-tbody');
        const emptyState = document.getElementById('module-filters-empty');
        const countText = document.getElementById('module-filters-count-text');
        const card = document.getElementById('module-filters-card');
        const moduleId = card ? Number.parseInt(card.dataset.moduleId, 10) : 0;
        const returnUrl = card ? card.dataset.returnUrl || globalThis.location.href : '';

        if (!tbody) {
            return;
        }

        if (countText) {
            countText.textContent = formatFilterCount(items.length);
        }

        if (items.length === 0) {
            clearDomNode(tbody);
            emptyState?.classList.remove('d-none');
            return;
        }

        emptyState?.classList.add('d-none');
        const fragment = document.createDocumentFragment();

        for (const item of items) {
            fragment.appendChild(createFilterRowElement(item, moduleId, returnUrl));
        }

        clearDomNode(tbody);
        tbody.appendChild(fragment);

        const deleteModalEl = document.getElementById('modal-module-filter-delete');
        const deleteFilterModal = deleteModalEl && globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getOrCreateInstance(deleteModalEl)
            : null;

        const deleteButtons = tbody.querySelectorAll('.btn-del-filter');
        for (const btn of deleteButtons) {
            btn.addEventListener('click', () => {
                pendingDeleteFilterId = Number.parseInt(btn.dataset.filterId, 10);
                const nameEl = document.getElementById('del-module-filter-name-text');
                if (nameEl) {
                    nameEl.textContent = btn.dataset.filterLabel || `#${pendingDeleteFilterId}`;
                }
                deleteFilterModal?.show();
            });
        }
    }

    async function executeDeleteFilter(moduleId, getCsrfTokenFn) {
        if (!pendingDeleteFilterId || !moduleId) {
            return;
        }

        const deleteModalEl = document.getElementById('modal-module-filter-delete');
        const deleteFilterModal = deleteModalEl && globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getInstance(deleteModalEl)
            : null;

        try {
            const response = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_modules/${moduleId}/filters/${pendingDeleteFilterId}`, {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': getCsrfTokenFn ? getCsrfTokenFn() : '',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            const json = await response.json();
            if (json.success) {
                deleteFilterModal?.hide();
                filtersCache = filtersCache.filter(f => f.id !== pendingDeleteFilterId);
                applyFilterColFilters();
            } else {
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger',
                    json.error || __t("Error while deleting filter.")
                );
            }
        } catch (err) {
            console.error('Failed to delete filter:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                'danger',
                __t("An error occurred while deleting the filter.")
            );
        }
    }

    globalThis.AmmonlyModuleRelationsFilters = {
        bindFilterColumnFilters,
        applyFilterColFilters,
        loadModuleFilters,
        executeDeleteFilter,
    };
})();
