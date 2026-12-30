/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-core-filter-tabs.js
 * @description Filter tab XHR switching, status counts, tooltip toggles, and filter preferences.
 * @module EngineGrid/FilterTabs
 */

(function () {
    function parseTabUserFilters(rawJson) {
        const out = {};
        if (!rawJson) return out;
        try {
            const parsed = JSON.parse(rawJson);
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                for (const [k, v] of Object.entries(parsed)) {
                    if (typeof v === 'string' && v.trim() !== '') out[k] = v.trim();
                }
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return out;
    }

    function relocateFilterTabActionsMenu(navList, targetLink, nextFilterId) {
        const targetItem = targetLink.closest('.engine-filter-tab-item');
        if (!targetItem) return;
        const dotsWrap = navList.querySelector('.engine-filter-tab-actions--dots');
        const menuEl = navList.querySelector('.engine-filter-dropdown-menu');
        if (dotsWrap && dotsWrap.parentElement !== targetItem) {
            const dotsBtn = dotsWrap.querySelector('.btn-filter-dots');
            if (dotsBtn) dotsBtn.id = `filter-dots-${nextFilterId}`;
            targetItem.appendChild(dotsWrap);
        }
        if (menuEl && menuEl.parentElement !== targetItem) {
            for (const btn of menuEl.querySelectorAll('[data-filter-id]')) {
                btn.dataset.filterId = nextFilterId;
            }
            const editLi = menuEl.querySelector('.btn-edit-filter')?.closest('li');
            if (editLi) editLi.classList.toggle('d-none', targetLink.dataset.canEditFilter === '0');
            const delLi = menuEl.querySelector('.btn-delete-filter')?.closest('li');
            if (delLi) delLi.classList.toggle('d-none', targetLink.dataset.canDeleteFilter === '0');
            const resetLi = menuEl.querySelector('.btn-reset-filter-columns')?.closest('li');
            if (resetLi) resetLi.classList.toggle('d-none', targetLink.dataset.isCustomized !== '1');
            targetItem.appendChild(menuEl);
        }
    }

    function canSwitchFilterViaXhr(event, link, state, moduleName, fetchDate) {
        if (event.type !== 'click' || !state || !moduleName || typeof fetchDate !== 'function') return false;
        if ((event.button && event.button !== 0) || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return false;
        }
        const navList = document.getElementById(`filter-tabs-${moduleName}`);
        if (!navList || !navList.contains(link) || !link.dataset.filterId) return false;
        const table = document.getElementById(`grid-table-${moduleName}`);
        if (!table) return false;
        const nextCols = (link.dataset.filterColumns ?? '').trim();
        if (nextCols === '') return true;
        if (globalThis.AmmonlyGridTableRender?.canResolveFilterColumns) {
            return globalThis.AmmonlyGridTableRender.canResolveFilterColumns(moduleName, nextCols);
        }
        const currentCols = Array.from(table.querySelectorAll('thead th[data-field]'), (th) => th.dataset.field)
            .join(',');
        return currentCols === nextCols;
    }

    function switchFilterTabViaXhr(link, state, moduleName, fetchDate) {
        const navList = document.getElementById(`filter-tabs-${moduleName}`);
        const nextFilterId = String(link.dataset.filterId || '').trim();
        if (!navList || !nextFilterId) return;

        closeAllFilterDropdowns();
        for (const tab of navList.querySelectorAll('.engine-filter-tab-link')) {
            const active = tab === link;
            tab.classList.toggle('active', active);
            tab.dataset.isActive = active ? '1' : '0';
        }
        relocateFilterTabActionsMenu(navList, link, nextFilterId);

        try {
            const nextUrl = new URL(globalThis.location.href);
            nextUrl.searchParams.set('filter', nextFilterId);
            nextUrl.searchParams.delete('filter_id');
            nextUrl.searchParams.delete('page');
            globalThis.history?.pushState?.({ filterId: nextFilterId }, '', nextUrl.toString());
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        state.filterId = Number.parseInt(nextFilterId, 10) || null;
        state._xhrFilterOverride = nextFilterId;
        state.page = 1;
        if (link.dataset.defaultSort) state.sortBy = link.dataset.defaultSort;
        if (link.dataset.defaultOrder) state.sortOrder = link.dataset.defaultOrder;
        const perPage = Number.parseInt(link.dataset.perPage || '', 10);
        if (!Number.isNaN(perPage) && perPage > 0) state.limit = perPage;
        const rawStatus = link.dataset.userRecordStatus ?? '';
        const parsedStatus = Number.parseInt(rawStatus, 10);
        state.recordStatus = rawStatus !== '' && !Number.isNaN(parsedStatus) ? parsedStatus : null;
        state.filters = parseTabUserFilters(link.dataset.userFilters);
        state.facetsLoaded = false;
        state.reuseFacets = false;

        globalThis.AmmonlyGridTableRender?.syncTableColumnsForFilter?.(
            moduleName, link.dataset.filterColumns ?? '', state, fetchDate
        );
        globalThis.AmmonlyGridTableRender?.syncSortHeaders?.(moduleName, state);
        globalThis.AmmonlyGridTableRender?.syncInitialColumnFilterInputs?.(moduleName, state);
        globalThis.AmmonlyGridColumnFilters?.syncListFilterActionButtons?.(state, moduleName);
        updateFilterTabTooltips(moduleName, navList.classList.contains('is-icon-only-mode'));
        fetchDate();
    }

    function handleFilterTabEvent(event, state, moduleName, fetchDate) {
        if (event.target.closest('.engine-filter-action-btn')) return;
        const link = event.target.closest('.engine-filter-tab-link');
        if (!link) return;
        const isActive = link.classList.contains('active')
            || link.dataset.isActive === '1'
            || link.dataset.isActive === 'true';
        if (isActive) {
            event.preventDefault();
            return;
        }
        if (canSwitchFilterViaXhr(event, link, state, moduleName, fetchDate)) {
            event.preventDefault();
            switchFilterTabViaXhr(link, state, moduleName, fetchDate);
        }
    }

    function updateGridStatusCounts(moduleName, counts) {
        if (!counts) return;
        const map = {
            system: counts.system ?? counts[0] ?? 0,
            available: counts.available ?? counts[1] ?? 0,
            archived: counts.archived ?? counts[2] ?? 0,
            deleted: counts.deleted ?? counts[3] ?? 0,
        };
        for (const [k, v] of Object.entries(map)) {
            const el = document.getElementById(`count-status-${k}-${moduleName}`);
            if (el) el.textContent = String(v);
        }
    }

    function updateFilterTabTooltips(mod, newMode) {
        const tabLinks = document.querySelectorAll(
            `#filter-tabs-${mod} .engine-filter-tab-link, #unified-grid-tabs-${mod} .engine-filter-tab-link, ` +
            `#unified-dashboard-tabs .engine-filter-tab-link, #filter-grid-tabs-${mod} .engine-filter-tab-link`
        );
        for (const tabLink of tabLinks) {
            const isActive = tabLink.classList.contains('active')
                || tabLink.dataset.isActive === '1'
                || tabLink.dataset.isActive === 'true';
            const label = tabLink.querySelector('.engine-filter-tab-label')?.textContent?.trim() || '';
            if (newMode && !isActive) {
                tabLink.setAttribute('title', label);
                tabLink.dataset.bsToggle = 'tooltip';
                tabLink.dataset.bsPlacement = 'top';
                globalThis.bootstrap?.Tooltip?.getOrCreateInstance(tabLink);
            } else {
                globalThis.bootstrap?.Tooltip?.getInstance(tabLink)?.dispose();
                tabLink.removeAttribute('title');
                delete tabLink.dataset.bsToggle;
                delete tabLink.dataset.bsOriginalTitle;
            }
        }
    }

    function saveFilterTabMode(mod, modeVal) {
        globalThis.AmmonlyPreferenceManager?.set?.('filter.tabs_mode', modeVal, { module: mod });
        try {
            localStorage.setItem(`ammonly_filter_tab_mode_${mod}`, modeVal);
            localStorage.setItem(`ammonly_pref_${mod}_filter.tabs_mode`, JSON.stringify(modeVal));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function readSavedFilterTabMode(moduleName) {
        const pref = globalThis.AmmonlyPreferenceManager?.get?.('filter.tabs_mode', { module: moduleName });
        if (pref) return pref;
        const raw = localStorage.getItem(`ammonly_pref_${moduleName}_filter.tabs_mode`)
            || localStorage.getItem(`ammonly_filter_tab_mode_${moduleName}`);
        if (raw?.startsWith('"')) {
            try { return JSON.parse(raw); } catch (err) { globalThis.AmmonlyDebug?.(err); }
        }
        return raw;
    }

    function initFilterTabPreference(moduleName) {
        try {
            const savedTabMode = readSavedFilterTabMode(moduleName);
            if (!savedTabMode) return;
            const isIconOnly = savedTabMode === 'icon_only';
            document.getElementById(`filter-tabs-${moduleName}`)?.classList.toggle('is-icon-only-mode', isIconOnly);
            const gridEl = document.getElementById(`unified-grid-tabs-${moduleName}`)
                || document.getElementById(`filter-grid-tabs-${moduleName}`);
            gridEl?.classList.toggle('is-icon-only-mode', isIconOnly);
            syncFilterModeToggleLabels(isIconOnly);
            updateFilterTabTooltips(moduleName, isIconOnly);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function closeAllFilterDropdowns() {
        document.querySelectorAll('.engine-filter-tab-item .dropdown-menu.show').forEach((openMenu) => {
            openMenu.classList.remove('show');
            for (const prop of ['position', 'top', 'right', 'left', 'z-index']) openMenu.style.removeProperty(prop);
        });
        document.querySelectorAll('.engine-filter-tab-item [aria-expanded="true"]').forEach((trigger) => {
            trigger.setAttribute('aria-expanded', 'false');
        });
    }

    function resolveFilterTabsElements(mod) {
        const listTabs = mod ? document.getElementById(`filter-tabs-${mod}`) : null;
        const gridTabs = mod
            ? (document.getElementById(`unified-grid-tabs-${mod}`)
                || document.getElementById(`filter-grid-tabs-${mod}`))
            : null;
        const allFilterTabs = document.querySelectorAll('.engine-filter-nav-tabs');
        let activeTabs = listTabs || gridTabs || allFilterTabs[0] || null;
        if (gridTabs && !gridTabs.classList.contains('d-none')) activeTabs = gridTabs;
        return { listTabs, gridTabs, allFilterTabs, activeTabs };
    }

    function syncFilterModeToggleLabels(isIconOnly) {
        const label = isIconOnly ? 'Show icons and labels' : 'Show icons only';
        for (const textEl of document.querySelectorAll('.filter-mode-toggle-text')) textEl.textContent = label;
        for (const directBtn of document.querySelectorAll('.btn-filter-tabs-mode-toggle, .btn-toggle-filter-labels')) {
            directBtn.setAttribute('title', label);
            directBtn.setAttribute('aria-label', label);
        }
    }

    function handleToggleFilterLabels(event) {
        const btn = event.target.closest('.btn-filter-tabs-mode-toggle, .btn-toggle-filter-labels');
        if (!btn) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const mod = btn.dataset.module;
        const { listTabs, gridTabs, allFilterTabs, activeTabs } = resolveFilterTabsElements(mod);
        if (!activeTabs) return;
        const newMode = !activeTabs.classList.contains('is-icon-only-mode');
        allFilterTabs.forEach((el) => el.classList.toggle('is-icon-only-mode', newMode));
        listTabs?.classList.toggle('is-icon-only-mode', newMode);
        gridTabs?.classList.toggle('is-icon-only-mode', newMode);
        if (mod) {
            saveFilterTabMode(mod, newMode ? 'icon_only' : 'full');
            updateFilterTabTooltips(mod, newMode);
        }
        syncFilterModeToggleLabels(newMode);
        closeAllFilterDropdowns();
    }

    function handleFilterSettingsClick(event) {
        const btn = event.target.closest(
            '.engine-filter-settings-btn, .btn-filter-dots, .btn-grid-filter-dots, .engine-filter-action-btn--dots'
        );
        if (!btn) return;
        event.preventDefault();
        event.stopPropagation();
        const parentLi = btn.closest('.engine-filter-tab-item') || btn.parentElement;
        const menu = parentLi?.querySelector('.dropdown-menu');
        if (!menu) return;
        const isCurrentlyShown = menu.classList.contains('show');
        closeAllFilterDropdowns();
        if (!isCurrentlyShown) {
            menu.classList.add('show');
            btn.setAttribute('aria-expanded', 'true');
            const rect = btn.getBoundingClientRect();
            menu.style.setProperty('position', 'fixed', 'important');
            menu.style.setProperty('top', `${Math.round(rect.bottom + 4)}px`, 'important');
            const rightOffset = Math.max(8, Math.round(document.documentElement.clientWidth - rect.right));
            menu.style.setProperty('right', `${rightOffset}px`, 'important');
            menu.style.setProperty('left', 'auto', 'important');
            menu.style.setProperty('z-index', '1060', 'important');
        }
    }

    function handleDocumentClickOutsideDropdown(event) {
        if (!event.target.closest('.engine-filter-tab-item')) closeAllFilterDropdowns();
    }

    async function handleFilterDelete(event) {
        const btn = event.target.closest('.btn-delete-filter');
        const filterId = btn?.dataset?.filterId;
        if (!btn || !filterId || !globalThis.confirm?.('Are you sure you want to delete this filter?')) return;
        try {
            const token = (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || '';
            const res = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/system_filters/${filterId}`, {
                method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-Token': token },
            });
            if (res.ok) {
                if (globalThis.AmmonlySafeRedirector?.safeRedirect) {
                    globalThis.AmmonlySafeRedirector.safeRedirect(globalThis.location.pathname, '/');
                } else globalThis.location.reload();
            } else {
                const json = await res.json();
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger', globalThis.AmmonlyApiClient.extractError(json, 'Failed to delete filter')
                );
            }
        } catch (err) {
            console.error('Filter deletion failure:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.('danger', 'Network error deleting filter');
        }
    }

    function handleAddFilterClick(event) {
        const btn = event.target.closest('.btn-add-filter-modal');
        if (!btn) return;
        event.preventDefault();
        globalThis.AmmonlyGridModals?.openCreateModal?.(
            `/system/filters/create?modal=1&module_id=${btn.dataset.moduleId}`, 'system_filters', (json) => {
                const newFilterId = json?.data?.id;
                if (newFilterId && globalThis.AmmonlySafeRedirector?.safeRedirect) {
                    globalThis.AmmonlySafeRedirector.safeRedirect(
                        `?filter=${encodeURIComponent(newFilterId)}`, globalThis.location.pathname
                    );
                } else globalThis.location.reload();
            }
        );
    }

    function handleEditFilterClick(event) {
        const btn = event.target.closest('.btn-edit-filter');
        if (!btn) return;
        event.preventDefault();
        event.stopPropagation();
        if (btn.dataset.filterId) {
            globalThis.AmmonlyGridModals?.openCreateModal?.(
                `/system/filters/edit/${btn.dataset.filterId}?modal=1`,
                'system_filters', () => { globalThis.location.reload(); }, 'edit'
            );
        }
    }

    function handleDuplicateFilterClick(event) {
        const btn = event.target.closest('.btn-duplicate-filter');
        if (!btn) return;
        event.preventDefault();
        event.stopPropagation();
        if (btn.dataset.filterId) {
            globalThis.AmmonlyGridModals?.openCreateModal?.(
                `/system/filters/create?modal=1&duplicate_from=${btn.dataset.filterId}`,
                'system_filters', () => { globalThis.location.reload(); }, 'duplicate'
            );
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        globalThis.document?.addEventListener?.('keydown', handler);
    }

    globalThis.AmmonlyGridFilterTabs = {
        handleFilterTabEvent, updateGridStatusCounts, updateFilterTabTooltips, saveFilterTabMode,
        initFilterTabPreference, handleToggleFilterLabels, handleFilterSettingsClick,
        handleDocumentClickOutsideDropdown, closeAllFilterDropdowns, handleFilterDelete,
        handleAddFilterClick, handleEditFilterClick, handleDuplicateFilterClick,
    };

    if (!globalThis._ammonlyFilterTabsEventsBound) {
        document.addEventListener('click', handleFilterSettingsClick);
        document.addEventListener('click', handleDocumentClickOutsideDropdown);
        document.addEventListener('click', handleToggleFilterLabels);
        document.addEventListener('show.bs.offcanvas', closeAllFilterDropdowns);
        document.addEventListener('show.bs.modal', closeAllFilterDropdowns);
        registerScopedKeydown('grid_filter_tabs_escape', (e) => { if (e.key === 'Escape') closeAllFilterDropdowns(); });
        globalThis.addEventListener('resize', closeAllFilterDropdowns, { passive: true });
        globalThis.addEventListener('scroll', (e) => {
            if (!e.target?.classList?.contains('engine-filter-nav-tabs')) closeAllFilterDropdowns();
        }, { passive: true });
        globalThis._ammonlyFilterTabsEventsBound = true;
    }
})();
