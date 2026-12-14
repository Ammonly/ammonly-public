/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-fields-modal.js
 * @description Modals and action button bindings for Module Fields management.
 * @module EngineModuleFields/Modal
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let picklistsCache = null;
    let relationModulesCache = null;
    let isModalInitialized = false;

    /**
     * Converts label into clean snake_case field key.
     * @param {string} text Source text.
     * @returns {string} Snake case slug.
     */
    function slugify(text) {
        if (globalThis.AmmonlyFieldFormManager?.slugifyFieldKey) {
            return globalThis.AmmonlyFieldFormManager.slugifyFieldKey(text);
        }
        return String(text || '').toLowerCase().replace(/[^a-z0-9_]/g, '_').replace(/_+/g, '_').replace(/^_|_$/g, '');
    }

    /**
     * Fetches picklists list for modal select.
     * @returns {Promise<Array<Object>>}
     */
    async function fetchPicklists() {
        if (picklistsCache !== null) {
            return picklistsCache;
        }
        try {
            const url = '/api/v1/engine/system_fields/relation-options?field_key=picklist_id&limit=200';
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { 'Accept': 'application/json' } });
            const json = await res.json();
            picklistsCache = Array.isArray(json.data?.items) ? json.data.items : [];
        } catch (err) {
            console.error('Failed to load picklists:', err);
            picklistsCache = [];
        }
        return picklistsCache;
    }

    /**
     * Fetches target relation modules list for modal select.
     * @returns {Promise<Array<Object>>}
     */
    async function fetchRelationModules() {
        if (relationModulesCache !== null) {
            return relationModulesCache;
        }
        try {
            const url = '/api/v1/engine/system_fields/relation-options?field_key=relation_module&limit=200';
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { 'Accept': 'application/json' } });
            const json = await res.json();
            relationModulesCache = Array.isArray(json.data?.items) ? json.data.items : [];
        } catch (err) {
            console.error('Failed to load relation modules:', err);
            relationModulesCache = [];
        }
        return relationModulesCache;
    }

    /**
     * Populates a select element with items.
     * @param {HTMLSelectElement} selectEl
     * @param {Array<Object>} items
     * @param {string} defaultLabel
     * @param {boolean} useMachineNameAsValue
     */
    function populateSelect(selectEl, items, defaultLabel, useMachineNameAsValue = false) {
        if (!selectEl) {
            return;
        }
        const defOpt = document.createElement('option');
        defOpt.value = '';
        defOpt.textContent = defaultLabel;
        selectEl.replaceChildren(defOpt);
        items.forEach(it => {
            const row = it.row || {};
            const val = useMachineNameAsValue ? (row.name || it.label) : it.id;
            const text = `${row.label || it.label} (${row.name || it.label})`;
            const opt = document.createElement('option');
            opt.value = String(val);
            opt.textContent = text;
            selectEl.appendChild(opt);
        });
    }

    /**
     * Populates sections select from sections cache.
     * @param {HTMLSelectElement} selectEl
     * @param {Array<Object>} sections
     */
    function populateSectionsSelect(selectEl, sections) {
        if (!selectEl) {
            return;
        }
        selectEl.innerHTML = '<option value="">' + __t("(Default section)") + '</option>';
        if (Array.isArray(sections)) {
            sections.forEach(sec => {
                const opt = document.createElement('option');
                opt.value = String(sec.id);
                opt.textContent = sec.label || `${__t("Section")} ${sec.id}`;
                selectEl.appendChild(opt);
            });
        }
    }

    async function syncConditionalSelectGroup(groupId, selector, isVisible, fetchFn, labelText, useMachineName) {
        const group = document.getElementById(groupId);
        if (!group) { return; }
        group.classList.toggle('d-none', !isVisible);
        if (!isVisible) { return; }
        const select = document.querySelector(selector);
        if (select instanceof HTMLSelectElement && select.options.length <= 1) {
            populateSelect(select, await fetchFn(), labelText, useMachineName);
        }
    }

    /** Updates visibility of conditional groups in the modal based on selected UiType. */
    async function updateModalVisibility(uitypeId) {
        const isPicklist = [6001, 7005].includes(uitypeId);
        const isRelational = [7001, 7002, 7003, 7004, 7007, 7008].includes(uitypeId);
        const isTextOrNum = [
            1001, 1002, 1003, 1004, 1005, 1006, 1007, 1008, 1009, 2001, 2002, 2003, 3001, 9001
        ].includes(uitypeId);
        const isComposite = uitypeId === 1010;

        globalThis.AmmonlyModuleFieldsComposite?.toggleCompositeGroupVisibility(isComposite);
        await syncConditionalSelectGroup(
            'modal-group-picklist', '#modal-field-picklist',
            isPicklist, fetchPicklists, __t("Select a picklist from the list..."), false
        );
        await syncConditionalSelectGroup(
            'modal-group-relation', '#modal-field-rel-module',
            isRelational, fetchRelationModules, __t("Select related module..."), true
        );

        document.getElementById('modal-group-placeholder')?.classList.toggle('d-none', !isTextOrNum || isComposite);
        const hasDefault = (isTextOrNum || isPicklist || uitypeId === 5001) && !isComposite;
        document.getElementById('modal-group-default-value')?.classList.toggle('d-none', !hasDefault);
    }

    /**
     * Initializes the Create Field Modal dialog.
     * @param {number} moduleId
     * @param {Function} getSectionsFn
     * @param {Function} onFieldCreated
     * @param {Function} [getFieldsFn]
     */
    function initCreateModal(moduleId, getSectionsFn, onFieldCreated, getFieldsFn) {
        const modalEl = document.getElementById('modal-module-field-create');
        if (!modalEl || isModalInitialized) {
            return;
        }
        isModalInitialized = true;

        const form = document.querySelector('#form-modal-module-field-create');
        const labelInput = document.querySelector('#modal-field-label');
        const keyInput = document.querySelector('#modal-field-key');
        const uitypeSelect = document.querySelector('#modal-field-uitype');
        const sectionSelect = document.querySelector('#modal-field-section');
        const errorAlert = document.getElementById('modal-field-create-error');
        const submitBtn = document.querySelector('#btn-modal-save-field');

        let isManualKeyEdit = false;

        if (keyInput instanceof HTMLInputElement) {
            keyInput.addEventListener('input', () => {
                isManualKeyEdit = Boolean(keyInput.value && keyInput.value.trim() !== '');
            });
        }
        if (labelInput instanceof HTMLInputElement && keyInput instanceof HTMLInputElement) {
            labelInput.addEventListener('input', () => {
                if (!isManualKeyEdit) {
                    keyInput.value = slugify(labelInput.value);
                }
            });
        }
        if (uitypeSelect instanceof HTMLSelectElement) {
            uitypeSelect.addEventListener('change', () => {
                updateModalVisibility(Number.parseInt(uitypeSelect.value, 10) || 1001);
            });
        }

        const radioSelect = document.querySelector('#modal_picklist_mode_select');
        const radioCreate = document.querySelector('#modal_picklist_mode_create');
        const panelSelect = document.getElementById('modal-subpanel-picklist-select');
        const panelCreate = document.getElementById('modal-subpanel-picklist-create');

        const toggleModalPicklistMode = () => {
            const isCreate = radioCreate instanceof HTMLInputElement && radioCreate.checked;
            panelSelect?.classList.toggle('d-none', Boolean(isCreate));
            panelCreate?.classList.toggle('d-none', !isCreate);
        };

        radioSelect?.addEventListener('change', toggleModalPicklistMode);
        radioCreate?.addEventListener('change', toggleModalPicklistMode);

        modalEl.addEventListener('show.bs.modal', () => {
            if (errorAlert) {
                errorAlert.classList.add('d-none');
                errorAlert.textContent = '';
            }
            if (form instanceof HTMLFormElement) {
                form.reset();
            }
            isManualKeyEdit = false;
            toggleModalPicklistMode();

            if (sectionSelect instanceof HTMLSelectElement && typeof getSectionsFn === 'function') {
                populateSectionsSelect(sectionSelect, getSectionsFn());
            }

            if (globalThis.AmmonlyModuleFieldsComposite) {
                globalThis.AmmonlyModuleFieldsComposite.resetCompositeFields();
                if (typeof getFieldsFn === 'function') {
                    const compSelect = document.querySelector('#modal-field-composite-fields');
                    if (compSelect instanceof HTMLSelectElement) {
                        globalThis.AmmonlyModuleFieldsComposite.initCompositeFieldsSelect(compSelect, getFieldsFn());
                    }
                }
            }

            const initialUid = (uitypeSelect instanceof HTMLSelectElement)
                ? (Number.parseInt(uitypeSelect.value, 10) || 1001)
                : 1001;
            updateModalVisibility(initialUid);
        });

        if (form instanceof HTMLFormElement) {
            const btn = submitBtn instanceof HTMLButtonElement ? submitBtn : null;
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                await handleCreateFormSubmit(form, moduleId, errorAlert, btn, modalEl, onFieldCreated);
            });
        }
    }

    /**
     * Safely reads string entry from FormData.
     * @param {FormData} fd Form data.
     * @param {string} key Key name.
     * @returns {string} String value.
     */
    function getFormString(fd, key) {
        const val = fd.get(key);
        return typeof val === 'string' ? val : '';
    }

    function getFormFlag(fd, key) {
        return fd.get(key) ? 1 : 0;
    }

    function getFormNullableInt(fd, key) {
        const raw = getFormString(fd, key);
        return raw !== '' ? Number.parseInt(raw, 10) : null;
    }

    function resolvePicklistPayloadFields(formData) {
        const picklistMode = getFormString(formData, 'modal_picklist_mode') || 'select';
        const newPickVals = getFormString(formData, 'new_picklist_values').trim();
        const isPickCreate = picklistMode === 'create' && newPickVals !== '';
        const newPickName = getFormString(formData, 'new_picklist_name').trim();
        return {
            picklist_id: isPickCreate ? null : getFormNullableInt(formData, 'picklist_id'),
            new_picklist_values: isPickCreate ? newPickVals : null,
            new_picklist_name: isPickCreate && newPickName ? newPickName : null,
        };
    }

    function buildCreateFieldPayload(formData) {
        const uitypeId = Number.parseInt(getFormString(formData, 'uitype_id') || '1001', 10) || 1001;
        const picklistFields = resolvePicklistPayloadFields(formData);
        const payload = {
            label: getFormString(formData, 'label'),
            field_key: getFormString(formData, 'field_key'),
            uitype_id: uitypeId,
            section_id: getFormNullableInt(formData, 'section_id'),
            ...picklistFields,
            relation_module: getFormString(formData, 'relation_module') || null,
            placeholder: getFormString(formData, 'placeholder') || null,
            default_value: getFormString(formData, 'default_value') || null,
            is_mandatory: getFormFlag(formData, 'is_mandatory'),
            is_unique: getFormFlag(formData, 'is_unique'),
            is_quick_create: getFormFlag(formData, 'is_quick_create'),
            is_global_search: getFormFlag(formData, 'is_global_search'),
            hidden_views: formData.getAll('hidden_views[]').join(',') || null,
        };

        if (uitypeId === 1010 && globalThis.AmmonlyModuleFieldsComposite) {
            payload.composite_fields = globalThis.AmmonlyModuleFieldsComposite.getSelectedCompositeKeys(formData);
            payload.hide_subfields = formData.get('hide_subfields') === '1' ? 1 : 0;
        }
        return payload;
    }

    function showCreateModalError(errorAlert, message) {
        if (errorAlert) {
            errorAlert.textContent = message;
            errorAlert.classList.remove('d-none');
        }
    }

    /** Submits the field creation request to the API. */
    async function handleCreateFormSubmit(form, moduleId, errorAlert, submitBtn, modalEl, onFieldCreated) {
        if (errorAlert) {
            errorAlert.classList.add('d-none');
            errorAlert.textContent = '';
        }

        const payload = buildCreateFieldPayload(new FormData(form));
        if (submitBtn) { submitBtn.disabled = true; }

        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/system_modules/${moduleId}/fields`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': token,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(payload)
            });

            const json = await res.json();
            if (!json.success) {
                showCreateModalError(errorAlert, json.error || __t("Error while creating field."));
                return;
            }
            if (modalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
            }
            if (typeof onFieldCreated === 'function') {
                onFieldCreated(json.data);
            }
        } catch (err) {
            console.error('Create field error:', err);
            showCreateModalError(errorAlert, __t("Server connection error while saving field."));
        } finally {
            if (submitBtn) { submitBtn.disabled = false; }
        }
    }

    /** Binds the Add Field button to open the creation modal. */
    function bindAddButton(moduleId, returnUrl, getSectionsFn, onFieldCreated, getFieldsFn) {
        initCreateModal(moduleId, getSectionsFn, onFieldCreated, getFieldsFn);
        document.getElementById('btn-add-module-field')?.addEventListener('click', (e) => {
            e.preventDefault();
            if (globalThis.AmmonlyFieldWizardModal?.openCreate
                && document.getElementById('modal-field-builder-wizard')) {
                globalThis.AmmonlyFieldWizardModal.openCreate({
                    moduleId,
                    onSaved: onFieldCreated
                });
                return;
            }
            const modalEl = document.getElementById('modal-module-field-create');
            if (modalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        });
    }

    function bindDeleteButtons(tbody) {
        tbody.querySelectorAll('.btn-delete-module-field').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const fId = Number.parseInt(btn.dataset.fieldId, 10);
                globalThis.AmmonlyModuleFieldsDelete?.openDeleteModal(fId, btn.dataset.fieldLabel || '');
            });
        });
    }

    globalThis.AmmonlyModuleFieldsModal = {
        bindAddButton,
        bindDeleteButtons,
        bindDeleteModal: (m, c, s) => globalThis.AmmonlyModuleFieldsDelete?.bindDeleteModal(m, c, s),
        openDeleteModal: (id, lbl) => globalThis.AmmonlyModuleFieldsDelete?.openDeleteModal(id, lbl),
        handleConfirmDelete: (m, c, s) => globalThis.AmmonlyModuleFieldsDelete?.handleConfirmDelete(m, c, s),
        initCreateModal,
    };
})();
