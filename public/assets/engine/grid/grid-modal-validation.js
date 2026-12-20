/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-modal-validation.js
 * @description DataGrid Modal form validation adapter delegating XSS-safe DOM error highlighting,
 *   `cssEscape`, ARIA lifecycle, and tab error badges to `AmmonlyFormValidationCore`.
 * @module EngineGrid/ModalValidation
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
            const txt = input?.closest?.(ROW_SEL)
                ?.querySelector?.(".engine-field-label-text, label:not(.visually-hidden)")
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
        const upsertPointerHint = (row, cleanKey, errorMsg, shakeRow) => {
            if (!row) return;
            row.classList.add("is-invalid");
            if (shakeRow) {
                row.classList.add("shake-invalid");
                setTimeout(() => row.classList.remove("shake-invalid"), 400);
            }
            const existing = row.querySelector(".engine-field-pointer-hint");
            if (existing) {
                const txt = existing.querySelector(".engine-pointer-text");
                if (txt && errorMsg) txt.textContent = errorMsg;
                return;
            }
            const hint = document.createElement("div");
            hint.className = "engine-field-pointer-hint";
            hint.id = `hint-${cleanKey}`;
            hint.setAttribute("aria-hidden", "true");
            const arrow = document.createElement("i");
            arrow.className = "bi bi-arrow-left-circle-fill engine-pointer-arrow";
            const txt = document.createElement("span");
            txt.className = "engine-pointer-text";
            txt.textContent = errorMsg || __t("Required field");
            hint.append(arrow, txt);
            row.appendChild(hint);
        };
        const applyFieldError = (form, cleanKey, rawError, options = {}) => {
            if (!form || !cleanKey) return null;
            const k = cssEscape(cleanKey);
            const errorMsg = Array.isArray(rawError) ? rawError.join(", ") : String(rawError?.message ?? rawError);
            const inputs = form.querySelectorAll(fieldSelector(cleanKey));
            let firstVisible = null;
            inputs.forEach((input) => {
                input.classList.add("is-invalid");
                input.setAttribute?.("aria-invalid", "true");
                input.tomselect?.control?.classList.add("is-invalid");
                input.tomselect?.wrapper?.classList.add("is-invalid");
                upsertPointerHint(input.closest?.(ROW_SEL), cleanKey, errorMsg, Boolean(options.shakeRow));
                const errId = `error-${cleanKey}`;
                const cur = input.getAttribute?.("aria-describedby") || "";
                if (!cur.split(/\s+/).includes(errId)) {
                    input.setAttribute?.("aria-describedby", cur ? `${cur} ${errId}` : errId);
                }
                if (!firstVisible && !input.closest?.(".d-none, [hidden]") && !input.disabled) firstVisible = input;
            });
            form.querySelectorAll(`#password-row-${k}, [id^="password-row-${k}"]`)
                ?.forEach((r) => r.classList.add("is-invalid", "border-danger"));
            form.querySelectorAll(`#error-${k}`)?.forEach((fb) => {
                fb.textContent = errorMsg;
                fb.style?.removeProperty?.("display");
                fb.classList.remove("d-none", "visually-hidden");
            });
            return firstVisible || inputs[0] || null;
        };
        const clearFieldError = (form, cleanKey) => {
            if (!form || !cleanKey) return;
            const k = cssEscape(cleanKey);
            form.querySelectorAll(fieldSelector(cleanKey)).forEach((inp) => {
                inp.classList.remove("is-invalid");
                inp.removeAttribute?.("aria-invalid");
                inp.tomselect?.control?.classList.remove("is-invalid");
                inp.tomselect?.wrapper?.classList.remove("is-invalid");
                unlinkDesc(inp, `error-${cleanKey}`);
                const grp = inp.closest?.(ROW_SEL);
                grp?.classList.remove("is-invalid", "shake-invalid");
                grp?.querySelector?.(".engine-field-pointer-hint")?.remove();
            });
            form.querySelectorAll(`#password-row-${k}, [id^="password-row-${k}"]`)
                ?.forEach((r) => r.classList.remove("is-invalid", "border-danger"));
            form.querySelectorAll(`#error-${k}`)?.forEach((fb) => {
                fb.textContent = "";
                fb.style?.removeProperty?.("display");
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
            form.querySelectorAll(".is-invalid, .shake-invalid, .has-validation-error, [id^='password-row-']")
                .forEach((el) => {
                    el.classList.remove("is-invalid", "shake-invalid", "has-validation-error", "border-danger");
                    el.removeAttribute?.("aria-invalid");
                    unlinkDesc(el, null);
                });
            form.querySelectorAll(".ts-wrapper.is-invalid").forEach((el) => el.classList.remove("is-invalid"));
            form.querySelectorAll(".invalid-feedback").forEach((fb) => {
                fb.textContent = "";
                fb.style?.removeProperty?.("display");
                fb.classList.add("d-none");
                fb.classList.remove("visually-hidden");
            });
            if (alertBox) {
                if (typeof alertBox.replaceChildren === "function") alertBox.replaceChildren();
                else alertBox.textContent = "";
                alertBox.classList.add("d-none");
            }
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
            const pane = field?.closest?.(".tab-pane");
            if (!pane?.id || pane.classList.contains("active")) return;
            const pid = cssEscape(pane.id);
            const btn = form?.querySelector?.(`[data-bs-target="#${pid}"], [href="#${pid}"]`);
            if (btn) root.bootstrap?.Tab ? root.bootstrap.Tab.getOrCreateInstance(btn).show() : btn.click?.();
        };
        const focusInvalidField = (target) => {
            if (!target) return;
            if (target.classList?.contains("tomselected") && target.tomselect) {
                try { target.tomselect.focus(); return; } catch (err) { root.AmmonlyDebug?.(err); }
            }
            try {
                target.focus?.({ preventScroll: true });
                if (typeof target.select === "function" && target.type !== "button") target.select();
            } catch (err) { root.AmmonlyDebug?.(err); }
            target.scrollIntoView?.({ behavior: "smooth", block: "center" });
        };
        const createAlertBanner = (messages) => {
            const box = document.createElement("div");
            box.className = "alert alert-danger alert-dismissible fade show "
                + "d-flex align-items-center gap-2 mb-2 shadow-sm";
            box.setAttribute("role", "alert");
            const icon = document.createElement("i");
            icon.className = "bi bi-exclamation-triangle-fill fs-4 flex-shrink-0 text-danger";
            icon.setAttribute("aria-hidden", "true");
            const col = document.createElement("div");
            col.className = "flex-grow-1 small";
            messages.forEach((m) => {
                const line = document.createElement("div");
                line.textContent = String(m ?? "");
                col.appendChild(line);
            });
            const closeBtn = document.createElement("button");
            closeBtn.type = "button";
            closeBtn.className = "btn-close";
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
                const msg = Array.isArray(rawMsg) ? rawMsg.join(", ") : String(rawMsg?.message ?? rawMsg ?? "");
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

    function clearModalErrors(form) {
        if (!form) return;
        const alertContainer = document.getElementById("modal-form-alert-container")
            || form.querySelector?.("#modal-form-alert-container");
        getCore().clearFormErrors(form, alertContainer);
    }

    function applyFieldValidationError(cleanKey, errVal, form) {
        return getCore().applyFieldError(form, cleanKey, errVal, { shakeRow: true });
    }

    function activateTabForField(firstInvalidField, form) {
        if (!firstInvalidField || !form) return;
        getCore().activateTabForField(form, firstInvalidField);
    }

    function shakeModalSurface(form) {
        const surface = form?.closest?.(".modal-content, .modal-dialog, .card, .engine-modal-content") || form;
        if (!surface) return;
        surface.classList.add("shake-invalid");
        setTimeout(() => surface.classList.remove("shake-invalid"), 400);
    }

    function highlightModalErrors(form, errors, alertBox) {
        if (!alertBox && !form) return;
        const core = getCore();
        shakeModalSurface(form);
        if (typeof errors === "string") {
            if (alertBox) {
                alertBox.className = "mb-3";
                alertBox.replaceChildren(core.createAlertBanner([errors], "danger"));
                alertBox.classList.remove("d-none");
            }
            return;
        }
        const { fieldErrors, unmappedErrors } = core.partitionErrors(form, errors);
        if (alertBox) {
            alertBox.replaceChildren();
            if (unmappedErrors.length > 0) {
                alertBox.className = "mb-3";
                alertBox.appendChild(core.createAlertBanner(unmappedErrors, "danger"));
                alertBox.classList.remove("d-none");
            } else {
                alertBox.classList.add("d-none");
            }
        }
        if (fieldErrors.length === 0) return;
        form?.classList.add("engine-form-spotlight-active");
        form?.closest?.(".modal-dialog")?.classList.add("modal-dialog-spotlight");
        let firstInvalidField = null;
        fieldErrors.forEach(({ key, msg }) => {
            const input = applyFieldValidationError(key, msg, form);
            if (input && !firstInvalidField) firstInvalidField = input;
        });
        core.updateTabErrorBadges(form);
        if (firstInvalidField) {
            activateTabForField(firstInvalidField, form);
            setTimeout(() => core.focusInvalidField(firstInvalidField), 120);
        }
    }

    function renderModalSubmitError(alertBox, errors) {
        highlightModalErrors(alertBox ? alertBox.closest?.("form") : null, errors, alertBox);
    }

    function setupModalInputClearHandlers(form) {
        if (!form || form.dataset?.validationBound) return;
        if (form.dataset) form.dataset.validationBound = "true";
        const clearField = (el) => {
            if (!el) return;
            const core = getCore();
            const fieldKey = core.normalizeFieldKey(el.name, el.id);
            if (!fieldKey) return;
            core.clearFieldError(form, fieldKey);
            core.updateTabErrorBadges(form);
            if (!core.hasRemainingFieldErrors(form)) {
                form.classList.remove("engine-form-spotlight-active");
                form.closest?.(".modal-dialog")?.classList.remove("modal-dialog-spotlight");
            }
        };
        form.addEventListener("input", (e) => clearField(e.target));
        form.addEventListener("change", (e) => clearField(e.target));
    }

    function validateDateOrder(input, form, fieldKey, errors) {
        const afterKey = input.dataset?.afterOrEqual;
        const startInput = afterKey ? form.querySelector(`[name="${getCore().cssEscape(afterKey)}"]`) : null;
        if (startInput?.value && input?.value && new Date(input.value) < new Date(startInput.value)) {
            errors[fieldKey] = __t("End date cannot be earlier than start date.");
            return false;
        }
        return true;
    }

    function validateSingleModalInput(input, form, errors) {
        if (input.disabled || input.type === "button" || input.type === "submit"
            || input.closest?.(".d-none, [hidden]")) return true;
        const core = getCore();
        const fieldKey = core.normalizeFieldKey(input.name, input.id);
        if (!fieldKey || fieldKey.startsWith("_")) return true;

        const isReq = input.required || input.hasAttribute?.("required") || input.dataset?.required === "1";
        if (isReq && !input.value?.trim()) {
            errors[fieldKey] = `${__t("Field \"")}${core.getFieldLabel(input, fieldKey)}${__t("\" is required.")}`;
            return false;
        }
        if (typeof input.checkValidity === "function" && !input.checkValidity()) {
            const lbl = core.getFieldLabel(input, fieldKey);
            errors[fieldKey] = input.validationMessage || `${__t("Field \"")}${lbl}${__t("\" is required.")}`;
            return false;
        }
        return validateDateOrder(input, form, fieldKey, errors);
    }

    function validateModalClientSide(form) {
        root.AmmonlyGridModalFormSync?.initUnifiedFormContainers?.(form);
        const errors = {};
        let isValid = true;
        form.querySelectorAll("input, select, textarea").forEach((input) => {
            if (!validateSingleModalInput(input, form, errors)) isValid = false;
        });
        return { isValid, errors };
    }

    function checkModalLinkRequirement(form, alertBox) {
        const wb = form.querySelector("#filter-link-warning-badge");
        if (wb && !wb.classList.contains("d-none") && alertBox) {
            const alertEl = document.createElement("div");
            alertEl.className = "alert alert-warning py-2 px-3 mb-3 small";
            alertEl.setAttribute("role", "alert");
            const icon = document.createElement("i");
            icon.className = "bi bi-exclamation-triangle me-1";
            icon.setAttribute("aria-hidden", "true");
            const text = document.createElement("span");
            text.textContent = __t("Selecting a link field is required.");
            alertEl.append(icon, text);
            if (typeof alertBox.replaceChildren === "function") alertBox.replaceChildren(alertEl);
            else { alertBox.textContent = ""; alertBox.appendChild?.(alertEl); }
            alertBox.classList.remove("d-none");
            return false;
        }
        return true;
    }

    root.AmmonlyGridModalValidation = {
        clearModalErrors, applyFieldValidationError, activateTabForField,
        highlightModalErrors, renderModalSubmitError, setupModalInputClearHandlers,
        validateModalClientSide, checkModalLinkRequirement,
    };
})(globalThis);
