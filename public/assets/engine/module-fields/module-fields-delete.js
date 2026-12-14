/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-fields-delete.js
 * @description Delete field confirmation modal logic for Module Fields.
 * @module EngineModuleFields/Delete
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const notifyToast = (type, msg) => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    let currentDeletingFieldId = null;

    function bindDeleteModal(moduleId, getCsrfTokenFn, onDeleteSuccess) {
        const confirmBtn = document.getElementById('btn-confirm-delete-field');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', () => {
                handleConfirmDelete(moduleId, getCsrfTokenFn, onDeleteSuccess);
            });
        }
    }

    function openDeleteModal(fieldId, fieldLabel) {
        currentDeletingFieldId = fieldId;
        const nameText = document.getElementById('del-field-name-text');
        if (nameText) {
            nameText.textContent = `"${fieldLabel}" (ID: ${fieldId})`;
        }

        const modalEl = document.getElementById('modal-module-field-delete');
        if (modalEl && globalThis.bootstrap?.Modal) {
            const modal = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
            modal.show();
        }
    }

    async function handleConfirmDelete(moduleId, getCsrfTokenFn, onDeleteSuccess) {
        if (!currentDeletingFieldId) {
            return;
        }

        const modalEl = document.getElementById('modal-module-field-delete');
        const confirmBtn = document.getElementById('btn-confirm-delete-field');

        if (confirmBtn) {
            confirmBtn.disabled = true;
        }

        try {
            const csrfToken = getCsrfTokenFn ? getCsrfTokenFn() : '';
            const headers = {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            };
            if (csrfToken) {
                headers['X-CSRF-Token'] = csrfToken;
            }

            const response = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_modules/${moduleId}/fields/${currentDeletingFieldId}`, {
                method: 'DELETE',
                headers: headers
            });

            const json = await response.json();
            if (json.success) {
                const deletedId = currentDeletingFieldId;
                if (modalEl && globalThis.bootstrap?.Modal) {
                    const modal = globalThis.bootstrap.Modal.getInstance(modalEl);
                    modal?.hide();
                }
                if (typeof onDeleteSuccess === 'function') {
                    onDeleteSuccess(deletedId);
                }
            } else {
                notifyToast('danger', json.error || __t("Failed to delete field."));
            }
        } catch (err) {
            console.error('Delete field error:', err);
            notifyToast('danger', __t("An error occurred while deleting the field."));
        } finally {
            if (confirmBtn) {
                confirmBtn.disabled = false;
            }
            currentDeletingFieldId = null;
        }
    }


    globalThis.AmmonlyModuleFieldsDelete = {
        bindDeleteModal,
        openDeleteModal,
        handleConfirmDelete,
    };
})();
