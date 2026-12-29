/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file field-form-manager.js
 * @description Dynamic UiType field visibility controller and auto-slugifier for system_fields.
 * @module EngineModuleFields/FormManager
 */

(function () {
    const uiTypes = () => globalThis.AmmonlyUiTypes;
    const defaultStringId = () => uiTypes()?.ID?.STRING_INPUT || 1001;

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

        return defaultStringId();
    }

    function classifyFieldUiType(uitypeId) {
        const ui = uiTypes();
        if (!ui) {
            return {
                isPicklist: false, isRelational: false, isTextual: true,
                isNumeric: false, isBoolean: false, isDateTime: false, isComposite: false,
            };
        }
        return {
            isPicklist: ui.is(uitypeId, 'single_select') || ui.is(uitypeId, 'relation_1m_picklist'),
            isRelational: ui.isRelational(uitypeId)
                && !ui.is(uitypeId, 'user_reference') && !ui.is(uitypeId, 'relation_1m_picklist'),
            isTextual: ui.isTextual(uitypeId),
            isNumeric: ui.isNumeric(uitypeId),
            isBoolean: ui.isBoolean(uitypeId) && !ui.is(uitypeId, 'superuser_toggle'),
            isDateTime: ui.is(uitypeId, 'date_picker') || ui.is(uitypeId, 'datetime_picker'),
            isComposite: ui.isComposite(uitypeId),
        };
    }

    /**
     * Applies conditional field visibility rules based on selected UiType.
     *
     * @param {number} uitypeId UiType identifier.
     * @param {HTMLElement|Document} root Context root container.
     */
    function applyUiTypeRules(uitypeId, root = document) {
        const {
            isPicklist, isRelational, isTextual, isNumeric, isBoolean, isDateTime, isComposite,
        } = classifyFieldUiType(uitypeId);
        const hasPlaceholder = isTextual || isNumeric;
        const hasDefault = hasPlaceholder || isPicklist || isBoolean || isDateTime;

        root.querySelector('#uitype-group-picklist')?.classList.toggle('d-none', !isPicklist);
        root.querySelector('#uitype-group-relation')?.classList.toggle('d-none', !isRelational);
        root.querySelector('#uitype-group-composite')?.classList.toggle('d-none', !isComposite);
        root.querySelector('#uitype-group-text-options')?.classList.toggle('d-none', !hasDefault);
        root.querySelector('#field-col-placeholder')?.classList.toggle('d-none', !hasPlaceholder);

        setFieldVisibility('picklist_id', isPicklist, root);
        setFieldVisibility('relation_module', isRelational, root);
        setFieldVisibility('relation_table', false, root);
        setFieldVisibility('relation_key', false, root);
        setFieldVisibility('placeholder', hasPlaceholder, root);
        setFieldVisibility('default_value', hasDefault, root);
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
            hiddenInput._uitypeObserver?.disconnect();
            hiddenInput.addEventListener('change', updateVisibility);
            const observer = new MutationObserver(updateVisibility);
            observer.observe(hiddenInput, { attributes: true, attributeFilter: ['value'] });
            hiddenInput._uitypeObserver = observer;
        }

        if (select) {
            select.addEventListener('change', updateVisibility);
        }

        updateVisibility();
    }

    if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
        document.addEventListener('htmx:beforeCleanupElement', (event) => {
            const elt = event?.detail?.elt || event?.target;
            if (!elt) return;
            const inputs = [
                ...(elt._uitypeObserver ? [elt] : []),
                ...(typeof elt.querySelectorAll === 'function'
                    ? elt.querySelectorAll('#field-uitype_id, [name="uitype_id"]')
                    : []),
            ];
            for (const inp of inputs) {
                inp._uitypeObserver?.disconnect();
                delete inp._uitypeObserver;
            }
        });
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
