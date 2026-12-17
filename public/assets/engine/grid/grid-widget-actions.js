/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-widget-actions.js
 * @description Event handlers, action buttons, modals, and viewport resize listeners for GridStack widgets.
 * @module EngineGrid/WidgetActions
 */

(function () {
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

    /**
     * Initializes global event handlers for widget interactions.
     */
    function initActionListeners() {
        // Global listener for widget tile refresh buttons
        document.addEventListener('click', async (event) => {
            const refreshBtn = event.target.closest('[data-widget-action="refresh"]');
            if (!refreshBtn) {
                return;
            }

            const relationId = Number.parseInt(refreshBtn.dataset.relationId || '0', 10);
            const gridCanvas = refreshBtn.closest('.ammonly-bento-grid, [data-bento-grid="1"], .grid-stack');
            const moduleAttr = refreshBtn.dataset.moduleName
                || gridCanvas?.dataset?.moduleName
                || (gridCanvas ? gridCanvas.id.replace('gridstack-', '') : '')
                || 'dashboard';

            if (relationId > 0 && moduleAttr) {
                event.preventDefault();
                const icon = refreshBtn.querySelector('i');
                if (icon) {
                    icon.classList.add('spin-icon');
                }
                refreshBtn.setAttribute('aria-busy', 'true');

                try {
                    await globalThis.AmmonlyWidgetManager?.refreshWidget(moduleAttr, relationId, true);
                    notify('Widget parameters updated successfully.', 'success');
                } catch (err) {
                    console.error('Failed refreshing widget:', err);
                    notify('Failed to refresh widget parameters.', 'danger');
                } finally {
                    if (icon) {
                        icon.classList.remove('spin-icon');
                    }
                    refreshBtn.removeAttribute('aria-busy');
                }
            }
        });

        // Global listener for reset widget cache buttons in user profile
        document.addEventListener('click', async (event) => {
            const resetBtn = event.target.closest('.btn-reset-widget-cache');
            if (!resetBtn) {
                return;
            }

            event.preventDefault();
            const icon = resetBtn.querySelector('i');
            if (icon) {
                icon.classList.add('spin-icon');
            }
            resetBtn.setAttribute('aria-busy', 'true');

            try {
                await globalThis.AmmonlyWidgetStorage?.resetAllWidgetCache();
            } finally {
                if (icon) {
                    icon.classList.remove('spin-icon');
                }
                resetBtn.removeAttribute('aria-busy');
            }
        });

        // Global listener for refresh grid widgets button in view settings dropdown
        document.addEventListener('click', async (event) => {
            const refreshBtn = event.target.closest('.btn-refresh-grid-widgets');
            if (!refreshBtn) {
                return;
            }

            event.preventDefault();
            const moduleName = refreshBtn.dataset.module;
            if (!moduleName) {
                return;
            }

            const icon = refreshBtn.querySelector('i');
            if (icon) {
                icon.classList.add('spin-icon');
            }
            refreshBtn.setAttribute('aria-busy', 'true');

            try {
                await globalThis.AmmonlyWidgetManager?.loadGridWidgets(moduleName);
                notify('Grid widgets refreshed successfully.', 'success');
            } catch (err) {
                console.error('Failed refreshing grid widgets:', err);
                notify('Failed to refresh grid widgets.', 'danger');
            } finally {
                if (icon) {
                    icon.classList.remove('spin-icon');
                }
                refreshBtn.removeAttribute('aria-busy');
            }
        });

        // Global listener when opening reset widgets confirmation modal
        document.addEventListener('click', (event) => {
            const openBtn = event.target.closest('.btn-open-reset-widgets-modal');
            if (!openBtn) {
                return;
            }

            const moduleName = openBtn.dataset.module || 'dashboard';
            const confirmBtn = document.getElementById('btn-confirm-reset-widgets');
            if (confirmBtn) {
                confirmBtn.dataset.module = moduleName;
            }
        });

        // Global listener for confirm reset widgets button inside modal
        document.addEventListener('click', async (event) => {
            const confirmBtn = event.target.closest('#btn-confirm-reset-widgets');
            if (!confirmBtn) {
                return;
            }

            event.preventDefault();
            const moduleName = confirmBtn.dataset.module || 'dashboard';
            const allDevicesCheck = document.getElementById('reset-widgets-all-devices');
            const allDevices = allDevicesCheck ? allDevicesCheck.checked : true;

            const icon = confirmBtn.querySelector('i');
            if (icon) {
                icon.classList.add('spin-icon');
            }
            confirmBtn.disabled = true;

            try {
                await globalThis.AmmonlyWidgetStorage?.resetLayout(moduleName, allDevices);

                const modalEl = document.getElementById('modal-reset-widgets');
                if (modalEl && globalThis.bootstrap?.Modal) {
                    const modalInst = globalThis.bootstrap.Modal.getInstance(modalEl)
                        || new globalThis.bootstrap.Modal(modalEl);
                    modalInst?.hide();
                }
            } catch (err) {
                console.error('Failed resetting widget layout:', err);
                notify('An error occurred while resetting widgets.', 'danger');
            } finally {
                if (icon) {
                    icon.classList.remove('spin-icon');
                }
                confirmBtn.disabled = false;
            }
        });

        // Auto-reload widgets on viewport breakpoint transitions
        let activeDeviceClass = globalThis.AmmonlyWidgetManager?.getDeviceClass() || 'desktop';
        let resizeDebounceTimer = null;
        globalThis.addEventListener('resize', () => {
            clearTimeout(resizeDebounceTimer);
            resizeDebounceTimer = setTimeout(() => {
                const currentClass = globalThis.AmmonlyWidgetManager?.getDeviceClass() || 'desktop';
                if (currentClass !== activeDeviceClass) {
                    activeDeviceClass = currentClass;
                    document.querySelectorAll(
                        '.ammonly-bento-grid[data-module-name], .grid-stack[data-module-name]'
                    ).forEach((gridEl) => {
                        const mod = gridEl.dataset.moduleName;
                        if (mod) {
                            globalThis.AmmonlyWidgetManager?.loadGridWidgets(mod);
                        }
                    });
                }
            }, 250);
        });

        globalThis.addEventListener('DOMContentLoaded', () => {
            if (globalThis.AmmonlyMapWidgetEngine
                && typeof globalThis.AmmonlyMapWidgetEngine.initAllMaps === 'function') {
                globalThis.AmmonlyMapWidgetEngine.initAllMaps(document);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initActionListeners);
    } else {
        initActionListeners();
    }
})();
