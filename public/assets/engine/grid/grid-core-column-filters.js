/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-core-column-filters.js
 * @description In-column filtering, debounce timers, level selection, and segmented status switches.
 * @module EngineGrid/ColumnFilters
 */

(function () {
    const Table = () => globalThis.AmmonlyGridTableRender;

    function applyDebouncedFilterChange(input, state, fieldKey, nextValue, delayMs, fetchDate) {
        state.filters[fieldKey] = nextValue;
        state.page = 1;
        input._debounceTimer = setTimeout(() => {
            fetchDate();
        }, delayMs);
    }

    function applyTextColumnFilter(input, state, fieldKey, fetchDate) {
        const rawVal = input.value.trim();
        const prevVal = (state.filters[fieldKey] || '').trim();

        if (rawVal === '') {
            if (prevVal !== '') {
                applyDebouncedFilterChange(input, state, fieldKey, '', 300, fetchDate);
            }
            return;
        }

        const isCompactOperator = rawVal.startsWith('@') || /^[><!=]/.test(rawVal) || /^\d+$/.test(rawVal);
        if (rawVal.length < 3 && !isCompactOperator) {
            if (prevVal !== '') {
                applyDebouncedFilterChange(input, state, fieldKey, '', 500, fetchDate);
            }
            return;
        }

        if (rawVal !== prevVal) {
            applyDebouncedFilterChange(input, state, fieldKey, rawVal, 500, fetchDate);
        }
    }

    function handleFilterInput(event, state, moduleName, fetchDate) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement || input instanceof HTMLSelectElement)) {
            return;
        }
        if (input.dataset.module !== moduleName || input.tomselect || input.classList.contains('tomselected')) {
            return;
        }
        const fieldKey = input.dataset.field;
        if (!fieldKey) {
            return;
        }

        clearTimeout(input._debounceTimer);

        if (input instanceof HTMLSelectElement) {
            const selected = input.multiple
                ? Array.from(input.selectedOptions).map(opt => opt.value).join(',')
                : input.value;
            applyDebouncedFilterChange(input, state, fieldKey, selected, 300, fetchDate);
            return;
        }

        applyTextColumnFilter(input, state, fieldKey, fetchDate);
    }

    function handleFilterKeydown(event, state, moduleName, fetchDate) {
        if (event.key !== 'Enter') {
            return;
        }
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.dataset.module !== moduleName) {
            return;
        }
        event.preventDefault();
        clearTimeout(input._debounceTimer);

        const fieldKey = input.dataset.field;
        if (!fieldKey) {
            return;
        }

        state.filters[fieldKey] = input.value.trim();
        state.page = 1;
        fetchDate();
    }

    function handleClearFiltersClick(event, state, moduleName, fetchDate) {
        const btn = event.target.closest('.btn-clear-grid-filters');
        if (!btn || (btn.dataset.module && btn.dataset.module !== moduleName)) {
            return;
        }
        event.preventDefault();

        const table = document.getElementById(`grid-table-${moduleName}`);
        if (table) {
            table.querySelectorAll('thead input.engine-filter-input').forEach(input => {
                input.value = '';
                clearTimeout(input._debounceTimer);
            });

            table.querySelectorAll('thead .engine-tom-select, thead .engine-filter-select').forEach(sel => {
                if (sel.tomselect) {
                    sel.tomselect.clear(true);
                } else {
                    sel.value = '';
                }
            });
        }

        const alphabetBar = document.getElementById(`grid-alphabet-bar-${moduleName}`);
        if (alphabetBar) {
            alphabetBar.querySelectorAll('.btn-grid-alphabet-letter').forEach(letterBtn => {
                letterBtn.classList.remove('active');
                letterBtn.setAttribute('aria-pressed', 'false');
            });
            alphabetBar.querySelectorAll('.btn-grid-alphabet-reset').forEach(resetBtn => {
                resetBtn.classList.add('active');
                resetBtn.setAttribute('aria-pressed', 'true');
            });
        }

        state.filters = {};
        state.page = 1;
        fetchDate();
    }

    function syncAlphabetBarButtons(moduleName, activeLetter) {
        const alphabetBar = document.getElementById(`grid-alphabet-bar-${moduleName}`);
        if (!alphabetBar) {
            return;
        }
        alphabetBar.querySelectorAll('.btn-grid-alphabet-letter').forEach(item => {
            const isActive = activeLetter !== '' && (item.dataset.letter || '') === activeLetter;
            item.classList.toggle('active', isActive);
            item.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
        alphabetBar.querySelectorAll('.btn-grid-alphabet-reset').forEach(item => {
            const isResetActive = activeLetter === '';
            item.classList.toggle('active', isResetActive);
            item.setAttribute('aria-pressed', isResetActive ? 'true' : 'false');
        });
    }

    function resetAlphabetFilter(event, state, moduleName, fetchDate) {
        event.preventDefault();
        const hadLetter = Boolean((state.filters._letter || '').trim());
        delete state.filters._letter;
        delete state.filters._letter_field;
        syncAlphabetBarButtons(moduleName, '');
        if (hadLetter) {
            state.page = 1;
            fetchDate();
        }
    }

    function handleAlphabetLetterClick(event, state, moduleName, fetchDate) {
        const resetBtn = event.target.closest('.btn-grid-alphabet-reset');
        if (resetBtn) {
            if (resetBtn.dataset.module === moduleName) {
                resetAlphabetFilter(event, state, moduleName, fetchDate);
            }
            return;
        }

        const btn = event.target.closest('.btn-grid-alphabet-letter');
        if (btn?.dataset.module !== moduleName || btn.disabled || btn.classList.contains('disabled')) {
            return;
        }
        event.preventDefault();

        const selectedLetter = (btn.dataset.letter || '').trim();
        const fieldKey = (btn.dataset.field || '').trim();
        const currentLetter = (state.filters._letter || '').trim();
        const nextLetter = (selectedLetter !== '' && selectedLetter === currentLetter) ? '' : selectedLetter;

        syncAlphabetBarButtons(moduleName, nextLetter);

        if (nextLetter === '') {
            delete state.filters._letter;
            delete state.filters._letter_field;
        } else {
            state.filters._letter = nextLetter;
            if (fieldKey !== '') {
                state.filters._letter_field = fieldKey;
            }
        }

        state.page = 1;
        fetchDate();
    }

    function handleLevelChange(event, state, moduleName, fetchDate) {
        const select = event.target.closest('.engine-level-select');
        if (select?.dataset.module !== moduleName) {
            return;
        }
        state.level = select.value;
        state.page = 1;
        if (state.level && document.body?.dataset) {
            document.body.dataset.managedTier = state.level;
        }
        const currentUrl = new URL(globalThis.location.href);
        currentUrl.searchParams.delete('level');
        currentUrl.searchParams.delete('tier');
        globalThis.history.replaceState({}, '', currentUrl.toString());
        fetchDate();
    }

    function handleLimitChange(event, state, moduleName, fetchDate) {
        const select = event.target.closest('.engine-page-limit-select');
        if (select?.dataset.module !== moduleName) {
            return;
        }
        const newLimit = Number.parseInt(select.value, 10);
        if (!Number.isNaN(newLimit) && newLimit > 0) {
            state.limit = newLimit;
            state.page = 1;
            fetchDate();
        }
    }

    function handleSegmentedStatusClick(event, state, moduleName, fetchDate) {
        const btn = event.target.closest('.engine-segmented-option');
        if (!btn) {
            return;
        }
        const container = btn.closest('.engine-record-status-segmented');
        if (container?.dataset.module !== moduleName) {
            return;
        }
        event.preventDefault();
        const targetStatus = Number.parseInt(btn.dataset.status || '1', 10);
        if (state.recordStatus === targetStatus) {
            return;
        }

        container.dataset.activeStatus = String(targetStatus);
        container.querySelectorAll('.engine-segmented-option').forEach(opt => {
            const isActive = opt === btn;
            opt.classList.toggle('active', isActive);
            opt.setAttribute('aria-checked', isActive ? 'true' : 'false');
        });

        Table()?.updateSegmentedGlider(container, moduleName);
        state.recordStatus = targetStatus;
        state.page = 1;
        fetchDate();
    }

    function resolveActiveFilterId(state, moduleName) {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const fromUrl = urlParams.get('filter') || urlParams.get('filter_id');
        if (fromUrl && !Number.isNaN(Number.parseInt(fromUrl, 10))) {
            return Number.parseInt(fromUrl, 10);
        }
        if (state.filterId && state.filterId > 0) {
            return state.filterId;
        }
        const activeTab = document.querySelector(
            `#filter-tabs-${moduleName} .engine-filter-tab-link.active, ` +
            `#filter-tabs-${moduleName} .engine-filter-tab-link[data-is-active="1"]`
        );
        return activeTab?.dataset.filterId ? Number.parseInt(activeTab.dataset.filterId, 10) : null;
    }

    function buildPersistedStatePayload(state) {
        const cleanFilters = {};
        const sortedKeys = Object.keys(state.filters || {}).sort((a, b) => a.localeCompare(b));
        for (const key of sortedKeys) {
            if (key === '_with_letters') {
                continue;
            }
            const val = (state.filters[key] || '').trim();
            if (val !== '') {
                cleanFilters[key] = val;
            }
        }
        return {
            sort_by:       state.sortBy,
            sort_order:    state.sortOrder,
            per_page:      state.limit,
            filters:       cleanFilters,
            record_status: state.recordStatus,
        };
    }

    function initUserStateSignature(state) {
        state._lastPersistedSignature = JSON.stringify(buildPersistedStatePayload(state));
    }

    function syncListFilterActionButtons(state, moduleName) {
        const hasFilters = Object.entries(state?.filters || {}).some(
            ([k, v]) => !k.startsWith('_') && String(v || '').trim() !== ''
        );
        document.getElementById(`btn-save-column-filter-${moduleName}`)?.classList.toggle('d-none', !hasFilters);
        document.getElementById(`btn-create-widget-from-list-${moduleName}`)?.classList.toggle('d-none', !hasFilters);
    }

    function schedulePersistUserState(state, moduleName) {
        syncListFilterActionButtons(state, moduleName);
        const payload = buildPersistedStatePayload(state);
        const sig = JSON.stringify(payload);
        if (sig === state._lastPersistedSignature) {
            return;
        }
        state._lastPersistedSignature = sig;
        const filterId = resolveActiveFilterId(state, moduleName);
        if (!filterId || filterId <= 0) {
            return;
        }
        clearTimeout(state._persistTimer);
        state._persistTimer = setTimeout(async () => {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const rawUrl = `/api/v1/engine/${moduleName}/filters/${filterId}/columns`;
            const targetUrl = typeof globalThis.AmmonlyUtils?.prefixPath === 'function'
                ? globalThis.AmmonlyUtils.prefixPath(rawUrl)
                : rawUrl;
            try {
                await globalThis.AmmonlyApiClient.raw(targetUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': csrf,
                    },
                    body: JSON.stringify(payload),
                });
            } catch (err) {
                console.warn('Failed to persist filter state:', err);
            }
        }, 250);
    }

    globalThis.AmmonlyGridColumnFilters = {
        handleFilterInput,
        handleFilterKeydown,
        handleClearFiltersClick,
        handleAlphabetLetterClick,
        handleLevelChange,
        handleLimitChange,
        handleSegmentedStatusClick,
        initUserStateSignature,
        schedulePersistUserState,
        syncListFilterActionButtons,
    };
})();
