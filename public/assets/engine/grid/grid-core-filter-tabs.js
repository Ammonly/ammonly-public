/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-core-filter-tabs.js
 * @description Filter tab interactions, status counts, tooltip toggles, and filter preferences.
 * @module EngineGrid/FilterTabs
 */

(function () {
    function handleFilterTabEvent(event) {
        if (event.target.closest('.engine-filter-action-btn')) {
            return;
        }
        const link = event.target.closest('.engine-filter-tab-link');
        if (!link) {
            return;
        }
        const isActive = link.dataset.isActive === '1' || link.dataset.isActive === 'true';
        if (isActive) {
            event.preventDefault();
        }
    }

    function updateGridStatusCounts(moduleName, counts) {
        if (!counts) {
            return;
        }
        const elements = {
            system: document.getElementById(`count-status-system-${moduleName}`),
            available: document.getElementById(`count-status-available-${moduleName}`),
            archived: document.getElementById(`count-status-archived-${moduleName}`),
            deleted: document.getElementById(`count-status-deleted-${moduleName}`),
        };
        if (elements.system) {
            elements.system.textContent = String(counts.system ?? counts[0] ?? 0);
        }
        if (elements.available) {
            elements.available.textContent = String(counts.available ?? counts[1] ?? 0);
        }
        if (elements.archived) {
            elements.archived.textContent = String(counts.archived ?? counts[2] ?? 0);
        }
        if (elements.deleted) {
            elements.deleted.textContent = String(counts.deleted ?? counts[3] ?? 0);
        }
    }

    function updateFilterTabTooltips(mod, newMode) {
        const tabLinks = document.querySelectorAll(
            `#filter-tabs-${mod} .engine-filter-tab-link, ` +
            `#unified-grid-tabs-${mod} .engine-filter-tab-link, ` +
            `#unified-dashboard-tabs .engine-filter-tab-link, ` +
            `#filter-grid-tabs-${mod} .engine-filter-tab-link`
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
                if (globalThis.bootstrap?.Tooltip) {
                    globalThis.bootstrap.Tooltip.getOrCreateInstance(tabLink);
                }
            } else {
                if (globalThis.bootstrap?.Tooltip) {
                    const inst = globalThis.bootstrap.Tooltip.getInstance(tabLink);
                    inst?.dispose();
                }
                tabLink.removeAttribute('title');
                delete tabLink.dataset.bsToggle;
                delete tabLink.dataset.bsOriginalTitle;
            }
        }
    }

    function saveFilterTabMode(mod, modeVal) {
        if (globalThis.AmmonlyPreferenceManager?.set) {
            globalThis.AmmonlyPreferenceManager.set('filter.tabs_mode', modeVal, { module: mod });
        }
        try {
            localStorage.setItem(`ammonly_filter_tab_mode_${mod}`, modeVal);
            localStorage.setItem(`ammonly_pref_${mod}_filter.tabs_mode`, JSON.stringify(modeVal));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function readSavedFilterTabMode(moduleName) {
        if (globalThis.AmmonlyPreferenceManager?.get) {
            const pref = globalThis.AmmonlyPreferenceManager.get('filter.tabs_mode', { module: moduleName });
            if (pref) {
                return pref;
            }
        }
        const raw = localStorage.getItem(`ammonly_pref_${moduleName}_filter.tabs_mode`)
            || localStorage.getItem(`ammonly_filter_tab_mode_${moduleName}`);
        if (raw?.startsWith('"')) {
            try {
                return JSON.parse(raw);
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        return raw;
    }

    function initFilterTabPreference(moduleName) {
        try {
            const savedTabMode = readSavedFilterTabMode(moduleName);
            if (!savedTabMode) {
                return;
            }
            const isIconOnly = savedTabMode === 'icon_only';
            document.getElementById(`filter-tabs-${moduleName}`)?.classList.toggle('is-icon-only-mode', isIconOnly);
            const gridEl = document.getElementById(`unified-grid-tabs-${moduleName}`)
                || document.getElementById(`filter-grid-tabs-${moduleName}`);
            gridEl?.classList.toggle('is-icon-only-mode', isIconOnly);
            const nextLabel = isIconOnly ? 'Show icons and labels' : 'Show icons only';
            for (const textEl of document.querySelectorAll('.filter-mode-toggle-text')) {
                textEl.textContent = nextLabel;
            }
            updateFilterTabTooltips(moduleName, isIconOnly);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function closeAllFilterDropdowns() {
        document.querySelectorAll('.engine-filter-tab-item .dropdown-menu.show').forEach((openMenu) => {
            openMenu.classList.remove('show');
            openMenu.style.removeProperty('position');
            openMenu.style.removeProperty('top');
            openMenu.style.removeProperty('right');
            openMenu.style.removeProperty('left');
            openMenu.style.removeProperty('z-index');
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
        if (gridTabs && !gridTabs.classList.contains('d-none')) {
            activeTabs = gridTabs;
        }
        return { listTabs, gridTabs, allFilterTabs, activeTabs };
    }

    function syncFilterModeToggleLabels(isIconOnly) {
        const label = isIconOnly ? 'Show icons and labels' : 'Show icons only';
        for (const textEl of document.querySelectorAll('.filter-mode-toggle-text')) {
            textEl.textContent = label;
        }
        const directButtons = document.querySelectorAll('.btn-filter-tabs-mode-toggle, .btn-toggle-filter-labels');
        for (const directBtn of directButtons) {
            directBtn.setAttribute('title', label);
            directBtn.setAttribute('aria-label', label);
        }
    }

    function handleToggleFilterLabels(event) {
        const btn = event.target.closest('.btn-filter-tabs-mode-toggle, .btn-toggle-filter-labels');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const mod = btn.dataset.module;
        const { listTabs, gridTabs, allFilterTabs, activeTabs } = resolveFilterTabsElements(mod);
        if (!activeTabs) {
            return;
        }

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
        const btn = event.target.closest('.engine-filter-settings-btn')
            || event.target.closest('.btn-filter-dots')
            || event.target.closest('.btn-grid-filter-dots')
            || event.target.closest('.engine-filter-action-btn--dots');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const parentLi = btn.closest('.engine-filter-tab-item') || btn.parentElement;
        const menu = parentLi?.querySelector('.dropdown-menu');
        if (!menu) {
            return;
        }

        const isCurrentlyShown = menu.classList.contains('show');
        closeAllFilterDropdowns();

        if (!isCurrentlyShown) {
            menu.classList.add('show');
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
        if (event.target.closest('.engine-filter-tab-item')) {
            return;
        }
        closeAllFilterDropdowns();
    }

    async function handleFilterDelete(event) {
        const btn = event.target.closest('.btn-delete-filter');
        if (!btn) {
            return;
        }
        const filterId = btn.dataset.filterId;
        if (!filterId) {
            return;
        }
        if (!globalThis.confirm?.('Are you sure you want to delete this filter?')) {
            return;
        }
        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const deleteUrl = `/htmx/engine/system_filters/${filterId}`;
            const res = await fetch(deleteUrl, {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': token },
            });
            if (res.ok) {
                if (globalThis.AmmonlySafeRedirector?.safeRedirect) {
                    globalThis.AmmonlySafeRedirector.safeRedirect(globalThis.location.pathname, '/');
                } else {
                    globalThis.location.reload();
                }
            } else {
                const json = await res.json();
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger',
                    json.error || 'Failed to delete filter'
                );
            }
        } catch (err) {
            console.error('Filter deletion failure:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.('danger', 'Network error deleting filter');
        }
    }

    function handleAddFilterClick(event) {
        const btn = event.target.closest('.btn-add-filter-modal');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const modId = btn.dataset.moduleId;
        if (globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                `/system/filters/create?modal=1&module_id=${modId}`,
                'system_filters',
                (json) => {
                    const newFilterId = json?.data?.id;
                    if (newFilterId) {
                        const targetFilterUrl = `?filter=${encodeURIComponent(newFilterId)}`;
                        globalThis.AmmonlySafeRedirector?.safeRedirect(
                            targetFilterUrl,
                            globalThis.location.pathname
                        );
                    } else {
                        globalThis.location.reload();
                    }
                }
            );
        }
    }

    function handleEditFilterClick(event) {
        const btn = event.target.closest('.btn-edit-filter');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        const fltId = btn.dataset.filterId;
        if (fltId && globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                `/system/filters/edit/${fltId}?modal=1`,
                'system_filters',
                () => { globalThis.location.reload(); },
                'edit'
            );
        }
    }

    function handleDuplicateFilterClick(event) {
        const btn = event.target.closest('.btn-duplicate-filter');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        const fltId = btn.dataset.filterId;
        if (fltId && globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                `/system/filters/create?modal=1&duplicate_from=${fltId}`,
                'system_filters',
                () => { globalThis.location.reload(); },
                'duplicate'
            );
        }
    }

    globalThis.AmmonlyGridFilterTabs = {
        handleFilterTabEvent,
        updateGridStatusCounts,
        updateFilterTabTooltips,
        saveFilterTabMode,
        initFilterTabPreference,
        handleToggleFilterLabels,
        handleFilterSettingsClick,
        handleDocumentClickOutsideDropdown,
        closeAllFilterDropdowns,
        handleFilterDelete,
        handleAddFilterClick,
        handleEditFilterClick,
        handleDuplicateFilterClick,
    };

    if (!globalThis._ammonlyFilterTabsEventsBound) {
        document.addEventListener('click', handleFilterSettingsClick);
        document.addEventListener('click', handleDocumentClickOutsideDropdown);
        document.addEventListener('click', handleToggleFilterLabels);
        document.addEventListener('show.bs.offcanvas', closeAllFilterDropdowns);
        document.addEventListener('show.bs.modal', closeAllFilterDropdowns);
        globalThis.addEventListener('resize', closeAllFilterDropdowns, { passive: true });
        globalThis.addEventListener('scroll', (e) => {
            if (e.target?.classList?.contains('engine-filter-nav-tabs')) {
                return;
            }
            closeAllFilterDropdowns();
        }, { passive: true });
        globalThis._ammonlyFilterTabsEventsBound = true;
    }
})();
