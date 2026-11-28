/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-view-renderers.js
 * @description View rendering handlers (Table List, GridStack, Calendar, Kanban, Gantt).
 * @module EngineGrid/ViewRenderers
 */

(() => {
    function resetHorizontalScroll() {
        if (typeof globalThis.scrollTo === "function") {
            globalThis.scrollTo({ left: 0, top: 0, behavior: "instant" });
        }
        if (document.documentElement) {
            document.documentElement.scrollLeft = 0;
        }
        if (document.body) {
            document.body.scrollLeft = 0;
        }
        const pageWrapper = document.querySelector(".page-wrapper");
        if (pageWrapper) {
            pageWrapper.scrollLeft = 0;
        }
        const mainContent = document.getElementById("main-content");
        if (mainContent) {
            mainContent.scrollLeft = 0;
        }
    }

    /**
     * Toggles visibility between list record button and grid widget actions.
     *
     * @param {Object} els DOM elements.
     * @param {boolean} isGridMode Whether grid mode is currently active.
     */
    function toggleToolbarActionButtons(els, isGridMode) {
        const gridActions = els.gridActionsContainer || els.addWidgetBtn?.parentElement;
        if (isGridMode) {
            els.addRecordBtn?.classList.add("d-none");
            els.moduleBuilderBtn?.classList.add("d-none");
            if (gridActions) {
                gridActions.classList.remove("d-none");
                gridActions.classList.add("d-flex", "align-items-end", "gap-1");
            }
            els.addWidgetBtn?.classList.remove("d-none");
        } else {
            if (gridActions) {
                gridActions.classList.add("d-none");
                gridActions.classList.remove("d-flex");
            }
            els.addRecordBtn?.classList.remove("d-none");
            els.moduleBuilderBtn?.classList.remove("d-none");
        }
    }

    /**
     * Renders active grid mode layout and initializes GridStack instances.
     *
     * @param {Object} els DOM element collection.
     * @param {string} modName Module machine name.
     * @returns {void}
     */
    function renderGridView(els, modName) {
        if (els.coinDisc) {
            els.coinDisc.classList.add("is-flipped");
        }
        if (els.toggleBtn) {
            els.toggleBtn.setAttribute("title", "Switch to table view");
        }
        els.listContainer?.classList.add("d-none");
        els.listFilterTabs?.classList.add("d-none");

        els.calendarContainer?.classList.add("d-none");
        els.kanbanContainer?.classList.add("d-none");
        els.ganttContainer?.classList.add("d-none");
        els.treeContainer?.classList.add("d-none");

        els.gridContainer?.classList.remove("d-none");
        els.gridFilterTabs?.classList.remove("d-none");
        toggleToolbarActionButtons(els, true);
        globalThis.AmmonlyGridCardsConfigModal?.syncConfigureButtonTooltip?.(modName, "grid");

        if (globalThis.AmmonlyWidgetManager) {
            globalThis.AmmonlyWidgetManager.loadGridWidgets(modName);
        }

        globalThis.requestAnimationFrame(() => {
            resetHorizontalScroll();
            const gs = globalThis.AmmonlyWidgetManager?.getGridStack(modName);
            if (typeof gs?.onParentResize === "function") {
                gs.onParentResize();
            }
        });
    }

    /**
     * Renders active list mode layout.
     *
     * @param {Object} els DOM element collection.
     * @returns {void}
     */
    function renderListView(els) {
        if (els.coinDisc) {
            els.coinDisc.classList.remove("is-flipped");
        }
        if (els.toggleBtn) {
            els.toggleBtn.setAttribute("title", "Switch to grid view");
        }
        els.gridContainer?.classList.add("d-none");
        els.gridFilterTabs?.classList.add("d-none");

        els.calendarContainer?.classList.add("d-none");
        els.kanbanContainer?.classList.add("d-none");
        els.ganttContainer?.classList.add("d-none");
        els.treeContainer?.classList.add("d-none");

        els.listFilterTabs?.classList.remove("d-none");
        toggleToolbarActionButtons(els, false);
        els.cardsWorkspace?.classList.add("d-none");
        els.tableWrapper?.classList.remove("d-none");
        els.listContainer?.classList.remove("d-none");
        if (els.modName) {
            globalThis.AmmonlyGridCardsConfigModal?.syncConfigureButtonTooltip?.(els.modName, "list");
        }
        globalThis.requestAnimationFrame(resetHorizontalScroll);
    }

    function renderCardsView(els, modName) {
        els.gridContainer?.classList.add("d-none");
        els.gridFilterTabs?.classList.add("d-none");
        els.calendarContainer?.classList.add("d-none");
        els.kanbanContainer?.classList.add("d-none");
        els.ganttContainer?.classList.add("d-none");
        els.treeContainer?.classList.add("d-none");

        els.listFilterTabs?.classList.remove("d-none");
        toggleToolbarActionButtons(els, false);
        els.tableWrapper?.classList.add("d-none");
        els.cardsWorkspace?.classList.remove("d-none");
        els.listContainer?.classList.remove("d-none");
        globalThis.AmmonlyGridCardsConfigModal?.syncConfigureButtonTooltip?.(modName, "cards");
        const activeState = globalThis.AmmonlyGridCore?.getCurrentState?.();
        if (activeState?.module === modName && Array.isArray(activeState.lastRecords)) {
            globalThis.AmmonlyGridCardsRender?.renderCards?.(modName, activeState.lastRecords, activeState);
            globalThis.AmmonlyGridSelection?.syncRenderedRows?.(modName);
        }
        globalThis.requestAnimationFrame(resetHorizontalScroll);
    }

    /**
     * Renders active calendar mode layout.
     *
     * @param {Object} els DOM element collection.
     * @param {string} modName Module machine name.
     * @returns {void}
     */
    function renderCalendarView(els, modName) {
        els.gridContainer?.classList.add("d-none");
        els.gridFilterTabs?.classList.add("d-none");

        els.listContainer?.classList.add("d-none");
        els.kanbanContainer?.classList.add("d-none");
        els.ganttContainer?.classList.add("d-none");
        els.treeContainer?.classList.add("d-none");

        els.calendarContainer?.classList.remove("d-none");
        els.listFilterTabs?.classList.remove("d-none");
        toggleToolbarActionButtons(els, false);

        const cal = globalThis.AmmonlyCalendarManager || globalThis.AmmonlyCalendar;
        if (cal && typeof cal.initCalendar === "function") {
            cal.initCalendar(modName);
        }
        globalThis.requestAnimationFrame(() => {
            resetHorizontalScroll();
            if (typeof globalThis.dispatchEvent === "function") {
                globalThis.dispatchEvent(new Event("resize"));
            }
        });
    }

    /**
     * Renders active kanban mode layout.
     *
     * @param {Object} els DOM element collection.
     * @param {string} modName Module machine name.
     * @returns {void}
     */
    function renderKanbanView(els, modName) {
        els.gridContainer?.classList.add("d-none");
        els.gridFilterTabs?.classList.add("d-none");

        els.listContainer?.classList.add("d-none");
        els.calendarContainer?.classList.add("d-none");
        els.ganttContainer?.classList.add("d-none");
        els.treeContainer?.classList.add("d-none");

        els.kanbanContainer?.classList.remove("d-none");
        els.listFilterTabs?.classList.remove("d-none");
        toggleToolbarActionButtons(els, false);

        const kbBoard = document.getElementById(`kanban-board-${modName}`);
        if (kbBoard && globalThis.AmmonlyKanban) {
            const initKb = globalThis.AmmonlyKanban.initBoard || globalThis.AmmonlyKanban.initKanbanBoard;
            if (typeof initKb === "function") {
                initKb(kbBoard);
            }
        }

        globalThis.requestAnimationFrame(() => {
            resetHorizontalScroll();
            if (typeof globalThis.dispatchEvent === "function") {
                globalThis.dispatchEvent(new Event("resize"));
            }
        });
    }

    /**
     * Renders active gantt mode layout.
     *
     * @param {Object} els DOM element collection.
     * @param {string} modName Module machine name.
     * @returns {void}
     */
    function renderGanttView(els, modName) {
        els.gridContainer?.classList.add("d-none");
        els.gridFilterTabs?.classList.add("d-none");

        els.listContainer?.classList.add("d-none");
        els.calendarContainer?.classList.add("d-none");
        els.kanbanContainer?.classList.add("d-none");
        els.treeContainer?.classList.add("d-none");

        els.ganttContainer?.classList.remove("d-none");
        els.listFilterTabs?.classList.remove("d-none");
        toggleToolbarActionButtons(els, false);

        const ganttContainer = document.getElementById(`gantt-board-container-${modName}`);
        if (ganttContainer && globalThis.AmmonlyGantt) {
            const initGantt = globalThis.AmmonlyGantt.initGanttWorkspace || globalThis.AmmonlyGantt.initGanttChart;
            if (typeof initGantt === "function") {
                initGantt(ganttContainer);
            }
        }

        globalThis.requestAnimationFrame(() => {
            resetHorizontalScroll();
            if (typeof globalThis.dispatchEvent === "function") {
                globalThis.dispatchEvent(new Event("resize"));
            }
        });
    }

    function syncSelectorDropdownHeader(viewSelector, activeItem) {
        if (!activeItem) {
            return;
        }
        const iconEl = viewSelector.querySelector(".engine-view-mode-toggle-icon");
        const labelEl = viewSelector.querySelector(".engine-view-mode-toggle-label");
        if (iconEl && activeItem.dataset.icon) {
            iconEl.className = `${activeItem.dataset.icon} engine-view-mode-toggle-icon`;
        }
        if (labelEl && activeItem.dataset.label) {
            labelEl.textContent = activeItem.dataset.label;
        }
        const modName = viewSelector.dataset?.module || "";
        const badgeEl = modName ? document.getElementById(`breadcrumb-view-badge-${modName}`) : null;
        if (badgeEl && activeItem.dataset.label) {
            badgeEl.textContent = `(${activeItem.dataset.label})`;
        }
    }

    /**
     * Updates visual state on view mode controls (segmented breadcrumb pills and dropdown).
     *
     * @param {Object} els DOM element collection.
     * @param {string} activeView Active view mode ('list', 'grid', 'calendar', 'kanban', 'gantt').
     */
    function updateSelectorControls(els, activeView) {
        if (els.viewSelect && els.viewSelect.value !== activeView) {
            els.viewSelect.value = activeView;
        }
        if (!els.viewSelector) {
            return;
        }
        const buttons = els.viewSelector.querySelectorAll(".engine-btn-view-mode");
        let activeItem = null;
        buttons.forEach((btn) => {
            const isMatch = btn.dataset.viewMode === activeView;
            btn.classList.toggle("active", isMatch);
            btn.classList.toggle("fw-semibold", isMatch);
            if (btn.classList.contains("engine-breadcrumb-pill-btn")) {
                btn.setAttribute("aria-pressed", isMatch ? "true" : "false");
            }
            btn.querySelector(".engine-view-item-check")?.classList.toggle("d-none", !isMatch);
            if (isMatch) {
                activeItem = btn;
            }
        });
        syncSelectorDropdownHeader(els.viewSelector, activeItem);
    }

    function dispatchTreeModuleManager(modName) {
        const managers = {
            system_profiles: () => globalThis.AmmonlyProfilesManager?.init?.(),
            system_access: () => globalThis.AmmonlyAccessManager?.init?.(),
            access: () => globalThis.AmmonlyAccessManager?.init?.(),
            system_modules: () => globalThis.AmmonlyModulesManager?.init?.(),
            modules: () => globalThis.AmmonlyModulesManager?.init?.(),
            system_structure: () => globalThis.AmmonlyStructureHierarchy?.init?.(modName),
            structure: () => globalThis.AmmonlyStructureHierarchy?.init?.(modName),
            settings_parameters: () => globalThis.AmmonlySettingsConfigurationManager?.init?.(),
            workflows: () => globalThis.AmmonlyWorkflowsManager?.init?.(),
            system_languages: () => globalThis.AmmonlyLanguagesManager?.init?.(),
            automation_cron: () => globalThis.AmmonlyCronManager?.init?.(),
            cron: () => globalThis.AmmonlyCronManager?.init?.(),
            system_picklists: () => globalThis.AmmonlyPicklistsManager?.init?.(),
            system_tags: () => globalThis.AmmonlyTagsManager?.init?.(),
            pdf_templates: () => globalThis.AmmonlyTemplatesManager?.init?.("pdf_templates"),
            mail_templates: () => globalThis.AmmonlyTemplatesManager?.init?.("mail_templates"),
            categories: () => globalThis.AmmonlyCategoriesTreeManager?.init?.(modName),
            shop_categories: () => globalThis.AmmonlyCategoriesTreeManager?.init?.(modName),
        };
        if (managers[modName]) {
            managers[modName]();
            return;
        }
        globalThis.AmmonlyMenuManager?.init?.(modName);
    }

    /**
     * Renders active tree / menu manager mode layout.
     *
     * @param {Object} els DOM element collection.
     * @param {string} modName Module machine name.
     * @returns {void}
     */
    function renderTreeView(els, modName) {
        els.gridContainer?.classList.add("d-none");
        els.gridFilterTabs?.classList.add("d-none");

        els.listContainer?.classList.add("d-none");
        els.calendarContainer?.classList.add("d-none");
        els.kanbanContainer?.classList.add("d-none");
        els.ganttContainer?.classList.add("d-none");

        els.treeContainer?.classList.remove("d-none");
        els.listFilterTabs?.classList.add("d-none");
        toggleToolbarActionButtons(els, false);
        dispatchTreeModuleManager(modName);

        globalThis.requestAnimationFrame(() => {
            resetHorizontalScroll();
            if (typeof globalThis.dispatchEvent === "function") {
                globalThis.dispatchEvent(new Event("resize"));
            }
        });
    }

    globalThis.AmmonlyGridViewRenderers = {
        resetHorizontalScroll,
        renderGridView,
        renderListView,
        renderCardsView,
        renderCalendarView,
        renderKanbanView,
        renderGanttView,
        renderTreeView,
        updateSelectorControls,
    };
})();
