/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file module-fields-composite.js
 * @description Manager for Virtual Composite Fields configuration in Module Fields editor.
 * @module EngineModuleFields/Composite
 */

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let tomSelectInstance = null;

    /**
     * Initializes or updates the composite fields select with TomSelect.
     *
     * @param {HTMLSelectElement|null} selectEl Target select element.
     * @param {Array<Object>} fields List of module field definitions.
     */
    function initCompositeFieldsSelect(selectEl, fields) {
        if (!selectEl) {
            return;
        }

        if (tomSelectInstance) {
            tomSelectInstance.destroy();
            tomSelectInstance = null;
        }

        clearDomNode(selectEl);
        if (Array.isArray(fields)) {
            fields.forEach(fld => {
                const uid = Number.parseInt(fld.uitype_id, 10);
                if (uid === 1010 || fld.uitype === 'virtual_composite') {
                    return;
                }
                const opt = document.createElement('option');
                opt.value = fld.field_key || fld.name || '';
                opt.textContent = `${fld.label || fld.field_key} (${fld.field_key || fld.name})`;
                selectEl.appendChild(opt);
            });
        }

        if (typeof root.TomSelect !== 'undefined') {
            tomSelectInstance = new root.TomSelect(selectEl, {
                plugins: ['remove_button', 'drag_drop'],
                persist: false,
                create: false,
                maxItems: null,
                placeholder: __t("Select fields and arrange them in order..."),
            });
        }
    }

    /**
     * Toggles visibility of composite fields group in create modal.
     *
     * @param {boolean} isComposite Whether selected UiType is virtual composite.
     */
    function toggleCompositeGroupVisibility(isComposite) {
        const groupEl = document.getElementById('modal-group-composite');
        if (groupEl) {
            groupEl.classList.toggle('d-none', !isComposite);
        }
    }

    /**
     * Gets the selected composite field keys in user-defined order.
     *
     * @param {FormData} formData
     * @returns {Array<string>}
     */
    function getSelectedCompositeKeys(formData) {
        if (tomSelectInstance && Array.isArray(tomSelectInstance.items)) {
            return tomSelectInstance.items.filter(item => typeof item === 'string' && item.trim() !== '');
        }
        if (formData && typeof formData.getAll === 'function') {
            return formData.getAll('composite_fields[]').filter(item => typeof item === 'string' && item.trim() !== '');
        }
        return [];
    }

    /**
     * Resets composite fields selector state.
     */
    function resetCompositeFields() {
        if (tomSelectInstance) {
            tomSelectInstance.clear();
        }
        const hideCheckbox = document.getElementById('modal-field-hide-subfields');
        if (hideCheckbox) {
            hideCheckbox.checked = true;
        }
    }

    root.AmmonlyModuleFieldsComposite = {
        initCompositeFieldsSelect,
        toggleCompositeGroupVisibility,
        getSelectedCompositeKeys,
        resetCompositeFields,
    };
})(globalThis);
