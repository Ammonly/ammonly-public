/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - Client-side & Server-side Validation Adapter.
 * @package Ammonly\Engine\Assets
 */
(function (root) {
    const __t = (s) => (root.AmmonlyUtils?.t || root.t)?.(s) ?? s;
    const ROW_SEL = ".engine-form-field-group, .engine-hero-title-group, .engine-descriptive-field-card";
    const VIEW_SCOPE_SEL = ".engine-quick-view-wrapper:not(.d-none), .engine-full-view-wrapper:not(.d-none)";
    const INVALID_GROUP_SEL = ".engine-form-field-group.is-invalid, .engine-descriptive-field-card.is-invalid, "
        + ".engine-hero-title-group.is-invalid";

    function createStandaloneCore() {
        const cssEscape = (v) => {
            const s = String(v ?? "");
            return typeof CSS !== "undefined" && typeof CSS.escape === "function"
                ? CSS.escape(s) : s.replace(/([^\w-])/g, "\\$1");
        };
        const normalizeFieldKey = (k, id = "") => (k ? String(k) : String(id || "").replace(
            /^(field|display|select|quick-field)-/, ""
        )).replace(/\[\]$/, "");
        const fieldSelector = (cleanKey) => {
            const k = cssEscape(cleanKey);
            return `[name="${k}"], [name="${k}[]"], #field-${k}, `
                + `#quick-field-${k}, #display-${k}, #select-${k}, [data-field-key="${k}"]`;
        };
        const getFieldLabel = (input, fieldKey) => {
            if (input?.dataset?.label) return input.dataset.label;
            const txt = input?.closest?.(ROW_SEL)?.querySelector?.(".engine-field-label-text")
                ?.textContent?.trim().replace(/[:*]/g, "").trim();
            if (txt) return txt;
            const ph = input?.getAttribute?.("placeholder");
            return (ph && !ph.startsWith("••••")) ? ph : fieldKey;
        };
        const unlinkDesc = (el, errId) => {
            const cur = el?.getAttribute?.("aria-describedby") || "";
            if (!cur) return;
            const next = cur.split(/\s+/).filter((id) => id && (errId ? id !== errId : !id.startsWith("error-")));
            if (next.length) el.setAttribute("aria-describedby", next.join(" "));
            else el.removeAttribute?.("aria-describedby");
        };
        const upsertPointerHint = (row, cleanKey, errorMsg) => {
            if (!row) return;
            row.classList.add("is-invalid");
            const existing = row.querySelector(".engine-field-pointer-hint");
            if (existing) {
                const txt = existing.querySelector(".engine-pointer-text");
                if (txt && errorMsg) txt.textContent = errorMsg;
                return;
            }
            const hint = Object.assign(document.createElement("div"), {
                className: "engine-field-pointer-hint", id: `hint-${cleanKey}`,
            });
            hint.setAttribute("aria-hidden", "true");
            const icon = Object.assign(document.createElement("i"), {
                className: "bi bi-arrow-left-circle-fill engine-pointer-arrow",
            });
            const span = Object.assign(document.createElement("span"), {
                className: "engine-pointer-text", textContent: errorMsg || __t("Required field"),
            });
            hint.append(icon, span);
            row.appendChild(hint);
        };
        const applyFieldError = (form, cleanKey, rawError, options = {}) => {
            const k = cssEscape(cleanKey);
            const errorMsg = Array.isArray(rawError) ? rawError.join(", ") : String(rawError?.message ?? rawError);
            const inputs = form.querySelectorAll(fieldSelector(cleanKey));
            let firstVisible = null;
            const focusSel = "input:not([type='hidden']), select, textarea";
            inputs.forEach((input) => {
                input.classList.add("is-invalid");
                input.setAttribute?.("aria-invalid", "true");
                input.tomselect?.control?.classList.add("is-invalid");
                input.tomselect?.wrapper?.classList.add("is-invalid");
                upsertPointerHint(
                    input.closest?.(ROW_SEL) || (options.fallbackParent ? input.parentElement : null),
                    cleanKey,
                    errorMsg
                );
                const errId = `error-${cleanKey}`;
                const cur = input.getAttribute?.("aria-describedby") || "";
                if (!cur.split(/\s+/).includes(errId)) {
                    input.setAttribute?.("aria-describedby", cur ? `${cur} ${errId}` : errId);
                }
                const focusEl = input.matches?.(focusSel) ? input : (input.querySelector?.(focusSel) || input);
                if (!firstVisible && !focusEl.closest?.(".d-none, [hidden]") && !focusEl.disabled) {
                    firstVisible = focusEl;
                }
            });
            form.querySelectorAll(`#password-row-${k}, [id^="password-row-${k}"]`).forEach((pwdRow) => {
                pwdRow.classList.add("is-invalid", "border-danger");
                pwdRow.closest?.(".engine-form-field-group")?.classList.add("is-invalid");
            });
            form.querySelectorAll(`#error-${k}`).forEach((fb) => {
                fb.textContent = errorMsg;
                fb.classList.remove("d-none", "visually-hidden");
            });
            return firstVisible || inputs[0] || null;
        };
        const clearFieldError = (form, cleanKey) => {
            const k = cssEscape(cleanKey);
            form.querySelectorAll(fieldSelector(cleanKey)).forEach((inp) => {
                inp.classList.remove("is-invalid");
                inp.removeAttribute?.("aria-invalid");
                inp.tomselect?.control?.classList.remove("is-invalid");
                inp.tomselect?.wrapper?.classList.remove("is-invalid");
                unlinkDesc(inp, `error-${cleanKey}`);
                const grp = inp.closest?.(ROW_SEL);
                grp?.classList.remove("is-invalid");
                grp?.querySelector?.(".engine-field-pointer-hint")?.remove();
            });
            form.querySelectorAll(`#password-row-${k}, [id^="password-row-${k}"]`)
                .forEach((r) => r.classList.remove("is-invalid", "border-danger"));
            form.querySelectorAll(`#error-${k}`).forEach((fb) => {
                fb.textContent = "";
                fb.classList.add("d-none");
                fb.classList.remove("visually-hidden");
            });
        };
        const clearFormErrors = (form, alertBox) => {
            if (!form) return;
            if (form.dataset) delete form.dataset.lastTourIndex;
            form.classList.remove("engine-form-spotlight-active");
            form.closest?.(".modal-dialog")?.classList.remove("modal-dialog-spotlight");
            form.querySelectorAll(".engine-field-pointer-hint, .engine-tab-error-badge").forEach((el) => el.remove());
            form.querySelectorAll(".is-invalid, .has-validation-error, [id^='password-row-']").forEach((el) => {
                el.classList.remove("is-invalid", "has-validation-error", "border-danger");
                el.removeAttribute?.("aria-invalid");
                unlinkDesc(el, null);
            });
            form.querySelectorAll(".invalid-feedback").forEach((fb) => {
                fb.textContent = "";
                fb.classList.add("d-none");
                fb.classList.remove("visually-hidden");
            });
            document.querySelectorAll?.(".engine-section-tab-btn.has-validation-error, .engine-tab-error-badge")
                ?.forEach((el) => {
                    el.classList.remove("has-validation-error");
                    if (el.tagName !== "BUTTON") el.remove();
                });
            if (alertBox) { alertBox.replaceChildren(); alertBox.classList.add("d-none"); }
        };
        const updateTabErrorBadges = (form) => {
            if (!form) return;
            const scope = form.querySelector(VIEW_SCOPE_SEL) || form;
            scope.querySelectorAll(".tab-pane").forEach((pane) => {
                if (!pane.id) return;
                const pid = cssEscape(pane.id);
                const sel = `[data-bs-target="#${pid}"], [href="#${pid}"], [data-section-target="#${pid}"]`;
                const tabBtn = form.querySelector(sel) || document.querySelector?.(sel);
                if (!tabBtn) return;
                const count = pane.querySelectorAll(INVALID_GROUP_SEL).length;
                tabBtn.classList.toggle("has-validation-error", count > 0);
                let badge = tabBtn.querySelector(".engine-tab-error-badge");
                if (count > 0) {
                    if (!badge) {
                        badge = document.createElement("span");
                        badge.className = "badge bg-danger text-white rounded-pill ms-1 engine-tab-error-badge";
                        tabBtn.appendChild(badge);
                    }
                    badge.textContent = String(count);
                } else badge?.remove();
            });
        };
        const activateTabForField = (form, field) => {
            const tabPane = field?.closest?.(".tab-pane");
            if (!tabPane?.id) return;
            const pid = cssEscape(tabPane.id);
            const sel = `[data-bs-target="#${pid}"], [href="#${pid}"], [data-section-target="#${pid}"]`;
            const tabBtn = form?.querySelector?.(sel) || document.querySelector?.(sel);
            if (tabBtn && root.bootstrap?.Tab) {
                try { root.bootstrap.Tab.getOrCreateInstance(tabBtn).show(); } catch { tabBtn.click?.(); }
            } else tabBtn?.click?.();
            if (!tabPane.classList.contains("active")) {
                tabPane.parentElement?.querySelectorAll?.(".tab-pane.active")
                    ?.forEach((p) => p.classList.remove("show", "active"));
                tabPane.classList.add("show", "active");
                tabBtn?.classList.add("active");
                tabBtn?.setAttribute?.("aria-selected", "true");
            }
        };
        const focusInvalidField = (field) => {
            if (!field) return;
            if (field.classList?.contains("tomselected") && field.tomselect) {
                try { field.tomselect.focus(); return; } catch (err) { root.AmmonlyDebug?.(err); }
            }
            try {
                field.focus?.({ preventScroll: true });
                if (typeof field.select === "function" && field.type !== "button") field.select();
            } catch (err) { root.AmmonlyDebug?.(err); }
            field.scrollIntoView?.({ behavior: "smooth", block: "center" });
        };
        const createAlertBanner = (errors) => {
            const cls = "alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 mb-2 shadow-sm";
            const box = Object.assign(document.createElement("div"), { className: cls });
            box.setAttribute("role", "alert");
            const icon = Object.assign(document.createElement("i"), {
                className: "bi bi-exclamation-triangle-fill fs-4 flex-shrink-0 text-danger",
            });
            icon.setAttribute("aria-hidden", "true");
            const col = Object.assign(document.createElement("div"), { className: "flex-grow-1 small" });
            errors.forEach((m) => col.appendChild(Object.assign(document.createElement("div"), {
                textContent: String(m ?? ""),
            })));
            const closeBtn = Object.assign(document.createElement("button"), {
                type: "button", className: "btn-close",
            });
            closeBtn.setAttribute("data-bs-dismiss", "alert");
            closeBtn.setAttribute("aria-label", __t("Close"));
            box.append(icon, col, closeBtn);
            return box;
        };
        const partitionErrors = (form, errors) => {
            const fieldErrors = [];
            const unmappedErrors = [];
            for (const [rawKey, rawMsg] of Object.entries(errors || {})) {
                const cleanKey = normalizeFieldKey(rawKey);
                const msg = Array.isArray(rawMsg) ? rawMsg.join(", ") : String(rawMsg);
                if (cleanKey && form?.querySelector?.(fieldSelector(cleanKey))) {
                    fieldErrors.push({ key: cleanKey, msg });
                } else unmappedErrors.push(msg);
            }
            return { fieldErrors, unmappedErrors };
        };
        const hasRemainingFieldErrors = (form) => Boolean(
            (form?.querySelector?.(VIEW_SCOPE_SEL) || form)?.querySelectorAll?.(INVALID_GROUP_SEL)?.length
        );
        return {
            cssEscape, normalizeFieldKey, fieldSelector, getFieldLabel, applyFieldError, clearFieldError,
            clearFormErrors, updateTabErrorBadges, activateTabForField, focusInvalidField, createAlertBanner,
            partitionErrors, hasRemainingFieldErrors,
        };
    }

    const getCore = () => root.AmmonlyFormValidationCore || (root.AmmonlyFormValidationCore = createStandaloneCore());
    const getAlertContainer = (form) => document.getElementById("form-alert-container")
        || form?.querySelector?.(".modal-alert-container");
    const parseTimestamp = (val) =>
        (root.AmmonlyAdvancedUiTypes?.parseDateTime || ((v) => new Date(v)))(val)?.getTime?.() ?? Number.NaN;

    function clearFormErrors(form) {
        getCore().clearFormErrors(form, getAlertContainer(form));
    }

    function validateJsonTextarea(input, fieldKey) {
        const isJson = fieldKey === "visible_fields"
            || input.dataset?.uitype === "json" || input.classList.contains("engine-json-editor");
        if (!isJson || !input.value?.trim()) return null;
        try { JSON.parse(input.value.trim()); return null; } catch { return __t("Entered value is not valid JSON."); }
    }

    function validateDateRelations(input) {
        const core = getCore();
        const afterKey = input.dataset?.afterOrEqual;
        const maxHours = input.dataset?.maxDurationHours ? Number.parseFloat(input.dataset.maxDurationHours) : null;
        if ((!afterKey && !maxHours) || !input.value) return null;
        const refKey = afterKey || "start_date";
        const refInput = input.closest("form")?.querySelector(`[name="${core.cssEscape(refKey)}"]`);
        if (!refInput?.value) return null;
        const [t1, t2] = [parseTimestamp(refInput.value), parseTimestamp(input.value)];
        if (Number.isNaN(t1) || Number.isNaN(t2)) return null;
        if (afterKey && t2 < t1) {
            return `${__t("Value must be later than or equal to field \"")}${core.getFieldLabel(refInput, afterKey)}”.`;
        }
        if (maxHours && maxHours > 0 && ((t2 - t1) / 3600000) > maxHours) {
            return `${__t("Duration cannot exceed")} ${maxHours} ${__t("hrs.")}`;
        }
        return null;
    }

    function updateDurationHoursField(form, endInput) {
        if (!form || !endInput) return;
        const durationInput = form.querySelector('[name="duration_hours"], #field-duration_hours');
        if (!durationInput || durationInput.disabled) return;
        const refKey = getCore().cssEscape(endInput.dataset?.afterOrEqual || "start_date");
        const startInput = form.querySelector(`[name="${refKey}"]`);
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
        const isReq = input.required || (input.type === "hidden" && input.dataset?.required === "1");
        if (isReq && !input.value?.trim()) {
            return `${__t("Field \"")}${getCore().getFieldLabel(input, fieldKey)}${__t("\" is required.")}`;
        }
        return validateDateRelations(input) || validateJsonTextarea(input, fieldKey);
    }

    function validateClientSide(form) {
        const core = getCore();
        const errors = {};
        form.querySelectorAll("input, select, textarea").forEach((input) => {
            const error = validateSingleInput(input);
            const cleanKey = core.normalizeFieldKey(input.name, input.id);
            if (error && cleanKey && !errors[cleanKey]) errors[cleanKey] = error;
        });
        return errors;
    }

    function highlightInvalidField(form, cleanKey, errorMsg) {
        return getCore().applyFieldError(form, cleanKey, errorMsg, { fallbackParent: true });
    }

    function updateTabErrorBadges(form) {
        getCore().updateTabErrorBadges(form);
    }

    function shakeFormContainer(form) {
        const el = form.closest(".modal-content, .modal-dialog, .card, .engine-modal-content") || form;
        el.classList.remove("engine-form-shake");
        el.getBoundingClientRect?.();
        el.classList.add("engine-form-shake");
        setTimeout(() => el.classList.remove("engine-form-shake"), 600);
    }

    function displayFormErrors(form, errors) {
        const core = getCore();
        clearFormErrors(form);
        const alertBox = getAlertContainer(form);
        const { fieldErrors, unmappedErrors } = core.partitionErrors(form, errors);
        if (alertBox) {
            alertBox.replaceChildren();
            const showUnmapped = unmappedErrors.length > 0;
            if (showUnmapped) {
                alertBox.className = "mb-3";
                alertBox.appendChild(core.createAlertBanner(unmappedErrors, "danger"));
            }
            alertBox.classList.toggle("d-none", !showUnmapped);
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
        core.updateTabErrorBadges(form);
        if (firstInvalid) {
            core.activateTabForField(form, firstInvalid);
            core.focusInvalidField(firstInvalid);
            setTimeout(() => core.focusInvalidField(firstInvalid), 150);
        }
    }

    function initFormValidationListeners(form) {
        const handleFieldInteraction = (target) => {
            const core = getCore();
            const cleanKey = core.normalizeFieldKey(target.name, target.id);
            if (!cleanKey) return;
            if (Boolean(target.value?.trim())) {
                core.clearFieldError(form, cleanKey);
                if (target.dataset?.passwordField === "true") {
                    form.querySelector('[id^="password-row-"]')?.classList.remove("is-invalid", "border-danger");
                }
            }
            core.updateTabErrorBadges(form);
            if (!core.hasRemainingFieldErrors(form)) {
                form.classList.remove("engine-form-spotlight-active");
                form.closest(".modal-dialog")?.classList.remove("modal-dialog-spotlight");
            }
        };
        const onEvent = (e) => e.target?.matches?.("input, select, textarea") && handleFieldInteraction(e.target);
        form.addEventListener("input", onEvent);
        form.addEventListener("change", onEvent);
    }

    function displaySuccessAlert(message) {
        const alertBox = getAlertContainer();
        if (!alertBox) return;
        const okIcon = Object.assign(document.createElement("i"), {
            className: "bi bi-check-circle-fill fs-3 text-success",
        });
        okIcon.setAttribute("aria-hidden", "true");
        const okText = Object.assign(document.createElement("div"), {
            className: "text-success small fw-medium", textContent: message,
        });
        alertBox.className = "alert alert-success alert-dismissible mb-3 shadow-sm d-flex align-items-center gap-2";
        alertBox.replaceChildren(okIcon, okText);
        alertBox.classList.remove("d-none");
    }

    root.AmmonlyRecordFormValidation = Object.freeze({
        clearFormErrors, validateSingleInput, validateClientSide, displayFormErrors,
        highlightInvalidField, updateDurationHoursField, updateTabErrorBadges,
        initFormValidationListeners, displaySuccessAlert,
    });
})(globalThis);
