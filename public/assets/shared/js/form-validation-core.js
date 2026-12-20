/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/form-validation-core.js
 * @description Shared XSS-safe DOM core for client/server form validation across Record Forms and DataGrid Modals.
 *   Enforces `cssEscape` on all dynamic field selectors, `aria-invalid` + `aria-describedby` lifecycle,
 *   `.invalid-feedback.d-none` toggling, TomSelect invalid states, tab error badges, and zero `innerHTML` writes.
 */
(function (root) {
    const __t = (s) => (root.AmmonlyUtils?.t || root.t)?.(s) ?? s;
    const VIEW_SCOPE_SEL = ".engine-quick-view-wrapper:not(.d-none), .engine-full-view-wrapper:not(.d-none)";
    const ROW_GROUP_SEL = ".engine-form-field-group, .engine-hero-title-group, .engine-descriptive-field-card";
    const INVALID_GROUP_SEL = ".engine-form-field-group.is-invalid, .engine-descriptive-field-card.is-invalid, "
        + ".engine-hero-title-group.is-invalid";

    function cssEscape(val) {
        const str = String(val ?? "");
        return typeof CSS !== "undefined" && typeof CSS.escape === "function"
            ? CSS.escape(str)
            : str.replace(/([^\w-])/g, "\\$1");
    }

    function normalizeFieldKey(rawKey, fallbackId = "") {
        if (rawKey) return String(rawKey).replace(/\[\]$/, "");
        return String(fallbackId || "").replace(/^(field|display|select|quick-field)-/, "").replace(/\[\]$/, "");
    }

    function fieldSelector(cleanKey) {
        const k = cssEscape(cleanKey);
        return `[name="${k}"], [name="${k}[]"], #field-${k}, `
            + `#quick-field-${k}, #display-${k}, #select-${k}, [data-field-key="${k}"]`;
    }

    function getFieldLabel(input, fieldKey) {
        if (input?.dataset?.label) return input.dataset.label;
        const row = input?.closest?.(ROW_GROUP_SEL);
        const labelEl = row?.querySelector?.(".engine-field-label-text, label:not(.visually-hidden)");
        const txt = labelEl?.textContent?.trim().replace(/[:*]/g, "").trim();
        if (txt) return txt;
        const placeholder = input?.getAttribute?.("placeholder");
        return (placeholder && !placeholder.startsWith("••••")) ? placeholder : fieldKey;
    }

    function linkAriaDescribedBy(input, errId) {
        if (!input?.setAttribute || !errId) return;
        const cur = input.getAttribute?.("aria-describedby") || "";
        const tokens = cur.split(/\s+/).filter(Boolean);
        if (!tokens.includes(errId)) {
            tokens.push(errId);
            input.setAttribute("aria-describedby", tokens.join(" "));
        }
    }

    function unlinkAriaDescribedBy(input, errId = null) {
        if (!input?.getAttribute) return;
        const cur = input.getAttribute("aria-describedby") || "";
        if (!cur) return;
        const next = cur.split(/\s+/).filter((tok) => {
            if (!tok) return false;
            return errId ? tok !== errId : !tok.startsWith("error-");
        });
        if (next.length > 0) input.setAttribute("aria-describedby", next.join(" "));
        else input.removeAttribute?.("aria-describedby");
    }

    function ensureFieldHint(row, cleanKey, errorMsg, shakeRow = false) {
        if (!row) return;
        row.classList.add("is-invalid");
        if (shakeRow) {
            row.classList.add("shake-invalid");
            setTimeout(() => row.classList.remove("shake-invalid"), 400);
        }
        const existing = row.querySelector?.(".engine-field-pointer-hint");
        if (existing) {
            const existingTxt = existing.querySelector?.(".engine-pointer-text");
            if (existingTxt && errorMsg) existingTxt.textContent = errorMsg;
            return;
        }
        const hint = document.createElement("div");
        hint.className = "engine-field-pointer-hint";
        hint.id = `hint-${cleanKey}`;
        hint.setAttribute("aria-hidden", "true");
        const arrow = document.createElement("i");
        arrow.className = "bi bi-arrow-left-circle-fill engine-pointer-arrow";
        arrow.setAttribute("aria-hidden", "true");
        const txt = document.createElement("span");
        txt.className = "engine-pointer-text";
        txt.textContent = errorMsg || __t("Required field");
        hint.append(arrow, txt);
        row.appendChild(hint);
    }

    function markTomSelectValidity(input, isInvalid) {
        const method = isInvalid ? "add" : "remove";
        input?.tomselect?.control?.classList?.[method]?.("is-invalid");
        input?.tomselect?.wrapper?.classList?.[method]?.("is-invalid");
    }

    function applyFieldError(form, cleanKey, rawError, options = {}) {
        if (!form || !cleanKey) return null;
        const k = cssEscape(cleanKey);
        const errorMsg = Array.isArray(rawError)
            ? rawError.join(", ")
            : String(rawError?.message ?? rawError ?? "");
        const inputs = form.querySelectorAll(fieldSelector(cleanKey));
        let firstVisibleInput = null;
        const focusSel = "input:not([type='hidden']), select, textarea";

        inputs.forEach((input) => {
            input.classList.add("is-invalid");
            input.setAttribute?.("aria-invalid", "true");
            markTomSelectValidity(input, true);
            const row = input.closest?.(ROW_GROUP_SEL) || (options.fallbackParent ? input.parentElement : null);
            ensureFieldHint(row, cleanKey, errorMsg, Boolean(options.shakeRow));
            linkAriaDescribedBy(input, `error-${cleanKey}`);

            const focusEl = input.matches?.(focusSel) ? input : (input.querySelector?.(focusSel) || input);
            if (!firstVisibleInput && focusEl && !focusEl.closest?.(".d-none, [hidden]") && !focusEl.disabled) {
                firstVisibleInput = focusEl;
            }
        });

        form.querySelectorAll(`#password-row-${k}, [id^="password-row-${k}"]`).forEach((pwdRow) => {
            pwdRow.classList.add("is-invalid", "border-danger");
            pwdRow.closest?.(".engine-form-field-group")?.classList.add("is-invalid");
        });
        form.querySelectorAll(`#error-${k}`).forEach((fb) => {
            fb.textContent = errorMsg;
            fb.style?.removeProperty?.("display");
            fb.classList.remove("d-none", "visually-hidden");
        });

        return firstVisibleInput || inputs[0] || null;
    }

    function clearFieldError(form, cleanKey) {
        if (!form || !cleanKey) return;
        const k = cssEscape(cleanKey);
        const errId = `error-${cleanKey}`;
        form.querySelectorAll(fieldSelector(cleanKey)).forEach((inp) => {
            inp.classList.remove("is-invalid");
            inp.removeAttribute?.("aria-invalid");
            markTomSelectValidity(inp, false);
            unlinkAriaDescribedBy(inp, errId);
            const grp = inp.closest?.(ROW_GROUP_SEL);
            grp?.classList.remove("is-invalid", "shake-invalid");
            grp?.querySelector?.(".engine-field-pointer-hint")?.remove();
        });
        form.querySelectorAll(`#password-row-${k}, [id^="password-row-${k}"]`).forEach((pwdRow) => {
            pwdRow.classList.remove("is-invalid", "border-danger");
        });
        form.querySelectorAll(`#error-${k}`).forEach((fb) => {
            fb.textContent = "";
            fb.style?.removeProperty?.("display");
            fb.classList.add("d-none");
            fb.classList.remove("visually-hidden");
        });
    }

    function clearFormErrors(form, alertBox = null) {
        if (!form) return;
        if (form.dataset) delete form.dataset.lastTourIndex;
        form.classList.remove("engine-form-spotlight-active");
        form.closest?.(".modal-dialog")?.classList.remove("modal-dialog-spotlight");
        form.querySelectorAll(".engine-field-pointer-hint, .engine-tab-error-badge").forEach((el) => el.remove());
        form.querySelectorAll(".is-invalid, .shake-invalid, .has-validation-error, [id^='password-row-']")
            .forEach((el) => {
                el.classList.remove("is-invalid", "shake-invalid", "has-validation-error", "border-danger");
                el.removeAttribute?.("aria-invalid");
                unlinkAriaDescribedBy(el, null);
                markTomSelectValidity(el, false);
            });
        form.querySelectorAll(".ts-wrapper.is-invalid").forEach((el) => el.classList.remove("is-invalid"));
        form.querySelectorAll(".invalid-feedback").forEach((fb) => {
            fb.textContent = "";
            fb.style?.removeProperty?.("display");
            fb.classList.add("d-none");
            fb.classList.remove("visually-hidden");
        });
        document.querySelectorAll?.(".engine-section-tab-btn.has-validation-error, .engine-tab-error-badge")
            ?.forEach((el) => {
                el.classList.remove("has-validation-error");
                if (el.tagName !== "BUTTON") el.remove();
            });
        if (alertBox) {
            if (typeof alertBox.replaceChildren === "function") alertBox.replaceChildren();
            else alertBox.textContent = "";
            alertBox.classList.add("d-none");
        }
    }

    function tabTriggerSelector(paneId) {
        const pid = cssEscape(paneId);
        return `[data-bs-target="#${pid}"], [href="#${pid}"], [data-section-target="#${pid}"]`;
    }

    function updateTabErrorBadges(form) {
        if (!form) return;
        const scope = form.querySelector(VIEW_SCOPE_SEL) || form;
        scope.querySelectorAll(".tab-pane").forEach((pane) => {
            if (!pane.id) return;
            const count = pane.querySelectorAll(INVALID_GROUP_SEL).length;
            const sel = tabTriggerSelector(pane.id);
            const tabBtn = form.querySelector(sel) || document.querySelector?.(sel);
            if (!tabBtn) return;
            tabBtn.classList.toggle("has-validation-error", count > 0);
            let badge = tabBtn.querySelector(".engine-tab-error-badge");
            if (count > 0) {
                if (!badge) {
                    badge = document.createElement("span");
                    badge.className = "badge bg-danger text-white rounded-pill ms-1 engine-tab-error-badge";
                    tabBtn.appendChild(badge);
                }
                badge.textContent = String(count);
            } else {
                badge?.remove();
            }
        });
    }

    function activateTabForField(form, field) {
        const tabPane = field?.closest?.(".tab-pane");
        if (!tabPane || !tabPane.id) return;
        const sel = tabTriggerSelector(tabPane.id);
        const tabBtn = form?.querySelector?.(sel) || document.querySelector?.(sel);
        if (tabBtn && root.bootstrap?.Tab) {
            try { root.bootstrap.Tab.getOrCreateInstance(tabBtn).show(); } catch { tabBtn.click?.(); }
        } else {
            tabBtn?.click?.();
        }
        if (!tabPane.classList.contains("active")) {
            tabPane.parentElement?.querySelectorAll?.(".tab-pane.active")
                ?.forEach((p) => p.classList.remove("show", "active"));
            tabPane.classList.add("show", "active");
            tabBtn?.parentElement?.parentElement?.querySelectorAll?.(".nav-link.active")
                ?.forEach((b) => { b.classList.remove("active"); b.setAttribute?.("aria-selected", "false"); });
            tabBtn?.classList.add("active");
            tabBtn?.setAttribute?.("aria-selected", "true");
        }
    }

    function focusInvalidField(field) {
        if (!field) return;
        if (field.classList?.contains("tomselected") && field.tomselect) {
            try { field.tomselect.focus(); return; } catch (err) { root.AmmonlyDebug?.(err); }
        }
        try {
            field.focus?.({ preventScroll: true });
            if (typeof field.select === "function" && field.type !== "button") field.select();
        } catch (err) { root.AmmonlyDebug?.(err); }
        field.scrollIntoView?.({ behavior: "smooth", block: "center" });
    }

    function createAlertBanner(messages, variant = "danger") {
        const isWarn = variant === "warning";
        const box = document.createElement("div");
        box.className = `alert alert-${variant} alert-dismissible fade show `
            + "d-flex align-items-center gap-2 mb-2 shadow-sm";
        box.setAttribute("role", "alert");
        const icon = document.createElement("i");
        icon.className = isWarn
            ? "bi bi-exclamation-triangle fs-5 flex-shrink-0"
            : "bi bi-exclamation-triangle-fill fs-4 flex-shrink-0 text-danger";
        icon.setAttribute("aria-hidden", "true");
        const col = document.createElement("div");
        col.className = "flex-grow-1 small";
        (Array.isArray(messages) ? messages : [messages]).forEach((msg) => {
            const line = document.createElement("div");
            line.textContent = String(msg ?? "");
            col.appendChild(line);
        });
        const closeBtn = document.createElement("button");
        closeBtn.type = "button";
        closeBtn.className = "btn-close";
        closeBtn.setAttribute("data-bs-dismiss", "alert");
        closeBtn.setAttribute("aria-label", __t("Close"));
        box.append(icon, col, closeBtn);
        return box;
    }

    function partitionErrors(form, errors) {
        const fieldErrors = [];
        const unmappedErrors = [];
        for (const [rawKey, rawMsg] of Object.entries(errors || {})) {
            const cleanKey = normalizeFieldKey(rawKey);
            const msg = Array.isArray(rawMsg) ? rawMsg.join(", ") : String(rawMsg?.message ?? rawMsg ?? "");
            if (cleanKey && form?.querySelector?.(fieldSelector(cleanKey))) {
                fieldErrors.push({ key: cleanKey, msg });
            } else {
                unmappedErrors.push(msg);
            }
        }
        return { fieldErrors, unmappedErrors };
    }

    function hasRemainingFieldErrors(form) {
        if (!form) return false;
        const scope = form.querySelector(VIEW_SCOPE_SEL) || form;
        return scope.querySelectorAll(INVALID_GROUP_SEL).length > 0;
    }

    root.AmmonlyFormValidationCore = Object.freeze({
        cssEscape,
        normalizeFieldKey,
        fieldSelector,
        getFieldLabel,
        linkAriaDescribedBy,
        unlinkAriaDescribedBy,
        ensureFieldHint,
        applyFieldError,
        clearFieldError,
        clearFormErrors,
        updateTabErrorBadges,
        activateTabForField,
        focusInvalidField,
        createAlertBanner,
        partitionErrors,
        hasRemainingFieldErrors,
    });
})(globalThis);
