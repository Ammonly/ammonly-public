/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file picklist-modal.js
 * @description Picklist Modals: Value form create/edit and Delete confirmation.
 * @module EnginePicklist/Modal
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);
    let currentEditingId = null;
    let currentDeletingId = null;
    let initialLockState = { locks_record_edit: 0, is_lock_irreversible: 0 };

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function clearAndAppend(el, nodes) {
        if (!el) return;
        if (typeof el.replaceChildren === 'function') { el.replaceChildren(...nodes); return; }
        el.textContent = '';
        if (Array.isArray(el.children)) el.children.length = 0;
        for (const n of nodes) { if (typeof el.appendChild === 'function') el.appendChild(n); }
    }

    function setButtonIconLabel(btn, iconOrSpinClass, labelText) {
        if (!btn) return;
        const iconEl = document.createElement(iconOrSpinClass.includes('spinner-border') ? 'span' : 'i');
        iconEl.className = `${iconOrSpinClass} me-1`;
        const textNode = typeof document.createTextNode === 'function'
            ? document.createTextNode(` ${labelText}`)
            : Object.assign(document.createElement('span'), { textContent: ` ${labelText}` });
        clearAndAppend(btn, [iconEl, textNode]);
    }

    const setFieldValue = (id, v) => { const el = byId(id); if (el) el.value = v ?? ''; };
    const setCheckbox = (id, checked) => { const el = byId(id); if (el) el.checked = Boolean(checked); };
    const isTruthyFlag = (v) => Number(v) === 1 || v === true;

    function showModalAlert(message) {
        const alertBox = byId('val-modal-alert');
        if (!alertBox) return;
        alertBox.textContent = message;
        alertBox.classList.toggle('d-none', message === '');
    }

    function slugify(text) {
        return text ? text.toLowerCase().trim().split(/[^a-z0-9]+/i).filter(Boolean).join('_') : '';
    }

    function handleLabelInput(e) {
        const valInput = byId('val-modal-value');
        if (currentEditingId === null && valInput && valInput.dataset.manual !== 'true') {
            valInput.value = slugify(e.target.value);
        }
        updateLivePreview();
    }

    function updateLivePreview() {
        const preview = byId('val-modal-preview-badge');
        if (!preview) return;

        const label = byId('val-modal-label')?.value || 'Preview values';
        const color = byId('val-modal-color')?.value || '';
        const icon = byId('val-modal-icon')?.value || '';
        const isDef = byId('val-modal-default')?.checked;
        const badgeClass = color && globalThis.AmmonlyPicklistIconPicker
            ? globalThis.AmmonlyPicklistIconPicker.getBadgeClass(color)
            : 'bg-body-secondary text-body';

        preview.className = `badge ${badgeClass} border fs-5 px-3 py-2 d-inline-flex align-items-center gap-2`;
        const nodes = [];
        if (icon) {
            const iconEl = document.createElement('i');
            iconEl.className = String(icon);
            nodes.push(iconEl);
        }
        const labelSpan = document.createElement('span');
        labelSpan.textContent = String(label);
        nodes.push(labelSpan);
        if (isDef) {
            const starEl = document.createElement('i');
            starEl.className = 'bi bi-star-fill text-warning ms-1';
            starEl.title = 'Default';
            nodes.push(starEl);
        }
        clearAndAppend(preview, nodes);
    }

    function openValueModal(id, valuesCache) {
        currentEditingId = id;
        const modalEl = byId('modal-picklist-val-form');
        showModalAlert('');
        const item = id === null ? null : (valuesCache || []).find((v) => v.id === id) || null;
        if (id !== null && !item) return;
        populateValueForm(item);
        updateLivePreview();
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function populateValueForm(item) {
        const src = item || {};
        const isNew = item === null;
        const modalTitle = byId('modal-val-title');
        if (modalTitle) {
            modalTitle.textContent = isNew ? __t("Add new picklist value") : `${__t("Edit value:")} ${src.label}`;
        }
        setFieldValue('val-modal-label', src.label || '');
        setFieldValue('val-modal-short-code', src.short_code || '');
        setFieldValue('val-modal-value', src.value || '');
        const valInput = byId('val-modal-value');
        if (valInput) valInput.dataset.manual = isNew ? 'false' : 'true';

        setCheckbox('val-modal-default', !isNew && src.is_default);
        setCheckbox('val-modal-active', isNew ? true : src.is_active);
        setCheckbox('val-modal-editable', isNew || src.is_editable === undefined ? true : src.is_editable);
        populateStageAndLockFields(src);
        syncIconPickerSelection(src);
    }

    function syncIconPickerSelection(src) {
        const picker = globalThis.AmmonlyPicklistIconPicker;
        if (!picker) return;
        picker.selectColor(src.color || '', updateLivePreview);
        picker.selectIcon(src.icon_class || '', updateLivePreview);
    }

    function parseLockExemptList(item) {
        if (Array.isArray(item.lock_exempt_fields)) return item.lock_exempt_fields;
        const raw = typeof item.lock_exempt_fields_json === 'string' ? item.lock_exempt_fields_json.trim() : '';
        if (raw === '') return [];
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }

    function populateStageAndLockFields(item) {
        setFieldValue('val-modal-stage-category', item.stage_category || 'open');
        setFieldValue('val-modal-default-probability', item.default_probability ?? '');
        setFieldValue('val-modal-sla-max-hours', item.sla_max_hours ?? '');
        setFieldValue('val-modal-requires-reason-picklist-id', item.requires_reason_picklist_id ?? '');
        setFieldValue('val-modal-stage-hint', item.stage_hint || '');

        const irrev = isTruthyFlag(item.is_lock_irreversible) ? 1 : 0;
        const locks = (irrev === 1 || isTruthyFlag(item.locks_record_edit)) ? 1 : 0;
        initialLockState = { locks_record_edit: locks, is_lock_irreversible: irrev };
        setCheckbox('val-modal-locks-record-edit', locks === 1);
        setCheckbox('val-modal-lock-irreversible', irrev === 1);
        setCheckbox('val-modal-confirm-lock-change', false);

        setFieldValue('val-modal-required-transition-action', item.required_transition_action || '');
        setFieldValue('val-modal-unlock-action', item.unlock_action || '');
        setFieldValue('val-modal-lock-exempt-fields', parseLockExemptList(item).join(', '));
        syncLockConfirmationUi();
    }

    const readTrimmed = (id) => byId(id)?.value.trim() || '';
    const readFlag = (id) => (byId(id)?.checked ? 1 : 0);
    const readNullableInt = (id) => {
        const raw = readTrimmed(id);
        return raw !== '' ? Number.parseInt(raw, 10) : null;
    };

    function resolveLockDescriptionKey(locks, irrev) {
        if (irrev === 1) return 'picklist_lock_irrev_desc';
        if (locks === 1) return 'picklist_lock_edit_desc';
        return 'picklist_lock_remove_desc';
    }

    function isLockPolicyConfirmationRequired() {
        if (globalThis.AmmonlyPicklistStageMetadata?.isLockPolicyConfirmationRequired) {
            return globalThis.AmmonlyPicklistStageMetadata.isLockPolicyConfirmationRequired();
        }
        const irrev = readFlag('val-modal-lock-irreversible');
        const locks = irrev === 1 ? 1 : readFlag('val-modal-locks-record-edit');
        return currentEditingId === null
            ? (locks === 1 || irrev === 1)
            : (locks !== initialLockState.locks_record_edit || irrev !== initialLockState.is_lock_irreversible);
    }

    function syncLockConfirmationUi() {
        if (globalThis.AmmonlyPicklistStageMetadata?.syncLockConfirmationUi) {
            globalThis.AmmonlyPicklistStageMetadata.syncLockConfirmationUi();
            return;
        }
        const box = byId('val-modal-lock-confirm-box');
        const desc = byId('val-modal-lock-confirm-desc');
        if (!box) return;
        const required = isLockPolicyConfirmationRequired();
        box.classList.toggle('d-none', !required);
        if (!required || !desc) return;
        const irrev = readFlag('val-modal-lock-irreversible');
        const locks = irrev === 1 ? 1 : readFlag('val-modal-locks-record-edit');
        desc.textContent = __t(resolveLockDescriptionKey(locks, irrev));
    }

    function validateLockConfirmationBeforeSave() {
        if (globalThis.AmmonlyPicklistStageMetadata?.validateLockConfirmationBeforeSave) {
            return globalThis.AmmonlyPicklistStageMetadata.validateLockConfirmationBeforeSave();
        }
        if (!isLockPolicyConfirmationRequired() || byId('val-modal-confirm-lock-change')?.checked) return true;
        syncLockConfirmationUi();
        showModalAlert(__t('picklist_lock_confirm_required'));
        return false;
    }

    function buildValuePayload(label) {
        const rawExempt = readTrimmed('val-modal-lock-exempt-fields');
        const exemptFields = rawExempt !== ''
            ? rawExempt.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)
            : [];
        const irrev = readFlag('val-modal-lock-irreversible');

        return {
            label,
            value: readTrimmed('val-modal-value'),
            short_code: readTrimmed('val-modal-short-code') || null,
            color: readTrimmed('val-modal-color') || null,
            icon_class: readTrimmed('val-modal-icon') || null,
            is_default: readFlag('val-modal-default'),
            is_active: readFlag('val-modal-active'),
            is_editable: readFlag('val-modal-editable'),
            stage_category: readTrimmed('val-modal-stage-category') || 'open',
            default_probability: readNullableInt('val-modal-default-probability'),
            sla_max_hours: readNullableInt('val-modal-sla-max-hours'),
            requires_reason_picklist_id: readNullableInt('val-modal-requires-reason-picklist-id'),
            stage_hint: readTrimmed('val-modal-stage-hint') || null,
            locks_record_edit: irrev === 1 ? 1 : readFlag('val-modal-locks-record-edit'),
            is_lock_irreversible: irrev,
            required_transition_action: readTrimmed('val-modal-required-transition-action') || null,
            unlock_action: readTrimmed('val-modal-unlock-action') || null,
            lock_exempt_fields: exemptFields,
            confirm_lock_policy_change: readFlag('val-modal-confirm-lock-change'),
        };
    }

    function hideModalById(id) {
        const modalEl = byId(id);
        if (modalEl && globalThis.bootstrap) globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
    }

    function toggleSaveButtonState(btnSave, isSaving) {
        if (!btnSave) return;
        btnSave.disabled = isSaving;
        const icon = isSaving ? 'spinner-border spinner-border-sm' : 'bi bi-check-lg';
        setButtonIconLabel(btnSave, icon, __t(isSaving ? "Saving..." : "Save"));
    }

    async function handleSaveValue(picklistId, csrfToken, onSuccess) {
        const label = readTrimmed('val-modal-label');
        if (!label) {
            showModalAlert(__t("The Label field is required."));
            return;
        }
        if (!validateLockConfirmationBeforeSave()) return;

        const isCreate = currentEditingId === null;
        const suffix = isCreate ? '' : `/${currentEditingId}`;
        const btnSave = byId('btn-save-picklist-val');
        toggleSaveButtonState(btnSave, true);
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_picklists/${picklistId}/values${suffix}`,
                {
                    method: isCreate ? 'POST' : 'PUT',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify(buildValuePayload(label)),
                }
            );
            const result = await resp.json();
            if (!result.success) {
                showModalAlert(result.error || __t("An error occurred while saving."));
                return;
            }
            hideModalById('modal-picklist-val-form');
            await onSuccess?.();
        } catch (err) {
            console.error('Failed to save picklist value:', err);
            showModalAlert(__t("Server communication error."));
        } finally {
            toggleSaveButtonState(btnSave, false);
        }
    }

    function openDeleteModal(id, valuesCache) {
        currentDeletingId = id;
        const item = (valuesCache || []).find((v) => v.id === id);
        if (!item) return;

        const modalEl = byId('modal-picklist-val-delete');
        const labelDisplay = byId('del-modal-val-label');
        const selectReassign = byId('del-modal-reassign-select');
        const reassignBlock = byId('del-modal-reassign-block');
        if (labelDisplay) labelDisplay.textContent = `${item.label} (${item.value})`;

        const otherValues = (valuesCache || []).filter((v) => v.id !== id && v.is_active);
        if (selectReassign) {
            const defaultOpt = document.createElement('option');
            defaultOpt.value = '';
            defaultOpt.textContent = `-- ${__t("Do not reassign (keep existing relations)")} --`;
            const opts = [defaultOpt, ...otherValues.map((other) => {
                const opt = document.createElement('option');
                opt.value = other.id;
                opt.textContent = `${other.label} (${other.value})`;
                return opt;
            })];
            clearAndAppend(selectReassign, opts);
        }
        if (reassignBlock) reassignBlock.classList.toggle('d-none', otherValues.length === 0);
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    async function handleConfirmDelete(picklistId, csrfToken, onSuccess) {
        if (!currentDeletingId) return;
        const selectReassign = byId('del-modal-reassign-select');
        const reassignId = selectReassign?.value ? Number.parseInt(selectReassign.value, 10) : null;
        const btnDelete = byId('btn-confirm-delete-picklist-val');
        if (btnDelete) {
            btnDelete.disabled = true;
            setButtonIconLabel(btnDelete, 'spinner-border spinner-border-sm', __t("Deleting..."));
        }
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/htmx/engine/system_picklists/${picklistId}/values/${currentDeletingId}`,
                {
                    method: 'DELETE',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ reassign_to_value_id: reassignId }),
                }
            );
            const result = await resp.json();
            if (result.success) {
                hideModalById('modal-picklist-val-delete');
                if (result.queued) {
                    showToastNotification(
                        __t('Task queued'),
                        result.message || __t('The task to delete and reassign values has been queued in background.'),
                        true
                    );
                }
                if (typeof onSuccess === 'function') await onSuccess();
            } else {
                showToastNotification(
                    __t('Error'),
                    result.error || __t("An error occurred while deleting the item."),
                    false
                );
            }
        } catch (err) {
            console.error('Failed to delete picklist item:', err);
            showToastNotification(__t('Error'), __t("Server communication error while deleting."), false);
        } finally {
            if (btnDelete) {
                btnDelete.disabled = false;
                setButtonIconLabel(btnDelete, 'bi bi-trash', __t("Reassign and delete"));
            }
        }
    }

    function showToastNotification(title, message, isSuccess = true) {
        const type = isSuccess ? 'success' : 'danger';
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message, title);
        } else if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(type, message, title);
        }
    }

    function getBadgeClass(color) {
        return globalThis.AmmonlyPicklistIconPicker?.getBadgeClass
            ? globalThis.AmmonlyPicklistIconPicker.getBadgeClass(color)
            : 'bg-secondary-lt';
    }

    globalThis.AmmonlyPicklistModal = {
        handleLabelInput, slugify, updateLivePreview, openValueModal, handleSaveValue,
        openDeleteModal, handleConfirmDelete, showToastNotification, escapeHtml, getBadgeClass,
        isLockPolicyConfirmationRequired, syncLockConfirmationUi, validateLockConfirmationBeforeSave,
    };
})();
