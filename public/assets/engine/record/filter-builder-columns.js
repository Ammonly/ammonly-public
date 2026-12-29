/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file filter-builder-columns.js
 * @description Filter Visual Builder - Columns selection, ordering, and sort field synchronizer.
 * @module EngineRecord/FilterBuilderColumns
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const escapeHtml = (val) => globalThis.AmmonlyUtils.escapeHtml(val);

    function renderAvailableFields(container, availableFields, onAdd) {
        if (!container) return;
        clearDomNode(container);
        if (availableFields.length === 0) {
            globalThis.AmmonlyDom.emptyState(container, {
                message: 'All fields added.',
                className: 'text-secondary small p-2',
            });
            return;
        }

        availableFields.forEach(f => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'list-group-item list-group-item-action d-flex ' +
                'justify-content-between align-items-center py-2 px-3';
            globalThis.AmmonlyDom.setSanitizedHtml(btn, `
                <div>
                    <span class="fw-medium">${escapeHtml(f.label)}</span>
                    <span class="text-secondary small ms-1 font-monospace">(${escapeHtml(f.field_key)})</span>
                </div>
                <i class="bi bi-plus-circle text-primary fs-5"></i>
            `);
            btn.addEventListener('click', () => onAdd(f.field_key));
            container.appendChild(btn);
        });
    }

    function renderSelectedFields(container, selectedKeys, schemaFields, onMove, onRemove) {
        if (!container) return;
        clearDomNode(container);
        if (selectedKeys.length === 0) {
            globalThis.AmmonlyDom.emptyState(container, {
                message: 'No columns selected. Click a field from the left list to add it.',
                className: 'text-secondary small p-3 text-center',
            });
            return;
        }

        selectedKeys.forEach((key, index) => {
            const dom = globalThis.AmmonlyDom;
            const f = schemaFields.find(field => field.field_key === key) || { field_key: key, label: key };
            const item = document.createElement('div');
            item.className = 'list-group-item d-flex justify-content-between ' +
                'align-items-center py-2 px-3 border-bottom';

            const leftDiv = document.createElement('div');
            leftDiv.className = 'd-flex align-items-center gap-2';
            dom.setSanitizedHtml(leftDiv, `
                <span class="badge bg-secondary-subtle text-secondary font-monospace">${Number(index + 1)}</span>
                <span class="fw-medium">${escapeHtml(f.label)}</span>
                <span class="text-secondary small font-monospace">(${escapeHtml(f.field_key)})</span>
            `);

            const btnGroup = document.createElement('div');
            btnGroup.className = 'btn-group btn-group-sm';

            const btnUp = document.createElement('button');
            btnUp.type = 'button';
            btnUp.className = 'btn btn-ghost-secondary btn-sm p-1';
            btnUp.title = 'Move up';
            btnUp.setAttribute('aria-label', 'Move up');
            dom.setChildren(btnUp, [dom.icon('bi bi-arrow-up')]);
            btnUp.disabled = index === 0;
            btnUp.addEventListener('click', () => onMove(index, -1));

            const btnDown = document.createElement('button');
            btnDown.type = 'button';
            btnDown.className = 'btn btn-ghost-secondary btn-sm p-1';
            btnDown.title = 'Move down';
            btnDown.setAttribute('aria-label', 'Move down');
            dom.setChildren(btnDown, [dom.icon('bi bi-arrow-down')]);
            btnDown.disabled = index === selectedKeys.length - 1;
            btnDown.addEventListener('click', () => onMove(index, 1));

            const btnDel = document.createElement('button');
            btnDel.type = 'button';
            btnDel.className = 'btn btn-ghost-danger btn-sm p-1 ms-1';
            btnDel.title = 'Delete column';
            btnDel.setAttribute('aria-label', 'Delete column');
            dom.setChildren(btnDel, [dom.icon('bi bi-x-lg')]);
            btnDel.addEventListener('click', () => onRemove(index));

            btnGroup.appendChild(btnUp);
            btnGroup.appendChild(btnDown);
            btnGroup.appendChild(btnDel);

            item.appendChild(leftDiv);
            item.appendChild(btnGroup);
            container.appendChild(item);
        });
    }

    function renderColumnsSelector(availContainer, selContainer, selectedKeys, schemaFields, onAdd, onMove, onRemove) {
        const widgetRoot = availContainer?.closest('.filter-columns-builder-widget') || document;
        const searchInput = widgetRoot.querySelector('.filter-fields-search-input');

        function doRender() {
            const query = (searchInput?.value || '').trim().toLowerCase();
            const availableFields = schemaFields
                .filter(f => !selectedKeys.includes(f.field_key))
                .filter(f => !query || f.label.toLowerCase().includes(query)
                    || f.field_key.toLowerCase().includes(query));

            renderAvailableFields(availContainer, availableFields, (key) => {
                onAdd(key);
                if (searchInput) {
                    searchInput.value = '';
                }
            });
            renderSelectedFields(selContainer, selectedKeys, schemaFields, onMove, onRemove);
        }

        if (searchInput) {
            searchInput._filterCtx = { schemaFields, selectedKeys, availContainer, onAdd };
            if (!searchInput._hasFilterListener) {
                searchInput._hasFilterListener = true;
                searchInput.addEventListener('input', () => {
                    const ctx = searchInput._filterCtx;
                    if (!ctx) return;
                    const query = searchInput.value.trim().toLowerCase();
                    const availableFields = ctx.schemaFields
                        .filter(f => !ctx.selectedKeys.includes(f.field_key))
                        .filter(f => !query || f.label.toLowerCase().includes(query)
                            || f.field_key.toLowerCase().includes(query));
                    renderAvailableFields(ctx.availContainer, availableFields, (key) => {
                        ctx.onAdd(key);
                        searchInput.value = '';
                    });
                });
            }
        }

        doRender();
    }

    function updateSortOptions(sortSelect, schemaFields, currentSortField) {
        if (!sortSelect) return;
        const currentVal = currentSortField || sortSelect.value || 'id';
        clearDomNode(sortSelect);
        const idOpt = document.createElement('option');
        idOpt.value = 'id';
        idOpt.textContent = 'ID';
        sortSelect.appendChild(idOpt);

        schemaFields.forEach(f => {
            if (f.field_key === 'id') return;
            const opt = document.createElement('option');
            opt.value = f.field_key;
            opt.textContent = `${f.label} (${f.field_key})`;
            if (f.field_key === currentVal) {
                opt.selected = true;
            }
            sortSelect.appendChild(opt);
        });

        if (currentVal === 'id') {
            sortSelect.value = 'id';
        }
    }

    function syncVisibleFieldsInput(hiddenInput, selectedKeys) {
        if (hiddenInput?.tagName === 'INPUT') {
            hiddenInput.value = JSON.stringify(selectedKeys);
        }
    }

    function validateLinkFieldRequirement(selectedKeys, schemaFields, linkFieldKey) {
        const warningEl = document.getElementById('filter-link-field-warning');
        if (!warningEl) return true;

        if (!linkFieldKey) {
            warningEl.classList.add('d-none');
            return true;
        }

        warningEl.classList.add('d-none');
        return true;
    }

    function initFieldsTomSelect(selectEl, schemaFields, selectedKeys, onOrderChange) {
        if (!selectEl || !globalThis.TomSelect) return null;

        if (selectEl.tomselect) {
            selectEl.tomselect.destroy();
        }

        const options = schemaFields.map(f => ({
            field_key: f.field_key,
            label: f.label || f.field_key,
            group: f.is_system ? 'system' : 'standard',
            is_system: f.is_system,
        }));

        const ts = new globalThis.TomSelect(selectEl, {
            dropdownParent: 'body',
            plugins: {
                remove_button: { title: 'Delete field' },
                clear_button: { title: 'Clear choice' },
            },
            optgroups: [
                { value: 'standard', label: 'Fields basic' },
                { value: 'system', label: 'Fields system' },
            ],
            optgroupField: 'group',
            valueField: 'field_key',
            labelField: 'label',
            searchField: ['label', 'field_key'],
            options: options,
            items: selectedKeys,
            closeAfterSelect: false,
            hideSelected: true,
            maxOptions: 300,
            render: {
                option: function(data, escape) {
                    return `<div class="d-flex justify-content-between align-items-center py-1">
                        <span class="fw-medium">${escape(data.label)}</span>
                        <span class="text-secondary small font-monospace">(${escape(data.field_key)})</span>
                    </div>`;
                },
                item: function(data, escape) {
                    return `<div class="d-inline-flex align-items-center gap-1 font-monospace">
                        <span>${escape(data.label || data.field_key)}</span>
                    </div>`;
                },
                optgroup_header: function(data, escape) {
                    const lbl = escape(data.label);
                    return `<div class="optgroup-header fw-bold text-uppercase text-secondary ` +
                        `fs-8 py-1 px-2 border-bottom bg-body-tertiary">${lbl}</div>`;
                }
            }
        });

        if (globalThis.Sortable && ts.control) {
            ts.sortableInstance = globalThis.Sortable.create(ts.control, {
                items: '.item',
                animation: 150,
                onEnd: function() {
                    const newItems = Array.from(ts.control.querySelectorAll('.item'))
                        .map(el => el.dataset.value)
                        .filter(Boolean);
                    ts.setValue(newItems, true);
                    if (typeof onOrderChange === 'function') {
                        onOrderChange(newItems);
                    }
                }
            });
        }

        ts.on('change', (val) => {
            let currentItems = [];
            if (Array.isArray(val)) {
                currentItems = val;
            } else if (val) {
                currentItems = [val];
            }
            if (typeof onOrderChange === 'function') {
                onOrderChange(currentItems);
            }
        });

        return ts;
    }

    globalThis.AmmonlyFilterBuilderColumns = {
        initFieldsTomSelect,
        renderColumnsSelector,
        updateSortOptions,
        syncVisibleFieldsInput,
        validateLinkFieldRequirement,
        escapeHtml,
    };
})();
