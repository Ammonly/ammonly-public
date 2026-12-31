/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-filter-columns.js
 * @description Manages DataGrid horizontal column reordering, customize modal, and defaults reset.
 * @module EngineGrid/FilterColumns
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const Table = () => globalThis.AmmonlyGridTableRender;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";
    const prefixPath = (rawPath) => globalThis.AmmonlyUtils.prefixPath(rawPath);
    const resolveModalApi = () =>
        globalThis.bootstrap?.Modal || globalThis.tabler?.bootstrap?.Modal || globalThis.tabler?.Modal || null;

    function getActiveFilterId(moduleName) {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const fromUrl = urlParams.get('filter') ?? urlParams.get('filter_id');
        if (fromUrl !== null && fromUrl !== '') return Number.parseInt(fromUrl, 10);
        const activeTab = document.querySelector(
            `#filter-tabs-${moduleName} .engine-filter-tab-link.active, `
            + `#filter-tabs-${moduleName} .engine-filter-tab-link[data-is-active="1"]`
        );
        const scriptSel = `script[src*="/assets/engine/grid.js"][data-module="${moduleName}"]`;
        const raw = activeTab?.dataset?.filterId !== undefined && activeTab.dataset.filterId !== ''
            ? activeTab.dataset.filterId
            : document.querySelector(scriptSel)?.dataset?.filterId;
        return raw !== undefined && raw !== '' ? Number.parseInt(raw, 10) : null;
    }

    function syncFilterRowPosition(filterRow, oldIndex, newIndex) {
        if (!filterRow || oldIndex === newIndex) return;
        const filterCells = Array.from(filterRow.children);
        const movedCell = filterCells[oldIndex];
        if (!movedCell) return;
        if (newIndex >= filterCells.length - 1) {
            filterRow.appendChild(movedCell);
        } else {
            const targetCell = filterCells[newIndex > oldIndex ? newIndex + 1 : newIndex];
            filterRow.insertBefore(movedCell, targetCell);
        }
    }

    function initHorizontalColumnReorder(moduleName, state) {
        if (typeof globalThis.Sortable !== 'function') return;
        const table = document.getElementById(`grid-table-${moduleName}`);
        if (!table) return;
        const headerRow = table.querySelector('thead tr:first-child');
        const filterRow = table.querySelector('thead tr:nth-child(2)');
        if (!headerRow || headerRow._sortableInit) return;
        headerRow._sortableInit = true;

        headerRow._ammonlySortable = new globalThis.Sortable(headerRow, {
            filter: '.engine-action-col, .engine-selection-col',
            preventOnFilter: false,
            animation: 150,
            touchStartThreshold: 5,
            onEnd: function (evt) {
                const { oldIndex, newIndex } = evt;
                if (oldIndex === newIndex) {
                    return;
                }
                syncFilterRowPosition(filterRow, oldIndex, newIndex);

                const tableBody = document.getElementById(`grid-table-body-${moduleName}`);
                if (tableBody && state?.lastRecords) {
                    Table()?.renderRows(tableBody, state.lastRecords, moduleName, state);
                    globalThis.AmmonlyGridSelection?.syncRenderedRows?.(moduleName);
                }

                const filterId = getActiveFilterId(moduleName);
                if (filterId === null || Number.isNaN(filterId) || filterId < 0) {
                    return;
                }
                const newColumns = Array.from(headerRow.querySelectorAll('th[data-field]'))
                    .map(th => th.dataset.field)
                    .filter(Boolean);

                if (newColumns.length > 0) {
                    autosaveColumnOrder(moduleName, filterId, newColumns);
                }
            },
        });
    }

    async function autosaveColumnOrder(moduleName, filterId, columns) {
        const barEl = document.getElementById(`grid-alphabet-bar-${moduleName}`);
        const letterField = barEl?.dataset?.letterField || null;
        const payload = letterField ? { columns, letter_field: letterField } : { columns };
        try {
            await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/engine/${moduleName}/filters/${filterId}/columns`), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': getCsrfToken(),
                },
                body: JSON.stringify(payload),
            });
        } catch (err) {
            console.error('Failed to autosave column order:', err);
        }
    }

    async function openCustomizeModal(moduleName, filterId, opts = {}) {
        let container = document.getElementById('modal-filter-columns-container');
        if (!container) {
            container = Object.assign(document.createElement('div'), { id: 'modal-filter-columns-container' });
            document.body.appendChild(container);
        }
        try {
            const isModDef = opts?.scope === 'module_default';
            const qs = isModDef ? '?scope=module_default' : '';
            const headers = { 'Accept': 'text/html' };
            if (isModDef && opts.tier) headers['X-Ammonly-Tier'] = String(opts.tier);
            const reqOpt = { credentials: 'same-origin', headers };
            const res = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/engine/${moduleName}/filters/${filterId}/columns-modal${qs}`), reqOpt
            );
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const modalHtml = await res.text();
            const ModalApi = resolveModalApi();
            const prevModalEl = document.getElementById('modal-customize-columns');
            if (prevModalEl && ModalApi) {
                ModalApi.getInstance(prevModalEl)?.dispose();
            }
            globalThis.AmmonlyDom.swapServerFragment(container, modalHtml, { dispatchAfterSwap: false });
            const modalEl = document.getElementById('modal-customize-columns');
            if (!modalEl || !ModalApi) return;
            const domFilterId = Number.parseInt(modalEl.dataset?.filterId ?? '', 10);
            const effectiveFilterId = !Number.isNaN(domFilterId) && domFilterId > 0 ? domFilterId : filterId;
            const modalInstance = ModalApi.getOrCreateInstance(modalEl);
            initModalEvents(modalEl, moduleName, effectiveFilterId, modalInstance);
            modalInstance.show();
        } catch (err) {
            console.error('Failed to open customize columns modal:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                'danger',
                __t('Failed to open column customization dialog.')
            );
        }
    }

    function handleColumnCheckboxChange(modalEl, target, updateCounter) {
        if (!target?.classList.contains('filter-col-checkbox')) {
            return;
        }
        const item = target.closest('.filter-column-item');
        if (item) {
            item.classList.toggle('bg-body', target.checked);
            item.classList.toggle('bg-body-tertiary', !target.checked);
            item.classList.toggle('text-muted', !target.checked);
            item.setAttribute('aria-selected', target.checked ? 'true' : 'false');
            const rowLetterBtn = !target.checked ? item.querySelector('.btn-toggle-letter-field.active') : null;
            if (rowLetterBtn) {
                rowLetterBtn.classList.remove('active', 'btn-primary');
                rowLetterBtn.classList.add('btn-ghost-secondary');
                rowLetterBtn.setAttribute('aria-pressed', 'false');
                const letterInput = modalEl.querySelector('#customize-columns-letter-field');
                if (letterInput) {
                    letterInput.value = 'none';
                }
            }
        }
        updateCounter();
    }

    function toggleLetterFieldSelection(modalEl, letterBtn, updateCounter) {
        const letterInput = modalEl.querySelector('#customize-columns-letter-field');
        const isAlreadyActive = letterBtn.classList.contains('active');
        modalEl.querySelectorAll('.btn-toggle-letter-field').forEach(btn => {
            btn.classList.remove('active', 'btn-primary');
            btn.classList.add('btn-ghost-secondary');
            btn.setAttribute('aria-pressed', 'false');
        });
        if (isAlreadyActive) {
            if (letterInput) letterInput.value = 'none';
            return;
        }
        letterBtn.classList.remove('btn-ghost-secondary');
        letterBtn.classList.add('active', 'btn-primary');
        letterBtn.setAttribute('aria-pressed', 'true');
        if (letterInput) letterInput.value = letterBtn.dataset.fieldKey || 'none';
        const item = letterBtn.closest('.filter-column-item');
        const checkbox = item?.querySelector('.filter-col-checkbox');
        if (checkbox && !checkbox.checked) {
            checkbox.checked = true;
            item.classList.add('bg-body');
            item.classList.remove('bg-body-tertiary', 'text-muted');
            item.setAttribute('aria-selected', 'true');
            updateCounter();
        }
    }

    function moveColumnItemRow(sortableList, btn, isUp, updateCounter) {
        const item = btn.closest('.filter-column-item');
        if (!item || !sortableList) return;
        const neighbor = isUp ? item.previousElementSibling : item.nextElementSibling;
        if (!neighbor) return;
        sortableList.insertBefore(isUp ? item : neighbor, isUp ? neighbor : item);
        updateCounter();
    }

    function bindCustomizeModalActions(modalEl, sortableList, moduleName, filterId, modalInstance) {
        const isModDef = modalEl.dataset?.configScope === 'module_default';
        const modTier = modalEl.dataset?.tier || 'panel';
        modalEl.querySelector('.btn-modal-save-columns')?.addEventListener('click', async function () {
            if (!sortableList) return;
            const selectedColumns = Array.from(sortableList.querySelectorAll('.filter-col-checkbox:checked'))
                .map(cb => cb.value).filter(Boolean);
            if (selectedColumns.length === 0) {
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'warning', __t("Select at least one visible column.")
                );
                return;
            }
            const letterField = modalEl.querySelector('#customize-columns-letter-field')?.value || null;
            await saveCustomizedColumns(
                moduleName, filterId, selectedColumns, letterField, modalInstance, isModDef, modTier
            );
        });

        modalEl.querySelector('.btn-modal-reset-columns')?.addEventListener('click', async function () {
            const confirmPrompt = __t("Are you sure you want to restore the default column layout for this filter?");
            if (await askConfirm(confirmPrompt)) {
                await resetColumnsToDefaults(moduleName, filterId, modalInstance, isModDef, modTier);
            }
        });
    }

    function initModalEvents(modalEl, moduleName, filterId, modalInstance) {
        const sortableList = modalEl.querySelector('#filter-columns-sortable-list');
        const searchInput = modalEl.querySelector('#filter-columns-search-input');
        const counterEl = modalEl.querySelector('#selected-columns-counter');

        function updateCounter() {
            if (!counterEl || !sortableList) return;
            const checkedCount = sortableList.querySelectorAll('.filter-col-checkbox:checked').length;
            const totalCount = sortableList.querySelectorAll('.filter-column-item').length;
            counterEl.textContent = `${checkedCount} / ${totalCount}`;
        }

        if (sortableList && typeof globalThis.Sortable === 'function') {
            sortableList._ammonlySortable = new globalThis.Sortable(sortableList, {
                handle: '.filter-col-drag-handle',
                animation: 150,
                onEnd: updateCounter,
            });
        }

        searchInput?.addEventListener('input', function () {
            if (!sortableList) return;
            const query = this.value.trim().toLowerCase();
            for (const item of sortableList.querySelectorAll('.filter-column-item')) {
                const match = (item.dataset.fieldLabel || '').includes(query)
                    || (item.dataset.fieldKey || '').includes(query);
                item.classList.toggle('d-none', !match);
            }
        });

        modalEl.addEventListener('change', (e) => handleColumnCheckboxChange(modalEl, e.target, updateCounter));
        modalEl.addEventListener('click', (e) => {
            const letterBtn = e.target.closest('.btn-toggle-letter-field');
            if (letterBtn) {
                toggleLetterFieldSelection(modalEl, letterBtn, updateCounter);
                return;
            }
            const upBtn = e.target.closest('.btn-move-col-up');
            if (upBtn) {
                moveColumnItemRow(sortableList, upBtn, true, updateCounter);
                return;
            }
            const downBtn = e.target.closest('.btn-move-col-down');
            if (downBtn) {
                moveColumnItemRow(sortableList, downBtn, false, updateCounter);
            }
        });

        bindCustomizeModalActions(modalEl, sortableList, moduleName, filterId, modalInstance);
        updateCounter();
    }

    async function saveCustomizedColumns(
        moduleName, filterId, columns, letterField, modalInstance, isModDef = false, modTier = 'panel'
    ) {
        const prefs = letterField ? { columns, letter_field: letterField } : { columns };
        const showToast = globalThis.AmmonlyUtils?.showToast || globalThis.showToast;
        const url = isModDef
            ? `/api/v1/system/modules/${encodeURIComponent(modTier)}/${encodeURIComponent(moduleName)}/view-defaults`
            : `/api/v1/engine/${moduleName}/filters/${filterId}/columns`;
        const body = isModDef ? { scope: 'datagrid', preferences: prefs } : prefs;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(prefixPath(url), {
                method: isModDef ? 'PUT' : 'POST', credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': getCsrfToken(),
                },
                body: JSON.stringify(body),
            });
            const data = await res.json();
            if (data.success) {
                modalInstance?.hide();
                globalThis.location.reload();
            } else {
                const errTxt = globalThis.AmmonlyApiClient.extractError(data, __t("Failed to save column layout."));
                showToast?.('danger', errTxt);
            }
        } catch (err) {
            console.error('Save columns error:', err);
            showToast?.('danger', __t("Error while saving column layout."));
        }
    }

    async function resetColumnsToDefaults(
        moduleName, filterId, modalInstance = null, isModDef = false, modTier = 'panel'
    ) {
        const showToast = globalThis.AmmonlyUtils?.showToast || globalThis.showToast;
        const url = isModDef
            ? `/api/v1/system/modules/${encodeURIComponent(modTier)}/${encodeURIComponent(moduleName)}/view-defaults`
            : `/api/v1/engine/${moduleName}/filters/${filterId}/columns/reset`;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(prefixPath(url), {
                method: isModDef ? 'PUT' : 'POST', credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': getCsrfToken(),
                },
                body: isModDef ? JSON.stringify({ scope: 'datagrid', reset_scope: true }) : undefined,
            });
            const data = await res.json();
            if (data.success) {
                modalInstance?.hide();
                globalThis.location.reload();
            } else {
                const errTxt = globalThis.AmmonlyApiClient.extractError(
                    data, __t("Failed to restore default column layout.")
                );
                showToast?.('danger', errTxt);
            }
        } catch (err) {
            console.error('Reset columns error:', err);
            showToast?.('danger', __t("Error while restoring default column layout."));
        }
    }

    function initEventListeners() {
        if (document._gridFilterColumnsEventsBound) {
            return;
        }
        document._gridFilterColumnsEventsBound = true;

        document.addEventListener('click', async function (e) {
            const customizeBtn = e.target.closest('.btn-customize-filter-columns');
            if (customizeBtn) {
                e.preventDefault();
                globalThis.AmmonlyGridFilterTabs?.closeAllFilterDropdowns?.();
                const filterId = Number.parseInt(customizeBtn.dataset.filterId, 10);
                const moduleName = customizeBtn.dataset.moduleName;
                if (!Number.isNaN(filterId) && filterId >= 0 && moduleName) {
                    openCustomizeModal(moduleName, filterId);
                }
                return;
            }

            const resetBtn = e.target.closest('.btn-reset-filter-columns');
            if (resetBtn) {
                e.preventDefault();
                globalThis.AmmonlyGridFilterTabs?.closeAllFilterDropdowns?.();
                const filterId = Number.parseInt(resetBtn.dataset.filterId, 10);
                const moduleName = resetBtn.dataset.moduleName;
                const promptMsg = __t("Are you sure you want to restore the default column layout for this filter?");
                if (!Number.isNaN(filterId) && filterId >= 0 && moduleName && (await askConfirm(promptMsg))) {
                    resetColumnsToDefaults(moduleName, filterId);
                }
            }
        });
    }

    initEventListeners();

    globalThis.AmmonlyGridFilterColumns = {
        initHorizontalColumnReorder,
        openCustomizeModal,
        resetColumnsToDefaults,
    };
})();
