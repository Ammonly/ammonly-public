/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-selection.js
 * @description State manager and event coordinator for DataGrid multi-selection.
 * @module EngineGrid/Selection
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const selectionStateByModule = new Map();
    function getOrCreateState(moduleName) {
        if (!selectionStateByModule.has(moduleName)) {
            selectionStateByModule.set(moduleName, {
                selectedIds: new Set(),
                isAllFilterSelected: false,
                totalFilterCount: 0,
            });
        }
        return selectionStateByModule.get(moduleName);
    }
    function isAllFilterSelected(moduleName) {
        return getOrCreateState(moduleName).isAllFilterSelected;
    }
    function updateToolbarVisibility(moduleName, count) {
        const pill = document.getElementById(`grid-selection-pill-${moduleName}`);
        if (pill) {
            pill.classList.toggle('d-none', count === 0);
            pill.classList.toggle('d-inline-flex', count > 0);
        }
    }
    function updateMasterCheckboxState(masterCheckbox, totalVisible, visibleChecked, isAllSelected) {
        if (!masterCheckbox) return;
        masterCheckbox.checked = totalVisible > 0 && (visibleChecked === totalVisible || isAllSelected);
        masterCheckbox.indeterminate = !isAllSelected && visibleChecked > 0 && visibleChecked < totalVisible;
    }
    function updateScopeLabels(moduleName, state) {
        const labels = document.querySelectorAll(
            `.label-select-scope-all[data-module="${moduleName}"]`
        );
        for (const el of labels) {
            el.textContent = state.totalFilterCount > 0
                ? `${__t("All (")}${state.totalFilterCount})`
                : __t("All");
        }
    }
    function updateActionsMenuState(moduleName, count) {
        const menu = document.getElementById(`grid-actions-menu-${moduleName}`);
        if (!menu) return;
        const isDisabled = count === 0;
        const items = menu.querySelectorAll('[data-requires-selection="true"]');
        for (const item of items) {
            item.classList.toggle('disabled', isDisabled);
            item.toggleAttribute('disabled', isDisabled);
            item.setAttribute('aria-disabled', String(isDisabled));
        }
    }
    function updateToolbarUI(moduleName) {
        const state = getOrCreateState(moduleName);
        const counter = document.getElementById(`bulk-selected-count-${moduleName}`);
        const masterCheckbox = document.getElementById(`select-all-page-${moduleName}`);
        const count = state.isAllFilterSelected
            ? state.totalFilterCount
            : state.selectedIds.size;
        if (counter) counter.textContent = String(count);

        updateToolbarVisibility(moduleName, count);
        updateActionsMenuState(moduleName, count);
        updateScopeLabels(moduleName, state);

        if (count === 0) {
            state.isAllFilterSelected = false;
        }

        const rowCheckboxes = document.querySelectorAll(
            `#grid-table-body-${moduleName} .engine-select-row-checkbox, ` +
            `#grid-cards-grid-${moduleName} .engine-select-row-checkbox`
        );
        const totalVisible = rowCheckboxes.length;
        let visibleChecked = 0;
        for (const cb of rowCheckboxes) {
            if (cb.checked) visibleChecked++;
        }

        updateMasterCheckboxState(masterCheckbox, totalVisible, visibleChecked, state.isAllFilterSelected);
    }

    function toggleRow(moduleName, recordId, isChecked, rowElement) {
        const state = getOrCreateState(moduleName);
        if (isChecked) {
            state.selectedIds.add(String(recordId));
            rowElement?.classList.add('engine-row-selected');
        } else {
            state.selectedIds.delete(String(recordId));
            state.isAllFilterSelected = false;
            rowElement?.classList.remove('engine-row-selected');
        }
        syncRenderedRows(moduleName);
    }

    function toggleAllPage(moduleName, isChecked) {
        const state = getOrCreateState(moduleName);
        const rowCheckboxes = document.querySelectorAll(
            `#grid-table-body-${moduleName} .engine-select-row-checkbox, ` +
            `#grid-cards-grid-${moduleName} .engine-select-row-checkbox`
        );
        for (const cb of rowCheckboxes) {
            if (cb.disabled) {
                continue;
            }
            cb.checked = isChecked;
            const recordId = cb.dataset.recordId;
            const container = cb.closest('tr, .ammonly-vcard');
            if (isChecked) {
                state.selectedIds.add(String(recordId));
                container?.classList.add('engine-row-selected');
            } else {
                state.selectedIds.delete(String(recordId));
                container?.classList.remove('engine-row-selected');
            }
        }
        if (!isChecked) state.isAllFilterSelected = false;
        updateToolbarUI(moduleName);
    }

    function appendColumnFilters(params, coreState, urlParams) {
        const filters = coreState?.filters;
        if (filters && typeof filters === 'object') {
            Object.entries(filters).forEach(([k, v]) => {
                if (typeof v === 'string' && v.trim() !== '') params.set(`filter[${k}]`, v.trim());
            });
        }
        urlParams.forEach((v, k) => {
            if (/^filter\[[^\]]+\]$/.test(k) && v.trim() !== '' && !params.has(k)) params.set(k, v.trim());
        });
    }

    function buildActiveListQueryParams(moduleName, limit) {
        const params = new URLSearchParams({ limit: String(limit) });
        const urlParams = new URLSearchParams(globalThis.location?.search || '');
        const rawState = globalThis.AmmonlyGridCore?.getCurrentState?.();
        const st = rawState && rawState.module === moduleName ? rawState : null;
        const stFilterId = st?.filterId ? String(st.filterId) : '';
        const filterId = urlParams.get('filter') || urlParams.get('filter_id') || stFilterId;
        const domStatus = document.getElementById(`grid-record-status-select-${moduleName}`)?.value;
        const stStatus = st?.recordStatus != null ? String(st.recordStatus) : '';
        const status = domStatus || stStatus;
        const domLevel = document.getElementById(`engine-level-select-${moduleName}`)?.value;
        const level = st?.level || domLevel || document.body?.dataset?.managedTier || '';
        if (filterId) params.set('filter_id', filterId);
        if (status !== '') params.set('record_status', status);
        appendColumnFilters(params, st, urlParams);
        return { params, level };
    }

    function toggleAllFilter(moduleName) {
        const state = getOrCreateState(moduleName);
        state.isAllFilterSelected = !state.isAllFilterSelected;
        updateToolbarUI(moduleName);
    }

    function resolveListApiUrl(moduleName) {
        const gridTable = document.getElementById(`grid-table-${moduleName}`);
        const rawApi = gridTable?.dataset?.api
            || gridTable?.closest?.('[data-api]')?.dataset?.api
            || gridTable?.closest?.('[data-module]')?.dataset?.api
            || `/api/v1/engine/${encodeURIComponent(moduleName)}/list`;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawApi) : rawApi;
    }

    async function selectCountScope(moduleName, scope) {
        const state = getOrCreateState(moduleName);
        if (scope === 'page') { toggleAllPage(moduleName, true); return; }
        if (scope === 'all') { state.isAllFilterSelected = true; updateToolbarUI(moduleName); return; }
        const count = Number.parseInt(String(scope), 10);
        if (!count || count <= 0) return;
        try {
            const api = resolveListApiUrl(moduleName);
            const { params: queryParams, level } = buildActiveListQueryParams(moduleName, count);
            const resp = await globalThis.AmmonlyApiClient.raw(`${api}?${queryParams.toString()}`, {
                ...(level ? { tier: level } : {}),
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (resp.ok) {
                const json = await resp.json();
                if (Array.isArray(json.data?.records)) {
                    state.selectedIds = new Set(
                        json.data.records
                            .filter((r) => !r.is_system && !r.is_system_account)
                            .map((r) => String(r.id))
                    );
                    state.isAllFilterSelected = false;
                    syncRenderedRows(moduleName);
                }
            }
        } catch (err) {
            console.warn('Failed to select records scope:', err);
        }
    }

    function clearSelection(moduleName) {
        const state = getOrCreateState(moduleName);
        state.selectedIds.clear();
        state.isAllFilterSelected = false;
        document.querySelectorAll(`#grid-table-body-${moduleName} .engine-select-row-checkbox`)
            .forEach((cb) => {
                cb.checked = false;
                cb.closest('tr')?.classList.remove('engine-row-selected');
            });
        const masterCheckbox = document.getElementById(`select-all-page-${moduleName}`);
        if (masterCheckbox) masterCheckbox.checked = masterCheckbox.indeterminate = false;
        updateToolbarUI(moduleName);
    }

    async function getSelectedIds(moduleName) {
        const state = getOrCreateState(moduleName);
        if (state.isAllFilterSelected && state.totalFilterCount > state.selectedIds.size) {
            try {
                const api = resolveListApiUrl(moduleName);
                const { params: queryParams, level } = buildActiveListQueryParams(moduleName, 10000);
                const resp = await globalThis.AmmonlyApiClient.raw(`${api}?${queryParams.toString()}`, {
                    ...(level ? { tier: level } : {}),
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (resp.ok) {
                    const json = await resp.json();
                    if (Array.isArray(json.data?.records)) {
                        return json.data.records
                            .filter((r) => !r.is_system && !r.is_system_account)
                            .map((r) => String(r.id));
                    }
                }
            } catch (err) {
                console.warn('Failed to fetch all filter IDs, falling back to local IDs:', err);
            }
        }
        return Array.from(state.selectedIds);
    }

    function setTotalFilterCount(moduleName, count) {
        const state = getOrCreateState(moduleName);
        state.totalFilterCount = Number.parseInt(String(count), 10) || 0;
    }

    function syncRenderedRows(moduleName) {
        const state = getOrCreateState(moduleName);
        const rowCheckboxes = document.querySelectorAll(
            `#grid-table-body-${moduleName} .engine-select-row-checkbox, ` +
            `#grid-cards-grid-${moduleName} .engine-select-row-checkbox`
        );

        for (const cb of rowCheckboxes) {
            if (cb.disabled) {
                cb.checked = false;
                continue;
            }
            const recordId = cb.dataset.recordId;
            const container = cb.closest('tr, .ammonly-vcard');
            if (state.isAllFilterSelected || state.selectedIds.has(String(recordId))) {
                cb.checked = true;
                state.selectedIds.add(String(recordId));
                if (container) container.classList.add('engine-row-selected');
            } else {
                cb.checked = false;
                if (container) container.classList.remove('engine-row-selected');
            }
        }
        updateToolbarUI(moduleName);
    }

    function resolveButtonModuleName(btn) {
        return btn?.dataset.module || btn?.closest('[data-module]')?.dataset.module;
    }

    function resolvePrefixed(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    function safeRedirect(targetUrl, fallback) {
        globalThis.AmmonlySafeRedirector?.safeRedirect(targetUrl, fallback);
    }

    function handleBulkPdfTrigger(btn) {
        const moduleName = resolveButtonModuleName(btn);
        if (!moduleName) return;
        getSelectedIds(moduleName).then((ids) => {
            if (ids.length === 0) return;
            const targetEl = document.getElementById('modal-bulk-pdf-container');
            if (!targetEl || !globalThis.htmx) return;
            const url = resolvePrefixed(
                `/htmx/pdf/${encodeURIComponent(moduleName)}/bulk-modal?record_ids=${encodeURIComponent(ids.join(','))}`
            );
            globalThis.htmx.ajax('GET', url, { target: '#modal-bulk-pdf-container', swap: 'innerHTML' }).then(() => {
                const modalEl = document.getElementById('modal-bulk-pdf');
                if (modalEl && globalThis.bootstrap?.Modal) {
                    globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }
            });
        });
    }

    function handleBulkEmailTrigger(btn) {
        const moduleName = resolveButtonModuleName(btn);
        if (!moduleName) return;
        getSelectedIds(moduleName).then((ids) => {
            if (ids.length === 0) return;
            const qs = `module=${encodeURIComponent(moduleName)}&record_ids=${encodeURIComponent(ids.join(','))}`;
            if (document.getElementById('global-mail-compose-container') && globalThis.htmx) {
                globalThis.htmx.ajax('GET', resolvePrefixed(`/htmx/mail/compose?${qs}`), {
                    target: '#global-mail-compose-container',
                    swap: 'innerHTML',
                });
            } else {
                safeRedirect(resolvePrefixed(`/emails?action=compose&${qs}`), resolvePrefixed('/emails'));
            }
        });
    }

    function handleBulkMapNavigation(btn, isTrip = false) {
        const moduleName = resolveButtonModuleName(btn);
        if (!moduleName) return;
        getSelectedIds(moduleName).then((ids) => {
            if (ids.length === 0) return;
            const tripParam = isTrip ? '&mode=trip' : '';
            const mapUrl = resolvePrefixed(
                `/maps?module=${encodeURIComponent(moduleName)}&ids=${encodeURIComponent(ids.join(','))}${tripParam}`
            );
            safeRedirect(mapUrl, resolvePrefixed('/maps'));
        });
    }

    function handleGridSelectionClick(e) {
        const target = e.target;
        if (!target) return;
        if (target.closest('.engine-actions-menu .disabled, .engine-actions-menu [disabled]')) {
            e.preventDefault();
            e.stopPropagation();
            return;
        }
        const btnClear = target.closest('.btn-clear-selection');
        if (btnClear) {
            const mod = resolveButtonModuleName(btnClear);
            if (mod) clearSelection(mod);
            return;
        }
        const btnScope = target.closest('.btn-select-scope-item');
        if (btnScope) {
            const mod = resolveButtonModuleName(btnScope);
            if (mod && btnScope.dataset.scope) selectCountScope(mod, btnScope.dataset.scope);
            return;
        }
        const triggers = [
            ['.btn-trigger-bulk-map', (b) => handleBulkMapNavigation(b, false)],
            ['.btn-trigger-bulk-pdf', (b) => handleBulkPdfTrigger(b)],
            ['.btn-trigger-bulk-email', (b) => handleBulkEmailTrigger(b)],
            ['.btn-trigger-bulk-trip', (b) => handleBulkMapNavigation(b, true)],
        ];
        for (const [sel, fn] of triggers) {
            const btn = target.closest(sel);
            if (btn) {
                fn(btn);
                return;
            }
        }
    }

    function initListeners() {
        document.addEventListener('change', (e) => {
            const target = e.target;
            if (target?.matches('.engine-select-row-checkbox')) {
                toggleRow(
                    target.dataset.module,
                    target.dataset.recordId,
                    target.checked,
                    target.closest('tr, .ammonly-vcard')
                );
            } else if (target?.matches('.engine-select-all-page-checkbox')) {
                toggleAllPage(target.dataset.module, target.checked);
            }
        });
        document.addEventListener('click', handleGridSelectionClick);
    }

    initListeners();

    globalThis.AmmonlyGridSelection = {
        getOrCreateState, isAllFilterSelected, updateToolbarUI, toggleRow, toggleAllPage,
        selectAllFilter: (moduleName) => {
            getOrCreateState(moduleName).isAllFilterSelected = true;
            updateToolbarUI(moduleName);
        },
        selectCountScope, clearSelection, getSelectedIds, setTotalFilterCount, syncRenderedRows,
        handleBulkPdfTrigger, handleBulkEmailTrigger, handleBulkMapNavigation,
    };
})();
