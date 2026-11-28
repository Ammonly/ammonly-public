/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - Main Coordinator.
 *
 * Coordinates record form lifecycles, integrates TomSelect inputs, client-side validation,
 * AJAX submissions, modal/standard redirects, and interactive widgets.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Retrieves CSRF token from document meta tag.
     *
     * @returns {string} CSRF token.
     */
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta?.content) {
            return meta.content;
        }
        const input = document.querySelector('input[name="_csrf"]');
        return input ? input.value : "";
    }

    function setSubmitButtonLoading(submitBtn, isLoading) {
        if (!submitBtn) {
            return;
        }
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
            const response = await fetch(actionUrl, {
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

    function attachGlobalClickDelegation() {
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
        form.addEventListener("input", () => markFormDirty(form));
        form.addEventListener("change", () => markFormDirty(form));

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
        } catch (err) {
            console.warn("[AmmonlyRecordForm] Widgets init warning:", err);
        }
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
        if (document.getElementById("engine-record-form-col")) {
            let savedMode = "docked";
            try {
                savedMode = localStorage.getItem("ammonly_create_page_layout_mode") || "docked";
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
            applyPageLayoutMode(savedMode);
        }
        attachGlobalClickDelegation();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }

    document.addEventListener("htmx:afterOnLoad", (e) => {
        const modalForm = e.detail?.target?.querySelector?.("form")
            || e.detail?.elt?.querySelector?.("form");
        if (modalForm) {
            initForm(modalForm);
        }
    });

    root.AmmonlyRecordForm = Object.freeze({
        init,
        initForm,
        handleFormSubmit,
        getCsrfToken,
        applyPageLayoutMode,
    });
})(globalThis);
