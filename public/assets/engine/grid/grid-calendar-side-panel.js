/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Calendar Side Panel & Quick Form Synchronizer.
 * @package Ammonly\Engine\Assets
 */
(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function closeCalendarSidePanel(moduleName) {
        const sideCol = document.getElementById(`calendar-side-col-${moduleName}`);
        const mainCol = document.getElementById(`calendar-main-col-${moduleName}`);
        const formContainer = document.getElementById(`calendar-side-form-container-${moduleName}`);
        if (sideCol) sideCol.className = "col-12 col-lg-5 col-xl-4 col-xxl-3 engine-calendar-side-col d-none";
        if (mainCol) mainCol.className = "col engine-calendar-main-col";
        if (formContainer) formContainer.innerHTML = "";
        const ec = root.AmmonlyCalendar?.getInstance(moduleName);
        if (ec?.updateSize) setTimeout(() => ec.updateSize(), 50);
    }

    async function handleSidePanelSubmit(moduleName, form, onSaveCallback) {
        const utils = root.AmmonlyCalendarUtils;
        const submitBtns = form.querySelectorAll('button[type="submit"], .btn-save-record, .btn-save-and-close');
        const alertContainer = form.querySelector("#modal-form-alert-container")
            || form.querySelector(".modal-alert-container");
        submitBtns.forEach((btn) => {
            btn.disabled = true;
            btn.dataset.origHtml = btn.innerHTML;
            btn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status"></span>`
                + ` ${__t("Saving...")}`;
        });
        if (alertContainer) {
            clearDomNode(alertContainer);
            alertContainer.classList.add("d-none");
        }
        try {
            const formData = new FormData(form);
            const rawAction = form.getAttribute("action") || utils?.getModuleRouteUrl(moduleName) || `/${moduleName}`;
            const actionUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawAction) || rawAction;
            const res = await globalThis.AmmonlyApiClient.raw(actionUrl, {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-Token": utils?.getCsrfToken() || "",
                },
                body: formData,
            });
            if (res.ok) {
                closeCalendarSidePanel(moduleName);
                root.AmmonlyCalendar?.refetchEvents(moduleName);
                utils?.showNotification("success", __t("Event has been successfully saved."));
                if (typeof onSaveCallback === "function") onSaveCallback();
            } else {
                await renderSidePanelFormError(res, alertContainer, utils);
            }
        } catch (err) {
            console.error("[AmmonlyCalendarSidePanel] Submission error:", err);
            utils?.showNotification("error", __t("Connection error while saving."));
        } finally {
            submitBtns.forEach((btn) => {
                btn.disabled = false;
                if (btn.dataset.origHtml) btn.innerHTML = btn.dataset.origHtml;
            });
        }
    }

    async function renderSidePanelFormError(res, alertContainer, utils) {
        const ct = res.headers.get("content-type") || "";
        let errorMsg = __t("An error occurred while saving the event.");
        if (ct.includes("application/json")) {
            const json = await res.json();
            errorMsg = json.message || errorMsg;
        } else {
            const text = await res.text();
            const alertEl = new DOMParser().parseFromString(text, "text/html").querySelector(".alert");
            if (alertEl) errorMsg = alertEl.textContent.trim();
        }

        if (alertContainer) {
            alertContainer.className = "alert alert-danger p-2 mb-3 text-start";
            alertContainer.textContent = errorMsg;
            alertContainer.classList.remove("d-none");
        } else {
            utils?.showNotification("error", errorMsg);
        }
    }

    /**
     * Opens the calendar side panel and fetches the HTMX/HTML form.
     */
    async function openCalendarSidePanel(
        moduleName, defaultDate = null, startTime = null, endTime = null,
        isAllDay = false, recordId = null, parentId = null, status = null, prefillPayload = null
    ) {
        const utils = root.AmmonlyCalendarUtils;
        const sideCol = document.getElementById(`calendar-side-col-${moduleName}`);
        const mainCol = document.getElementById(`calendar-main-col-${moduleName}`);
        const formContainer = document.getElementById(`calendar-side-form-container-${moduleName}`);
        if (!sideCol || !mainCol || !formContainer) return;

        sideCol.className = "col-12 col-lg-5 col-xl-4 col-xxl-3 engine-calendar-side-col";
        sideCol.classList.remove("d-none");
        mainCol.className = "col engine-calendar-main-col";

        const ec = root.AmmonlyCalendar?.getInstance(moduleName);
        if (ec?.updateSize) setTimeout(() => ec.updateSize(), 50);

        formContainer.innerHTML = `
            <div class="d-flex align-items-center justify-content-center p-5 text-secondary">
                <span class="spinner-border spinner-border-sm me-2" role="status"></span>
                <span>${__t("Loading form...")}</span>
            </div>
        `;

        try {
            const formHtml = await fetchSidePanelFormHtml(
                moduleName, defaultDate, startTime, endTime, isAllDay, recordId, parentId, status, utils
            );
            renderSidePanelForm(
                moduleName, formContainer, formHtml, startTime, endTime, isAllDay, recordId, prefillPayload
            );
        } catch (err) {
            console.error("[AmmonlyCalendarSidePanel] Failed to open drawer:", err);
            formContainer.innerHTML = `
                <div class="alert alert-danger m-3 p-3">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    ${__t("Failed to load form.")}
                </div>
            `;
        }
    }

    function buildSidePanelQuery(defaultDate, startTime, endTime, isAllDay, parentId, status) {
        const q = new URLSearchParams({ modal: "1", view_mode: "drawer" });
        const entries = [
            ["default_date", defaultDate],
            ["start_time", startTime],
            ["end_time", endTime],
            ["is_all_day", isAllDay ? "1" : ""],
            ["parent_id", parentId ? String(parentId) : ""],
            ["status", status],
        ];
        entries.forEach(([k, v]) => {
            if (v) q.set(k, v);
        });
        return q.toString();
    }

    function resolveSidePanelEndpoint(moduleName, recordId, utils) {
        const rawBaseRoute = utils?.getModuleRouteUrl(moduleName) || `/${encodeURIComponent(moduleName)}`;
        const baseRoute = globalThis.AmmonlyUtils?.prefixPath?.(rawBaseRoute) || rawBaseRoute;
        if (!baseRoute.startsWith("/") || baseRoute.startsWith("//")) {
            throw new Error("Invalid calendar route");
        }
        const safeId = recordId != null && String(recordId).trim() !== ""
            ? String(recordId).trim()
            : null;
        if (safeId !== null && !/^\d+$/.test(safeId)) {
            throw new Error("Invalid record ID");
        }
        return safeId ? `${baseRoute}/${safeId}/edit` : `${baseRoute}/create`;
    }

    async function fetchSidePanelFormHtml(
        moduleName, defaultDate, startTime, endTime, isAllDay, recordId, parentId, status, utils
    ) {
        const endpoint = resolveSidePanelEndpoint(moduleName, recordId, utils);
        const query = buildSidePanelQuery(defaultDate, startTime, endTime, isAllDay, parentId, status);
        const res = await globalThis.AmmonlyApiClient.raw(`${endpoint}?${query}`, {
            credentials: "same-origin",
            headers: { "X-Requested-With": "XMLHttpRequest", Accept: "text/html, application/xhtml+xml" },
        });
        const loginUrl = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
        const redirector = globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector;
        if (res.status === 401 || res.status === 403) {
            redirector?.safeRedirect(loginUrl, loginUrl);
            return "";
        }
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const contentType = (res.headers?.get?.("content-type") || "").toLowerCase();
        if (contentType && !contentType.includes("text/html") && !contentType.includes("application/xhtml+xml")) {
            throw new Error("Unexpected response content type");
        }
        const text = await res.text();
        if (text.includes('id="login-form"') || text.includes('action="/login"')) {
            redirector?.safeRedirect(loginUrl, loginUrl);
            return "";
        }
        return text;
    }

    function applySidePanelInitialSchedule(form, startTime, endTime, isAllDay) {
        if (startTime) {
            form.querySelectorAll('[name="start_date"], #field-start_date').forEach((i) => { i.value = startTime; });
        }
        if (endTime) {
            form.querySelectorAll('[name="end_date"], #field-end_date').forEach((i) => { i.value = endTime; });
        }
        if (isAllDay) {
            form.querySelectorAll('[name="is_all_day"], #field-is_all_day').forEach((i) => { i.checked = true; });
        }
    }

    function bindSidePanelFormControls(moduleName, form, recordId) {
        form.addEventListener("submit", (e) => {
            e.preventDefault();
            handleSidePanelSubmit(moduleName, form);
        });
        form.querySelectorAll('[data-bs-dismiss="modal"], .btn-cancel-modal, .btn-secondary, .btn-close')
            .forEach((btn) => {
                btn.addEventListener("click", (e) => {
                    e.preventDefault();
                    closeCalendarSidePanel(moduleName);
                });
            });
        const expandBtn = form.querySelector(".btn-modal-expand-full");
        if (expandBtn) {
            expandBtn.addEventListener("click", (e) => {
                e.preventDefault();
                const route = expandBtn.dataset.routeUrl || `/${moduleName}`;
                const rawUrl = recordId ? `${route}/${recordId}/edit` : `${route}/create`;
                const fullUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
                const fallbackUrl = globalThis.AmmonlyUtils?.prefixPath?.(`/${moduleName}`) || `/${moduleName}`;
                globalThis.AmmonlySafeRedirector?.safeRedirect(fullUrl, fallbackUrl);
            });
        }
    }

    function applySidePanelPrefillPayload(form, prefillPayload) {
        if (!prefillPayload) return;
        globalThis.AmmonlyGridModalFormSync?.applyPayloadToForm?.(form, prefillPayload);
        Object.entries(prefillPayload).forEach(([k, v]) => {
            const safeKey = globalThis.CSS?.escape ? globalThis.CSS.escape(k) : k.replaceAll(/["\\]/g, "\\$&");
            const s = form.querySelector(`select[name="${safeKey}"], select[name="${safeKey}[]"]`);
            if (s?.tomselect && v) {
                try {
                    s.tomselect.setValue(v, true);
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            }
        });
    }

    function renderSidePanelForm(
        moduleName, formContainer, html, startTime, endTime, isAllDay, recordId, prefillPayload = null
    ) {
        const tempDiv = document.createElement("div");
        if (typeof globalThis.AmmonlyDom?.swapServerFragment === "function") {
            globalThis.AmmonlyDom.swapServerFragment(tempDiv, html, { processHtmx: false, dispatchAfterSwap: false });
        } else { tempDiv.innerHTML = html; }
        const form = tempDiv.querySelector("#record-modal-form") || tempDiv.querySelector("form");
        if (!form) {
            if (typeof globalThis.AmmonlyDom?.swapServerFragment === "function") {
                globalThis.AmmonlyDom.swapServerFragment(formContainer, html);
            } else { formContainer.innerHTML = html; }
            return;
        }
        const customizerEl = tempDiv.querySelector('[data-fields-customizer="1"]');
        applySidePanelInitialSchedule(form, startTime, endTime, isAllDay);
        setupSidePanelLayoutModes(moduleName, form, recordId);
        clearDomNode(formContainer);
        formContainer.appendChild(form);
        if (customizerEl && customizerEl !== form && !form.contains?.(customizerEl)) {
            formContainer.appendChild(customizerEl);
        }
        bindSidePanelFormControls(moduleName, form, recordId);
        initSidePanelPlugins(formContainer, form);
        applySidePanelPrefillPayload(form, prefillPayload);
    }

    function initSidePanelPlugins(container, form) {
        globalThis.AmmonlyGridModalFormSync?.initUnifiedFormContainers?.(form);
        globalThis.AmmonlyGridFilters?.initModalTomSelects?.(container);
        if (typeof globalThis.initEntityRelationSelects === "function") {
            globalThis.initEntityRelationSelects(container);
        }
        globalThis.AmmonlyRecordFieldsCustomizer?.init?.(container);
        globalThis.AmmonlyCalendarCreateSplitPreview?.init?.(container);
        globalThis.AmmonlyRecordForm?.initFormValidationListeners?.(form);
        globalThis.AmmonlyAdvancedUiTypees?.updateDurationHours?.(form);
        globalThis.AmmonlyEditorFullscreen?.syncAll?.();
        globalThis.htmx?.process?.(form);
    }

    function switchSidePanelToModalLayout(targetMode, moduleName, form, recordId) {
        const payload = globalThis.AmmonlyGridModalFormSync?.extractModalFormData
            ? globalThis.AmmonlyGridModalFormSync.extractModalFormData(form)
            : {};
        closeCalendarSidePanel(moduleName);
        const base = root.AmmonlyCalendarUtils?.getModuleRouteUrl(moduleName) || `/${moduleName}`;
        const endpoint = recordId ? `${base}/${recordId}/edit` : `${base}/create`;
        globalThis.AmmonlyGridModals?.openCreateModal(
            `${endpoint}?modal=1`,
            moduleName,
            () => root.AmmonlyCalendar?.refetchEvents(moduleName),
            recordId ? "edit" : "create",
            payload,
            targetMode
        );
    }

    function setupSidePanelLayoutModes(moduleName, form, recordId) {
        const group = form.querySelector(".engine-layout-mode-group");
        if (group) {
            group.querySelectorAll(".js-btn-layout-mode").forEach((b) => {
                const isDocked = b.dataset.layoutMode === "docked";
                b.classList.toggle("active", isDocked);
                b.disabled = isDocked;
                if (!isDocked) {
                    b.addEventListener("click", (e) => {
                        e.preventDefault();
                        switchSidePanelToModalLayout(b.dataset.layoutMode, moduleName, form, recordId);
                    });
                }
            });
        }
        form.querySelector(".btn-dock-to-sidebar")?.remove();
    }

    function toDateInstance(val) { return val instanceof Date ? val : new Date(val); }
    function resolveEndDateValue(startDt, end, isAllDay) {
        if (end) return toDateInstance(end);
        return new Date(startDt.getTime() + (isAllDay ? 86400000 : 3600000));
    }

    /**
     * Updates form date-time inputs when selecting a slot in embedded calendar.
     */
    function updateFormDateFields(start, end, isAllDay = false) {
        const recordForm = document.getElementById("record-form");
        if (!recordForm) return;

        const startInput = recordForm.querySelector('[name="start_date"], #field-start_date');
        const endInput = recordForm.querySelector('[name="end_date"], #field-end_date');
        const allDayCheckbox = recordForm.querySelector('[name="is_all_day"], #field-is_all_day');
        if (allDayCheckbox) allDayCheckbox.checked = Boolean(isAllDay);
        if (!start || !startInput) return;

        const startDt = toDateInstance(start);
        applyValueToInput(startInput, startDt, isAllDay);
        if (endInput) {
            applyValueToInput(endInput, resolveEndDateValue(startDt, end, isAllDay), isAllDay);
        }
    }

    function applyValueToInput(input, dt, allDay) {
        const type = (input.getAttribute("type") || "text").toLowerCase();
        const p = (n) => String(n).padStart(2, "0");
        const dateStr = `${dt.getFullYear()}-${p(dt.getMonth() + 1)}-${p(dt.getDate())}`;
        const timeStr = `${p(allDay ? 9 : dt.getHours())}:${p(allDay ? 0 : dt.getMinutes())}`;
        if (type === "date") {
            input.value = dateStr;
        } else if (type === "datetime-local") {
            input.value = `${dateStr}T${timeStr}`;
        } else {
            input.value = `${dateStr} ${timeStr}:00`;
        }
    }

    /**
     * Synchronizes status badge and input on single record edit form.
     */
    function updateCalendarFormFieldUI(action) {
        const badge = document.getElementById("cal-field-status-badge");
        const icon = document.getElementById("cal-field-status-icon");
        const label = document.getElementById("cal-field-status-label");
        const input = document.getElementById("field-status");
        if (!badge || !label || !input) return;

        const isDone = action === "completed";
        badge.className = `badge ${isDone ? "bg-success-lt" : "bg-secondary-lt"}`;
        if (icon) {
            icon.className = isDone ? "bi bi-check2-circle text-success me-1" : "bi bi-x-circle text-secondary me-1";
        }
        label.textContent = isDone ? __t("Completed") : __t("Cancelled");
        input.value = isDone ? "completed" : "cancelled";
    }

    root.AmmonlyCalendarSidePanel = Object.freeze({
        closeCalendarSidePanel,
        handleSidePanelSubmit,
        openCalendarSidePanel,
        updateFormDateFields,
        updateCalendarFormFieldUI,
    });
})(globalThis);
