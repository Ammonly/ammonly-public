/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-bulk-edit.js
 * @description Bulk Edit modal form state and field toggling for DataGrid.
 * @module EngineGrid/BulkEdit
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function showToastNotification(type = "success", message = "", title = "") {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message, title);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message, title);
        }
    }

    function updateBulkEditScopeCount(modalEl, moduleName, selectedCount) {
        const countEl = document.getElementById(`bulk-edit-scope-count-${moduleName}`);
        if (!countEl) {
            return;
        }
        const bulkLimit = Number.parseInt(modalEl.dataset.bulkLimit || '100', 10);
        countEl.textContent = selectedCount > bulkLimit
            ? `${bulkLimit} (${__t("limit, of")} ${selectedCount})`
            : String(selectedCount);
    }

    function resetBulkInputControl(input) {
        input.disabled = true;
        if (input.type === 'checkbox') {
            input.checked = false;
        } else if (input.tagName === 'SELECT') {
            input.selectedIndex = 0;
            input.value = '';
        } else {
            input.value = '';
        }
    }

    function resetBulkEditFormState(form) {
        if (!form) {
            return;
        }
        if (typeof form.reset === 'function') {
            form.reset();
        }
        form.querySelectorAll('.engine-bulk-field-checkbox').forEach((cb) => {
            cb.checked = false;
            const row = cb.closest('.engine-bulk-field-row, .engine-descriptive-field-card');
            if (row) {
                row.classList.remove('engine-bulk-field-active');
                row.querySelectorAll('.engine-bulk-input').forEach(resetBulkInputControl);
            }
        });
        form.querySelectorAll('.form-check-label.engine-field-value-text').forEach((lbl) => {
            lbl.textContent = 'Inactive';
        });
    }

    function syncBulkModalTabsMode(modalEl) {
        if (typeof globalThis.AmmonlyRecordTabs?.initSectionTabsModeToggle === 'function') {
            globalThis.AmmonlyRecordTabs.initSectionTabsModeToggle();
            return;
        }
        const savedMode = globalThis.localStorage?.getItem('ammonly_section_tabs_mode') || 'icons_only';
        const isIcons = savedMode === 'icons_only';
        modalEl.querySelectorAll('.engine-section-tabs-wrapper').forEach((w) => {
            w.classList.toggle('engine-section-tabs--icons-only', isIcons);
        });
    }

    async function ensureBulkEditFormLoaded(modalEl, moduleName) {
        if (document.getElementById(`form-bulk-edit-${moduleName}`)) {
            return true;
        }
        const modalUrl = modalEl.dataset?.bulkModalUrl;
        if (!modalUrl || !globalThis.htmx?.ajax) {
            return Boolean(document.getElementById(`form-bulk-edit-${moduleName}`));
        }
        await globalThis.htmx.ajax('GET', modalUrl, {
            target: `#bulk-edit-modal-body-${moduleName}`,
            swap: 'innerHTML',
        });
        return Boolean(document.getElementById(`form-bulk-edit-${moduleName}`));
    }

    async function openBulkEditModal(moduleName) {
        const modalEl = document.getElementById(`modal-bulk-edit-${moduleName}`);
        if (!modalEl) {
            return;
        }

        const selectedIds = await (globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName) || []);
        if (selectedIds.length === 0) {
            showToastNotification(
                'warning',
                'Please select at least one record to edit.',
                'No selection'
            );
            return;
        }

        updateBulkEditScopeCount(modalEl, moduleName, selectedIds.length);
        globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl)?.show();
        await ensureBulkEditFormLoaded(modalEl, moduleName);
        resetBulkEditFormState(document.getElementById(`form-bulk-edit-${moduleName}`));
        syncBulkModalTabsMode(modalEl);
    }


    function handleBulkFieldToggle(checkbox) {
        const row = checkbox.closest('.engine-bulk-field-row, .engine-descriptive-field-card');
        if (!row) {
            return;
        }

        const isChecked = checkbox.checked;
        row.classList.toggle('engine-bulk-field-active', isChecked);

        const inputs = row.querySelectorAll('.engine-bulk-input');
        inputs.forEach((input) => {
            input.disabled = !isChecked;
        });

        if (isChecked && inputs.length > 0) {
            const firstInput = inputs[0];
            if (typeof firstInput.focus === 'function') {
                firstInput.focus();
            }
        }
    }

    function handleBooleanSwitchChange(switchInput) {
        const fieldKey = switchInput.dataset.fieldKey;
        const label = document.getElementById(`bulk-label-${fieldKey}`);
        if (label) {
            label.textContent = switchInput.checked ? 'Active' : 'Inactive';
        }
    }

    function handleBulkFormSubmit(form) {
        const moduleName = form.dataset.module;
        if (!moduleName) {
            return;
        }

        const checkedBoxes = form.querySelectorAll('.engine-bulk-field-checkbox:checked');
        if (checkedBoxes.length === 0) {
            showToastNotification(
                'warning',
                'Please select at least one field for bulk modification.',
                'Selection required'
            );
            return;
        }

        const updates = {};
        checkedBoxes.forEach((cb) => {
            const fieldKey = cb.dataset.fieldKey;
            if (!fieldKey) {
                return;
            }

            const row = cb.closest('.engine-bulk-field-row, .engine-descriptive-field-card');
            if (!row) {
                return;
            }

            const input = row.querySelector(`.engine-bulk-input[data-field-key="${fieldKey}"]`)
                || row.querySelector(`.engine-bulk-input[name="${fieldKey}"]`)
                || row.querySelector('.engine-bulk-input');

            if (!input) {
                return;
            }

            if (input.type === 'checkbox') {
                updates[fieldKey] = input.checked ? '1' : '0';
            } else {
                updates[fieldKey] = input.value;
            }
        });

        globalThis.AmmonlyGridBulkActions?.submitBulkAction(moduleName, 'bulk_edit', updates);
    }


    globalThis.AmmonlyGridBulkEdit = {
        openBulkEditModal,
        handleBulkFieldToggle,
        handleBooleanSwitchChange,
        handleBulkFormSubmit,
    };
})();
