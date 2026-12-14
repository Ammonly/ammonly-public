/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/record/record-layout-switcher.js
 * @description Unified Record Gridstack Workspace & Customizer:
 *              - Renders record detail/edit views inside an interactive 12-column Gridstack canvas.
 *              - Supports live drag & resize customizer with tile visibility selector.
 *              - Persists layout per module and user in localStorage.
 */
(() => {
    const STORAGE_KEY_PREFIX = "ammonly_record_widgets_layout_v7_";
    const DESKTOP_BREAKPOINT = 992;

    let recordGridInstance = null;

    // Purge outdated storage versions so user layout never conflicts with structural fixes
    try {
        for (let i = localStorage.length - 1; i >= 0; i--) {
            const key = localStorage.key(i);
            if (key && (key.startsWith("ammonly_record_widgets_layout_") || key.startsWith("record_widgets_layout_"))) {
                if (!key.startsWith(STORAGE_KEY_PREFIX)) {
                    localStorage.removeItem(key);
                }
            }
        }
    } catch (err) {
        globalThis.AmmonlyDebug?.(err);
    }

    function isDesktop() {
        return (globalThis.innerWidth || document.documentElement.clientWidth || 0) >= DESKTOP_BREAKPOINT;
    }

    function getGridstackEl() {
        return document.getElementById("engine-record-gridstack");
    }

    function getUserId() {
        const container = document.getElementById("engine-record-widgets-container");
        if (container?.dataset.userId) {
            return container.dataset.userId;
        }
        if (document.body?.dataset.userId) {
            return document.body.dataset.userId;
        }
        const userEl = document.querySelector("[data-user-id]");
        return userEl?.dataset.userId || "1";
    }

    function getRecordViewSlug() {
        return document.getElementById("engine-record-widgets-container")?.dataset?.recordView || "default";
    }

    function getStorageKey(moduleName) {
        const viewSlug = getRecordViewSlug();
        return viewSlug === "default"
            ? `${STORAGE_KEY_PREFIX}u${getUserId()}_${moduleName}`
            : `${STORAGE_KEY_PREFIX}u${getUserId()}_${moduleName}_${viewSlug}`;
    }

    function getModuleName() {
        return document.getElementById("engine-record-widgets-container")?.dataset.module
            || document.querySelector("[data-module]")?.dataset.module || "default";
    }

    function getHiddenWidgets() {
        const raw = document.getElementById("engine-record-widgets-container")?.dataset?.hiddenWidgets;
        try { return raw ? (JSON.parse(raw) || []) : []; } catch { return []; }
    }

    function getDefaultLayout() {
        const raw = document.getElementById("engine-record-widgets-container")?.dataset?.defaultLayout;
        try { return raw ? (JSON.parse(raw) || {}) : {}; } catch { return {}; }
    }

    function syncCheckboxes(widgetId, isChecked) {
        document.querySelectorAll(`.js-toggle-widget-item[data-widget-id="${widgetId}"]`).forEach((chk) => {
            chk.checked = isChecked;
        });
    }

    function persistLayout() {
        if (!recordGridInstance) {
            return;
        }
        try {
            const raw = recordGridInstance.save(false) || [];
            const serialized = raw.map((item) => {
                const el = document.getElementById("item-" + item.id);
                if (el) {
                    return {
                        ...item,
                        autoHeightActive: el.dataset.autoHeightActive === "1",
                        savedFixedH: el.dataset.savedFixedH || null,
                    };
                }
                return item;
            });
            localStorage.setItem(getStorageKey(getModuleName()), JSON.stringify(serialized));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function readAttrFallback(el, id) {
        const defaultX = id === "widget-fields-summary" ? "0" : "4";
        const defaultW = id === "widget-fields-summary" ? "4" : "8";
        return {
            x: Number.parseInt(el.getAttribute("gs-x") || defaultX, 10),
            y: Number.parseInt(el.getAttribute("gs-y") || "0", 10),
            w: Number.parseInt(el.getAttribute("gs-w") || defaultW, 10),
            h: Number.parseInt(el.getAttribute("gs-h") || "12", 10),
        };
    }

    function resolveWidgetItemCoordinates(el, id, savedItem, defaultLayout, isSummaryVisible) {
        const explicit = savedItem || defaultLayout[id] || null;
        if (explicit) {
            return { ...explicit };
        }
        const attrFallback = readAttrFallback(el, id);
        const itemData = { ...attrFallback };
        if (id === "widget-fields-summary" && isSummaryVisible) {
            itemData.x = 0;
            itemData.y = 0;
            itemData.w = 4;
        } else if (id === "widget-relations" && isSummaryVisible) {
            itemData.x = attrFallback.x || 4;
            itemData.w = attrFallback.w || 8;
            itemData.y = document.getElementById("item-widget-cron-activity") ? itemData.y : 0;
        }
        return itemData;
    }

    function applySavedLayout() {
        if (!recordGridInstance) {
            return;
        }

        const moduleName = getModuleName();
        let saved = null;
        try {
            const raw = localStorage.getItem(getStorageKey(moduleName));
            if (raw) {
                saved = JSON.parse(raw);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const hiddenWidgets = getHiddenWidgets();
        const defaultLayout = getDefaultLayout();
        const widgetElements = document.querySelectorAll(".engine-record-widget-item");
        const savedMap = new Map();
        if (Array.isArray(saved)) {
            saved.forEach((item) => {
                if (item?.id) {
                    savedMap.set(item.id, item);
                }
            });
        }

        const isSummaryVisible = !hiddenWidgets.includes("widget-fields-summary");
        recordGridInstance.batchUpdate();

        widgetElements.forEach((el) => {
            const id = el.getAttribute("gs-id") || el.id.replace(/^item-/, "");
            const savedItem = savedMap.get(id);
            const shouldHide = hiddenWidgets.includes(id)
                || (!savedItem && !defaultLayout[id] && el.classList.contains("d-none"));

            if (shouldHide) {
                el.classList.add("d-none");
                recordGridInstance.removeWidget(el, false);
                syncCheckboxes(id, false);
                return;
            }

            el.classList.remove("d-none");
            if (!el.gridstackNode) {
                recordGridInstance.makeWidget(el);
            }

            const itemData = resolveWidgetItemCoordinates(el, id, savedItem, defaultLayout, isSummaryVisible);
            const isAuto = Boolean(savedItem?.autoHeightActive);
            el.dataset.autoHeightActive = isAuto ? "1" : "0";
            if (savedItem?.savedFixedH) {
                el.dataset.savedFixedH = String(savedItem.savedFixedH);
            }
            globalThis.AmmonlyWidgetContextActions?.syncAutoHeightUi?.(id, isAuto);

            recordGridInstance.update(el, itemData);
            syncCheckboxes(id, true);
        });

        recordGridInstance.batchUpdate(false);

        if (!isDesktop()) {
            getGridstackEl()?.style?.removeProperty?.("height");
            widgetElements.forEach((el) => {
                el.style?.removeProperty?.("height");
                el.style?.removeProperty?.("min-height");
                el.style?.removeProperty?.("top");
                el.style?.removeProperty?.("left");
            });
        }

        // For widgets saved with autoHeightActive, adapt height to active content
        setTimeout(() => {
            widgetElements.forEach((el) => {
                if (el.dataset.autoHeightActive === "1") {
                    const id = el.getAttribute("gs-id") || el.id.replace(/^item-/, "");
                    globalThis.AmmonlyWidgetContextActions?.autoFitWidgetHeight?.(id, false, true);
                }
            });
        }, 80);
    }

    function initRecordGrid(retryCount = 0) {
        const gridEl = getGridstackEl();
        if (!gridEl) {
            return;
        }

        if (globalThis.GridStack === undefined) {
            if (retryCount < 40) {
                setTimeout(() => initRecordGrid(retryCount + 1), 50);
            }
            return;
        }

        if (gridEl.gridstack) {
            recordGridInstance = gridEl.gridstack;
            applySavedLayout();
            return;
        }

        const desktop = isDesktop();
        recordGridInstance = globalThis.GridStack.init({
            column: desktop ? 12 : 1,
            cellHeight: 56,
            minRow: 2,
            animate: true,
            float: desktop,
            mode: desktop ? "float" : "list",
            disableResize: !desktop,
            disableDrag: !desktop,
            handle: ".card-header",
            resizable: {
                handles: "se",
            },
            margin: 8,
        }, gridEl);

        applySavedLayout();

        ["resizestart", "resize"].forEach((evt) => {
            recordGridInstance.on(evt, (_event, el) => {
                globalThis.AmmonlyGridResizeBadge?.show(el || _event?.target);
            });
        });

        recordGridInstance.on("resizestop", (_event, el) => {
            globalThis.AmmonlyGridResizeBadge?.hide(el || _event?.target);
            const targetEl = el || _event?.target;
            if (targetEl) {
                const widgetId = targetEl.getAttribute("gs-id") || targetEl.id.replace(/^item-/, "");
                targetEl.dataset.autoHeightActive = "0";
                targetEl.dataset.savedFixedH = targetEl.getAttribute("gs-h") || "12";
                globalThis.AmmonlyWidgetContextActions?.syncAutoHeightUi?.(widgetId, false);
            }
            persistLayout();
        });

        recordGridInstance.on("dragstop", () => {
            persistLayout();
        });
    }

    function resetLayout() {
        try {
            localStorage.removeItem(getStorageKey(getModuleName()));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        document.querySelectorAll(".engine-record-widget-item").forEach((el) => {
            el.dataset.autoHeightActive = "0";
            delete el.dataset.savedFixedH;
            const id = el.getAttribute("gs-id") || el.id.replace(/^item-/, "");
            globalThis.AmmonlyWidgetContextActions?.syncAutoHeightUi?.(id, false);
        });

        applySavedLayout();
    }

    function toggleTileVisibility(checkbox) {
        if (!recordGridInstance) {
            return;
        }
        const widgetId = checkbox.dataset.widgetId;
        const itemEl = document.getElementById("item-" + widgetId);
        if (!itemEl) {
            return;
        }

        const isChecked = checkbox.checked;
        syncCheckboxes(widgetId, isChecked);

        if (isChecked) {
            itemEl.classList.remove("d-none");
            if (!itemEl.gridstackNode) {
                recordGridInstance.makeWidget(itemEl);
            }
            const defaultLayout = getDefaultLayout();
            if (defaultLayout[widgetId]) {
                recordGridInstance.update(itemEl, defaultLayout[widgetId]);
            }
        } else {
            itemEl.classList.add("d-none");
            recordGridInstance.removeWidget(itemEl, false);
        }
        persistLayout();
    }

    function initListeners() {
        document.addEventListener("click", (e) => {
            if (e.target.closest("#btn-breadcrumbs-grid-reset, [data-action='reset-grid-layout']")) {
                e.preventDefault();
                resetLayout();
            }
        });

        document.addEventListener("change", (e) => {
            const chk = e.target.closest(".js-toggle-widget-item");
            if (chk) {
                toggleTileVisibility(chk);
            }
        });

        ["htmx:afterSwap", "htmx:afterSettle", "htmx:historyRestore", "amm:surfaceSwapped"].forEach((evt) => {
            document.addEventListener(evt, () => initRecordGrid());
        });

        // Responsive resize & GridStack 14.1 desktop/tablet drag-resize toggle
        let resizeTimer = null;
        globalThis.addEventListener("resize", () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                if (!recordGridInstance) return;
                const desktopNow = isDesktop();
                recordGridInstance.enableMove?.(desktopNow);
                recordGridInstance.enableResize?.(desktopNow);
                if (typeof recordGridInstance.onParentResize === "function") {
                    recordGridInstance.onParentResize();
                }
            }, 150);
        });
    }

    function bootstrap() {
        initRecordGrid();
        initListeners();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", bootstrap);
    } else {
        bootstrap();
    }

    globalThis.AmmonlyRecordWidgets = {
        init: initRecordGrid,
        resetLayout,
        getDefaultLayout,
        getGrid: () => recordGridInstance,
        debounceSaveLayout: persistLayout,
    };
})();
