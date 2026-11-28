/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file field-form-manager.js
 * @description Dynamic UiType field visibility controller and auto-slugifier for system_fields.
 * @module EngineModuleFields/FormManager
 */

(function () {
    const UITYPE_TEXTUAL = [1001, 1002, 1003, 1004, 1005, 1006, 1007, 1008, 1009];
    const UITYPE_NUMERIC = [2001, 2002, 2003, 3001, 9001];
    const UITYPE_PICKLIST = [6001, 7005];
    const UITYPE_RELATIONAL = [7001, 7002, 7003, 7007, 7008];
    const UITYPE_BOOLEAN = [5001, 5002, 5003];
    const UITYPE_DATETIME = [4001, 4002];

    /**
     * Converts UTF-8 Polish and international characters into clean ASCII snake_case slug.
     *
     * @param {string} text Source label text.
     * @returns {string} Clean snake_case identifier.
     */
    function slugifyFieldKey(text) {
        if (!text) {
            return '';
        }
        return String(text)
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[\u0142\u0141]/g, 'l')
            .toLowerCase()
            .replace(/[^a-z0-9_]/g, '_')
            .replace(/_+/g, '_')
            .replace(/^_|_$/g, '');
    }

    /**
     * Shows or hides a form field group container smoothly.
     *
     * @param {string} fieldKey Machine name of the field.
     * @param {boolean} isVisible Whether to show or hide the field.
     * @param {HTMLElement|Document} root Root DOM node to search within.
     */
    function setFieldVisibility(fieldKey, isVisible, root = document) {
        const group = root.querySelector ? root.querySelector(`#field-group-${fieldKey}`) : null;
        if (!group) {
            return;
        }

        if (isVisible) {
            group.classList.remove('d-none');
            group.querySelectorAll('input, select, textarea').forEach(el => {
                el.removeAttribute('data-hidden-by-uitype');
            });
        } else {
            group.classList.add('d-none');
            group.querySelectorAll('input, select, textarea').forEach(el => {
                el.setAttribute('data-hidden-by-uitype', '1');
            });
        }
    }

    /**
     * Resolves selected UiType integer ID from hidden or select input.
     *
     * @param {HTMLElement|Document} root Context container.
     * @returns {number} UiType ID or 0.
     */
    function getSelectedUiTypeId(root = document) {
        const hiddenInput = root.querySelector
            ? root.querySelector('#field-uitype_id, [name="uitype_id"]')
            : null;
        if (hiddenInput instanceof HTMLInputElement && hiddenInput.value) {
            const parsed = Number.parseInt(hiddenInput.value, 10);
            if (!Number.isNaN(parsed) && parsed > 0) {
                return parsed;
            }
        }

        const select = root.querySelector
            ? root.querySelector('#select-uitype_id, select[name="uitype_id"]')
            : null;
        if (select instanceof HTMLSelectElement && select.value) {
            const parsed = Number.parseInt(select.value, 10);
            if (!Number.isNaN(parsed) && parsed > 0) {
                return parsed;
            }
        }

        return 1001; // default string_input
    }

    /**
     * Applies conditional field visibility rules based on selected UiType.
     *
     * @param {number} uitypeId UiType identifier.
     * @param {HTMLElement|Document} root Context root container.
     */
    function applyUiTypeRules(uitypeId, root = document) {
        const isPicklist = UITYPE_PICKLIST.includes(uitypeId);
        const isRelational = UITYPE_RELATIONAL.includes(uitypeId);
        const isTextual = UITYPE_TEXTUAL.includes(uitypeId);
        const isNumeric = UITYPE_NUMERIC.includes(uitypeId);
        const isBoolean = UITYPE_BOOLEAN.includes(uitypeId);
        const isDateTime = UITYPE_DATETIME.includes(uitypeId);
        const isComposite = uitypeId === 1010;

        // Dedicated custom containers in form_fields_system_fields.twig
        const groupPicklist = root.querySelector('#uitype-group-picklist');
        if (groupPicklist) {
            groupPicklist.classList.toggle('d-none', !isPicklist);
        }
        const groupRelation = root.querySelector('#uitype-group-relation');
        if (groupRelation) {
            groupRelation.classList.toggle('d-none', !isRelational);
        }
        const groupComposite = root.querySelector('#uitype-group-composite');
        if (groupComposite) {
            groupComposite.classList.toggle('d-none', !isComposite);
        }
        const groupTextOptions = root.querySelector('#uitype-group-text-options');
        if (groupTextOptions) {
            const hasTextOpts = isTextual || isNumeric || isPicklist || isBoolean || isDateTime;
            groupTextOptions.classList.toggle('d-none', !hasTextOpts);
        }
        const colPlaceholder = root.querySelector('#field-col-placeholder');
        if (colPlaceholder) {
            colPlaceholder.classList.toggle('d-none', !isTextual && !isNumeric);
        }

        // Standard single field row fallback
        setFieldVisibility('picklist_id', isPicklist, root);
        setFieldVisibility('relation_module', isRelational, root);
        setFieldVisibility('relation_table', false, root);
        setFieldVisibility('relation_key', false, root);
        setFieldVisibility('placeholder', isTextual || isNumeric, root);
        setFieldVisibility('default_value', isTextual || isNumeric || isBoolean || isDateTime || isPicklist, root);
        setFieldVisibility('column_expression', false, root);
        setFieldVisibility('validation_rules', isComposite, root);
    }

    /**
     * Initializes toggle between existing picklist selection and inline picklist creation.
     *
     * @param {HTMLElement|Document} root Context root.
     */
    function initPicklistSourceModeToggle(root = document) {
        const radioSelect = root.querySelector ? root.querySelector('#picklist_mode_select') : null;
        const radioCreate = root.querySelector ? root.querySelector('#picklist_mode_create') : null;
        const subpanelExisting = root.querySelector ? root.querySelector('#subpanel-picklist-existing') : null;
        const subpanelNew = root.querySelector ? root.querySelector('#subpanel-picklist-new') : null;

        if (
            !(radioSelect instanceof HTMLInputElement) ||
            !(radioCreate instanceof HTMLInputElement) ||
            !subpanelExisting ||
            !subpanelNew
        ) {
            return;
        }

        const updatePicklistMode = () => {
            const isCreate = Boolean(radioCreate.checked);
            subpanelExisting.classList.toggle('d-none', isCreate);
            subpanelNew.classList.toggle('d-none', !isCreate);
        };

        radioSelect.addEventListener('change', updatePicklistMode);
        radioCreate.addEventListener('change', updatePicklistMode);
        updatePicklistMode();
    }

    /**
     * Initializes auto-slugification from label to field_key on create forms.
     *
     * @param {HTMLElement|Document} root Form container.
     */
    function initAutoSlugifier(root = document) {
        const labelInput = root.querySelector ? root.querySelector('#field-label, [name="label"]') : null;
        const keyInput = root.querySelector ? root.querySelector('#field-field_key, [name="field_key"]') : null;

        if (!(labelInput instanceof HTMLInputElement) || !(keyInput instanceof HTMLInputElement)) {
            return;
        }

        let isManualKeyEdit = Boolean(keyInput.value && keyInput.value.trim() !== '');

        keyInput.addEventListener('input', () => {
            isManualKeyEdit = Boolean(keyInput.value && keyInput.value.trim() !== '');
        });

        labelInput.addEventListener('input', () => {
            if (!isManualKeyEdit) {
                keyInput.value = slugifyFieldKey(labelInput.value);
            }
        });
    }

    /**
     * Binds change listeners on UiType inputs to update visibility dynamically.
     *
     * @param {HTMLElement|Document} root Context root.
     */
    function bindUiTypeWatcher(root = document) {
        /** @type {HTMLInputElement|null} */
        const hiddenInput = root.querySelector('#field-uitype_id, [name="uitype_id"]');
        /** @type {HTMLSelectElement|null} */
        const select = root.querySelector('#select-uitype_id, select[name="uitype_id"]');

        const updateVisibility = () => {
            const uitypeId = getSelectedUiTypeId(root);
            applyUiTypeRules(uitypeId, root);
        };

        if (hiddenInput) {
            hiddenInput.addEventListener('change', updateVisibility);
            const observer = new MutationObserver(updateVisibility);
            observer.observe(hiddenInput, { attributes: true, attributeFilter: ['value'] });
        }

        if (select) {
            select.addEventListener('change', updateVisibility);
        }

        updateVisibility();
    }

    // Expose utility on globalThis for reuse in modal and custom flows
    globalThis.AmmonlyFieldFormManager = {
        slugifyFieldKey,
        applyUiTypeRules,
        setFieldVisibility,
        initAutoSlugifier,
        bindUiTypeWatcher,
        initPicklistSourceModeToggle,
    };

    // Auto-init on DOMContentLoaded if inside system_fields create or edit page
    document.addEventListener('DOMContentLoaded', () => {
        const isFieldForm = document.querySelector('form[data-module="system_fields"]')
            || document.getElementById('field-group-field_key')
            || document.getElementById('field-group-uitype_id')
            || document.getElementById('card-uitype-contextual');

        if (isFieldForm) {
            initAutoSlugifier(document);
            bindUiTypeWatcher(document);
            initPicklistSourceModeToggle(document);
        }
    });
})();
