/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/record/record-widget-context-actions.js
 * @description Context menu actions handler for record GridStack widget tiles (3 vertical dots):
 *              a) Hide widget (Hide widget)
 *              b) Pin / Unpin widget (Pin / Unpin widget)
 *              c) Reset widget position and dimensions (Reset widget)
 *              d) Clear widget cache (Clear cache)
 */
(() => {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Hides a specific widget tile and synchronizes the breadcrumb toggle.
     *
     * @param {string} widgetId
     */
    function hideWidget(widgetId) {
        const grid = globalThis.AmmonlyRecordWidgets?.getGrid();
        if (!grid) {
            return;
        }
        const itemEl = document.getElementById("item-" + widgetId);
        if (itemEl) {
            itemEl.classList.add("d-none");
            grid.removeWidget(itemEl, false);
            const chk = document.querySelector(`.js-toggle-widget-item[data-widget-id="${widgetId}"]`);
            if (chk) {
                chk.checked = false;
            }
            globalThis.AmmonlyRecordWidgets?.debounceSaveLayout();
            if (typeof globalThis.showToastNotification === "function") {
                globalThis.showToastNotification("info", __t("Widget hidden"), __t("Widgets"));
            }
        }
    }

    /**
     * Pins or unpins a widget tile in place (disables/enables move & resize).
     *
     * @param {string} widgetId
     */
    function togglePinWidget(widgetId) {
        const grid = globalThis.AmmonlyRecordWidgets?.getGrid();
        if (!grid) {
            return;
        }
        const itemEl = document.getElementById("item-" + widgetId);
        if (!itemEl) {
            return;
        }
        const isPinned = itemEl.classList.toggle("engine-record-widget-pinned");
        grid.update(itemEl, {
            noMove: isPinned,
            noResize: isPinned,
            locked: isPinned
        });
        const icon = itemEl.querySelector(".js-widget-pin-icon");
        const text = itemEl.querySelector(".js-widget-pin-text");
        if (icon) {
            icon.className = isPinned
                ? "bi bi-pin-angle-fill fs-5 text-danger js-widget-pin-icon"
                : "bi bi-pin-angle fs-5 text-secondary js-widget-pin-icon";
        }
        if (text) {
            text.textContent = isPinned ? __t("Unpin widget") : __t("Pin widget");
        }
        globalThis.AmmonlyRecordWidgets?.debounceSaveLayout();
        if (typeof globalThis.showToastNotification === "function") {
            const msg = isPinned ? __t("Widget pinned (movement locked)") : __t("Widget unpinned");
            globalThis.showToastNotification("success", msg, __t("Widgets"));
        }
    }

    /**
     * Resets a specific widget tile to default dimensions and position.
     *
     * @param {string} widgetId
     */
    function resetWidget(widgetId) {
        const grid = globalThis.AmmonlyRecordWidgets?.getGrid();
        if (!grid) {
            return;
        }
        const itemEl = document.getElementById("item-" + widgetId);
        if (!itemEl) {
            return;
        }
        const defaults = widgetId === "widget-fields-summary"
            ? { x: 0, y: 0, w: 4, h: 12, noMove: false, noResize: false, locked: false }
            : { x: 4, y: 0, w: 8, h: 12, noMove: false, noResize: false, locked: false };

        itemEl.classList.remove("engine-record-widget-pinned");
        const icon = itemEl.querySelector(".js-widget-pin-icon");
        const text = itemEl.querySelector(".js-widget-pin-text");
        if (icon) {
            icon.className = "bi bi-pin-angle fs-5 text-secondary js-widget-pin-icon";
        }
        if (text) {
            text.textContent = __t("Pin widget");
        }
        itemEl.dataset.autoHeightActive = "0";
        syncAutoHeightUi(widgetId, false);
        grid.update(itemEl, defaults);
        globalThis.AmmonlyRecordWidgets?.debounceSaveLayout();
        if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification("info", __t("Widget position and size reset"), __t("Widgets"));
        }
    }

    /**
     * Synchronizes visual state of auto-height buttons and context menu items.
     *
     * @param {string} widgetId
     * @param {boolean} isActive
     */
    function syncAutoHeightUi(widgetId, isActive) {
        const buttons = document.querySelectorAll(`.js-widget-auto-height[data-widget-id="${widgetId}"]`);
        buttons.forEach((btn) => {
            btn.classList.toggle("is-active", isActive);
            btn.classList.toggle("active", isActive);
            btn.setAttribute("aria-pressed", isActive ? "true" : "false");
            const label = isActive ? __t("Restore default height") : __t("Fit height");
            btn.setAttribute("title", label);
            btn.setAttribute("aria-label", label);
        });

        const menuItems = document.querySelectorAll(
            `.js-widget-action[data-action="auto-height"][data-widget-id="${widgetId}"]`
        );
        menuItems.forEach((item) => {
            item.classList.toggle("is-active", isActive);
            const textEl = item.querySelector(".js-widget-auto-height-text");
            if (textEl) {
                textEl.textContent = isActive ? __t("Default height") : __t("Fit height");
            }
        });
    }

    /**
     * Toggles or adjusts widget height between auto-fit and fixed/default height.
     *
     * @param {string} widgetId
     * @param {boolean} showToast
     * @param {boolean|null} forceState
     */
    function restoreDefaultWidgetHeight(grid, itemEl, widgetId, showToast) {
        let defaultH = Number.parseInt(itemEl.dataset.savedFixedH || "0", 10);
        if (!defaultH || defaultH < 6) {
            const layout = globalThis.AmmonlyRecordWidgets?.getDefaultLayout?.();
            defaultH = Number.parseInt(layout?.[widgetId]?.h || "12", 10);
        }
        const minH = Number.parseInt(itemEl.getAttribute("gs-min-h") || "4", 10);
        const maxH = Number.parseInt(itemEl.getAttribute("gs-max-h") || "32", 10);
        const restoredH = Math.min(maxH, Math.max(minH, defaultH || 12));

        grid.update(itemEl, { h: restoredH });

        itemEl.dataset.autoHeightActive = "0";
        syncAutoHeightUi(widgetId, false);
        globalThis.AmmonlyRecordWidgets?.debounceSaveLayout();

        if (showToast && typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification("info", __t("Default widget height restored"), __t("Widgets"));
        }
    }

    function calculateScrollableHeight(scrollable) {
        const activePane = scrollable.querySelector(".tab-pane.active");
        if (!activePane) {
            return Math.max(scrollable.scrollHeight || 0, scrollable.offsetHeight || 0);
        }
        let paneH = Math.max(activePane.scrollHeight || 0, activePane.offsetHeight || 0);
        const stack = activePane.querySelector(
            ".engine-form-fields-stack, .engine-relations-tab-content, .table-responsive"
        );
        if (stack) {
            paneH = Math.max(paneH, stack.scrollHeight || 0, stack.offsetHeight || 0);
        }
        const tabsWrapper = scrollable.querySelector(".engine-section-tabs-wrapper, .nav-tabs");
        const tabsH = tabsWrapper ? tabsWrapper.offsetHeight : 0;
        const style = globalThis.getComputedStyle(scrollable);
        const padTop = Number.parseFloat(style.paddingTop) || 10;
        const padBottom = Number.parseFloat(style.paddingBottom) || 10;
        return tabsH + paneH + padTop + padBottom;
    }

    function computeTargetWidgetRows(grid, itemEl, card) {
        const headerH = card.querySelector(".card-header, header")?.offsetHeight || 0;
        const footerH = card.querySelector(".card-footer, footer")?.offsetHeight || 0;
        const scrollable = card.querySelector(".engine-widget-scrollable, .card-body");
        const contentH = scrollable
            ? calculateScrollableHeight(scrollable)
            : (card.scrollHeight || card.offsetHeight || 0);
        const totalNeededPx = headerH + footerH + contentH + 40;
        const cellHeight = typeof grid.getCellHeight === "function" ? (grid.getCellHeight() || 56) : 56;
        const margin = 8;
        const computedRows = Math.ceil((totalNeededPx + margin) / (cellHeight + margin));
        const minRows = Number.parseInt(itemEl.getAttribute("gs-min-h") || "4", 10);
        const maxRows = Number.parseInt(itemEl.getAttribute("gs-max-h") || "32", 10);
        return Math.min(maxRows, Math.max(minRows, computedRows));
    }

    function rememberSavedFixedHeight(itemEl, isCurrentlyAuto, targetH) {
        if (isCurrentlyAuto) {
            return;
        }
        const currentH = Number.parseInt(itemEl.getAttribute("gs-h") || "14", 10);
        if (currentH > targetH) {
            itemEl.dataset.savedFixedH = String(currentH);
        } else if (!itemEl.dataset.savedFixedH) {
            itemEl.dataset.savedFixedH = "14";
        }
    }

    /**
     * Toggles or adjusts widget height between auto-fit and fixed/default height.
     *
     * @param {string} widgetId
     * @param {boolean} showToast
     * @param {boolean|null} forceState
     */
    function autoFitWidgetHeight(widgetId, showToast = true, forceState = null) {
        const grid = globalThis.AmmonlyRecordWidgets?.getGrid();
        const itemEl = document.getElementById("item-" + widgetId);
        if (!grid || !itemEl) {
            return;
        }

        const isCurrentlyAuto = itemEl.dataset.autoHeightActive === "1";
        const willBeAuto = forceState !== null ? Boolean(forceState) : !isCurrentlyAuto;

        if (!willBeAuto) {
            restoreDefaultWidgetHeight(grid, itemEl, widgetId, showToast);
            return;
        }

        const card = itemEl.querySelector(".card, .grid-stack-item-content");
        if (!card) {
            return;
        }

        const targetH = computeTargetWidgetRows(grid, itemEl, card);
        rememberSavedFixedHeight(itemEl, isCurrentlyAuto, targetH);

        grid.update(itemEl, { h: targetH });
        itemEl.dataset.autoHeightActive = "1";
        syncAutoHeightUi(widgetId, true);
        globalThis.AmmonlyRecordWidgets?.debounceSaveLayout();

        if (showToast && typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification("success", __t("Widget height adjusted"), __t("Widgets"));
        }
    }

    /**
     * Clears cache and reloads the active contents of a widget tile.
     *
     * @param {string} widgetId
     */
    function clearWidgetCache(widgetId) {
        const itemEl = document.getElementById("item-" + widgetId);
        if (!itemEl) {
            return;
        }
        if (widgetId === "widget-relations") {
            const activeTabBtn = itemEl.querySelector(".extension-nav-tabs .nav-link.active");
            if (activeTabBtn) {
                activeTabBtn.click();
            }
        }
        if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification("success", __t("Widget cache cleared"), __t("Cache"));
        }
    }

    function initListeners() {
        document.addEventListener("click", (e) => {
            const autoBtn = e.target.closest(".js-widget-auto-height");
            if (autoBtn) {
                e.preventDefault();
                const widgetId = autoBtn.dataset.widgetId;
                if (widgetId) {
                    autoFitWidgetHeight(widgetId);
                }
                return;
            }

            const actionBtn = e.target.closest(".js-widget-action");
            if (actionBtn) {
                e.preventDefault();
                const action = actionBtn.dataset.action;
                const widgetId = actionBtn.dataset.widgetId;
                if (action === "hide") {
                    hideWidget(widgetId);
                } else if (action === "pin") {
                    togglePinWidget(widgetId);
                } else if (action === "reset") {
                    resetWidget(widgetId);
                } else if (action === "auto-height") {
                    autoFitWidgetHeight(widgetId);
                } else if (action === "clear-cache") {
                    clearWidgetCache(widgetId);
                }
            }
        });

        document.addEventListener("shown.bs.tab", (e) => {
            const targetSel = e.target.dataset.bsTarget || e.target.getAttribute("href");
            if (!targetSel) {
                return;
            }
            const pane = document.querySelector(targetSel);
            if (!pane) {
                return;
            }
            const itemEl = pane.closest(".grid-stack-item");
            if (itemEl?.dataset?.autoHeightActive !== "1") {
                return;
            }
            const widgetId = itemEl.getAttribute("gs-id") || itemEl.id.replace(/^item-/, "");
            autoFitWidgetHeight(widgetId, false, true);
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initListeners);
    } else {
        initListeners();
    }

    globalThis.AmmonlyWidgetContextActions = {
        hideWidget,
        togglePinWidget,
        resetWidget,
        autoFitWidgetHeight,
        clearWidgetCache,
        syncAutoHeightUi,
    };
})();
