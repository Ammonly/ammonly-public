/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-modal-form-sync.js
 * @description Form synchronization, unified containers, and payload extraction for grid modals.
 * @module EngineGrid/ModalFormSync
 */

(function () {
    /**
     * Synchronizes enabled/disabled states between Quick view and Full sections view containers.
     *
     * @param {HTMLElement|Document} [scope] Scope DOM element.
     */
    function initUnifiedFormContainers(scope = document) {
        const unified = scope.querySelectorAll('.engine-form-unified-container');
        unified.forEach((container) => {
            const quick = container.querySelector('#engine-quick-fields-container');
            const full = container.querySelector('#engine-full-fields-container');
            if (!quick || !full) {
                return;
            }
            const isFullHidden = full.classList.contains('d-none')
                || globalThis.getComputedStyle(full).display === 'none';

            if (isFullHidden) {
                full.querySelectorAll('input, select, textarea').forEach((el) => {
                    el.disabled = true;
                });
                quick.querySelectorAll('input, select, textarea').forEach((el) => {
                    el.disabled = false;
                });
            } else {
                quick.querySelectorAll('input, select, textarea').forEach((el) => {
                    el.disabled = true;
                });
                full.querySelectorAll('input, select, textarea').forEach((el) => {
                    el.disabled = false;
                });
            }
        });
    }

    /**
     * Extracts form payload values into an object map.
     *
     * @param {HTMLFormElement} form Form element.
     * @returns {Record<string, unknown>} Payload map.
     */
    function extractModalFormData(form) {
        initUnifiedFormContainers(form);
        const formData = new FormData(form);
        const payload = {};

        for (const [key, value] of formData.entries()) {
            if (key.startsWith('_')) {
                continue;
            }
            if (key.endsWith('[]')) {
                const cleanKey = key.slice(0, -2);
                if (!Array.isArray(payload[cleanKey])) {
                    payload[cleanKey] = [];
                }
                payload[cleanKey].push(value);
            } else {
                payload[key] = value;
            }
        }

        form.querySelectorAll('select[multiple]').forEach(select => {
            if (select.disabled || select.closest('.d-none, [hidden]')) {
                return;
            }
            if (select.name) {
                const cleanKey = select.name.replace(/\[\]$/, '');
                if (cleanKey && !cleanKey.startsWith('_') && payload[cleanKey] === undefined) {
                    payload[cleanKey] = [];
                }
            }
        });

        form.querySelectorAll('input[type="checkbox"]').forEach(checkbox => {
            if (checkbox.disabled || checkbox.closest('.d-none, [hidden]')) {
                return;
            }
            const name = checkbox.name;
            if (name && !name.startsWith('_') && payload[name] === undefined) {
                payload[name] = '0';
            }
        });

        return payload;
    }

    function formatSafeValueString(value) {
        if (typeof value === 'string') {
            return value;
        }
        if (typeof value === 'number' || typeof value === 'boolean') {
            return String(value);
        }
        if (typeof value === 'object' && value !== null) {
            return JSON.stringify(value);
        }
        return '';
    }

    function applySinglePayloadValue(input, cleanKey, value, targetForm) {
        const safeStrVal = formatSafeValueString(value);
        if (input.type === 'checkbox') {
            input.checked = (value === '1' || value === 1 || value === true || value === 'true');
        } else if (input.type === 'radio') {
            const radio = targetForm.querySelector(
                `input[name="${cleanKey}"][value="${CSS.escape(safeStrVal)}"]`
            );
            if (radio) {
                radio.checked = true;
            }
        } else {
            input.value = safeStrVal;
            if (input.tomselect && typeof input.tomselect.setValue === 'function') {
                input.tomselect.setValue(value, true);
            }
            if (input._flatpickr && typeof input._flatpickr.setDate === 'function') {
                input._flatpickr.setDate(value, true);
            }
        }

        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function applyPolymorphicPayloadValue(targetForm, cleanKey, safeStrVal) {
        const colonIdx = safeStrVal.indexOf(':');
        if (colonIdx <= 0 || typeof targetForm.querySelector !== 'function') {
            return false;
        }
        const escKey = globalThis.CSS?.escape ? globalThis.CSS.escape(cleanKey) : cleanKey;
        const polyGroup = targetForm.querySelector(`.engine-polymorphic-group[data-field-key="${escKey}"]`);
        const polyApi = globalThis.AmmonlyRelationPolymorphic;
        if (!polyGroup || !polyApi) {
            return false;
        }
        const polyMod = safeStrVal.slice(0, colonIdx).trim();
        const polyId = safeStrVal.slice(colonIdx + 1).trim();
        if (!polyMod) {
            return false;
        }
        if (polyId && typeof polyApi.setPolymorphicGroupValue === 'function') {
            polyApi.setPolymorphicGroupValue(polyGroup, polyMod, polyId, '');
            return true;
        }
        const escMod = globalThis.CSS?.escape ? globalThis.CSS.escape(polyMod) : polyMod;
        const modBtn = polyGroup.querySelector(`.engine-polymorphic-module-item[data-module-name="${escMod}"]`);
        if (modBtn && typeof polyApi.handlePolymorphicModuleSelect === 'function') {
            polyApi.handlePolymorphicModuleSelect(modBtn);
            return true;
        }
        return false;
    }

    /**
     * Applies a key-value data payload to form inputs.
     *
     * @param {HTMLFormElement|HTMLElement} targetForm Target form element.
     * @param {Record<string, unknown>} payload Data payload.
     */
    function applyPayloadToForm(targetForm, payload) {
        if (!targetForm || !payload || typeof payload !== 'object') {
            return;
        }
        for (const [key, value] of Object.entries(payload)) {
            if (key.startsWith('_')) {
                continue;
            }
            const cleanKey = key.replace(/\[\]$/, '');
            const safeStrVal = formatSafeValueString(value);
            if (applyPolymorphicPayloadValue(targetForm, cleanKey, safeStrVal)) {
                continue;
            }
            const input = targetForm.querySelector(
                `[name="${cleanKey}"], [name="${cleanKey}[]"], #field-${cleanKey}, #quick-field-${cleanKey}`
            );
            if (input) {
                applySinglePayloadValue(input, cleanKey, value, targetForm);
            }
        }
    }

    function applyInputSyncValue(input, targetInput, target, name) {
        if (input.type === 'checkbox') {
            targetInput.checked = input.checked;
            return;
        }
        if (input.type === 'radio') {
            if (input.checked) {
                const targetRadio = target.querySelector(`input[name="${name}"][value="${input.value}"]`);
                if (targetRadio) {
                    targetRadio.checked = true;
                }
            }
            return;
        }
        targetInput.value = input.value;
        if (targetInput.tomselect && typeof targetInput.tomselect.setValue === 'function') {
            targetInput.tomselect.setValue(input.value, true);
        }
        if (targetInput._flatpickr && typeof targetInput._flatpickr.setDate === 'function') {
            targetInput._flatpickr.setDate(input.value, true);
        }
    }

    function syncSingleInputValue(input, target) {
        const name = input.name;
        if (!name || name.startsWith('_')) {
            return;
        }
        const cleanKey = name.replace(/\[\]$/, '');
        const targetInput = target.querySelector(
            `[name="${name}"], [name="${cleanKey}"], #field-${cleanKey}, #quick-field-${cleanKey}`
        );
        if (!targetInput) {
            return;
        }

        applyInputSyncValue(input, targetInput, target, name);

        targetInput.dispatchEvent(new Event('input', { bubbles: true }));
        targetInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Synchronizes form values between two view containers (Quick vs Full).
     *
     * @param {HTMLElement} source Source view container.
     * @param {HTMLElement} target Target view container.
     */
    function syncFormValues(source, target) {
        if (!source || !target) {
            return;
        }
        const inputs = source.querySelectorAll('input, select, textarea');
        inputs.forEach((input) => syncSingleInputValue(input, target));
    }

    function storeModalPrefill(moduleName, payload) {
        if (!moduleName || Object.keys(payload).length === 0) {
            return;
        }
        try {
            sessionStorage.setItem('ammonly_prefill_' + moduleName, JSON.stringify(payload));
        } catch (err) {
            console.warn('Unable to store prefill in sessionStorage:', err);
        }
    }

    globalThis.AmmonlyGridModalFormSync = {
        initUnifiedFormContainers,
        extractModalFormData,
        applyPayloadToForm,
        syncFormValues,
        storeModalPrefill,
    };
})();
