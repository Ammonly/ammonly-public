/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-bulk-actions.js
 * @description Mass Action executor and Bulk Edit modal controller for DateGrid.
 * @module EngineGrid/BulkActions
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Displays a toast notification using global toast service.
     *
     * @param {'success'|'danger'|'info'|'warning'} type Visual style.
     * @param {string} message Toast body text.
     * @param {string} title Optional title text.
     * @returns {void}
     */
    function showToastNotification(type = 'success', message = '', title = '') {
        if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(type, message, title);
        }
    }

    async function openBulkEditModal(moduleName) {
        if (globalThis.AmmonlyGridBulkEdit) {
            return globalThis.AmmonlyGridBulkEdit.openBulkEditModal(moduleName);
        }
    }
    async function openBulkConfirmModal(moduleName, actionTypee) {
        const selectedIds = (await globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName)) || [];
        if (selectedIds.length === 0) {
            showToastNotification('warning', 'Please select records for this action.', 'No selection');
            return;
        }

        const modalEl = document.getElementById(`modal-bulk-confirm-${moduleName}`);
        if (!modalEl) {
            submitBulkAction(moduleName, actionTypee);
            return;
        }

        const configMap = {
            bulk_archive: {
                title: 'Archive records',
                text: 'Are you sure you want to move selected records to archive?',
                btnText: 'Archive',
                btnClass: 'btn-warning',
                statusClass: 'bg-warning',
                iconClass: 'bi-archive-fill text-warning',
            },
            bulk_restore: {
                title: 'Restore records',
                text: 'Are you sure you want to restore selected records to active?',
                btnText: 'Restore',
                btnClass: 'btn-success',
                statusClass: 'bg-success',
                iconClass: 'bi-arrow-counterclockwise text-success',
            },
            bulk_delete: {
                title: 'Move to trash',
                text: 'Are you sure you want to move selected records to trash?',
                btnText: 'Move to trash',
                btnClass: 'btn-danger',
                statusClass: 'bg-danger',
                iconClass: 'bi-trash3-fill text-danger',
            },
        };

        const config = configMap[actionTypee] || {
            title: 'Confirm operation',
            text: 'Are you sure you want to perform this action for selected records?',
            btnText: 'Confirm',
            btnClass: 'btn-primary',
            statusClass: 'bg-primary',
            iconClass: 'bi-question-circle-fill text-primary',
        };

        const titleEl = document.getElementById(`bulk-confirm-title-${moduleName}`);
        const textEl = document.getElementById(`bulk-confirm-text-${moduleName}`);
        const countEl = document.getElementById(`bulk-confirm-count-${moduleName}`);
        const iconEl = document.getElementById(`bulk-confirm-icon-${moduleName}`);
        const statusEl = document.getElementById(`bulk-confirm-status-${moduleName}`);
        const submitBtn = document.getElementById(`btn-bulk-confirm-submit-${moduleName}`);

        if (titleEl) {
            titleEl.textContent = config.title;
        }
        if (textEl) {
            textEl.textContent = config.text;
        }
        if (countEl) {
            countEl.textContent = String(selectedIds.length);
        }
        if (iconEl) {
            iconEl.className = `bi ${config.iconClass} fs-1 mb-2 d-inline-block`;
        }
        if (statusEl) {
            statusEl.className = `modal-status ${config.statusClass}`;
        }
        if (submitBtn) {
            submitBtn.textContent = config.btnText;
            submitBtn.className = `btn ${config.btnClass} w-100 btn-submit-bulk-confirm`;
            submitBtn.dataset.action = actionTypee;
            submitBtn.dataset.module = moduleName;
        }

        const modal = globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl);
        if (modal) {
            modal.show();
        }
    }

    async function submitBulkAction(moduleName, actionTypee, updates = {}) {
        const selectedIds = (await globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName)) || [];
        if (selectedIds.length === 0) {
            showToastNotification('warning', __t('Please select records for this action.'), __t('No selection'));
            return;
        }

        try {
            const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/bulk-action`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: 'POST',
                body: {
                    action: actionTypee,
                    record_ids: selectedIds,
                    updates: updates,
                },
            });

            const json = await resp.json();
            if (!resp.ok || !json.success) {
                throw new Error(globalThis.AmmonlyApiClient.extractError(json, `HTTP ${resp.status}`));
            }

            // 1. Immediately close the bulk edit modal if open
            const modalEditEl = document.getElementById(`modal-bulk-edit-${moduleName}`);
            if (modalEditEl) {
                const modal = globalThis.bootstrap?.Modal?.getInstance(modalEditEl);
                if (modal) {
                    modal.hide();
                }
            }

            // 2. Clear grid selection
            globalThis.AmmonlyGridSelection?.clearSelection(moduleName);

            // 3. Show clean Bootstrap toast at bottom right
            const affected = json.data?.affected_records
                ?? json.data?.updated_records
                ?? json.data?.total_records
                ?? selectedIds.length;
            const toastMsg = json.data?.message
                || `${__t("Successfully updated")} ${affected} ${__t("records.")}`;

            showToastNotification('success', toastMsg, __t("Success"));

            // 4. Refresh grid
            const refreshBtn = document.getElementById(`btn-refresh-grid-${moduleName}`);
            if (refreshBtn) {
                setTimeout(() => refreshBtn.click(), 350);
            }

        } catch (error) {
            console.error('Bulk action error:', error);
            const errMsg = error instanceof Error ? error.message : String(error);
            showToastNotification('danger', `Error: ${errMsg}`, 'Bulk action error');
        }
    }

    async function openBulkMergeFromGrid(moduleName) {
        const selectedIds = (await globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName)) || [];
        if (selectedIds.length < 2) {
            showToastNotification('warning', 'Select at least 2 records to merge.', 'Merge Records');
            return;
        }
        await globalThis.AmmonlyBulkMerge?.openMergeModal(moduleName, selectedIds);
    }

    function handleActionSelection(moduleName, actionTypee) {
        if (!actionTypee) {
            return;
        }

        if (actionTypee === 'bulk_edit') {
            openBulkEditModal(moduleName);
        } else if (actionTypee === 'create_purchase_order') {
            globalThis.AmmonlyCatalogReorderModal?.openFromGrid(moduleName);
        } else if (actionTypee === 'bulk_merge' || actionTypee === 'merge_records') {
            openBulkMergeFromGrid(moduleName)?.catch?.((err) => globalThis.AmmonlyDebug?.(err));
        } else if (actionTypee === 'bulk_archive' || actionTypee === 'bulk_restore' || actionTypee === 'bulk_delete') {
            openBulkConfirmModal(moduleName, actionTypee);
        }
    }

    function closeAllBulkDropdowns() {
        document.querySelectorAll('.engine-bulk-dropdown-menu.show').forEach((menu) => {
            menu.classList.remove('show');
            const btn = menu.previousElementSibling;
            if (btn) {
                btn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    function handleBulkFieldToggle(checkbox) {
        globalThis.AmmonlyGridBulkEdit?.handleBulkFieldToggle(checkbox);
    }

    function handleBooleanSwitchChange(switchInput) {
        globalThis.AmmonlyGridBulkEdit?.handleBooleanSwitchChange(switchInput);
    }

    function handleBulkFormSubmit(form) {
        return globalThis.AmmonlyGridBulkEdit?.handleBulkFormSubmit(form);
    }
    function handleDropdownToggleClick(e, target) {
        const btnToggle = target?.closest('.engine-bulk-action-btn');
        if (!btnToggle) {
            return false;
        }
        e.preventDefault();
        e.stopPropagation();
        const dropdownMenu = btnToggle.nextElementSibling;
        if (dropdownMenu?.classList.contains('engine-bulk-dropdown-menu')) {
            const isOpen = dropdownMenu.classList.contains('show');
            closeAllBulkDropdowns();
            if (!isOpen) {
                dropdownMenu.classList.add('show');
                btnToggle.setAttribute('aria-expanded', 'true');
            }
        }
        return true;
    }

    function handleActionItemClick(e, target) {
        const btnActionItem = target?.closest('.btn-bulk-action-item, .btn-trigger-bulk-action');
        if (!btnActionItem) {
            return false;
        }
        e.preventDefault();
        closeAllBulkDropdowns();
        const actionTypee = btnActionItem.dataset.action;
        const moduleName = btnActionItem.dataset.module
            || btnActionItem.closest('[data-module]')?.dataset.module;
        if (actionTypee && moduleName) {
            handleActionSelection(moduleName, actionTypee);
        }
        return true;
    }

    function handleConfirmSubmitClick(e, target) {
        const btnConfirmSubmit = target?.closest('.btn-submit-bulk-confirm');
        if (!btnConfirmSubmit) {
            return false;
        }
        e.preventDefault();
        const actionTypee = btnConfirmSubmit.dataset.action;
        const moduleName = btnConfirmSubmit.dataset.module;
        const modalEl = document.getElementById(`modal-bulk-confirm-${moduleName}`);
        if (modalEl) {
            const modal = globalThis.bootstrap?.Modal?.getInstance(modalEl);
            modal?.hide();
        }
        if (actionTypee && moduleName) {
            submitBulkAction(moduleName, actionTypee);
        }
        return true;
    }

    function handleSubmitEditClick(e, target) {
        const btnSubmitEdit = target?.closest('.btn-submit-bulk-edit');
        if (!btnSubmitEdit) {
            return false;
        }
        e.preventDefault();
        const form = btnSubmitEdit.form
            || btnSubmitEdit.closest('.engine-bulk-edit-modal')?.querySelector('form')
            || document.querySelector(`form#${btnSubmitEdit.getAttribute('form')}`);
        if (form) {
            handleBulkFormSubmit(form);
        }
        return true;
    }

    function handleInactiveRowClick(target) {
        const modalOpen = target?.closest('.engine-bulk-edit-modal');
        if (!modalOpen) {
            return;
        }
        const inactiveRow = target.closest('.engine-bulk-field-row:not(.engine-bulk-field-disabled)');
        if (inactiveRow && !inactiveRow.classList.contains('engine-bulk-field-active')
            && !target.closest('.engine-bulk-field-checkbox')) {
            const cb = inactiveRow.querySelector('.engine-bulk-field-checkbox');
            if (cb && !cb.disabled) {
                cb.checked = true;
                handleBulkFieldToggle(cb);
            }
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.('keydown', handler);
    }

    function initListeners() {
        document.addEventListener('click', (e) => {
            const target = e.target;
            if (handleDropdownToggleClick(e, target)) {
                return;
            }
            if (handleActionItemClick(e, target)) {
                return;
            }
            if (target.closest('.engine-bulk-dropdown-menu button')) {
                closeAllBulkDropdowns();
            }
            if (handleConfirmSubmitClick(e, target)) {
                return;
            }
            if (!target.closest('.engine-bulk-dropdown')) {
                closeAllBulkDropdowns();
            }
            if (handleSubmitEditClick(e, target)) {
                return;
            }
            handleInactiveRowClick(target);
        });

        // Checkbox change listener for per-field enabling/disabling
        document.addEventListener('change', (e) => {
            const cb = e.target ? e.target.closest('.engine-bulk-field-checkbox') : null;
            if (cb) {
                handleBulkFieldToggle(cb);
                return;
            }

            const sw = e.target ? e.target.closest('.engine-bulk-input[type="checkbox"]') : null;
            if (sw) {
                handleBooleanSwitchChange(sw);
            }
        });

        // Form submit listener
        document.addEventListener('submit', (e) => {
            const form = e.target ? e.target.closest('.engine-bulk-edit-modal form') : null;
            if (form) {
                e.preventDefault();
                handleBulkFormSubmit(form);
            }
        });

        // Close dropdown on Escape key
        registerScopedKeydown('grid_bulk_actions', (e) => {
            if (e.key === 'Escape') {
                closeAllBulkDropdowns();
            }
        });
    }

    initListeners();

    globalThis.AmmonlyGridBulkActions = {
        openBulkEditModal,
        openBulkConfirmModal,
        submitBulkAction,
        handleActionSelection,
        closeAllBulkDropdowns,
        showToastNotification,
    };
})();
