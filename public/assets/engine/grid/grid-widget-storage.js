/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-widget-storage.js
 * @description Manages persistence of widget positions, parameters, layout reset, and cache invalidation.
 * @module EngineGrid/WidgetStorage
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function resolveActiveTier() {
        const el = document.querySelector('.dashboard-section[data-tier], .engine-module-section[data-tier]');
        const domTier = el?.dataset?.tier || document.body?.dataset?.managedTier || '';
        return String(domTier).trim().toLowerCase();
    }
    function withTierParam(rawUrl) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
    }
    function buildLocalStorageKey(moduleName, deviceClass) {
        const tier = resolveActiveTier();
        const tierSeg = tier ? `${tier}_` : '';
        return `ammonly_grid_pos_${tierSeg}${moduleName}_${deviceClass}`;
    }
    /**
     * Retrieves CSRF token from document meta tag.
     *
     * @returns {string} CSRF token.
     */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Displays a notification toast message.
     *
     * @param {string} message Toast body text.
     * @param {string} type Alert visual style.
     */
    function notify(message, type = 'success') {
        if (typeof globalThis.AmmonlyWidgetManager?.showToast === 'function') {
            globalThis.AmmonlyWidgetManager.showToast(message, type);
        } else if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(message, type);
        }
    }

    const AmmonlyWidgetStorage = {
        saveDebounceTimers: new Map(),

        /**
         * Debounces saving of widget positions to avoid excessive network requests.
         *
         * @param {string} moduleName Module machine name.
         */
        debounceSavePositions(moduleName) {
            if (globalThis.AmmonlyWidgetManager?.getDeviceClass?.() === 'mobile') {
                return;
            }
            if (this.saveDebounceTimers.has(moduleName)) {
                clearTimeout(this.saveDebounceTimers.get(moduleName));
            }
            const timer = setTimeout(() => {
                this.savePositions(moduleName);
                this.saveDebounceTimers.delete(moduleName);
            }, 300);
            this.saveDebounceTimers.set(moduleName, timer);
        },

        /**
         * Extracts widget positions array from Bento CSS Grid tiles (or legacy engine nodes).
         *
         * @param {object} grid Bento Grid controller or legacy GridStack object.
         * @returns {Array<object>} Serialized items array packed onto a 12-column row cursor.
         */
        extractGridItems(grid) {
            const containerEl = grid?.el || (typeof grid?.querySelectorAll === 'function' ? grid : null);
            const bentoTiles = containerEl?.querySelectorAll?.('[data-bento-item="1"]') || [];
            if (bentoTiles.length > 0) {
                const items = [];
                let curX = 0;
                let curY = 0;
                let rowMaxH = 0;
                bentoTiles.forEach((tileEl) => {
                    const relId = Number.parseInt(String(tileEl.getAttribute?.('gs-id') || ''), 10);
                    if (Number.isNaN(relId) || relId <= 0) return;
                    const w = Math.min(12, Math.max(1, Number.parseInt(tileEl.dataset?.bentoSpan || '6', 10) || 6));
                    const h = Math.max(1, Number.parseInt(tileEl.dataset?.bentoHeight || '6', 10) || 6);
                    if (curX + w > 12) {
                        curX = 0;
                        curY += Math.max(1, rowMaxH);
                        rowMaxH = 0;
                    }
                    items.push({ relation_id: relId, x: curX, y: curY, w, h });
                    curX += w;
                    if (h > rowMaxH) rowMaxH = h;
                });
                return items;
            }

            const items = [];
            const nodes = grid?.engine ? (grid.engine.nodes || []) : [];
            nodes.forEach((node) => {
                const relId = node.id
                    || node.el?.getAttribute('gs-id')
                    || node.el?.dataset.gsId
                    || node.el?.querySelector('[data-relation-id]')?.dataset.relationId;
                if (!relId) {
                    return;
                }
                const posX = typeof node.x === 'number'
                    ? node.x
                    : Number.parseInt(node.el?.getAttribute('gs-x') || '0', 10);
                const posY = typeof node.y === 'number'
                    ? node.y
                    : Number.parseInt(node.el?.getAttribute('gs-y') || '0', 10);
                const posW = typeof node.w === 'number'
                    ? node.w
                    : Number.parseInt(node.el?.getAttribute('gs-w') || '4', 10);
                const posH = typeof node.h === 'number'
                    ? node.h
                    : Number.parseInt(node.el?.getAttribute('gs-h') || '4', 10);

                items.push({
                    relation_id: Number.parseInt(String(relId), 10),
                    x: posX,
                    y: posY,
                    w: posW,
                    h: posH
                });
            });
            return items;
        },

        /**
         * Saves updated widget tile positions to the database and user preferences.
         *
         * @param {string} moduleName Module machine name.
         * @returns {Promise<void>}
         */
        async savePositions(moduleName) {
            const mgr = globalThis.AmmonlyWidgetManager;
            const grid = mgr?.getGridStack(moduleName);
            if (!grid) {
                return;
            }

            const items = this.extractGridItems(grid);
            if (items.length === 0) {
                return;
            }

            const deviceClass = mgr?.getDeviceClass() || 'desktop';
            if (deviceClass === 'mobile') {
                return;
            }
            try {
                globalThis.localStorage?.setItem(buildLocalStorageKey(moduleName, deviceClass), JSON.stringify(items));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }

            try {
                const url = withTierParam(`/api/v1/engine/${encodeURIComponent(moduleName)}/widget/positions`);
                await globalThis.AmmonlyApiClient.raw(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': getCsrfToken(),
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ items, device_class: deviceClass })
                });
            } catch (err) {
                console.warn(`Failed saving grid positions for ${moduleName}:`, err);
            }
        },

        /**
         * Persists custom parameters or filter settings for an individual widget.
         *
         * @param {string} moduleName Module machine name.
         * @param {number} relationId Relation primary key.
         * @param {object} params Widget parameters / filter state.
         * @returns {Promise<boolean>} True if saved successfully.
         */
        async saveWidgetParams(moduleName, relationId, params) {
            const mgr = globalThis.AmmonlyWidgetManager;
            const deviceClass = mgr?.getDeviceClass() || 'desktop';
            if (deviceClass === 'mobile') {
                return;
            }
            try {
                const url = withTierParam(
                    `/api/v1/engine/${encodeURIComponent(moduleName)}/widget/${encodeURIComponent(relationId)}/params`
                );
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': getCsrfToken(),
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ widget_params: params, device_class: deviceClass })
                });
                return res.ok;
            } catch (err) {
                console.warn(`Failed saving widget params for relation ${relationId}:`, err);
                return false;
            }
        },

        /**
         * Resets user custom widget layout and parameters back to system default.
         *
         * @param {string} moduleName Module machine name.
         * @param {boolean} allDevices Whether to reset across all device classes.
         * @returns {Promise<void>}
         */
        async resetLayout(moduleName, allDevices = false) {
            const mgr = globalThis.AmmonlyWidgetManager;
            const deviceClass = mgr?.getDeviceClass() || 'desktop';
            if (deviceClass === 'mobile') {
                return;
            }
            try {
                if (allDevices) {
                    ['mobile', 'tablet', 'desktop'].forEach((dc) => {
                        globalThis.localStorage?.removeItem(buildLocalStorageKey(moduleName, dc));
                    });
                } else {
                    globalThis.localStorage?.removeItem(buildLocalStorageKey(moduleName, deviceClass));
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }

            try {
                const res = await globalThis.AmmonlyApiClient.raw(
                    withTierParam(`/api/v1/engine/${encodeURIComponent(moduleName)}/widget/reset`),
                    {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': getCsrfToken(),
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify({ device_class: deviceClass, all_devices: allDevices })
                    }
                );
                if (res.ok) {
                    notify('Default widget layout and parameters restored successfully.', 'success');
                    await mgr?.loadGridWidgets(moduleName);
                } else {
                    notify('Failed to reset widget layout.', 'danger');
                }
            } catch (err) {
                console.warn(`Failed resetting grid layout for ${moduleName}:`, err);
                notify('Failed to reset widget layout.', 'danger');
            }
        },

        /**
         * Resets user custom parameters and positions for a single widget relation.
         *
         * @param {string} moduleName Module machine name.
         * @param {number|string} relationId Widget relation ID.
         * @returns {Promise<boolean>}
         */
        async resetSingleWidget(moduleName, relationId) {
            const mgr = globalThis.AmmonlyWidgetManager;
            const deviceClass = mgr?.getDeviceClass() || 'desktop';
            if (deviceClass === 'mobile') {
                return;
            }
            try {
                globalThis.localStorage?.removeItem(buildLocalStorageKey(moduleName, deviceClass));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }

            try {
                const url = withTierParam(
                    `/api/v1/engine/${encodeURIComponent(moduleName)}/widget/${encodeURIComponent(relationId)}/reset`
                );
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': getCsrfToken(),
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ device_class: deviceClass, all_devices: true })
                });
                if (res.ok) {
                    notify(__t("Widget settings have been reset."), 'success');
                    await mgr?.loadGridWidgets(moduleName);
                    return true;
                }
                notify(__t("Failed to reset widget."), 'danger');
                return false;
            } catch (err) {
                console.warn(`Failed resetting widget ${relationId} for ${moduleName}:`, err);
                notify(__t("Failed to reset widget."), 'danger');
                return false;
            }
        },

        /**
         * Resets all widget cache preferences across all modules and devices.
         *
         * @returns {Promise<boolean>} True if reset succeeded.
         */
        async resetAllWidgetCache() {
            const mgr = globalThis.AmmonlyWidgetManager;
            try {
                const rawReset = '/api/v1/engine/widget/cache/reset';
                const resetUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawReset) || rawReset;
                const res = await globalThis.AmmonlyApiClient.raw(resetUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': getCsrfToken(),
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin'
                });

                if (!res.ok) {
                    throw new Error(`HTTP ${res.status}`);
                }

                notify('Successfully invalidated all widget cache.', 'success');

                document.querySelectorAll('.grid-stack[data-module-name]').forEach((gridEl) => {
                    const mod = gridEl.dataset.moduleName;
                    if (mod) {
                        mgr?.loadGridWidgets(mod);
                    }
                });
                return true;
            } catch (err) {
                console.error('Failed resetting all widget cache:', err);
                notify('Failed to invalidate widget cache.', 'danger');
                return false;
            }
        }
    };

    globalThis.AmmonlyWidgetStorage = AmmonlyWidgetStorage;
})();
