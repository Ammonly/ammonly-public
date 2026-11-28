/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-modal-validation.js
 * @description Client-side form validation, error highlighting, and tab activation for grid modals.
 * @module EngineGrid/ModalValidation
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /** Clears all validation errors and invalid classes on modal form fields. */
    function clearModalErrors(form) {
        if (!form) return;
        delete form.dataset.lastTourIndex;
        form.classList.remove('engine-form-spotlight-active');
        form.closest('.modal-dialog')?.classList.remove('modal-dialog-spotlight');
        form.querySelectorAll('.engine-field-pointer-hint, .engine-tab-error-badge').forEach((el) => el.remove());
        form.querySelectorAll('.is-invalid, .shake-invalid')
            .forEach((el) => el.classList.remove('is-invalid', 'shake-invalid'));
        form.querySelectorAll('.ts-wrapper.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
        form.querySelectorAll('[id^="password-row-"]').forEach((el) => el.classList.remove('border-danger'));
        form.querySelectorAll('.has-validation-error').forEach((btn) => btn.classList.remove('has-validation-error'));
        form.querySelectorAll('.invalid-feedback').forEach((el) => { el.textContent = ''; el.style.display = 'none'; });
        const alertContainer = document.getElementById('modal-form-alert-container')
            || form.querySelector('#modal-form-alert-container');
        if (alertContainer) { alertContainer.innerHTML = ''; alertContainer.classList.add('d-none'); }
    }
    /** Updates error counts and red badges on section tabs in modals. */
    function updateModalTabErrorBadges(form) {
        if (!form) return;
        const scope = form.querySelector(
            '.engine-quick-view-wrapper:not(.d-none), .engine-full-view-wrapper:not(.d-none)'
        ) || form;
        scope.querySelectorAll('.tab-pane').forEach((pane) => {
            const count = pane.querySelectorAll(
                '.engine-form-field-group.is-invalid, .engine-hero-title-group.is-invalid, ' +
                '.engine-descriptive-field-card.is-invalid'
            ).length;
            const tabBtn = form.querySelector(
                `button[data-bs-target="#${pane.id}"], a[href="#${pane.id}"], [data-section-target="#${pane.id}"]`
            ) || document.querySelector(`[data-bs-target="#${pane.id}"], [href="#${pane.id}"]`);
            if (!tabBtn) return;
            tabBtn.classList.toggle('has-validation-error', count > 0);
            let badge = tabBtn.querySelector('.engine-tab-error-badge');
            if (count > 0) {
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'badge bg-danger text-white rounded-pill ms-1.5 engine-tab-error-badge';
                    tabBtn.appendChild(badge);
                }
                badge.textContent = String(count);
            } else {
                badge?.remove();
            }
        });
    }
    function createErrorAlertBox(messages) {
        const box = Object.assign(document.createElement('div'), {
            className: 'alert alert-danger alert-dismissible fade show ' +
                'd-flex align-items-center gap-2 mb-2.5 shadow-sm',
        });
        box.setAttribute('role', 'alert');
        const icon = Object.assign(document.createElement('i'), {
            className: 'bi bi-exclamation-triangle-fill fs-4 flex-shrink-0 text-danger',
        });
        icon.setAttribute('aria-hidden', 'true');
        const col = Object.assign(document.createElement('div'), { className: 'flex-grow-1 small' });
        messages.forEach((m) => col.appendChild(Object.assign(document.createElement('div'), { textContent: m })));
        const closeBtn = Object.assign(document.createElement('button'), { type: 'button', className: 'btn-close' });
        closeBtn.setAttribute('data-bs-dismiss', 'alert');
        closeBtn.setAttribute('aria-label', __t("Close"));
        box.append(icon, col, closeBtn);
        return box;
    }
    /** Extracts a user-friendly field label for modal error feedback. */
    function getModalFieldLabel(input, fieldKey) {
        if (input.dataset?.label) return input.dataset.label;
        const row = input.closest('.engine-form-field-group, .engine-hero-title-group, .engine-descriptive-field-card');
        const txt = row?.querySelector('.engine-field-label-text, label:not(.visually-hidden)')?.textContent?.trim();
        if (txt) return txt.replace(/[:*]/g, '').trim();
        const placeholder = input.getAttribute?.('placeholder');
        return (placeholder && !placeholder.startsWith('••••')) ? placeholder : fieldKey;
    }
    function cssEscape(val) {
        const str = String(val ?? '');
        return typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
            ? CSS.escape(str)
            : str.replace(/([^\w-])/g, '\\$1');
    }
    function fieldSelector(cleanKey) {
        const k = cssEscape(cleanKey);
        return `[name="${k}"], [name="${k}[]"], #field-${k}, ` +
            `#quick-field-${k}, #display-${k}, #select-${k}, [data-field-key="${k}"]`;
    }
    /** Highlights an invalid field and attaches validation feedback text. */
    function applyFieldValidationError(cleanKey, errVal, form) {
        const inputs = form?.querySelectorAll(fieldSelector(cleanKey)) || [];
        let firstVisibleInput = null;
        const errorMsg = Array.isArray(errVal) ? errVal.join(', ') : (errVal?.message || String(errVal));
        inputs.forEach((input) => {
            input.classList.add('is-invalid');
            if (input.tomselect?.wrapper) input.tomselect.wrapper.classList.add('is-invalid');
            const parent = input.closest(
                '.engine-form-field-group, .engine-hero-title-group, .engine-descriptive-field-card'
            );
            if (parent) {
                parent.classList.add('is-invalid', 'shake-invalid');
                setTimeout(() => parent.classList.remove('shake-invalid'), 400);
                if (!parent.querySelector('.engine-field-pointer-hint')) {
                    const hint = Object.assign(document.createElement('div'), {
                        className: 'engine-field-pointer-hint',
                        id: `hint-${cleanKey}`,
                        innerHTML: '<i class="bi bi-arrow-left-circle-fill engine-pointer-arrow"></i>' +
                            '<span class="engine-pointer-text">' + __t("Required field") + '</span>',
                    });
                    hint.setAttribute('aria-hidden', 'true');
                    parent.appendChild(hint);
                }
            }
            if (!firstVisibleInput && !input.closest('.d-none, [hidden]') && !input.disabled) firstVisibleInput = input;
        });
        form?.querySelectorAll(`#password-row-${cleanKey}`)
            ?.forEach((r) => r.classList.add('is-invalid', 'border-danger'));
        form?.querySelectorAll(`#error-${cleanKey}`)
            ?.forEach((fb) => { fb.textContent = errorMsg; fb.classList.remove('d-none'); });
        return firstVisibleInput || inputs[0] || null;
    }
    /** Activates tab pane containing the target field and scrolls to it. */
    function activateTabForField(firstInvalidField, form) {
        if (!firstInvalidField || !form) return;
        const pane = firstInvalidField.closest('.tab-pane');
        if (pane && !pane.classList.contains('active')) {
            const btn = form.querySelector(`[data-bs-target="#${pane.id}"], [href="#${pane.id}"]`);
            if (btn) globalThis.bootstrap?.Tab ? globalThis.bootstrap.Tab.getOrCreateInstance(btn).show() : btn.click();
        }
    }
    /** Focuses input, opens TomSelect dropdown if applicable, and selects text for typing. */
    function focusFieldElement(target) {
        if (!target) return;
        if (target.classList?.contains('tomselected') && target.tomselect) {
            try { target.tomselect.focus(); return; } catch (err) { globalThis.AmmonlyDebug?.(err); }
        }
        try {
            target.focus({ preventScroll: true });
            if (typeof target.select === 'function' && target.type !== 'button') target.select();
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    function shakeModalSurface(form) {
        const surface = form?.closest('.modal-content, .modal-dialog, .card, .engine-modal-content') || form;
        if (!surface) return;
        surface.classList.add('shake-invalid');
        setTimeout(() => surface.classList.remove('shake-invalid'), 400);
    }
    function partitionModalErrors(form, errors) {
        const fieldErrors = [];
        const unmappedErrors = [];
        for (const [rawKey, rawMsg] of Object.entries(errors || {})) {
            const cleanKey = rawKey.replace(/\[\]$/, '');
            const msg = Array.isArray(rawMsg) ? rawMsg.join(', ') : String(rawMsg);
            if (form?.querySelector(fieldSelector(cleanKey))) fieldErrors.push({ key: cleanKey, msg });
            else unmappedErrors.push(msg);
        }
        return { fieldErrors, unmappedErrors };
    }
    function applySpotlightFieldErrors(form, fieldErrors) {
        form?.classList.add('engine-form-spotlight-active');
        form?.closest('.modal-dialog')?.classList.add('modal-dialog-spotlight');
        let firstInvalidField = null;
        fieldErrors.forEach(({ key, msg }) => {
            const input = applyFieldValidationError(key, msg, form);
            if (input && !firstInvalidField) firstInvalidField = input;
        });
        updateModalTabErrorBadges(form);
        if (firstInvalidField) {
            activateTabForField(firstInvalidField, form);
            setTimeout(() => focusFieldElement(firstInvalidField), 120);
        }
    }
    /** Displays general error alerts (if any), shakes dialog, and highlights invalid fields directly. */
    function highlightModalErrors(form, errors, alertBox) {
        if (!alertBox && !form) return;
        shakeModalSurface(form);
        if (typeof errors === 'string') {
            if (alertBox) {
                alertBox.className = 'mb-3';
                alertBox.replaceChildren(createErrorAlertBox([errors]));
                alertBox.classList.remove('d-none');
            }
            return;
        }
        const { fieldErrors, unmappedErrors } = partitionModalErrors(form, errors);
        if (alertBox) {
            alertBox.replaceChildren();
            if (unmappedErrors.length > 0) {
                alertBox.className = 'mb-3';
                alertBox.appendChild(createErrorAlertBox(unmappedErrors));
                alertBox.classList.remove('d-none');
            } else {
                alertBox.classList.add('d-none');
            }
        }
        if (fieldErrors.length === 0) return;
        applySpotlightFieldErrors(form, fieldErrors);
    }

    function renderModalSubmitError(alertBox, errors) {
        highlightModalErrors(alertBox ? alertBox.closest('form') : null, errors, alertBox);
    }

    /** Binds input and change event listeners to dynamically clear errors when modified. */
    function setupModalInputClearHandlers(form) {
        if (!form || form.dataset.validationBound) return;
        form.dataset.validationBound = 'true';

        const clearField = (el) => {
            if (!el) return;
            const fieldKey = el.name ? el.name.replace(/\[\]$/, '')
                : el.id.replace(/^(field|display|select|quick-field)-/, '');
            form.querySelectorAll(fieldSelector(fieldKey)).forEach((inp) => {
                inp.classList.remove('is-invalid');
                inp.tomselect?.wrapper?.classList.remove('is-invalid');
                const grp = inp.closest(
                    '.engine-form-field-group, .engine-hero-title-group, .engine-descriptive-field-card'
                );
                grp?.classList.remove('is-invalid');
                grp?.querySelector('.engine-field-pointer-hint')?.remove();
            });
            form.querySelectorAll(`#password-row-${fieldKey}`)
                ?.forEach((r) => r.classList.remove('is-invalid', 'border-danger'));
            form.querySelectorAll(`#error-${fieldKey}`)
                ?.forEach((fb) => { fb.textContent = ''; fb.style.display = 'none'; });

            updateModalTabErrorBadges(form);
            const activeScope = form.querySelector(
                '.engine-quick-view-wrapper:not(.d-none), .engine-full-view-wrapper:not(.d-none)'
            ) || form;
            const remaining = activeScope.querySelectorAll(
                '.engine-form-field-group.is-invalid, .engine-descriptive-field-card.is-invalid, ' +
                '.engine-hero-title-group.is-invalid'
            ).length;

            if (remaining === 0) {
                form.classList.remove('engine-form-spotlight-active');
                form.closest('.modal-dialog')?.classList.remove('modal-dialog-spotlight');
            }
        };

        form.addEventListener('input', (e) => clearField(e.target));
        form.addEventListener('change', (e) => clearField(e.target));
    }

    function validateDateOrder(input, form, fieldKey, errors) {
        const afterKey = input.dataset?.afterOrEqual;
        const startInput = afterKey ? form.querySelector(`[name="${afterKey}"]`) : null;
        if (startInput?.value && input?.value && new Date(input.value) < new Date(startInput.value)) {
            errors[fieldKey] = __t("End date cannot be earlier than start date.");
            return false;
        }
        return true;
    }

    function validateSingleModalInput(input, form, errors) {
        if (input.disabled || input.type === 'button' || input.type === 'submit'
            || input.closest('.d-none, [hidden]')) return true;
        const fieldKey = input.name ? input.name.replace(/\[\]$/, '')
            : input.id.replace(/^(field|display|select|quick-field)-/, '');
        if (!fieldKey || fieldKey.startsWith('_')) return true;

        const isReq = input.required || input.hasAttribute('required') || input.dataset?.required === '1';
        if (isReq && !input.value?.trim()) {
            errors[fieldKey] = `${__t("Field \"")}${getModalFieldLabel(input, fieldKey)}${__t("\" is required.")}`;
            return false;
        }
        if (!input.checkValidity()) {
            const lbl = getModalFieldLabel(input, fieldKey);
            errors[fieldKey] = input.validationMessage || `${__t("Field \"")}${lbl}${__t("\" is required.")}`;
            return false;
        }
        return validateDateOrder(input, form, fieldKey, errors);
    }

    /** Performs instant client-side validation check before dispatching save request. */
    function validateModalClientSide(form) {
        globalThis.AmmonlyGridModalFormSync?.initUnifiedFormContainers?.(form);
        const errors = {};
        let isValid = true;
        form.querySelectorAll('input, select, textarea').forEach((input) => {
            if (!validateSingleModalInput(input, form, errors)) isValid = false;
        });
        return { isValid, errors };
    }

    /** Validates filter link requirement before submission. */
    function checkModalLinkRequirement(form, alertBox) {
        const wb = form.querySelector('#filter-link-warning-badge');
        if (wb && !wb.classList.contains('d-none') && alertBox) {
            alertBox.innerHTML = '<div class="alert alert-warning py-2 px-3 mb-3 small">' +
                '<i class="bi bi-exclamation-triangle me-1"></i> ' + __t("Selecting a link field is required.") +
                    '</div>';
            return false;
        }
        return true;
    }
    globalThis.AmmonlyGridModalValidation = {
        clearModalErrors, applyFieldValidationError, activateTabForField,
        highlightModalErrors, renderModalSubmitError, setupModalInputClearHandlers,
        validateModalClientSide, checkModalLinkRequirement,
    };
})();
