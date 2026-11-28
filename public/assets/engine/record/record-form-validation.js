/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - Client-side & Server-side Validation Handler.
 * Implements interactive Spotlight walkthrough mode, right-side pointer arrow hints,
 * tab error indicators & badges, friendly translated labels, and real-time completion tracking.
 * @package Ammonly\Engine\Assets
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const VIEW_SCOPE_SEL = ".engine-quick-view-wrapper:not(.d-none), .engine-full-view-wrapper:not(.d-none)";
    const INVALID_GROUP_SEL = ".engine-form-field-group.is-invalid, .engine-descriptive-field-card.is-invalid, " +
        ".engine-hero-title-group.is-invalid";
    function getAlertContainer(form) {
        return document.getElementById("form-alert-container") || form?.querySelector(".modal-alert-container");
    }
    function parseTimestamp(val) {
        return (root.AmmonlyAdvancedUiTypes?.parseDateTime || ((v) => new Date(v)))(val)?.getTime?.() ?? Number.NaN;
    }
    /** Clears all validation error messages, borders, badges, and spotlight styling. */
    function clearFormErrors(form) {
        delete form.dataset.lastTourIndex;
        form.classList.remove("engine-form-spotlight-active");
        form.closest(".modal-dialog")?.classList.remove("modal-dialog-spotlight");
        form.querySelectorAll(".engine-field-pointer-hint, .engine-tab-error-badge").forEach((el) => el.remove());
        form.querySelectorAll(".is-invalid, .has-validation-error, [id^='password-row-']")
            .forEach((el) => el.classList.remove("is-invalid", "has-validation-error", "border-danger"));
        form.querySelectorAll(".invalid-feedback")
            .forEach((el) => { el.textContent = ""; el.classList.add("visually-hidden"); });
        document.querySelectorAll(".engine-section-tab-btn.has-validation-error, .engine-tab-error-badge")
            .forEach((el) => {
                el.classList.remove("has-validation-error");
                if (el.tagName !== "BUTTON") el.remove();
            });
        const alertBox = getAlertContainer(form);
        if (alertBox) { alertBox.replaceChildren(); alertBox.classList.add("d-none"); }
    }
    /** Extracts friendly translated label for user-facing error messages. */
    function getFieldLabel(input, fieldKey) {
        if (input.dataset.label) return input.dataset.label;
        const labelEl = input.closest(".engine-form-field-group, .engine-descriptive-field-card")
            ?.querySelector(".engine-field-label-text");
        const txt = labelEl?.textContent.trim().replace(/[:*]/g, "").trim();
        if (txt) return txt;
        const placeholder = input.getAttribute("placeholder");
        return (placeholder && !placeholder.startsWith("••••")) ? placeholder : fieldKey;
    }
    function validateJsonTextarea(input, fieldKey) {
        const isJson = fieldKey === "visible_fields" || input.dataset.uitype === "json"
            || input.classList.contains("engine-json-editor");
        if (!isJson || !input.value?.trim()) return null;
        try { JSON.parse(input.value.trim()); return null; } catch {
            return __t("Entered value is not valid JSON.");
        }
    }
    function validateDateRelations(input, fieldKey) {
        const afterKey = input.dataset.afterOrEqual;
        const maxDurationHours = input.dataset.maxDurationHours
            ? Number.parseFloat(input.dataset.maxDurationHours) : null;
        if ((!afterKey && !maxDurationHours) || !input.value) return null;
        const refInput = input.closest("form")?.querySelector(`[name="${afterKey || "start_date"}"]`);
        if (!refInput?.value) return null;
        const [t1, t2] = [parseTimestamp(refInput.value), parseTimestamp(input.value)];
        if (Number.isNaN(t1) || Number.isNaN(t2)) return null;
        if (afterKey && t2 < t1) {
            return `${__t("Value must be later than or equal to field \"")}${getFieldLabel(refInput, afterKey)}”.`;
        }
        if (maxDurationHours && maxDurationHours > 0 && ((t2 - t1) / 3600000) > maxDurationHours) {
            return `${__t("Duration cannot exceed")} ${maxDurationHours} ${__t("hrs.")}`;
        }
        return null;
    }
    function updateDurationHoursField(form, endInput) {
        if (!form || !endInput) return;
        const durationInput = form.querySelector('[name="duration_hours"], #field-duration_hours');
        if (!durationInput || durationInput.disabled) return;
        const startInput = form.querySelector(`[name="${endInput.dataset?.afterOrEqual || "start_date"}"]`);
        if (!startInput?.value || !endInput.value) return;
        const [t1, t2] = [parseTimestamp(startInput.value), parseTimestamp(endInput.value)];
        if (!Number.isNaN(t1) && !Number.isNaN(t2) && t2 >= t1) {
            const diffHours = (t2 - t1) / 3600000;
            durationInput.value = Number.isInteger(diffHours) ? String(diffHours) : diffHours.toFixed(2);
        }
    }
    function validateSingleInput(input) {
        if (input.disabled || input.closest(".d-none")) return null;
        const fieldKey = input.name || input.id;
        if (!fieldKey) return null;
        if ((input.required || (input.type === "hidden" && input.dataset.required === "1")) && !input.value?.trim()) {
            return `${__t("Field \"")}${getFieldLabel(input, fieldKey)}${__t("\" is required.")}`;
        }
        return validateDateRelations(input, fieldKey) || validateJsonTextarea(input, fieldKey);
    }
    function validateClientSide(form) {
        const errors = {};
        form.querySelectorAll("input, select, textarea").forEach((input) => {
            const error = validateSingleInput(input);
            const cleanKey = (input.name || input.id || "").replace(/\[\]$/, "");
            if (error && cleanKey && !errors[cleanKey]) errors[cleanKey] = error;
        });
        return errors;
    }
    function cssEscape(val) {
        const s = String(val ?? "");
        return typeof CSS !== "undefined" && typeof CSS.escape === "function"
            ? CSS.escape(s) : s.replace(/([^\w-])/g, "\\$1");
    }
    function fieldSelector(cleanKey) {
        const k = cssEscape(cleanKey);
        return `[name="${k}"], [name="${k}[]"], #field-${k}, ` +
            `#quick-field-${k}, #display-${k}, #select-${k}, [data-field-key="${k}"]`;
    }
    function highlightInvalidField(form, cleanKey, errorMsg) {
        const k = cssEscape(cleanKey);
        const inputs = form.querySelectorAll(fieldSelector(cleanKey));
        let firstVisibleInput = null;
        const rowSel = ".engine-form-field-group, .engine-hero-title-group, .engine-descriptive-field-card";
        inputs.forEach((input) => {
            input.classList.add("is-invalid");
            input.setAttribute("aria-invalid", "true");
            if (input.classList.contains("tomselected") && input.tomselect) {
                input.tomselect.control?.classList.add("is-invalid");
            }
            const row = input.closest(rowSel) || input.parentElement;
            if (row && !row.querySelector(".engine-field-pointer-hint")) {
                row.classList.add("is-invalid");
                const hint = Object.assign(document.createElement("div"), {
                    className: "engine-field-pointer-hint", id: `hint-${cleanKey}`,
                    innerHTML: '<i class="bi bi-arrow-left-circle-fill engine-pointer-arrow"></i>' +
                        '<span class="engine-pointer-text">' + __t("Required field") + '</span>',
                });
                hint.setAttribute("aria-hidden", "true");
                row.appendChild(hint);
            }
            const focusSel = "input:not([type='hidden']), select, textarea";
            const focusEl = input.matches(focusSel) ? input : input.querySelector(focusSel);
            if (!firstVisibleInput && focusEl && !focusEl.closest(".d-none, [hidden]") && !focusEl.disabled) {
                firstVisibleInput = focusEl;
            }
        });
        form.querySelectorAll(`[id^="password-row-${k}"]`).forEach((pwdRow) => {
            pwdRow.classList.add("is-invalid", "border-danger");
            pwdRow.closest(".engine-form-field-group")?.classList.add("is-invalid");
        });
        form.querySelectorAll(`#error-${k}`)
            .forEach((fb) => { fb.textContent = errorMsg; fb.classList.remove("d-none"); });
        return firstVisibleInput || inputs[0] || null;
    }

    /** Updates error counts and red badges on section tabs and accordion items. */
    function updateTabErrorBadges(form) {
        if (!form) return;
        const scope = form.querySelector(VIEW_SCOPE_SEL) || form;
        scope.querySelectorAll(".tab-pane").forEach((pane) => {
            const count = pane.querySelectorAll(INVALID_GROUP_SEL).length;
            const sel = `[data-bs-target="#${pane.id}"], [href="#${pane.id}"], [data-section-target="#${pane.id}"]`;
            const tabBtn = form.querySelector(sel) || document.querySelector(sel);
            if (!tabBtn) return;
            tabBtn.classList.toggle("has-validation-error", count > 0);
            let badge = tabBtn.querySelector(".engine-tab-error-badge");
            if (count > 0) {
                if (!badge) {
                    badge = Object.assign(document.createElement("span"), {
                        className: "badge bg-danger text-white rounded-pill ms-1.5 engine-tab-error-badge",
                    });
                    tabBtn.appendChild(badge);
                }
                badge.textContent = String(count);
            } else {
                badge?.remove();
            }
        });
    }

    function shakeFormContainer(form) {
        const el = form.closest(".modal-content, .modal-dialog, .card, .engine-modal-content") || form;
        el.classList.remove("engine-form-shake");
        el.getBoundingClientRect?.(); el.classList.add("engine-form-shake");
        setTimeout(() => el.classList.remove("engine-form-shake"), 600);
    }

    function activateTabForField(form, field) {
        const tabPane = field?.closest(".tab-pane");
        if (!tabPane) return;
        const sel = `[data-bs-target="#${tabPane.id}"], [href="#${tabPane.id}"], ` +
            `[data-section-target="#${tabPane.id}"]`;
        const tabBtn = form?.querySelector(sel) || document.querySelector(sel);
        if (tabBtn && root.bootstrap?.Tab) {
            try { root.bootstrap.Tab.getOrCreateInstance(tabBtn).show(); } catch { tabBtn.click(); }
        } else tabBtn?.click();
        if (!tabPane.classList.contains("active")) {
            tabPane.parentElement?.querySelectorAll(".tab-pane.active")
                ?.forEach((p) => p.classList.remove("show", "active"));
            tabPane.classList.add("show", "active");
            tabBtn?.parentElement?.parentElement?.querySelectorAll(".nav-link.active")
                ?.forEach((b) => { b.classList.remove("active"); b.setAttribute("aria-selected", "false"); });
            tabBtn?.classList.add("active");
            tabBtn?.setAttribute("aria-selected", "true");
        }
    }

    function focusInvalidField(field) {
        if (!field) return;
        if (field.classList.contains("tomselected") && field.tomselect) {
            try { field.tomselect.focus(); return; } catch (err) { globalThis.AmmonlyDebug?.(err); }
        }
        try {
            field.focus({ preventScroll: true });
            if (typeof field.select === "function" && field.type !== "button") field.select();
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
        field.scrollIntoView({ behavior: "smooth", block: "center" });
    }

    function createUnmappedAlert(errors) {
        const box = Object.assign(document.createElement("div"), {
            className: "alert alert-danger alert-dismissible fade show d-flex " +
                "align-items-center gap-2 mb-2.5 shadow-sm",
        });
        box.setAttribute("role", "alert");
        const icon = Object.assign(document.createElement("i"), {
            className: "bi bi-exclamation-triangle-fill fs-4 flex-shrink-0 text-danger",
        });
        icon.setAttribute("aria-hidden", "true");
        const col = Object.assign(document.createElement("div"), { className: "flex-grow-1 small" });
        errors.forEach((m) => col.appendChild(Object.assign(document.createElement("div"), { textContent: m })));
        const closeBtn = Object.assign(document.createElement("button"), { type: "button", className: "btn-close" });
        closeBtn.setAttribute("data-bs-dismiss", "alert");
        closeBtn.setAttribute("aria-label", __t("Close"));
        box.append(icon, col, closeBtn);
        return box;
    }

    function displayFormErrors(form, errors) {
        clearFormErrors(form);
        const alertBox = getAlertContainer(form);
        const fieldErrors = [];
        const unmappedErrors = [];
        for (const [rawKey, rawMsg] of Object.entries(errors || {})) {
            const cleanKey = rawKey.replace(/\[\]$/, "");
            const msg = Array.isArray(rawMsg) ? rawMsg.join(", ") : String(rawMsg);
            if (form.querySelector(fieldSelector(cleanKey))) fieldErrors.push({ key: cleanKey, msg });
            else unmappedErrors.push(msg);
        }

        if (alertBox) {
            alertBox.replaceChildren();
            if (unmappedErrors.length > 0) {
                alertBox.className = "mb-3";
                alertBox.appendChild(createUnmappedAlert(unmappedErrors));
                alertBox.classList.remove("d-none");
            } else {
                alertBox.classList.add("d-none");
            }
        }

        shakeFormContainer(form);
        if (fieldErrors.length === 0) return;
        form.classList.add("engine-form-spotlight-active");
        form.closest(".modal-dialog")?.classList.add("modal-dialog-spotlight");
        let firstInvalid = null;
        fieldErrors.forEach(({ key, msg }) => {
            const input = highlightInvalidField(form, key, msg);
            if (!firstInvalid && input) firstInvalid = input;
        });
        updateTabErrorBadges(form);
        if (firstInvalid) {
            activateTabForField(form, firstInvalid);
            focusInvalidField(firstInvalid); setTimeout(() => focusInvalidField(firstInvalid), 150);
        }
    }

    function initFormValidationListeners(form) {
        const handleFieldInteraction = (target) => {
            const fieldKey = target.name || target.id;
            if (!fieldKey) return;
            if (Boolean(target.value?.trim())) {
                target.classList.remove("is-invalid");
                target.removeAttribute("aria-invalid");
                target.tomselect?.control?.classList.remove("is-invalid");
                const grp = target.closest(
                    ".engine-form-field-group, .engine-descriptive-field-card, .engine-hero-title-group"
                );
                grp?.classList.remove("is-invalid");
                grp?.querySelector(".engine-field-pointer-hint")?.remove();
                if (target.dataset.passwordField === "true") {
                    form.querySelector(`[id^="password-row-"]`)?.classList.remove("is-invalid", "border-danger");
                }
            }
            updateTabErrorBadges(form);
            const scope = form.querySelector(VIEW_SCOPE_SEL) || form;
            const remaining = scope.querySelectorAll(INVALID_GROUP_SEL).length;
            if (remaining === 0) {
                form.classList.remove("engine-form-spotlight-active");
                form.closest(".modal-dialog")?.classList.remove("modal-dialog-spotlight");
            }
        };

        const handleEvent = (e) => e.target.matches("input, select, textarea") && handleFieldInteraction(e.target);
        form.addEventListener("input", handleEvent);
        form.addEventListener("change", handleEvent);
    }

    function displaySuccessAlert(message) {
        const alertBox = getAlertContainer();
        if (!alertBox) return;
        alertBox.replaceChildren();
        alertBox.className = "alert alert-success alert-dismissible mb-3 shadow-sm d-flex align-items-center gap-2";
        const okIcon = Object.assign(document.createElement("i"), {
            className: "bi bi-check-circle-fill fs-3 text-success",
        });
        const okText = Object.assign(document.createElement("div"), {
            className: "text-success small fw-medium", textContent: message,
        });
        alertBox.append(okIcon, okText);
        alertBox.classList.remove("d-none");
    }

    root.AmmonlyRecordFormValidation = Object.freeze({
        clearFormErrors, validateSingleInput, validateClientSide, displayFormErrors,
        highlightInvalidField, updateDurationHoursField, updateTabErrorBadges,
        initFormValidationListeners, displaySuccessAlert,
    });
})(globalThis);
