/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-core-table-render.js
 * @description Table column parsing, row rendering, pagination, and info summary for Engine Grid.
 * @module EngineGrid/TableRender
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const columnPools = new Map();

    function ensureModuleColumnPool(moduleName, table) {
        let pool = columnPools.get(moduleName);
        if (pool && pool.table === table) return pool;
        pool = { table, headers: new Map(), filters: new Map() };
        const headerThs = Array.from(table.querySelectorAll('thead tr:first-child th[data-field]'));
        const filterThs = Array.from(
            table.querySelectorAll('thead tr:nth-child(2) th:not(.engine-action-col):not(.engine-selection-col)')
        );
        headerThs.forEach((th, idx) => {
            const key = th.dataset.field;
            if (!key) return;
            pool.headers.set(key, th);
            const fltTh = table.querySelector(`thead th[data-filter-col="${cssEscape(key)}"]`) || filterThs[idx];
            if (fltTh) pool.filters.set(key, fltTh);
        });
        const tpl = document.getElementById(`grid-columns-pool-${moduleName}`);
        const root = tpl?.content || tpl;
        if (root) {
            root.querySelectorAll('[data-pool-row="headers"] th[data-field]').forEach((th) => {
                if (th.dataset.field && !pool.headers.has(th.dataset.field)) pool.headers.set(th.dataset.field, th);
            });
            root.querySelectorAll('[data-pool-row="filters"] th[data-filter-col]').forEach((th) => {
                const k = th.dataset.filterCol;
                if (k && !pool.filters.has(k)) pool.filters.set(k, th);
            });
        }
        columnPools.set(moduleName, pool);
        return pool;
    }

    function canResolveFilterColumns(moduleName, nextColsCsv) {
        const table = document.getElementById(`grid-table-${moduleName}`);
        if (!table) return false;
        const keys = String(nextColsCsv || '').split(',').map((s) => s.trim()).filter(Boolean);
        if (keys.length === 0) return true;
        const cur = Array.from(table.querySelectorAll('thead th[data-field]'), (th) => th.dataset.field).join(',');
        if (cur === keys.join(',')) return true;
        const pool = ensureModuleColumnPool(moduleName, table);
        return keys.every((k) => pool.headers.has(k) && pool.filters.has(k));
    }

    function resetTableHeadFilterValues(table) {
        table.querySelectorAll('thead input.engine-filter-input').forEach((inp) => { inp.value = ''; });
        table.querySelectorAll('thead select[data-field]').forEach((sel) => {
            if (sel.tomselect) sel.tomselect.clear(true);
            else Array.from(sel.options).forEach((o) => { o.selected = false; });
        });
    }

    function mountResolvedHeaderColumns(table, pool, keys) {
        const hRow = table.querySelector('thead tr:first-child');
        const fRow = table.querySelector('thead tr:nth-child(2)');
        if (!hRow || !fRow) return false;
        const hEnd = hRow.querySelector('.engine-selection-col') || null;
        const fEnd = fRow.querySelector('.engine-selection-col') || null;
        Array.from(hRow.querySelectorAll('th[data-field]')).forEach((th) => {
            pool.headers.set(th.dataset.field, th);
            th.remove();
        });
        Array.from(fRow.querySelectorAll('th:not(.engine-action-col):not(.engine-selection-col)')).forEach((th) => {
            if (th.dataset.filterCol) pool.filters.set(th.dataset.filterCol, th);
            th.remove();
        });
        for (const key of keys) {
            hRow.insertBefore(pool.headers.get(key), hEnd);
            fRow.insertBefore(pool.filters.get(key), fEnd);
        }
        return true;
    }

    function syncTableColumnsForFilter(moduleName, nextColsCsv, state, fetchDate) {
        const table = document.getElementById(`grid-table-${moduleName}`);
        if (!table) return;
        const keys = String(nextColsCsv || '').split(',').map((s) => s.trim()).filter(Boolean);
        const cur = Array.from(table.querySelectorAll('thead th[data-field]'), (th) => th.dataset.field).join(',');
        if (keys.length > 0 && cur !== keys.join(',') && canResolveFilterColumns(moduleName, nextColsCsv)) {
            if (mountResolvedHeaderColumns(table, ensureModuleColumnPool(moduleName, table), keys)) {
                globalThis.AmmonlyGridFilters?.initTomSelects?.(state, fetchDate);
            }
        }
        resetTableHeadFilterValues(table);
    }
    function collectHeaderColumnMeta(th, acc) {
        const fieldKey = th.dataset.field;
        if (!fieldKey) return;
        acc.columns.push(fieldKey);
        acc.types[fieldKey] = th.dataset.uitype || 'default';
        acc.labels[fieldKey] = th.childNodes[0]?.textContent?.trim() || fieldKey;
        if (th.dataset.readonly === '1') acc.readonlyCols[fieldKey] = true;
        if (th.dataset.isTitle === '1') acc.titleCols[fieldKey] = true;
        if (th.dataset.canViewRelation !== undefined) {
            acc.canViewRelations[fieldKey] = th.dataset.canViewRelation === '1';
        }
        if (th.dataset.relationModule) acc.relModules[fieldKey] = th.dataset.relationModule;
    }

    function getTableColumns(moduleName) {
        const acc = {
            columns: [], types: {}, relModules: {}, labels: {}, readonlyCols: {}, titleCols: {}, canViewRelations: {},
        };
        const table = document.getElementById(`grid-table-${moduleName}`);
        if (!table) return acc;
        for (const th of table.querySelectorAll('thead th[data-field]')) collectHeaderColumnMeta(th, acc);
        return acc;
    }

    function renderRows(tableBody, records, moduleName, state) {
        if (records.length === 0) {
            const tr = document.createElement('tr');
            const td = Object.assign(document.createElement('td'), { className: 'text-center py-5 text-secondary' });
            td.setAttribute('colspan', '25');
            const icon = Object.assign(document.createElement('i'), { className: 'bi bi-inbox fs-3 d-block mb-2' });
            icon.setAttribute('aria-hidden', 'true');
            td.append(icon, document.createTextNode(__t('No records found.')));
            tr.appendChild(td);
            tableBody.replaceChildren(tr);
            return;
        }
        const {
            columns: columnKeys, types: columnUiTypees, relModules: columnRelModules, labels: columnLabels,
            readonlyCols: columnReadonly, titleCols: columnIsTitle, canViewRelations: columnCanViewRel,
        } = getTableColumns(moduleName);
        if (state && typeof state === 'object') state.columnIsTitle = columnIsTitle;
        const fragment = document.createDocumentFragment();
        for (const record of records) {
            if (globalThis.AmmonlyGridFormatter?.createRowElement) {
                fragment.appendChild(globalThis.AmmonlyGridFormatter.createRowElement(
                    record, columnKeys, columnUiTypees, state, columnRelModules,
                    columnLabels, columnReadonly, columnCanViewRel
                ));
            }
        }
        tableBody.replaceChildren(fragment);
    }

    function renderPagination(paginationId, state, handlePaginationClick) {
        const paginationEl = document.getElementById(paginationId);
        if (!paginationEl) return;
        const { page, totalPages } = state;
        const fragment = document.createDocumentFragment();

        const addPageItem = (label, targetPage, disabled, active, title = '') => {
            const li = Object.assign(document.createElement('li'), {
                className: `page-item${disabled ? ' disabled' : ''}${active ? ' active' : ''}`,
            });
            const a = Object.assign(document.createElement('a'), { className: 'page-link', href: '#' });
            a.setAttribute('aria-label', title || `${__t('Page')} ${targetPage}`);
            if (title) a.title = title;
            a.dataset.page = String(targetPage);
            if (active) a.setAttribute('aria-current', 'page');
            if (typeof label === 'string' && label.includes('<')) {
                const icon = document.createElement('i');
                if (label.includes('chevron-double-left')) icon.className = 'bi bi-chevron-double-left';
                else if (label.includes('chevron-left')) icon.className = 'bi bi-chevron-left';
                else if (label.includes('chevron-double-right')) icon.className = 'bi bi-chevron-double-right';
                else if (label.includes('chevron-right')) icon.className = 'bi bi-chevron-right';
                icon.setAttribute('aria-hidden', 'true');
                a.appendChild(icon);
            } else {
                a.textContent = String(label);
            }
            li.appendChild(a);
            fragment.appendChild(li);
        };

        addPageItem('<i class="bi bi-chevron-double-left"></i>', 1, page <= 1, false, __t('First page'));
        addPageItem('<i class="bi bi-chevron-left"></i>', page - 1, page <= 1, false, __t('Previous page'));
        const windowSize = 5;
        let start = Math.max(1, page - Math.floor(windowSize / 2));
        const end = Math.min(totalPages, start + windowSize - 1);
        start = Math.max(1, end - windowSize + 1);
        for (let i = start; i <= end; i++) addPageItem(String(i), i, false, i === page, `${__t('Page')} ${i}`);
        addPageItem('<i class="bi bi-chevron-right"></i>', page + 1, page >= totalPages, false, __t('Next page'));
        const lastIcon = '<i class="bi bi-chevron-double-right"></i>';
        addPageItem(lastIcon, totalPages, page >= totalPages, false, __t('Last page'));

        paginationEl.replaceChildren(fragment);
        paginationEl.addEventListener('click', handlePaginationClick);
    }

    function renderInfo(infoId, state) {
        const infoEl = document.getElementById(infoId);
        if (!infoEl) return;
        if (state.total === 0) {
            infoEl.textContent = __t('0 records');
            return;
        }
        const start = ((state.page - 1) * state.limit) + 1;
        const end = Math.min(state.total, state.page * state.limit);
        const locale = (typeof document !== 'undefined' && document.documentElement?.lang) || undefined;
        infoEl.textContent = `${start}–${end} ${__t('of')} ${state.total.toLocaleString(locale)}`;
    }

    function updateSegmentedGlider(container, moduleName) {
        if (!container) {
            container = document.getElementById(`grid-record-status-switcher-${moduleName}`);
        }
        if (!container) {
            return;
        }
        const activeBtn = container.querySelector('.engine-segmented-option.active')
            || container.querySelector('.engine-segmented-option');
        const glider = container.querySelector('.engine-segmented-glider');
        if (glider && activeBtn) {
            glider.style.width = `${activeBtn.offsetWidth}px`;
            glider.style.transform = `translateX(${activeBtn.offsetLeft - 2}px)`;
        }
    }

    function ensureDynamicFilterOption(select, valStr) {
        if (!valStr || Array.from(select.options).some(opt => opt.value === valStr)) {
            return;
        }
        const opt = document.createElement('option');
        opt.value = valStr;
        opt.textContent = valStr;
        select.appendChild(opt);
        if (select.tomselect && typeof select.tomselect.addOption === 'function') {
            select.tomselect.addOption({ value: valStr, text: valStr });
        }
    }

    function syncSelectElementFilterValue(select, filterVal) {
        const valStr = String(filterVal);
        const parts = select.multiple ? valStr.split(',').map(s => s.trim()).filter(Boolean) : [valStr];
        parts.forEach(part => ensureDynamicFilterOption(select, part));
        if (select.tomselect) {
            select.tomselect.setValue(select.multiple ? parts : valStr, true);
            return;
        }
        if (select.multiple) {
            const partSet = new Set(parts);
            Array.from(select.options).forEach(opt => {
                opt.selected = partSet.has(opt.value);
            });
        } else {
            select.value = valStr;
        }
    }

    function syncSortHeaders(moduleName, state) {
        const table = document.getElementById(`grid-table-${moduleName}`);
        if (!table) {
            return;
        }
        const sortField = state?.sortBy || '';
        const isAsc = (state?.sortOrder || 'ASC').toUpperCase() === 'ASC';
        const activeSortDir = isAsc ? 'ascending' : 'descending';
        table.querySelectorAll('thead th.engine-sort-header').forEach(th => {
            const isSorted = th.dataset.field === sortField;
            th.setAttribute('aria-sort', isSorted ? activeSortDir : 'none');
            const icon = th.querySelector('i.bi-chevron-expand, i.bi-chevron-up, i.bi-chevron-down');
            if (icon) {
                icon.classList.remove('bi-chevron-expand', 'bi-chevron-up', 'bi-chevron-down', 'text-primary');
                if (isSorted) {
                    icon.classList.add(isAsc ? 'bi-chevron-up' : 'bi-chevron-down', 'text-primary');
                } else {
                    icon.classList.add('bi-chevron-expand', 'text-secondary');
                }
            }
        });
    }

    function cssEscape(val) {
        const str = String(val ?? '');
        return typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
            ? CSS.escape(str)
            : str.replace(/([^\w-])/g, '\\$1');
    }

    function syncTableHeadFilterInputs(table, filters) {
        if (!table || !filters) {
            return;
        }
        for (const [fieldKey, filterVal] of Object.entries(filters)) {
            if (!filterVal || fieldKey === '_letter' || fieldKey === '_letter_field') {
                continue;
            }
            const safeKey = cssEscape(fieldKey);
            const input = table.querySelector(`thead input.engine-filter-input[data-field="${safeKey}"]`);
            if (input) {
                input.value = filterVal;
            }
            const select = table.querySelector(`thead select[data-field="${safeKey}"]`);
            if (select) {
                syncSelectElementFilterValue(select, filterVal);
            }
        }
    }

    function syncSegmentedStatusSwitcher(moduleName, recordStatus) {
        if (recordStatus === null || recordStatus === undefined) {
            return;
        }
        const segContainer = document.getElementById(`grid-record-status-switcher-${moduleName}`);
        if (!segContainer) {
            return;
        }
        segContainer.dataset.activeStatus = String(recordStatus);
        segContainer.querySelectorAll('.engine-segmented-option').forEach(opt => {
            const isActive = Number.parseInt(opt.dataset.status || '1', 10) === recordStatus;
            opt.classList.toggle('active', isActive);
            opt.setAttribute('aria-checked', isActive ? 'true' : 'false');
        });
        updateSegmentedGlider(segContainer, moduleName);
    }

    function syncInitialAlphabetBarState(moduleName, state) {
        const alphabetBar = document.getElementById(`grid-alphabet-bar-${moduleName}`);
        if (!alphabetBar) {
            return;
        }
        const activeLetter = (state.filters._letter || '').trim().toUpperCase();
        const hasAvailableList = Array.isArray(state.availableLetters);
        alphabetBar.querySelectorAll('.btn-grid-alphabet-letter').forEach(btn => {
            const letter = (btn.dataset.letter || '').trim().toUpperCase();
            const isMatch = activeLetter !== '' && letter === activeLetter;
            btn.classList.toggle('active', isMatch);
            btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
            if (!hasAvailableList) {
                btn.disabled = false;
                btn.classList.remove('disabled');
                btn.setAttribute('aria-disabled', 'false');
            }
        });
        alphabetBar.querySelectorAll('.btn-grid-alphabet-reset').forEach(btn => {
            const isResetActive = activeLetter === '';
            btn.classList.toggle('active', isResetActive);
            btn.setAttribute('aria-pressed', isResetActive ? 'true' : 'false');
        });
    }

    function syncInitialColumnFilterInputs(moduleName, state) {
        syncTableHeadFilterInputs(document.getElementById(`grid-table-${moduleName}`), state.filters);
        syncSortHeaders(moduleName, state);

        const limitSelect = document.getElementById(`grid-limit-${moduleName}`);
        if (limitSelect instanceof HTMLSelectElement && state.limit) {
            limitSelect.value = String(state.limit);
        }

        syncSegmentedStatusSwitcher(moduleName, state.recordStatus);
        syncInitialAlphabetBarState(moduleName, state);
    }

    function updateAlphabetBarAvailability(moduleName, availableLetters, state) {
        const alphabetBar = document.getElementById(`grid-alphabet-bar-${moduleName}`);
        if (!alphabetBar || !Array.isArray(availableLetters)) return;
        const availableSet = new Set(availableLetters.map(l => String(l).trim().toUpperCase()));
        const activeLetter = (state?.filters?._letter || '').trim().toUpperCase();
        alphabetBar.querySelectorAll('.btn-grid-alphabet-letter').forEach(btn => {
            const letter = (btn.dataset.letter || '').trim().toUpperCase();
            const isActive = activeLetter !== '' && letter === activeLetter;
            const isAvailable = isActive || availableSet.has(letter);
            btn.disabled = !isAvailable;
            btn.classList.toggle('disabled', !isAvailable);
            btn.setAttribute('aria-disabled', isAvailable ? 'false' : 'true');
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
        alphabetBar.querySelectorAll('.btn-grid-alphabet-reset').forEach(btn => {
            const isResetActive = activeLetter === '';
            btn.classList.toggle('active', isResetActive);
            btn.setAttribute('aria-pressed', isResetActive ? 'true' : 'false');
        });
    }

    globalThis.AmmonlyGridTableRender = {
        getTableColumns, renderRows, renderPagination, renderInfo, updateSegmentedGlider,
        syncSortHeaders, syncInitialColumnFilterInputs, updateAlphabetBarAvailability,
        canResolveFilterColumns, syncTableColumnsForFilter,
    };
})();
