/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-core.js
 * @description Core asynchronous DataGrid engine coordinator, fetching, sorting, and pagination.
 * @module EngineGrid/Core
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const Tabs = () => globalThis.AmmonlyGridFilterTabs;
    const Actions = () => globalThis.AmmonlyGridRowActions;
    const Table = () => globalThis.AmmonlyGridTableRender;
    const Filters = () => globalThis.AmmonlyGridColumnFilters;

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.('keydown', handler);
    }

    function syncSearchUrlParam(searchVal) {
        try {
            const url = new URL(globalThis.location.href);
            if (searchVal) url.searchParams.set('search', searchVal);
            else url.searchParams.delete('search');
            globalThis.history?.replaceState?.(null, '', url.toString());
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
    }

    function applyRawUserFiltersJson(rawJson, target) {
        if (!rawJson) return;
        try {
            const parsed = JSON.parse(rawJson);
            if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return;
            for (const [k, v] of Object.entries(parsed)) {
                if (typeof v === 'string' && v.trim() !== '') target[k] = v.trim();
            }
        } catch (err) { console.warn('Failed to parse user filters:', err); }
    }

    function parseInitialGridFilters(scriptTag, initialUrlParams) {
        const initialFilters = {};
        applyRawUserFiltersJson(scriptTag.dataset.userFilters, initialFilters);
        const filterPattern = /^filter\[([^\]]+)\]$/;
        for (const [key, value] of initialUrlParams.entries()) {
            const match = filterPattern.exec(key);
            if (match && value.trim() !== '') initialFilters[match[1]] = value.trim();
        }
        return initialFilters;
    }

    function readDatasetMeta(ds, moduleName) {
        return {
            routeBase: ds.route || `/system/${moduleName}`, isWritable: ds.writable !== '0',
            hasTree: ds.hasTree === '1', canExport: ds.canExport === '1',
            wizardEditClass: ds.wizardEditClass || '', wizardEditLabel: ds.wizardEditLabel || '',
            configurationParam: ds.configurationParam || '', titleFieldKey: ds.titleFieldKey || '',
            limit: Number.parseInt(ds.limit || '15', 10), sortBy: ds.sort || 'id', sortOrder: ds.order || 'DESC',
        };
    }

    function createInitialGridState(scriptTag) {
        const ds = scriptTag?.dataset;
        if (!ds?.module || !ds?.api) return null;
        const defaultFilterId = Number.parseInt(ds.filterId || '0', 10);
        const rawUserStatus = ds.userRecordStatus ?? '';
        const parsedStatus = Number.parseInt(rawUserStatus, 10);
        const initialUrlParams = new URLSearchParams(globalThis.location.search);
        return {
            module: ds.module, api: ds.api, ...readDatasetMeta(ds, ds.module),
            filterId: defaultFilterId > 0 ? defaultFilterId : null, page: 1,
            recordStatus: rawUserStatus !== '' && !Number.isNaN(parsedStatus) ? parsedStatus : null,
            level: ds.level || document.body?.dataset?.managedTier || null,
            search: (initialUrlParams.get('search') || '').trim(),
            filters: parseInitialGridFilters(scriptTag, initialUrlParams),
            total: 0, totalPages: 0, availableLetters: null, cachedLettersSignature: null,
            _initialLoaded: false, _readyForLazyFetch: false,
        };
    }

    function computeLettersSignature(state, activeLevel, activeFilterId) {
        const baseFilters = {};
        for (const key of Object.keys(state.filters).sort((a, b) => a.localeCompare(b))) {
            if (key === '_letter' || key === '_letter_field' || key === '_with_letters') continue;
            const val = (state.filters[key] || '').trim();
            if (val !== '') baseFilters[key] = val;
        }
        return JSON.stringify({
            level: activeLevel || '', filterId: activeFilterId || '',
            recordStatus: state.recordStatus ?? '', search: state.search || '', filters: baseFilters,
        });
    }

    function resolveActiveGridLevel(state, moduleName) {
        if (state.level) return state.level;
        const levelEl = document.getElementById(`engine-level-select-${moduleName}`);
        if (levelEl instanceof HTMLSelectElement || levelEl instanceof HTMLInputElement) {
            return levelEl.value || null;
        }
        return document.body?.dataset?.managedTier || null;
    }

    function appendAlphabetQueryParams(params, state, moduleName, activeLevel, activeFilterId) {
        const alphabetBar = document.getElementById(`grid-alphabet-bar-${moduleName}`);
        if (!alphabetBar) return;
        const barField = (alphabetBar.dataset.letterField || '').trim();
        if (barField !== '' && !params.has('filter[_letter_field]')) {
            params.append('filter[_letter_field]', barField);
        }
        state._pendingLettersSignature = computeLettersSignature(state, activeLevel, activeFilterId);
    }

    function renderGridLoadingRow(tableBody) {
        const loadingText = __t('Loading...');
        tableBody.setAttribute('aria-busy', 'true');
        const tr = document.createElement('tr');
        const td = Object.assign(document.createElement('td'), { className: 'text-center py-4' });
        td.setAttribute('colspan', '25');
        const spinner = Object.assign(document.createElement('div'), {
            className: 'spinner-border spinner-border-sm text-primary',
        });
        spinner.setAttribute('role', 'status');
        spinner.appendChild(Object.assign(document.createElement('span'), {
            className: 'visually-hidden', textContent: loadingText,
        }));
        td.append(spinner, Object.assign(document.createElement('span'), {
            className: 'ms-2 text-secondary', textContent: loadingText,
        }));
        tr.appendChild(td);
        tableBody.replaceChildren(tr);
    }

    function applyFetchedGridPayload(data, state, ctx) {
        const { moduleName, tableBody, paginationId, infoId, handlePaginationClick } = ctx;
        state.lastRecords = data.records;
        if (data.facets !== false) {
            state.total = data.total;
            state.totalPages = data.total_pages;
            state.facetsLoaded = true;
            globalThis.AmmonlyGridSelection?.setTotalFilterCount(moduleName, data.total);
            Tabs()?.updateGridStatusCounts(moduleName, data.status_counts);
        }
        if (Array.isArray(data.available_letters)) {
            state.availableLetters = data.available_letters;
            state.cachedLettersSignature = state._pendingLettersSignature || null;
        }
        if (Array.isArray(state.availableLetters)) {
            Table()?.updateAlphabetBarAvailability?.(moduleName, state.availableLetters, state);
        }
        Table()?.renderRows(tableBody, data.records, moduleName, state);
        globalThis.AmmonlyGridCardsRender?.renderCards?.(moduleName, data.records, state);
        Table()?.syncSortHeaders?.(moduleName, state);
        globalThis.AmmonlyGridSelection?.syncRenderedRows(moduleName);
        Table()?.renderPagination(paginationId, state, handlePaginationClick);
        Table()?.renderInfo(infoId, state);
        const statusSelectEl = document.getElementById(`grid-record-status-select-${moduleName}`);
        if (statusSelectEl instanceof HTMLSelectElement && statusSelectEl.value !== String(state.recordStatus)) {
            statusSelectEl.value = String(state.recordStatus);
        }
        Table()?.updateSegmentedGlider(null, moduleName);
        tableBody.setAttribute('aria-busy', 'false');
    }

    function handleQuickSearchEvent(event, state, moduleName, fetchDate, immediate = false) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.classList.contains('engine-grid-quick-search-input')
            || input.dataset.module !== moduleName || (immediate && event.key !== 'Enter')) {
            return;
        }
        if (immediate) event.preventDefault();
        clearTimeout(input._quickSearchTimer);
        const apply = () => {
            const nextVal = input.value.trim();
            if (nextVal === (state.search || '')) return;
            state.search = nextVal;
            state.page = 1;
            syncSearchUrlParam(nextVal);
            fetchDate();
        };
        if (immediate) apply();
        else input._quickSearchTimer = setTimeout(apply, 250);
    }

    function bindGridDocumentEvents(gridElement, state, moduleName, fetchDate, handleSortClick) {
        if (gridElement.dataset.gridEventsBound === 'true') return;
        const onClick = (fn) => document.addEventListener('click', fn);
        onClick(handleSortClick);
        onClick((e) => Tabs()?.handleFilterDelete?.(e));
        onClick((e) => Actions()?.handleAddRecordClick(e, state, fetchDate));
        onClick((e) => Actions()?.handleDuplicateRecordClick(e, state, fetchDate));
        onClick((e) => Actions()?.handleEditRecordClick(e, state, fetchDate));
        onClick((e) => Tabs()?.handleAddFilterClick?.(e));
        onClick((e) => Tabs()?.handleEditFilterClick?.(e));
        onClick((e) => Tabs()?.handleDuplicateFilterClick?.(e));
        onClick((e) => Tabs()?.handleFilterTabEvent(e, state, moduleName, fetchDate));
        document.addEventListener('contextmenu', (e) => Tabs()?.handleFilterTabEvent(e));
        onClick((e) => Filters()?.handleSegmentedStatusClick(e, state, moduleName, fetchDate));
        onClick((e) => Actions()?.handleDeleteRecordClick(e, moduleName));
        onClick((e) => Actions()?.handleConfirmDeleteSubmit(e, fetchDate));
        onClick((e) => Actions()?.handleStatusChangeClick(e, moduleName, fetchDate));
        onClick((e) => Actions()?.handleSetDefaultRecordClick?.(e, state, moduleName, fetchDate));
        onClick((e) => Actions()?.handleToggleFavoriteClick(e, moduleName));
        onClick((e) => Actions()?.handleTogglePinClick(e, moduleName));
        onClick((e) => {
            const clearBtn = e.target?.closest?.('.btn-clear-grid-filters');
            if (clearBtn && (!clearBtn.dataset.module || clearBtn.dataset.module === moduleName)) {
                state.search = '';
                const searchEl = document.getElementById(`grid-quick-search-${moduleName}`);
                if (searchEl instanceof HTMLInputElement) searchEl.value = '';
                syncSearchUrlParam('');
            }
            Filters()?.handleClearFiltersClick(e, state, moduleName, fetchDate);
        });
        onClick((e) => Filters()?.handleAlphabetLetterClick?.(e, state, moduleName, fetchDate));
        document.addEventListener('input', (e) => {
            handleQuickSearchEvent(e, state, moduleName, fetchDate, false);
            Filters()?.handleFilterInput(e, state, moduleName, fetchDate);
        });
        document.addEventListener('change', (e) => Filters()?.handleFilterInput(e, state, moduleName, fetchDate));
        registerScopedKeydown(`grid_core_${moduleName}`, (e) => {
            handleQuickSearchEvent(e, state, moduleName, fetchDate, true);
            Filters()?.handleFilterKeydown(e, state, moduleName, fetchDate);
        });
        document.addEventListener('change', (e) => Filters()?.handleLimitChange(e, state, moduleName, fetchDate));
        document.addEventListener('change', (e) => Filters()?.handleLevelChange(e, state, moduleName, fetchDate));
        gridElement.dataset.gridEventsBound = 'true';
    }

    function initGridAuxControls(moduleName, state, fetchDate) {
        Tabs()?.initFilterTabPreference(moduleName);
        const levelSelectEl = document.getElementById(`engine-level-select-${moduleName}`);
        if (levelSelectEl instanceof HTMLSelectElement && state.level) levelSelectEl.value = state.level;
        const quickSearchEl = document.getElementById(`grid-quick-search-${moduleName}`);
        if (quickSearchEl instanceof HTMLInputElement && state.search) quickSearchEl.value = state.search;
        if (globalThis.bootstrap?.Tooltip) {
            document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
                globalThis.bootstrap.Tooltip.getOrCreateInstance(el);
            });
        }
        globalThis.AmmonlyGridViewToggle?.initCoinToggleAndViewMode?.(moduleName);
        Table()?.syncInitialColumnFilterInputs(moduleName, state);
        globalThis.AmmonlyGridFilters?.initTomSelects?.(state, fetchDate);
        Table()?.syncInitialColumnFilterInputs(moduleName, state);
        Filters()?.syncListFilterActionButtons?.(state, moduleName);
        if (typeof globalThis.initFilterVisualBuilder === 'function') globalThis.initFilterVisualBuilder(document);
        globalThis.AmmonlyGridFilterColumns?.initHorizontalColumnReorder?.(moduleName, state);
    }

    function handlePaginationClick(event, state, fetchDate) {
        event.preventDefault();
        const link = event.target.closest('[data-page]');
        if (!link || link.closest('.disabled')) return;
        const p = Number.parseInt(link.dataset.page, 10);
        if (Number.isNaN(p) || p < 1 || p > state.totalPages || p === state.page) return;
        state.page = p;
        state.reuseFacets = true;
        fetchDate();
    }

    let activeState = null, activeFetchDate = null;

    function initEngineGrid() {
        const scriptTag = document.currentScript || document.querySelector('script[data-module]');
        const state = createInitialGridState(scriptTag);
        if (!state) return;
        activeState = state;
        const moduleName = state.module;
        const tableBodyId = `grid-table-body-${moduleName}`;
        const paginationId = `grid-pagination-${moduleName}`;
        const infoId = `grid-info-${moduleName}`;
        Filters()?.initUserStateSignature?.(state);

        function buildQueryString() {
            const params = new URLSearchParams({
                page: String(state.page), limit: String(state.limit), sort: state.sortBy, dir: state.sortOrder,
            });
            if (state.recordStatus !== null && state.recordStatus !== undefined) {
                params.append('record_status', String(state.recordStatus));
            }
            const urlParams = new URLSearchParams(globalThis.location.search);
            const activeLevel = resolveActiveGridLevel(state, moduleName);
            const activeFilterId = urlParams.get('filter') || urlParams.get('filter_id')
                || (state._xhrFilterOverride ? String(state._xhrFilterOverride) : '');
            if (activeFilterId) params.append('filter_id', activeFilterId);
            if (state.search && state.search.trim() !== '') params.set('search', state.search.trim());
            for (const [key, value] of Object.entries(state.filters)) {
                if (value.trim() !== '') params.append(`filter[${key}]`, value.trim());
            }
            appendAlphabetQueryParams(params, state, moduleName, activeLevel, activeFilterId);
            if (state.reuseFacets === true && state.facetsLoaded === true && !params.has('filter[_with_letters]')) {
                params.append('facets', '0');
            }
            state.reuseFacets = false;
            return params.toString();
        }

        async function fetchDate() {
            Filters()?.schedulePersistUserState?.(state, moduleName);
            const tableBody = document.getElementById(tableBodyId);
            if (!tableBody) return;
            renderGridLoadingRow(tableBody);
            try {
                const reqOpts = state.level ? { tier: state.level } : undefined;
                const response = await globalThis.AmmonlyApiClient.raw(`${state.api}?${buildQueryString()}`, reqOpts);
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                const json = await response.json();
                if (!json.success || !Array.isArray(json.data.records)) {
                    globalThis.AmmonlyGridFormatter?.renderError?.(tableBody, json.error || 'Unknown server error');
                    return;
                }
                applyFetchedGridPayload(json.data, state, {
                    moduleName, tableBody, paginationId, infoId,
                    handlePaginationClick: (e) => handlePaginationClick(e, state, fetchDate),
                });
            } catch (error) {
                globalThis.AmmonlyGridFormatter?.renderError?.(
                    tableBody, error instanceof Error ? error.message : 'Network error'
                );
            }
        }

        function handleSortClick(event) {
            if (event.target.closest('.engine-field-help-icon')) return;
            const th = event.target.closest('.engine-sort-header');
            if (!th || (th.dataset.module && th.dataset.module !== moduleName) || !th.dataset.field) return;
            const fieldKey = th.dataset.field;
            state.sortOrder = state.sortBy === fieldKey && state.sortOrder === 'ASC' ? 'DESC' : 'ASC';
            state.sortBy = fieldKey;
            state.page = 1;
            Table()?.syncSortHeaders?.(moduleName, state);
            state.reuseFacets = true;
            fetchDate();
        }

        const listContainerEl = document.getElementById(`view-list-container-${moduleName}`);
        const gridElement = listContainerEl || document.getElementById(tableBodyId) || document.body;
        activeFetchDate = fetchDate;
        bindGridDocumentEvents(gridElement, state, moduleName, fetchDate, handleSortClick);
        initGridAuxControls(moduleName, state, fetchDate);
        state._readyForLazyFetch = true;
        if (!listContainerEl?.classList?.contains('d-none')) {
            state._initialLoaded = true;
            fetchDate();
        }
    }

    function ensureLoaded(moduleName) {
        if (!activeState?._readyForLazyFetch || activeState._initialLoaded
            || (moduleName && activeState.module !== moduleName)) return;
        activeState._initialLoaded = true;
        activeFetchDate?.();
    }

    function applyCardsSort(moduleName, sortField, sortOrder) {
        if (!activeState || (moduleName && activeState.module !== moduleName)) return;
        if (sortField) activeState.sortBy = sortField;
        if (sortOrder) activeState.sortOrder = sortOrder;
        activeState.page = 1;
        Table()?.syncSortHeaders?.(activeState.module, activeState);
        activeState.reuseFacets = true;
        activeFetchDate?.();
    }

    function applyCardsQuickSearch(moduleName, searchField, value) {
        if (!activeState || !searchField || (moduleName && activeState.module !== moduleName)) return;
        const trimmed = String(value || '').trim();
        if (trimmed === '') delete activeState.filters[searchField];
        else activeState.filters[searchField] = trimmed;
        activeState.page = 1;
        Table()?.syncInitialColumnFilterInputs?.(activeState.module, activeState);
        activeFetchDate?.();
    }

    globalThis.AmmonlyGridCore = {
        initEngineGrid, ensureLoaded, getCurrentState: () => activeState,
        refreshCurrentGrid: () => activeFetchDate?.(), applyCardsSort, applyCardsQuickSearch,
    };
})();
