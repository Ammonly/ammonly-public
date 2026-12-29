/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file picklist-table.js
 * @description Picklist Values table rendering, column filtering, and SortableJS drag & drop order persistence.
 * @module EnginePicklist/Table
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let sortableInstance = null;

    const activeFilters = {
        label: '',
        value: '',
        color: '',
        status: ''
    };

    const escapeHtml = (val) => {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        const box = { innerHTML: "" };
        globalThis.AmmonlyDom.setChildren(box, [String(val ?? "")]);
        return box.innerHTML;
    };

    function bindColumnFilters(onFilterApply) {
        const filterInputs = document.querySelectorAll('.picklist-col-filter');
        filterInputs.forEach(input => {
            input.addEventListener('input', (e) => handleColumnFilterChange(e, onFilterApply));
            input.addEventListener('change', (e) => handleColumnFilterChange(e, onFilterApply));
        });

        const btnClear = document.getElementById('btn-clear-picklist-filters');
        if (btnClear) {
            btnClear.addEventListener('click', () => clearAllColumnFilters(onFilterApply));
        }
    }

    function handleColumnFilterChange(e, onFilterApply) {
        const filterKey = e.target.dataset.filter;
        if (filterKey && Object.hasOwn(activeFilters, filterKey)) {
            activeFilters[filterKey] = e.target.value.trim().toLowerCase();
        }
        if (typeof onFilterApply === 'function') {
            onFilterApply();
        }
    }

    function clearAllColumnFilters(onFilterApply) {
        Object.keys(activeFilters).forEach(k => {
            activeFilters[k] = '';
        });
        document.querySelectorAll('.picklist-col-filter').forEach(input => {
            input.value = '';
        });
        if (typeof onFilterApply === 'function') {
            onFilterApply();
        }
    }

    function applyColumnFilters(valuesCache, isSystem) {
        const hasFilters = Object.values(activeFilters).some(v => v !== '');
        const btnClear = document.getElementById('btn-clear-picklist-filters');
        if (btnClear) {
            if (hasFilters) {
                btnClear.classList.remove('d-none');
            } else {
                btnClear.classList.add('d-none');
            }
        }

        const filtered = valuesCache.filter(item => {
            if (activeFilters.label && !item.label.toLowerCase().includes(activeFilters.label)) {
                return false;
            }
            if (activeFilters.value && !item.value.toLowerCase().includes(activeFilters.value)) {
                return false;
            }
            if (activeFilters.color && (item.color || '').toLowerCase() !== activeFilters.color) {
                return false;
            }
            if (activeFilters.status !== '') {
                const itemStatus = item.is_active ? '1' : '0';
                if (itemStatus !== activeFilters.status) {
                    return false;
                }
            }
            return true;
        });

        renderValuesTable(filtered, isSystem, valuesCache);
        updateFooterCount(filtered.length, valuesCache.length, hasFilters);
    }

    function updateFooterCount(visibleCount, totalCount, isFiltered) {
        const countText = document.getElementById('picklist-val-count-text');
        if (!countText) {
            return;
        }
        if (isFiltered) {
            countText.textContent = `Visible: ${visibleCount} ${__t("of")} ${totalCount} positions`;
        } else {
            countText.textContent = `${totalCount} positions`;
        }
    }

    function renderValuesTable(values, isSystem, valuesCache) {
        const tbody = document.getElementById('picklist-values-tbody');
        if (!tbody) {
            return;
        }

        clearDomNode(tbody);

        if (values.length === 0) {
            globalThis.AmmonlyDom.emptyState(tbody, {
                colSpan: 6,
                icon: 'bi bi-inbox fs-2 d-block mb-1',
                message: 'No picklist values defined.',
                className: 'text-center py-4 text-secondary',
            });
            return;
        }

        values.forEach(item => {
            const tr = createTableRow(item, isSystem);
            tbody.appendChild(tr);
        });

        bindRowActionButtons(tbody, isSystem, valuesCache);
    }

    function resolveBadgeClass(color) {
        if (!color) {
            return 'bg-secondary-lt';
        }
        if (typeof globalThis.AmmonlyPicklistIconPicker?.getBadgeClass === 'function') {
            return globalThis.AmmonlyPicklistIconPicker.getBadgeClass(color);
        }
        if (typeof globalThis.AmmonlyPicklistModal?.getBadgeClass === 'function') {
            return globalThis.AmmonlyPicklistModal.getBadgeClass(color);
        }
        return 'bg-secondary-lt';
    }

    function createTableRow(item, isSystem) {
        const tr = document.createElement('tr');
        tr.dataset.id = item.id;
        tr.className = item.is_active ? '' : 'opacity-75 bg-body-tertiary';

        const colorClass = resolveBadgeClass(item.color);
        const colorHtml = item.color
            ? `<span class="badge ${colorClass} text-uppercase font-monospace fs-7">${escapeHtml(item.color)}</span>`
            : '<span class="text-secondary small fst-italic">—</span>';

        const iconHtml = item.icon_class
            ? `<span class="d-inline-flex align-items-center gap-1">`
                + `<i class="${escapeHtml(item.icon_class)} fs-4 text-primary"></i>`
                + `<code class="small text-secondary">${escapeHtml(item.icon_class)}</code></span>`
            : '<span class="text-secondary small fst-italic">—</span>';

        const defaultHtml = item.is_default
            ? '<span class="badge bg-warning-subtle text-warning border border-warning-subtle">'
                + '<i class="bi bi-star-fill me-1"></i>Default</span>'
            : '<span class="text-secondary small fst-italic">—</span>';

        const statusHtml = item.is_active
            ? '<span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>'
            : '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Inactive</span>';

        const handleHtml = isSystem
            ? '<td class="text-center text-secondary small py-2">—</td>'
            : '<td class="text-center cursor-grab drag-handle py-2 text-secondary hover-text-primary" '
                + 'title="Drag to reorder"><i class="bi bi-grip-vertical fs-4"></i></td>';

        const shortCodeHtml = item.short_code
            ? '<span class="badge bg-purple-lt border font-monospace ms-1" '
                + `title="${escapeHtml(__t("Prefix shortcut"))}">${escapeHtml(item.short_code)}</span>`
            : '';

        const isNonEditable = item.is_editable === 0 || item.is_editable === false || item.is_editable === '0';
        const editableHtml = isNonEditable
            ? '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle ms-1" '
                + `title="${escapeHtml(__t("Automatically computed / non-editable value"))}">`
                + `<i class="bi bi-lock me-1"></i>${escapeHtml(__t("Automatic"))}</span>`
            : '';
        const isIrrevLock = Number(item.is_lock_irreversible) === 1 || item.is_lock_irreversible === true;
        const locksRecord = isIrrevLock || Number(item.locks_record_edit) === 1 || item.locks_record_edit === true;
        let lockHtml = '';
        if (isIrrevLock) {
            lockHtml = '<span class="badge bg-danger-subtle text-danger-emphasis border border-danger-subtle ms-1" '
                + `title="${escapeHtml(__t("Irreversible status lock"))}">`
                + `<i class="bi bi-shield-lock-fill me-1"></i>${escapeHtml(__t("Irreversible Lock"))}</span>`;
        } else if (locksRecord) {
            lockHtml = '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1" '
                + `title="${escapeHtml(__t("Lock record editing on this status"))}">`
                + `<i class="bi bi-lock-fill me-1"></i>${escapeHtml(__t("Locks Record"))}</span>`;
        }

        globalThis.AmmonlyDom.setSanitizedHtml(tr, `
            ${handleHtml}
            <td class="fw-semibold py-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="badge ${colorClass} border px-2 py-1 fs-6 d-inline-flex align-items-center gap-1">
                        ${item.icon_class ? `<i class="${escapeHtml(item.icon_class)}"></i>` : ''}
                        <span>${escapeHtml(item.label)}</span>
                    </span>
                    <code class="text-secondary small">${escapeHtml(item.value)}</code>
                    ${shortCodeHtml}
                    ${editableHtml}
                    ${lockHtml}
                </div>
            </td>
            <td class="py-2">${colorHtml}</td>
            <td class="py-2">${iconHtml}</td>
            <td class="text-center py-2">${defaultHtml}</td>
            <td class="text-center py-2">${statusHtml}</td>
            ${renderActionsColumn(item, isSystem)}
        `);

        return tr;
    }

    function renderActionsColumn(item, isSystem) {
        const safeId = escapeHtml(item.id);
        if (isSystem) {
            return `
                <td class="text-end py-2 pe-3">
                    <button type="button" class="btn btn-ghost-secondary btn-sm btn-edit-val"
                            data-id="${safeId}" title="Preview values" aria-label="Preview values">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </td>
            `;
        }

        return `
            <td class="text-end py-2 pe-3">
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-ghost-secondary btn-edit-val"
                            data-id="${safeId}" title="Edit value" aria-label="Edit value">
                        <i class="bi bi-pencil" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn-ghost-danger btn-delete-val"
                            data-id="${safeId}" title="Delete value" aria-label="Delete value">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </div>
            </td>
        `;
    }

    function bindRowActionButtons(tbody, isSystem, valuesCache) {
        tbody.querySelectorAll('.btn-edit-val').forEach(btn => {
            btn.addEventListener('click', () => {
                const id = Number.parseInt(btn.dataset.id, 10);
                if (globalThis.AmmonlyPicklistModal?.openValueModal) {
                    globalThis.AmmonlyPicklistModal.openValueModal(id, valuesCache);
                }
            });
        });

        if (!isSystem) {
            tbody.querySelectorAll('.btn-delete-val').forEach(btn => {
                btn.addEventListener('click', () => {
                    const id = Number.parseInt(btn.dataset.id, 10);
                    if (globalThis.AmmonlyPicklistModal?.openDeleteModal) {
                        globalThis.AmmonlyPicklistModal.openDeleteModal(id, valuesCache);
                    }
                });
            });
        }
    }

    function initSortable(tbody, picklistId, csrfToken) {
        if (!globalThis.Sortable || !tbody) {
            return;
        }

        if (sortableInstance) {
            sortableInstance.destroy();
        }

        sortableInstance = new globalThis.Sortable(tbody, {
            handle: '.drag-handle',
            animation: 150,
            ghostClass: 'table-active',
            chosenClass: 'bg-primary-subtle',
            onEnd: async function () {
                const rows = tbody.querySelectorAll('tr[data-id]');
                const orderArray = [];
                rows.forEach((row, index) => {
                    orderArray.push({
                        id: Number.parseInt(row.dataset.id, 10),
                        sort_order: index + 1
                    });
                });

                await saveSortOrder(orderArray, picklistId, csrfToken);
            }
        });
    }

    async function saveSortOrder(orderArray, picklistId, csrfToken) {
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_picklists/${picklistId}/values/reorder`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ order: orderArray })
            });
            const result = await resp.json();
            if (!result.success) {
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger',
                    __t("Error while saving sort order.")
                );
            }
        } catch (err) {
            console.error('Failed to reorder picklist items:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                'danger',
                __t("Communication error while sorting.")
            );
        }
    }

    globalThis.AmmonlyPicklistTable = {
        bindColumnFilters,
        applyColumnFilters,
        renderValuesTable,
        initSortable,
    };
})();
