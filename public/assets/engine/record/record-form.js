/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - Main Coordinator.
 * Coordinates record form lifecycles, TomSelect inputs, validation, AJAX submissions, and widgets.
 * @package Ammonly\Engine\Assets
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "") : "");

    function setSubmitButtonLoading(submitBtn, isLoading) {
        if (!submitBtn) return;
        submitBtn.disabled = isLoading;
        if (isLoading) {
            submitBtn.dataset.originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status"></span> `
                + `${__t("Saving...")}`;
        } else if (submitBtn.dataset.originalHtml) {
            submitBtn.innerHTML = submitBtn.dataset.originalHtml;
        }
    }

    /**
     * Handles record form submission via asynchronous Fetch API.
     *
     * @param {Event} event Form submit event.
     */
    async function handleFormSubmit(event) {
        event.preventDefault();
        const form = event.target;
        const validation = root.AmmonlyRecordFormValidation;
        const payloadHelper = root.AmmonlyRecordFormPayload;

        validation?.clearFormErrors(form);
        const clientErrors = validation?.validateClientSide(form) || {};
        if (Object.keys(clientErrors).length > 0) {
            validation?.displayFormErrors(form, clientErrors);
            return;
        }

        const submitBtn = document.getElementById("btn-submit-record")
            || form.querySelector('button[type="submit"]');
        const mode = form.dataset.mode || "create";
        const actionUrl = form.getAttribute("action") || "";
        const redirectUrl = form.dataset.redirectUrl || "/";

        setSubmitButtonLoading(submitBtn, true);

        try {
            const payload = payloadHelper?.extractFormData(form) || {};
            const response = await globalThis.AmmonlyApiClient.raw(actionUrl, {
                method: mode === "edit" ? "PUT" : "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    Accept: "application/json",
                },
                body: JSON.stringify(payload),
            });

            const json = await response.json().catch(() => ({}));
            if (response.ok && json.success) {
                handleSuccessResponse(form, mode, redirectUrl, json, payloadHelper);
            } else {
                validation?.displayFormErrors(form, payloadHelper?.resolveServerErrors(json) || {});
            }
        } catch (err) {
            console.error("[AmmonlyRecordForm] Submit error:", err);
            validation?.displayFormErrors(form, {
                general: __t("A server connection error occurred while saving."),
            });
        } finally {
            setSubmitButtonLoading(submitBtn, false);
        }
    }

    function handleSuccessResponse(form, mode, redirectUrl, json, payloadHelper) {
        clearFormDirty(form);
        const targetRedirect = payloadHelper?.computeTargetRedirect(form, mode, redirectUrl, json);
        const fallback = redirectUrl || "/";
        const safeRedirector = root.AmmonlySafeRedirector;

        if (form.closest(".modal")) {
            globalThis.dispatchEvent(new CustomEvent("ammonly:record-saved", { detail: json.data }));
            const bsModal = root.bootstrap?.Modal?.getInstance(form.closest(".modal"));
            if (bsModal) {
                bsModal.hide();
                return;
            }
        }

        if (safeRedirector && typeof safeRedirector.safeRedirect === "function") {
            safeRedirector.safeRedirect(targetRedirect, fallback);
        }
    }

    let delegationBound = false;

    function attachGlobalClickDelegation() {
        if (delegationBound) return;
        delegationBound = true;
        document.addEventListener("click", (e) => {
            const widgets = root.AmmonlyRecordFormWidgets;
            if (!widgets) {
                return;
            }

            if (e.target.closest(".engine-color-swatch-inline, .engine-color-swatch")) {
                widgets.handleColorSwatchClick(e);
            } else if (e.target.closest(".engine-icon-choice-btn")) {
                widgets.handleIconChoiceClick(e);
            } else if (e.target.closest(".engine-priority-step-btn, .btn-cal-status-opt")) {
                widgets.handlePriorityAndStatusOptions(e);
            } else if (e.target.closest(
                ".btn-cal-field-complete, .btn-cal-field-cancel, .btn-cal-field-postpone-opt"
            )) {
                widgets.handleCalendarActionClicks(e);
            } else if (e.target.closest(".btn-toggle-create-mode")) {
                handleModeToggleClick(e);
            } else if (e.target.closest(".js-btn-layout-mode")) {
                handlePageLayoutModeClick(e);
            } else if (e.target.closest(".engine-section-tab-btn")) {
                handleSectionTabClick(e);
            }
        });
    }

    function handleModeToggleClick(e) {
        const btn = e.target.closest(".btn-toggle-create-mode");
        const widgets = root.AmmonlyRecordFormWidgets;
        if (widgets && typeof widgets.cycleFieldsDisplayMode === "function") {
            widgets.cycleFieldsDisplayMode(btn, e);
        }
    }

    function applyLayoutColumns(formCol, tabsCol, mode) {
        if (mode === "center") {
            formCol.className = "engine-record-form-col col-12 col-xl-6 col-lg-8 mx-auto";
            if (tabsCol) tabsCol.className = "engine-record-tabs-col d-none";
            return;
        }
        if (mode === "side") {
            formCol.className = tabsCol
                ? "engine-record-form-col col-12 col-xl-4 col-lg-5 order-lg-2 ms-auto"
                : "engine-record-form-col col-12 col-xl-6 col-lg-8 ms-auto";
            if (tabsCol) tabsCol.className = "engine-record-tabs-col col-12 col-xl-8 col-lg-7 order-lg-1";
            return;
        }
        formCol.className = tabsCol
            ? "engine-record-form-col col-12 col-xl-4 col-lg-5 order-lg-1"
            : "engine-record-form-col col-12";
        if (tabsCol) tabsCol.className = "engine-record-tabs-col col-12 col-xl-8 col-lg-7 order-lg-2";
    }

    function applyPageLayoutMode(rawMode) {
        const formCol = document.getElementById("engine-record-form-col");
        if (!formCol) {
            return;
        }
        const tabsCol = document.getElementById("engine-record-tabs-col");
        const mode = rawMode === "center" || rawMode === "side" ? rawMode : "docked";
        applyLayoutColumns(formCol, tabsCol, mode);

        formCol.querySelectorAll(".engine-layout-mode-group .js-btn-layout-mode").forEach((btn) => {
            const isCur = btn.dataset.layoutMode === mode;
            btn.classList.toggle("active", isCur);
            btn.disabled = isCur;
        });

        try {
            localStorage.setItem("ammonly_create_page_layout_mode", mode);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        globalThis.dispatchEvent(new Event("resize"));
    }

    function handlePageLayoutModeClick(e) {
        const btn = e.target.closest(".js-btn-layout-mode");
        if (!btn || btn.disabled || btn.closest(".modal") || btn.closest('[id^="calendar-side-col-"]')) {
            return;
        }
        e.preventDefault();
        applyPageLayoutMode(btn.dataset.layoutMode || "docked");
    }

    function handleSectionTabClick(e) {
        const btn = e.target.closest(".engine-section-tab-btn");
        if (!btn) {
            return;
        }
        const targetSel = btn.dataset.bsTarget || btn.dataset.sectionTarget || btn.getAttribute("href");
        if (!targetSel || targetSel === "#") {
            return;
        }
        const scope = btn.closest(".engine-fields-mode-container, form, .card") || document;
        const pane = scope.querySelector(targetSel) || document.querySelector(targetSel);
        if (!pane) {
            return;
        }
        btn.closest(".nav")?.querySelectorAll(".nav-link").forEach((link) => {
            link.classList.toggle("active", link === btn);
            link.setAttribute("aria-selected", link === btn ? "true" : "false");
        });
        pane.closest(".tab-content")?.querySelectorAll(".js-section-pane").forEach((p) => {
            p.classList.toggle("show", p === pane);
            p.classList.toggle("active", p === pane);
        });
    }

    let isFormDirty = false;

    function markFormDirty(form) {
        if (!isFormDirty) {
            isFormDirty = true;
            const badge = form.querySelector('.engine-dirty-badge');
            if (badge) {
                badge.classList.remove('d-none');
            }
        }
    }

    function clearFormDirty(form) {
        isFormDirty = false;
        const badge = form?.querySelector?.('.engine-dirty-badge');
        if (badge) {
            badge.classList.add('d-none');
        }
    }

    globalThis.addEventListener("beforeunload", (e) => {
        if (isFormDirty) {
            e.preventDefault();
            e.returnValue = "";
        }
    });

    /**
     * Initializes record form listeners and interactive widgets.
     *
     * @param {HTMLFormElement} form Form element.
     */
    function initForm(form) {
        if (!form || form.dataset.formInitialized === "1") {
            return;
        }
        form.dataset.formInitialized = "1";

        form.addEventListener("submit", handleFormSubmit);
        form.addEventListener("input", () => { markFormDirty(form); evaluateDeclarativeDependencies(form); });
        form.addEventListener("change", () => { markFormDirty(form); evaluateDeclarativeDependencies(form); });

        try {
            root.AmmonlyRecordFormTomSelect?.initAll();
        } catch (err) {
            console.warn("[AmmonlyRecordForm] TomSelect init warning:", err);
        }
        try {
            root.AmmonlyRecordFormValidation?.initFormValidationListeners(form);
        } catch (err) {
            console.warn("[AmmonlyRecordForm] Validation init warning:", err);
        }
        try {
            root.AmmonlyRecordFormWidgets?.initUnifiedFormContainers(form);
            root.AmmonlyRecordFormWidgets?.applySessionPrefill(form);
            evaluateDeclarativeDependencies(form);
        } catch (err) {
            console.warn("[AmmonlyRecordForm] Widgets init warning:", err);
        }
    }

    function matchesFieldDepRule(rule, actual) {
        const expected = String(rule.source_value ?? rule.expected_value ?? rule.value ?? "").trim();
        const op = String(rule.operator || "eq").toLowerCase();
        if (op === "neq" || op === "!=") return actual !== expected;
        if (op === "not_empty") return actual !== "";
        if (op === "empty") return actual === "";
        return actual === expected;
    }

    function syncFieldDepRowVisibility(row, action, matched) {
        if (!row || (action !== "hide" && action !== "show")) return;
        const hideByDep = action === "hide" ? matched : !matched;
        row.dataset.depHidden = hideByDep ? "1" : "0";
        const hideExtra = row.dataset.prefHidden === "1" || row.classList.contains("engine-summary-hidden");
        row.classList.toggle("d-none", hideByDep || hideExtra);
    }

    function applySingleFieldDepRule(form, rule, readVal) {
        const src = String(rule.source_field || rule.controlling_field || "").trim();
        const tgt = String(rule.target_field || "").trim();
        if (!src || !tgt) return;
        const matched = matchesFieldDepRule(rule, readVal(src));
        const action = String(rule.action || rule.effect || "").toLowerCase();
        const selector = `[data-field-row="${CSS.escape(tgt)}"], [data-field-key="${CSS.escape(tgt)}"]`;
        const row = form.querySelector(selector)
            ?.closest(".js-engine-field-row, .engine-field-row, .mb-2, .col-12") || null;
        syncFieldDepRowVisibility(row, action, matched);
        const input = form.querySelector(`[name="${CSS.escape(tgt)}"]`);
        if ((action === "mandatory" || action === "require" || rule.is_mandatory) && input) {
            input.required = matched;
        }
    }

    function resolvePicklistAllowed(pRule, srcVal) {
        const rawMap = pRule.mapping_json || pRule.allowed_values_json || pRule.target_values;
        const parsed = typeof rawMap === "string" ? JSON.parse(rawMap || "{}") : (rawMap || {});
        if (pRule.source_value) {
            return String(pRule.source_value) === srcVal && Array.isArray(parsed) ? parsed.map(String) : null;
        }
        return Array.isArray(parsed?.[srcVal]) ? parsed[srcVal].map(String) : null;
    }

    function evaluateDeclarativeDependencies(form) {
        const holder = form.querySelector(".js-declarative-dependencies");
        if (!holder) return;
        let fieldDeps = [];
        let picklistDeps = [];
        try {
            fieldDeps = JSON.parse(holder.dataset.fieldDependencies || "[]") || [];
            picklistDeps = JSON.parse(holder.dataset.picklistDependencies || "[]") || [];
        } catch { return; }
        const readVal = (name) => {
            const el = form.elements?.namedItem?.(name) || form.querySelector(`[name="${CSS.escape(name)}"]`);
            if (!el) return "";
            if (el.type === "checkbox") return el.checked ? "1" : "0";
            return String(el.value ?? "").trim();
        };
        fieldDeps.forEach((rule) => applySingleFieldDepRule(form, rule, readVal));
        picklistDeps.forEach((pRule) => {
            const src = String(pRule.source_field || "").trim();
            const tgt = String(pRule.target_field || "").trim();
            const select = tgt ? form.querySelector(`select[name="${CSS.escape(tgt)}"]`) : null;
            const allowed = src && select ? resolvePicklistAllowed(pRule, readVal(src)) : null;
            if (!allowed || !select) return;
            Array.from(select.options).forEach((opt) => {
                if (opt.value !== "") opt.hidden = !allowed.includes(opt.value);
            });
        });
    }

    function init() {
        const recordForm = document.getElementById("record-form")
            || document.querySelector('form[data-module]:not([id*="filter"])');
        if (recordForm) {
            initForm(recordForm);
        } else {
            try {
                root.AmmonlyRecordFormTomSelect?.initAll();
                root.AmmonlyRecordFormWidgets?.initUnifiedFormContainers(document);
            } catch (err) {
                console.warn("[AmmonlyRecordForm] TomSelect init warning:", err);
            }
        }
        const formCol = document.getElementById("engine-record-form-col");
        const tabsCol = document.getElementById("engine-record-tabs-col");
        const hasCalSplit = Boolean(tabsCol?.querySelector?.('[data-cal-split-preview="1"]'));
        if (formCol && !hasCalSplit && formCol.querySelector?.(".engine-layout-mode-group")) {
            let savedMode = "docked";
            try { savedMode = localStorage.getItem("ammonly_create_page_layout_mode") || "docked"; } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
            applyPageLayoutMode(savedMode);
        }
        attachGlobalClickDelegation();
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
    else init();

    const handleDynamicSwap = (e) => {
        const scope = e?.detail?.target || e?.detail?.elt || e?.target || document;
        const modalForm = scope?.querySelector?.("form[data-module]:not([id*='filter'])");
        if (modalForm) initForm(modalForm);
        else init();
    };
    document.addEventListener("htmx:afterOnLoad", handleDynamicSwap);
    document.addEventListener("htmx:afterSwap", handleDynamicSwap);
    document.addEventListener("amm:surfaceSwapped", () => init());

    root.AmmonlyRecordForm = Object.freeze({
        init,
        initForm,
        handleFormSubmit,
        getCsrfToken,
        applyPageLayoutMode,
    });
})(globalThis);
