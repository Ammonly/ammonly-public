/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file picklist-modal.js
 * @description Picklist Modals: Value form create/edit and Delete confirmation.
 * @module EnginePicklist/Modal
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let currentEditingId = null;
    let currentDeletingId = null;

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function slugify(text) {
        return text ? text.toLowerCase().trim().split(/[^a-z0-9]+/i).filter(Boolean).join('_') : '';
    }

    function handleLabelInput(e) {
        const valInput = document.getElementById('val-modal-value');
        if (currentEditingId === null && valInput && valInput.dataset.manual !== 'true') {
            valInput.value = slugify(e.target.value);
        }
        updateLivePreview();
    }

    function updateLivePreview() {
        const preview = document.getElementById('val-modal-preview-badge');
        if (!preview) return;

        const label = document.getElementById('val-modal-label')?.value || 'Preview values';
        const color = document.getElementById('val-modal-color')?.value || '';
        const icon = document.getElementById('val-modal-icon')?.value || '';
        const isDef = document.getElementById('val-modal-default')?.checked;

        const badgeClass = color && globalThis.AmmonlyPicklistIconPicker
            ? globalThis.AmmonlyPicklistIconPicker.getBadgeClass(color)
            : 'bg-body-secondary text-body';

        preview.className = `badge ${badgeClass} border fs-5 px-3 py-2 d-inline-flex align-items-center gap-2`;

        let html = '';
        if (icon) {
            html += `<i class="${escapeHtml(icon)}"></i>`;
        }
        html += `<span>${escapeHtml(label)}</span>`;
        if (isDef) {
            html += `<i class="bi bi-star-fill text-warning ms-1" title="Default"></i>`;
        }

        preview.innerHTML = html;
    }

    function openValueModal(id, valuesCache) {
        currentEditingId = id;
        const modalEl = document.getElementById('modal-picklist-val-form');
        const alertBox = document.getElementById('val-modal-alert');

        if (alertBox) {
            alertBox.classList.add('d-none');
            alertBox.textContent = '';
        }

        if (id === null) {
            populateNewValueForm();
        } else {
            const item = (valuesCache || []).find(v => v.id === id);
            if (!item) return;
            populateEditValueForm(item);
        }

        updateLivePreview();

        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function populateNewValueForm() {
        const modalTitle = document.getElementById('modal-val-title');
        const labelInput = document.getElementById('val-modal-label');
        const valInput = document.getElementById('val-modal-value');
        const shortCodeInput = document.getElementById('val-modal-short-code');
        const defInput = document.getElementById('val-modal-default');
        const actInput = document.getElementById('val-modal-active');
        const editInput = document.getElementById('val-modal-editable');

        if (modalTitle) modalTitle.textContent = __t("Add new picklist value");
        if (labelInput) labelInput.value = '';
        if (shortCodeInput) shortCodeInput.value = '';
        if (valInput) {
            valInput.value = '';
            valInput.dataset.manual = 'false';
        }
        if (defInput) defInput.checked = false;
        if (actInput) actInput.checked = true;
        if (editInput) editInput.checked = true;
        populateStageAndLockFields({});

        if (globalThis.AmmonlyPicklistIconPicker) {
            globalThis.AmmonlyPicklistIconPicker.selectColor('', updateLivePreview);
            globalThis.AmmonlyPicklistIconPicker.selectIcon('', updateLivePreview);
        }
    }

    function populateEditValueForm(item) {
        const modalTitle = document.getElementById('modal-val-title');
        const labelInput = document.getElementById('val-modal-label');
        const valInput = document.getElementById('val-modal-value');
        const shortCodeInput = document.getElementById('val-modal-short-code');
        const defInput = document.getElementById('val-modal-default');
        const actInput = document.getElementById('val-modal-active');
        const editInput = document.getElementById('val-modal-editable');

        if (modalTitle) modalTitle.textContent = `${__t("Edit value:")} ${item.label}`;
        if (labelInput) labelInput.value = item.label;
        if (shortCodeInput) shortCodeInput.value = item.short_code || '';
        if (valInput) {
            valInput.value = item.value;
            valInput.dataset.manual = 'true';
        }
        if (defInput) defInput.checked = Boolean(item.is_default);
        if (actInput) actInput.checked = Boolean(item.is_active);
        if (editInput) {
            editInput.checked = item.is_editable !== undefined ? Boolean(item.is_editable) : true;
        }
        populateStageAndLockFields(item);

        if (globalThis.AmmonlyPicklistIconPicker) {
            globalThis.AmmonlyPicklistIconPicker.selectColor(item.color || '', updateLivePreview);
            globalThis.AmmonlyPicklistIconPicker.selectIcon(item.icon_class || '', updateLivePreview);
        }
    }

    function populateStageAndLockFields(item) {
        const setVal = (id, v) => {
            const el = document.getElementById(id);
            if (el) el.value = v ?? '';
        };
        const setChk = (id, v) => {
            const el = document.getElementById(id);
            if (el) el.checked = Boolean(Number(v) === 1 || v === true);
        };
        setVal('val-modal-stage-category', item.stage_category || 'open');
        setVal('val-modal-default-probability', item.default_probability ?? '');
        setVal('val-modal-sla-max-hours', item.sla_max_hours ?? '');
        setVal('val-modal-requires-reason-picklist-id', item.requires_reason_picklist_id ?? '');
        setVal('val-modal-stage-hint', item.stage_hint || '');
        setChk('val-modal-locks-record-edit', item.locks_record_edit);
        setChk('val-modal-lock-irreversible', item.is_lock_irreversible);
        setVal('val-modal-required-transition-action', item.required_transition_action || '');
        setVal('val-modal-unlock-action', item.unlock_action || '');
        let exemptList = [];
        if (Array.isArray(item.lock_exempt_fields)) {
            exemptList = item.lock_exempt_fields;
        } else if (typeof item.lock_exempt_fields_json === 'string' && item.lock_exempt_fields_json.trim() !== '') {
            try {
                const parsed = JSON.parse(item.lock_exempt_fields_json);
                if (Array.isArray(parsed)) exemptList = parsed;
            } catch { exemptList = []; }
        }
        setVal('val-modal-lock-exempt-fields', exemptList.join(', '));
    }

    function readTrimmed(id) {
        const el = document.getElementById(id);
        return el ? el.value.trim() : '';
    }

    function readFlag(id) {
        const el = document.getElementById(id);
        return el?.checked ? 1 : 0;
    }

    function readNullableInt(id) {
        const raw = readTrimmed(id);
        return raw !== '' ? Number.parseInt(raw, 10) : null;
    }

    function buildValuePayload(label) {
        const rawExempt = readTrimmed('val-modal-lock-exempt-fields');
        const exemptFields = rawExempt !== ''
            ? rawExempt.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)
            : [];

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
            locks_record_edit: readFlag('val-modal-locks-record-edit'),
            is_lock_irreversible: readFlag('val-modal-lock-irreversible'),
            required_transition_action: readTrimmed('val-modal-required-transition-action') || null,
            unlock_action: readTrimmed('val-modal-unlock-action') || null,
            lock_exempt_fields: exemptFields,
        };
    }

    function hideValueModal() {
        const modalEl = document.getElementById('modal-picklist-val-form');
        if (modalEl && globalThis.bootstrap) globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
    }

    async function handleSaveValue(picklistId, csrfToken, onSuccess) {
        const label = document.getElementById('val-modal-label')?.value.trim();
        const alertBox = document.getElementById('val-modal-alert');
        const btnSave = document.getElementById('btn-save-picklist-val');

        if (!label) {
            if (alertBox) {
                alertBox.textContent = __t("The Label field is required.");
                alertBox.classList.remove('d-none');
            }
            return;
        }

        const payload = buildValuePayload(label);
        const url = currentEditingId === null
            ? `/htmx/engine/system_picklists/${picklistId}/values`
            : `/htmx/engine/system_picklists/${picklistId}/values/${currentEditingId}`;
        const method = currentEditingId === null ? 'POST' : 'PUT';

        if (btnSave) {
            btnSave.disabled = true;
            btnSave.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ' + __t("Saving...");
        }

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: method,
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify(payload)
            });
            const result = await resp.json();

            if (result.success) {
                hideValueModal();
                if (typeof onSuccess === 'function') {
                    await onSuccess();
                }
            } else if (alertBox) {
                alertBox.textContent = result.error || __t("An error occurred while saving.");
                alertBox.classList.remove('d-none');
            }
        } catch (err) {
            console.error('Failed to save picklist value:', err);
            if (alertBox) {
                alertBox.textContent = __t("Server communication error.");
                alertBox.classList.remove('d-none');
            }
        } finally {
            if (btnSave) {
                btnSave.disabled = false;
                btnSave.innerHTML = '<i class="bi bi-check-lg me-1"></i> ' + __t("Save");
            }
        }
    }

    function openDeleteModal(id, valuesCache) {
        currentDeletingId = id;
        const item = (valuesCache || []).find(v => v.id === id);
        if (!item) return;

        const modalEl = document.getElementById('modal-picklist-val-delete');
        const labelDisplay = document.getElementById('del-modal-val-label');
        const selectReassign = document.getElementById('del-modal-reassign-select');
        const reassignBlock = document.getElementById('del-modal-reassign-block');

        if (labelDisplay) {
            labelDisplay.textContent = `${item.label} (${item.value})`;
        }

        const otherValues = (valuesCache || []).filter(v => v.id !== id && v.is_active);

        if (selectReassign) {
            selectReassign.innerHTML = '<option value="">-- '
                + escapeHtml(__t("Do not reassign (keep existing relations)"))
                + ' --</option>';
            otherValues.forEach(other => {
                const opt = document.createElement('option');
                opt.value = other.id;
                opt.textContent = `${other.label} (${other.value})`;
                selectReassign.appendChild(opt);
            });
        }

        if (reassignBlock) {
            reassignBlock.classList.toggle('d-none', otherValues.length === 0);
        }

        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function hideDeleteModal() {
        const modalEl = document.getElementById('modal-picklist-val-delete');
        if (modalEl && globalThis.bootstrap) globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
    }

    async function handleConfirmDelete(picklistId, csrfToken, onSuccess) {
        if (!currentDeletingId) return;

        const selectReassign = document.getElementById('del-modal-reassign-select');
        const reassignId = selectReassign?.value ? Number.parseInt(selectReassign.value, 10) : null;
        const btnDelete = document.getElementById('btn-confirm-delete-picklist-val');

        if (btnDelete) {
            btnDelete.disabled = true;
            btnDelete.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ' + __t("Deleting...");
        }

        try {
            const deleteUrl = `/htmx/engine/system_picklists/${picklistId}/values/${currentDeletingId}`;
            const resp = await globalThis.AmmonlyApiClient.raw(deleteUrl, {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ reassign_to_value_id: reassignId })
            });
            const result = await resp.json();

            if (result.success) {
                hideDeleteModal();
                if (result.queued) {
                    showToastNotification(
                        __t('Task queued'),
                        result.message || __t('The task to delete and reassign values has been queued in background.'),
                        true,
                        '/automation/queue'
                    );
                }
                if (typeof onSuccess === 'function') {
                    await onSuccess();
                }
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
                btnDelete.innerHTML = '<i class="bi bi-trash me-1"></i> ' + __t("Reassign and delete");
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
        if (globalThis.AmmonlyPicklistIconPicker?.getBadgeClass) {
            return globalThis.AmmonlyPicklistIconPicker.getBadgeClass(color);
        }
        return 'bg-secondary-lt';
    }

    globalThis.AmmonlyPicklistModal = {
        handleLabelInput, slugify, updateLivePreview, openValueModal, handleSaveValue,
        openDeleteModal, handleConfirmDelete, showToastNotification, escapeHtml, getBadgeClass,
    };
})();
