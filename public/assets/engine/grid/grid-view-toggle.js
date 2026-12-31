/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-view-toggle.js
 * @description View mode toggle (Table List, GridStack, and EventCalendar) controller.
 * @module EngineGrid/ViewToggle
 */

(function () {
    /**
     * Resets horizontal and vertical scroll on containers after view transitions.
     *
     * @returns {void}
     */
    function resetHorizontalScroll() {
        globalThis.AmmonlyGridViewRenderers?.resetHorizontalScroll?.();
    }

    function renderGridView(els, modName) {
        globalThis.AmmonlyGridViewRenderers?.renderGridView(els, modName);
    }

    function renderListView(els) {
        globalThis.AmmonlyGridViewRenderers?.renderListView(els);
    }

    function renderCardsView(els, modName) {
        globalThis.AmmonlyGridViewRenderers?.renderCardsView?.(els, modName);
    }

    function renderCalendarView(els, modName) {
        globalThis.AmmonlyGridViewRenderers?.renderCalendarView(els, modName);
    }

    function renderKanbanView(els, modName) {
        globalThis.AmmonlyGridViewRenderers?.renderKanbanView(els, modName);
    }

    function renderGanttView(els, modName) {
        globalThis.AmmonlyGridViewRenderers?.renderGanttView(els, modName);
    }

    function renderTreeView(els, modName) {
        globalThis.AmmonlyGridViewRenderers?.renderTreeView(els, modName);
    }

    function updateSelectorControls(els, activeView) {
        globalThis.AmmonlyGridViewRenderers?.updateSelectorControls(els, activeView);
    }
    function resolveCapabilities(scriptEl, els) {
        if (scriptEl) {
            return {
                hasList: scriptEl.dataset.hasList !== "0",
                hasCards: scriptEl.dataset.hasCards === "1",
                hasGrid: scriptEl.dataset.hasGrid !== "0",
                hasCalendar: scriptEl.dataset.hasCalendar === "1",
                hasKanban: scriptEl.dataset.hasKanban === "1",
                hasGantt: scriptEl.dataset.hasGantt === "1",
                hasTree: scriptEl.dataset.hasTree === "1",
                defaultView: scriptEl.dataset.defaultView || "list",
            };
        }
        return {
            hasList: els.listContainer !== null,
            hasCards: els.cardsWorkspace !== null,
            hasGrid: els.gridContainer !== null,
            hasCalendar: els.calendarContainer !== null,
            hasKanban: els.kanbanContainer !== null,
            hasGantt: els.ganttContainer !== null,
            hasTree: els.treeContainer !== null,
            defaultView: "list",
        };
    }

    function isViewSupported(view, caps) {
        return (view === "list" && caps.hasList)
            || (view === "cards" && caps.hasCards)
            || (view === "grid" && caps.hasGrid)
            || (view === "calendar" && caps.hasCalendar)
            || (view === "kanban" && caps.hasKanban)
            || (view === "gantt" && caps.hasGantt)
            || (view === "tree" && caps.hasTree);
    }

    function sanitizeViewMode(view, caps) {
        if (isViewSupported(view, caps)) {
            return view;
        }

        if (caps.defaultView && isViewSupported(caps.defaultView, caps)) {
            return caps.defaultView;
        }

        if (caps.hasTree) {
            return "tree";
        }
        if (caps.hasList) {
            return "list";
        }
        if (caps.hasGrid) {
            return "grid";
        }
        if (caps.hasCalendar) {
            return "calendar";
        }
        if (caps.hasKanban) {
            return "kanban";
        }
        return "list";
    }

    /**
     * Resolves initial view mode for module taking local storage and supported views into account.
     *
     * @param {string} modName Module name.
     * @param {HTMLElement|null} scriptEl Script element with metadata.
     * @param {object} els Elements map.
     * @returns {{ currentView: string, hasList: boolean, hasGrid: boolean, storageKey: string }}
     */
    function resolveInitialViewMode(modName, scriptEl, els) {
        const caps = resolveCapabilities(scriptEl, els);
        const rawTier = String(document.body?.dataset?.tier || document.body?.dataset?.level || "").trim();
        const rawUid = String(document.body?.dataset?.userId || "").trim();
        const scopePfx = (rawTier || rawUid) ? `${rawTier || "app"}_${rawUid || "0"}_` : "";
        const storageKey = `ammonly_view_mode_${scopePfx}${modName}`;
        const urlParams = new URLSearchParams(globalThis.location.search);
        const hasRecordDeepLink = Boolean(urlParams.get("record_id") || urlParams.get("workflow_id"));
        const isGridRoute = /\/grid\/?$/.test(String(globalThis.location?.pathname || ""));
        const urlViewMode = urlParams.get("view_mode")
            || (isGridRoute && caps.hasGrid ? "grid" : null)
            || (hasRecordDeepLink && caps.hasTree ? "tree" : null);
        const stored = globalThis.localStorage?.getItem(storageKey);
        const currentView = sanitizeViewMode(urlViewMode || stored || caps.defaultView, caps);

        return {
            currentView, defaultView: caps.defaultView || "list",
            hasList: caps.hasList, hasGrid: caps.hasGrid, storageKey,
        };
    }

    /**
     * Binds filter listeners for widgets in grid view.
     *
     * @param {object} els Elements map.
     * @param {string} modName Module name.
     */
    function initGridFilterListeners(els, modName) {
        const switchGridFilter = (filterId) => {
            if (Number.isNaN(filterId) || !els.gridFilterTabs) {
                return;
            }
            const allLinks = els.gridFilterTabs.querySelectorAll(".engine-filter-tab-link");
            for (const link of allLinks) {
                link.classList.remove("active", "text-primary", "fw-semibold");
                link.dataset.isActive = "0";
                link.removeAttribute("aria-current");
            }
            const matchingLink = els.gridFilterTabs.querySelector(
                `.engine-filter-tab-link[data-grid-filter-id="${filterId}"]`
            );
            if (matchingLink) {
                matchingLink.classList.add("active");
                matchingLink.dataset.isActive = "1";
                matchingLink.setAttribute("aria-current", "page");
                if (globalThis.bootstrap?.Tooltip) {
                    const inst = globalThis.bootstrap.Tooltip.getInstance(matchingLink);
                    inst?.hide();
                }
            }

            try {
                const newUrl = new URL(globalThis.location.href);
                newUrl.searchParams.set("grid_filter", String(filterId));
                globalThis.history.replaceState(null, "", newUrl.toString());
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }

            if (globalThis.AmmonlyWidgetManager) {
                globalThis.AmmonlyWidgetManager.loadGridWidgets(modName, filterId);
            }
        };

        els.gridFilterTabs?.addEventListener("click", function (e) {
            if (e.target.closest(".engine-filter-action-btn") || e.target.closest(".dropdown-menu")) {
                return;
            }
            const tabLink = e.target.closest(".engine-filter-tab-link[data-grid-filter-id]");
            if (!tabLink) {
                return;
            }
            e.preventDefault();
            const filterId = Number.parseInt(tabLink.dataset.gridFilterId || "0", 10);
            switchGridFilter(filterId);
        });

        els.gridContainer?.addEventListener("click", function (e) {
            const btn = e.target.closest("[data-grid-filter-id]");
            if (!btn || btn.closest(`#filter-grid-tabs-${modName}`)) {
                return;
            }
            e.preventDefault();
            const filterId = Number.parseInt(btn.dataset.gridFilterId || "0", 10);
            switchGridFilter(filterId);
        });
    }

    function collectViewToggleElements(modName) {
        return {
            modName,
            toggleBtn: document.getElementById(`btn-coin-toggle-${modName}`),
            coinDisc: document.getElementById(`coin-toggle-disc-${modName}`),
            viewSelector: document.getElementById(`view-mode-selector-${modName}`),
            viewSelect: document.getElementById(`view-mode-select-${modName}`),
            listContainer: document.getElementById(`view-list-container-${modName}`),
            tableWrapper: document.getElementById(`grid-table-wrapper-${modName}`),
            cardsWorkspace: document.getElementById(`grid-cards-workspace-${modName}`),
            gridContainer: document.getElementById(`view-grid-container-${modName}`),
            calendarContainer: document.getElementById(`view-calendar-container-${modName}`),
            kanbanContainer: document.getElementById(`view-kanban-container-${modName}`),
            ganttContainer: document.getElementById(`view-gantt-container-${modName}`),
            treeContainer: document.getElementById(`view-tree-container-${modName}`),
            listFilterTabs: document.getElementById(`filter-tabs-${modName}`),
            gridFilterTabs: document.getElementById(`unified-grid-tabs-${modName}`)
                || document.getElementById(`filter-grid-tabs-${modName}`),
            addRecordBtn: document.getElementById(`btn-add-record-${modName}`)
                || document.querySelector(".btn-add-record-modal"),
            addWidgetBtn: document.getElementById(`btn-add-widget-${modName}`)
                || document.querySelector(".btn-open-widget-builder"),
            gridActionsContainer: document.getElementById(`grid-actions-container-${modName}`)
                || document.querySelector(".engine-grid-actions-group"),
            moduleBuilderBtn: document.getElementById(`btn-module-builder-${modName}`),
        };
    }

    function syncContextualWorkspacePlugin(modName, viewMode) {
        const calCol = document.getElementById(`calendar-filter-col-${modName}`);
        const docTree = document.querySelector(`[data-document-folders-tree="${modName}"]`);
        const targetEl = calCol || docTree;
        if (!targetEl) {
            return;
        }
        const shouldShow = calCol ? viewMode === "calendar" : viewMode === "list";
        if (docTree) {
            docTree.classList?.toggle?.("d-none", !shouldShow);
        }
        const shellAside = targetEl.closest?.(".ammonly-sidebar-right, .ammonly-workspace-left");
        if (!shellAside) {
            return;
        }
        shellAside.classList.toggle("is-aside-hidden", !shouldShow);
        const gridEl = shellAside.closest?.(".ammonly-workspace-grid");
        const isLeft = shellAside.classList.contains("ammonly-workspace-left");
        gridEl?.classList.toggle(isLeft ? "is-left-aside-hidden" : "is-right-aside-hidden", !shouldShow);
    }

    function dispatchViewModeRender(viewMode, els, modName) {
        resetHorizontalScroll();
        updateSelectorControls(els, viewMode);
        syncContextualWorkspacePlugin(modName, viewMode);
        if (viewMode === "cards") {
            renderCardsView(els, modName);
        } else if (viewMode === "grid") {
            renderGridView(els, modName);
        } else if (viewMode === "calendar") {
            renderCalendarView(els, modName);
        } else if (viewMode === "kanban") {
            renderKanbanView(els, modName);
        } else if (viewMode === "gantt") {
            renderGanttView(els, modName);
        } else if (viewMode === "tree") {
            renderTreeView(els, modName);
        } else {
            renderListView(els);
        }
    }

    function resolveAltViewDigit(event) {
        if (!event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return null;
        }
        const tag = String(event.target?.tagName || "").toUpperCase();
        if (tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT" || event.target?.isContentEditable) {
            return null;
        }
        const m = /^Digit([1-9])$/.exec(String(event.code || ""));
        const digit = m ? Number.parseInt(m[1], 10) : Number.parseInt(String(event.key || ""), 10);
        return Number.isInteger(digit) && digit >= 1 && digit <= 9 ? digit : null;
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function bindCollectionViewShortcuts(viewSelector, modName, getCurrentView, switchToMode) {
        if (!viewSelector || viewSelector.dataset.shortcutsBound === "1") {
            return;
        }
        viewSelector.dataset.shortcutsBound = "1";
        registerScopedKeydown(`grid_view_toggle_${modName || "default"}`, function (event) {
            const digit = resolveAltViewDigit(event);
            if (digit === null) {
                return;
            }
            const targetBtn = viewSelector.querySelector(`.engine-btn-view-mode[data-view-index="${digit}"]`);
            if (targetBtn?.dataset?.viewMode && targetBtn.dataset.viewMode !== getCurrentView()) {
                event.preventDefault();
                switchToMode(targetBtn.dataset.viewMode);
            }
        });
    }

    /**
     * Initializes view mode selector and manages persistent view mode per module.
     *
     * @param {string} modName Module machine name.
     * @returns {void}
     */
    function initCoinToggleAndViewMode(modName) {
        const els = collectViewToggleElements(modName);
        const scriptEl = document.querySelector(`script[data-module="${modName}"]`);
        const { currentView: initView, defaultView, hasList, hasGrid, storageKey } =
            resolveInitialViewMode(modName, scriptEl, els);
        let currentView = initView;
        const applyView = (viewMode) => dispatchViewModeRender(viewMode, els, modName);
        const switchToMode = (selectedMode) => {
            if (!selectedMode || selectedMode === currentView) {
                return;
            }
            currentView = selectedMode;
            globalThis.localStorage?.setItem(storageKey, currentView);
            applyView(currentView);
        };

        applyView(currentView);

        els.viewSelect?.addEventListener("change", function () {
            switchToMode(this.value);
        });

        els.viewSelector?.addEventListener("click", function (e) {
            const rstBtn = e.target.closest(".js-btn-reset-view-mode");
            if (rstBtn) {
                e.preventDefault();
                globalThis.localStorage?.removeItem(storageKey);
                const fallbackMode = rstBtn.dataset.defaultView || defaultView || "list";
                currentView = fallbackMode;
                applyView(currentView);
                return;
            }
            const btn = e.target.closest(".engine-btn-view-mode");
            if (btn) {
                e.preventDefault();
                switchToMode(btn.dataset.viewMode);
            }
        });

        if (els.toggleBtn && hasList && hasGrid) {
            els.toggleBtn.addEventListener("click", function (e) {
                e.preventDefault();
                switchToMode(currentView === "list" ? "grid" : "list");
            });
        }

        bindCollectionViewShortcuts(els.viewSelector, modName, () => currentView, switchToMode);
        initGridFilterListeners(els, modName);
    }

    globalThis.AmmonlyGridViewToggle = {
        resetHorizontalScroll,
        initCoinToggleAndViewMode,
    };
})();
