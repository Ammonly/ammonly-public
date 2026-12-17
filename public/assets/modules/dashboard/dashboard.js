/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file dashboard.js
 * @description Interactive Controller for Executive Dashboard widgets and widget picker.
 * Follows strict ES2024 standards and Universal CSRF rules.
 * @module Dashboard
 */

(function () {
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    async function toggleWidget(widgetKey, enable) {
        try {
            const rawToggle = '/api/v1/dashboard/widgets/toggle';
            const toggleUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawToggle) || rawToggle;
            const res = await globalThis.AmmonlyApiClient.raw(toggleUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ widget: widgetKey, enable })
            });

            const json = await res.json();
            if (!res.ok) {
                showToast(json.message || 'Failed to toggle widget.', 'danger');
                return;
            }

            showToast(json.message || 'Dashboard updated.', 'success');
            await refreshDashboardWidgets();
        } catch (err) {
            console.error('Failed toggling widget:', err);
            showToast('Error updating widget.', 'danger');
        }
    }

    async function refreshDashboardWidgets() {
        const container = document.getElementById('dashboard-widgets-container');
        if (!container) return;

        const prefix = (p) => globalThis.AmmonlyUtils?.prefixPath?.(p) || p;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(prefix('/htmx/dashboard/widget/toggle'), {
                headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (res.ok) {
                container.innerHTML = await res.text();
                globalThis.htmx?.process?.(container);
            }

            const pickerContainer = document.getElementById('dashboard-widget-picker-container');
            if (pickerContainer) {
                const pickerRes = await globalThis.AmmonlyApiClient.raw(prefix('/htmx/dashboard/widget-picker'), {
                    headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (pickerRes.ok) {
                    pickerContainer.outerHTML = await pickerRes.text();
                    const updatedPicker = document.getElementById('dashboard-widget-picker-container');
                    if (updatedPicker) globalThis.htmx?.process?.(updatedPicker);
                }
            }
        } catch (err) {
            console.error('Failed refreshing dashboard widgets:', err);
        }
    }

    function resolveWidgetEventsEndpoint(widgetKey, limit) {
        const prefix = (p) => globalThis.AmmonlyUtils?.prefixPath?.(p) || p;
        return prefix(widgetKey === 'current_calendar_events'
            ? `/htmx/dashboard/widget/current-events?limit=${limit}`
            : `/htmx/dashboard/widget/overdue-events?limit=${limit}`);
    }

    function persistWidgetLimitIfGridItem(widgetKey, newLimit) {
        const updatedCard = document.getElementById(`dashboard-widget-${widgetKey}`);
        const gridItem = updatedCard?.closest('[data-bento-item="1"], .ammonly-bento-item, .grid-stack-item');
        const relationId = Number.parseInt(gridItem?.getAttribute('gs-id') || '0', 10);
        if (relationId > 0 && globalThis.AmmonlyWidgetManager?.saveWidgetParams) {
            globalThis.AmmonlyWidgetManager.saveWidgetParams('dashboard', relationId, { limit: newLimit });
        }
    }

    async function loadMoreWidget(widgetKey, btn) {
        if (!widgetKey || !btn || btn.disabled) return;

        const widgetCard = document.getElementById(`dashboard-widget-${widgetKey}`);
        if (!widgetCard) return;

        const currentLimit = Number.parseInt(btn.dataset.currentLimit || '5', 10);
        const step = Number.parseInt(btn.dataset.step || '5', 10);
        const newLimit = currentLimit + step;

        const icon = btn.querySelector('i');
        const prevIconClass = icon ? icon.className : '';
        if (icon) icon.className = 'spinner-border spinner-border-sm text-secondary';
        btn.disabled = true;

        try {
            const res = await globalThis.AmmonlyApiClient.raw(resolveWidgetEventsEndpoint(widgetKey, newLimit), {
                headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);

            widgetCard.outerHTML = await res.text();
            const updatedCard = document.getElementById(`dashboard-widget-${widgetKey}`);
            if (updatedCard) globalThis.htmx?.process?.(updatedCard);
            persistWidgetLimitIfGridItem(widgetKey, newLimit);
        } catch (err) {
            console.error('Failed loading more events:', err);
            showToast('Failed to load additional records.', 'danger');
            btn.disabled = false;
            if (icon) icon.className = prevIconClass;
        }
    }

    async function refreshSingleWidget(widgetKey, btn) {
        if (!widgetKey) return;

        const widgetCard = document.getElementById(`dashboard-widget-${widgetKey}`);
        if (!widgetCard) return;

        const currentLimit = Number.parseInt(btn?.dataset?.currentLimit || '5', 10);
        const icon = btn?.querySelector('i');
        if (icon) icon.classList.add('spin-icon');

        try {
            const res = await globalThis.AmmonlyApiClient.raw(resolveWidgetEventsEndpoint(widgetKey, currentLimit), {
                headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);

            widgetCard.outerHTML = await res.text();
            const updatedCard = document.getElementById(`dashboard-widget-${widgetKey}`);
            if (updatedCard) globalThis.htmx?.process?.(updatedCard);
        } catch (err) {
            console.error('Failed refreshing widget:', err);
            showToast('Failed to refresh widget.', 'danger');
        } finally {
            if (icon) icon.classList.remove('spin-icon');
        }
    }

    function openCreateEventModal(targetModule = 'calendar') {
        const prefix = (p) => globalThis.AmmonlyUtils?.prefixPath?.(p) || p;
        const createUrl = prefix(`/${targetModule}/create?modal=1`);

        if (globalThis.AmmonlyGridModals && typeof globalThis.AmmonlyGridModals.openCreateModal === 'function') {
            globalThis.AmmonlyGridModals.openCreateModal(
                createUrl,
                targetModule,
                async () => {
                    await refreshDashboardWidgets();
                    if (globalThis.AmmonlyWidgetManager && document.getElementById('gridstack-dashboard')) {
                        globalThis.AmmonlyWidgetManager.loadGridWidgets('dashboard');
                    }
                    showToast('Event created successfully.', 'success');
                },
                'create'
            );
            return;
        }

        const fallbackUrl = prefix(`/${targetModule}/create`);
        globalThis.AmmonlySafeRedirector?.safeRedirect(fallbackUrl, prefix('/dashboard'));
    }

    function handleAddWidgetEventClicks(e) {
        const addBtn = e.target.closest('.btn-add-widget-event');
        if (!addBtn) return false;
        e.preventDefault();
        const targetModule = addBtn.dataset.module || 'calendar';
        openCreateEventModal(targetModule);
        return true;
    }

    function handleWidgetToggleClicks(e) {
        const hideBtn = e.target.closest('.btn-hide-widget');
        if (hideBtn) {
            e.preventDefault();
            const key = hideBtn.dataset.widgetKey || '';
            if (key) toggleWidget(key, false);
            return true;
        }

        const addBtn = e.target.closest('.btn-add-widget');
        if (addBtn) {
            e.preventDefault();
            const key = addBtn.dataset.widgetKey || '';
            if (key) toggleWidget(key, true);
            return true;
        }
        return false;
    }

    function refreshAllDashboardGridWidgets(refreshAllBtn) {
        const icon = refreshAllBtn.querySelector('i');
        icon?.classList.add('spin-icon');
        const activeTab = document.querySelector('#unified-dashboard-tabs .engine-filter-tab-link.active');
        const modName = activeTab?.dataset.tabModule || 'dashboard';
        if (globalThis.AmmonlyWidgetManager) {
            globalThis.AmmonlyWidgetManager.loadGridWidgets(modName).finally(() => {
                icon?.classList.remove('spin-icon');
            });
        } else if (icon) {
            setTimeout(() => icon.classList.remove('spin-icon'), 500);
        }
    }

    function handleWidgetControlClicks(e) {
        const loadMoreBtn = e.target.closest('.btn-load-more-widget');
        if (loadMoreBtn) {
            e.preventDefault();
            const key = loadMoreBtn.dataset.widgetKey || '';
            if (key) loadMoreWidget(key, loadMoreBtn);
            return true;
        }

        const refreshAllBtn = e.target.closest('.btn-refresh-dashboard, #btn-refresh-dashboard');
        if (refreshAllBtn) {
            e.preventDefault();
            refreshAllDashboardGridWidgets(refreshAllBtn);
            return true;
        }

        const refreshSingleBtn = e.target.closest('.btn-refresh-single-widget');
        if (refreshSingleBtn) {
            e.preventDefault();
            const key = refreshSingleBtn.dataset.widgetKey || '';
            if (key) refreshSingleWidget(key, refreshSingleBtn);
            return true;
        }
        return false;
    }

    function buildDashboardModuleWrapper(safeMod) {
        const wrapper = document.createElement('div');
        wrapper.className = 'gridstack-module-wrapper';
        wrapper.id = `gridstack-wrapper-${safeMod}`;

        const gridEl = document.createElement('div');
        gridEl.className = 'grid-stack grid-stack-12 gs-12';
        gridEl.id = `gridstack-${safeMod}`;
        gridEl.dataset.moduleName = safeMod;

        const emptyBanner = document.createElement('div');
        emptyBanner.className = 'gridstack-placeholder-banner my-4 text-center py-5 d-none';
        emptyBanner.id = `gridstack-empty-${safeMod}`;

        const iconEl = document.createElement('i');
        iconEl.className = 'bi bi-grid-3x3-gap text-primary fs-1 mb-2 d-inline-block';

        const headingEl = document.createElement('h3');
        headingEl.className = 'h4 mb-1';
        headingEl.textContent = 'Workspace (Layout 12/12)';

        const descEl = document.createElement('p');
        descEl.className = 'text-secondary small mb-3';
        descEl.textContent = 'The 12-column grid is active. Add analytical charts or record summaries.';

        const addWidgetBtn = document.createElement('button');
        addWidgetBtn.type = 'button';
        addWidgetBtn.className = 'btn btn-primary btn-sm btn-open-widget-builder';
        addWidgetBtn.setAttribute('data-bs-toggle', 'modal');
        addWidgetBtn.setAttribute('data-bs-target', '#modal-add-widget');
        addWidgetBtn.dataset.module = safeMod;

        const btnIcon = document.createElement('i');
        btnIcon.className = 'bi bi-plus-lg me-1';
        btnIcon.setAttribute('aria-hidden', 'true');
        addWidgetBtn.append(btnIcon, document.createTextNode(' Add widget to grid'));

        emptyBanner.append(iconEl, headingEl, descEl, addWidgetBtn);
        gridEl.appendChild(emptyBanner);
        wrapper.appendChild(gridEl);
        return wrapper;
    }

    function activateDashboardTab(targetTabSlug, url, shouldPushState = true) {
        if (!targetTabSlug) return;

        let activeTabId = '';
        const allTabs = document.querySelectorAll('#unified-dashboard-tabs .engine-filter-tab-link');
        allTabs.forEach((tab) => {
            const isTarget = tab.dataset.tabModule === targetTabSlug;
            tab.classList.toggle('active', isTarget);
            tab.setAttribute('data-is-active', isTarget ? '1' : '0');
            if (isTarget) {
                activeTabId = tab.dataset.tabId || '';
            }
        });
        if (!activeTabId) {
            const m = /^tab_(\d+)$/.exec(String(targetTabSlug));
            if (m) activeTabId = m[1];
        }

        if (shouldPushState && url && globalThis.history?.pushState) {
            globalThis.history.pushState({ tab: targetTabSlug }, '', url);
        }

        const addBtn = document.getElementById('btn-add-widget-dashboard');
        if (addBtn) {
            addBtn.dataset.module = 'dashboard';
            addBtn.dataset.tabId = activeTabId;
        }
        const resetBtn = document.querySelector('.btn-open-reset-widgets-modal');
        if (resetBtn) resetBtn.dataset.module = 'dashboard';

        const gridEl = document.getElementById('gridstack-dashboard');
        if (gridEl) {
            gridEl.dataset.tabId = activeTabId;
            const emptyBtn = gridEl.querySelector('.btn-open-widget-builder');
            if (emptyBtn) emptyBtn.dataset.tabId = activeTabId;
            globalThis.AmmonlyWidgetManager?.loadGridWidgets('dashboard');
        }
    }

    function handleDashboardTabClick(e) {
        const tabLink = e.target.closest('#unified-dashboard-tabs .engine-filter-tab-link');
        if (!tabLink) return false;
        e.preventDefault();
        const targetTabSlug = tabLink.dataset.tabModule || 'dashboard';
        activateDashboardTab(targetTabSlug, tabLink.href, true);
        return true;
    }

    function initDashboardGrid() {
        const gridEl = document.getElementById('gridstack-dashboard');
        if (globalThis.AmmonlyWidgetManager && gridEl) {
            globalThis.AmmonlyWidgetManager.loadGridWidgets('dashboard');
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initDashboardGrid);
    } else {
        initDashboardGrid();
    }

    document.addEventListener('click', (e) => {
        if (handleDashboardTabClick(e)) return;
        if (handleAddWidgetEventClicks(e)) return;
        if (handleWidgetToggleClicks(e)) return;
        handleWidgetControlClicks(e);
    });

    globalThis.addEventListener('popstate', () => {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const tab = urlParams.get('tab') || 'dashboard';
        activateDashboardTab(tab, null, false);
    });

    globalThis.AmmonlyDashboard = {
        refreshDashboardWidgets,
        toggleWidget,
        loadMoreWidget,
        refreshSingleWidget,
        openCreateEventModal,
        activateDashboardTab
    };
})();
