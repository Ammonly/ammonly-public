/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file quick-edit-modal.js
 * @description Centralized modal dialog coordinator for editing record fields across CRUD modules.
 * @module Engine/QuickEditModal
 */

(function () {
    const MODAL_ID = "engine-quick-edit-modal";
    let activeModalInstance = null;
    let activeContext = null;

    /** Retrieves CSRF token from document meta tag. */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /** Escapes unsafe HTML characters including quotes for attribute safety. */
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    /** Dispatches notification toast. */
    function notify(type, message, title = "") {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message, title);
        } else if (typeof globalThis.AmmonlyToast?.show === "function") {
            globalThis.AmmonlyToast.show(message, type);
        }
    }

    /** Ensures the modal DOM element exists and returns it. */
    function ensureModalElement() {
        let modalEl = document.getElementById(MODAL_ID);
        if (modalEl) {
            return modalEl;
        }

        const container = document.createElement("div");
        container.id = `${MODAL_ID}-container`;
        container.innerHTML = `
            <div class="modal fade engine-quick-edit-modal" id="${escapeHtml(MODAL_ID)}" tabindex="-1"
                 aria-labelledby="${escapeHtml(MODAL_ID)}-title" aria-hidden="true" data-bs-backdrop="static">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content shadow-lg border-secondary-subtle">
                        <div class="modal-header py-2.5 px-3 bg-body-tertiary border-bottom">
                            <div class="d-flex align-items-center gap-2">
                                <i class="bi bi-pencil-square text-primary fs-4" aria-hidden="true"></i>
                                <div>
                                    <h5 class="modal-title fs-5 fw-semibold m-0" id="${escapeHtml(MODAL_ID)}-title">
                                        Edit Field
                                    </h5>
                                    <div class="text-secondary small" id="${escapeHtml(MODAL_ID)}-subtitle"></div>
                                </div>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"
                                    aria-label="Close"></button>
                        </div>
                        <form id="${escapeHtml(MODAL_ID)}-form" class="m-0" novalidate>
                            <div class="modal-body py-3 px-3">
                                <div id="${escapeHtml(MODAL_ID)}-alert"
                                     class="alert alert-danger py-2 px-3 small d-none" role="alert"></div>
                                <div id="${escapeHtml(MODAL_ID)}-body"></div>
                            </div>
                            <div class="modal-footer py-2 px-3 bg-body-tertiary border-top d-flex
                                        justify-content-end align-items-center gap-2">
                                <button type="button" class="btn btn-ghost-secondary btn-sm"
                                        data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-primary btn-sm d-inline-flex
                                        align-items-center gap-1.5" id="${escapeHtml(MODAL_ID)}-submit">
                                    <i class="bi bi-check2 fs-5" aria-hidden="true"></i>
                                    <span>Save Changes</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>`;
        document.body.appendChild(container);
        modalEl = document.getElementById(MODAL_ID);

        const form = document.getElementById(`${MODAL_ID}-form`);
        form.addEventListener("submit", handleFormSubmit);

        return modalEl;
    }

    function isBooleanUitype(uitype) {
        return uitype === "boolean" || uitype === "toggle" || uitype === "boolean_toggle";
    }

    function isNumericUitype(uitype) {
        return uitype.includes("number")
            || uitype === "integer"
            || uitype === "decimal"
            || uitype === "currency_amount";
    }

    function isBooleanTruthy(val) {
        return val === true || val === 1 || val === "1" || val === "true";
    }

    function renderBooleanSwitchHtml(fieldLabel, safeName, val) {
        const checkedAttr = isBooleanTruthy(val) ? "checked" : "";
        return `
            <div class="form-check form-switch p-0 d-flex align-items-center gap-2">
                <input class="form-check-input ms-0 mt-0" type="checkbox" role="switch"
                       id="quick-edit-input" name="${safeName}"
                       ${checkedAttr} style="cursor: pointer; width: 2.25rem; height: 1.25rem;">
                <label class="form-check-label user-select-none" for="quick-edit-input">
                    ${escapeHtml(fieldLabel)}
                </label>
            </div>`;
    }

    function renderNumericControlHtml(fieldLabel, safeName, uitype, val) {
        const stepAttr = uitype.includes("decimal") || uitype.includes("currency") ? "0.01" : "1";
        const inp = `<input type="number" step="${stepAttr}" class="form-control" id="quick-edit-input"
            name="${safeName}" value="${escapeHtml(val)}" required autofocus>`;
        return renderInputGroupField(fieldLabel, "bi bi-123", inp);
    }

    function renderInputGroupField(label, iconCls, inputHtml) {
        return `
            <label for="quick-edit-input" class="form-label fw-medium mb-1 small text-secondary">
                ${escapeHtml(label)}
            </label>
            <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="${iconCls}"></i></span>
                ${inputHtml}
            </div>`;
    }

    function renderRelationControlHtml(ctx, val) {
        const relMod = ctx.relationModule || "";
        return `
            <label for="quick-edit-input-display" class="form-label fw-medium mb-1 small text-secondary">
                ${escapeHtml(ctx.fieldLabel)}
            </label>
            <div class="input-group input-group-sm">
                <input type="hidden" id="quick-edit-input" name="${escapeHtml(ctx.fieldKey)}"
                       value="${escapeHtml(val)}">
                <input type="text" class="form-control bg-body" id="quick-edit-input-display"
                       value="${escapeHtml(ctx.currentLabel || val)}" placeholder="Select related record..."
                       readonly>
                <button type="button" class="btn btn-outline-secondary" id="btn-quick-edit-relation-search"
                        data-relation-module="${escapeHtml(relMod)}"
                        aria-label="Search record" title="Search record">
                    <i class="bi bi-search" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary" id="btn-quick-edit-relation-clear"
                        aria-label="Clear selection" title="Clear selection">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>`;
    }

    /** Builds input control element based on field uitype. */
    function createFieldControl(ctx) {
        const wrapper = document.createElement("div");
        wrapper.className = "engine-quick-edit-control-wrapper";
        const val = ctx.currentValue ?? "";
        const uitype = String(ctx.uitype || "").toLowerCase();
        const safeName = escapeHtml(ctx.fieldKey);

        if (isBooleanUitype(uitype)) {
            wrapper.innerHTML = renderBooleanSwitchHtml(ctx.fieldLabel, safeName, val);
        } else if (isNumericUitype(uitype)) {
            wrapper.innerHTML = renderNumericControlHtml(ctx.fieldLabel, safeName, uitype, val);
        } else if (uitype === "date" || uitype === "date_picker") {
            const dateStr = typeof val === "string" ? val.slice(0, 10) : "";
            const inp = `<input type="date" class="form-control" id="quick-edit-input"
                name="${safeName}" value="${escapeHtml(dateStr)}" required autofocus>`;
            wrapper.innerHTML = renderInputGroupField(ctx.fieldLabel, "bi bi-calendar3", inp);
        } else if (uitype === "text_area" || uitype === "textarea") {
            wrapper.innerHTML = `
                <label for="quick-edit-input" class="form-label fw-medium mb-1 small text-secondary">
                    ${escapeHtml(ctx.fieldLabel)}
                </label>
                <textarea class="form-control" id="quick-edit-input" name="${safeName}"
                          rows="4" autofocus>${escapeHtml(val)}</textarea>`;
        } else if (uitype.includes("relation") || uitype.includes("reference")) {
            wrapper.innerHTML = renderRelationControlHtml(ctx, val);
            setupRelationPickerListeners(wrapper, ctx);
        } else {
            const inp = `<input type="text" class="form-control" id="quick-edit-input"
                name="${safeName}" value="${escapeHtml(val)}" required autofocus>`;
            wrapper.innerHTML = renderInputGroupField(ctx.fieldLabel, "bi bi-type", inp);
        }

        return wrapper;
    }

    function applySelectedRelationRecord(selectedRecord, hiddenInput, displayInput) {
        if (!selectedRecord) {
            return;
        }
        if (hiddenInput && selectedRecord.id) {
            hiddenInput.value = selectedRecord.id;
        }
        if (displayInput) {
            displayInput.value = selectedRecord.label || selectedRecord.name || selectedRecord.id;
        }
    }

    /** Attaches relation picker listeners if relation modal is available. */
    function setupRelationPickerListeners(wrapper, ctx) {
        const searchBtn = wrapper.querySelector("#btn-quick-edit-relation-search");
        const clearBtn = wrapper.querySelector("#btn-quick-edit-relation-clear");
        const hiddenInput = wrapper.querySelector("#quick-edit-input");
        const displayInput = wrapper.querySelector("#quick-edit-input-display");

        clearBtn?.addEventListener("click", () => {
            if (hiddenInput) { hiddenInput.value = ""; }
            if (displayInput) { displayInput.value = ""; }
        });

        if (searchBtn && typeof globalThis.AmmonlyRelationModal?.openEntityPickerModal === "function") {
            searchBtn.addEventListener("click", () => {
                globalThis.AmmonlyRelationModal.openEntityPickerModal({
                    sourceModule: ctx.module || "",
                    targetModule: ctx.relationModule || "",
                    fieldKey: ctx.fieldKey || "",
                    recordId: ctx.recordId || "",
                    onSelect: (rec) => applySelectedRelationRecord(rec, hiddenInput, displayInput)
                });
            });
        }
    }

    function readQuickEditInputValue(inputEl) {
        if (inputEl.type === "checkbox") {
            return inputEl.checked ? 1 : 0;
        }
        if (inputEl.type === "number") {
            return inputEl.value !== "" ? Number(inputEl.value) : null;
        }
        return inputEl.value;
    }

    function showQuickEditAlert(alertBox, message) {
        if (alertBox) {
            alertBox.textContent = message;
            alertBox.classList.remove("d-none");
        }
    }

    function setQuickEditSubmitBusy(submitBtn, isBusy) {
        if (!submitBtn) {
            return;
        }
        submitBtn.disabled = isBusy;
        submitBtn.innerHTML = isBusy
            ? `<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
               <span>Saving...</span>`
            : `<i class="bi bi-check2 fs-5" aria-hidden="true"></i>
               <span>Save Changes</span>`;
    }

    /** Handles modal form submission and API partial update. */
    async function handleFormSubmit(e) {
        e.preventDefault();
        if (!activeContext) {
            return;
        }

        const alertBox = document.getElementById(`${MODAL_ID}-alert`);
        const submitBtn = document.getElementById(`${MODAL_ID}-submit`);
        const inputEl = document.getElementById("quick-edit-input");

        if (alertBox) {
            alertBox.classList.add("d-none");
            alertBox.textContent = "";
        }

        const parsedVal = readQuickEditInputValue(inputEl);
        setQuickEditSubmitBusy(submitBtn, true);

        const payload = { [activeContext.fieldKey]: parsedVal };
        const rawUrl = `/htmx/engine/${encodeURIComponent(activeContext.module)}`
            + `/${encodeURIComponent(activeContext.recordId)}`;
        const targetUrl = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;

        try {
            const res = await globalThis.AmmonlyApiClient.raw(targetUrl, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest"
                },
                body: JSON.stringify(payload)
            });

            const json = await res.json();
            if (!res.ok || json.success === false) {
                const errMsg = json?.error || json?.message || json?.invalid_params?.[activeContext.fieldKey]
                    || "Failed to save field changes.";
                showQuickEditAlert(alertBox, errMsg);
                return;
            }

            notify("success", "Field updated successfully.", "Quick Edit");
            if (typeof activeContext.onSuccess === "function") {
                activeContext.onSuccess(parsedVal, json);
            }
            closeModal();
        } catch (err) {
            showQuickEditAlert(alertBox, err instanceof Error ? err.message : "Network error during save.");
        } finally {
            setQuickEditSubmitBusy(submitBtn, false);
        }
    }

    /**
     * Hides and resets the modal.
     *
     * @returns {void}
     */
    function closeModal() {
        if (activeModalInstance) {
            activeModalInstance.hide();
        }
        activeContext = null;
    }

    /**
     * Opens quick edit modal with populated field control.
     *
     * @param {Object} ctx Modal configuration parameters.
     * @returns {void}
     */
    function openModal(ctx) {
        if (!ctx || !ctx.module || !ctx.recordId || !ctx.fieldKey) {
            return;
        }

        activeContext = ctx;
        const modalEl = ensureModalElement();

        const titleEl = document.getElementById(`${MODAL_ID}-title`);
        const subTitleEl = document.getElementById(`${MODAL_ID}-subtitle`);
        const alertBox = document.getElementById(`${MODAL_ID}-alert`);
        const bodyEl = document.getElementById(`${MODAL_ID}-body`);

        if (titleEl) {
            titleEl.textContent = `Edit Field: ${ctx.fieldLabel || ctx.fieldKey}`;
        }
        if (subTitleEl) {
            subTitleEl.textContent = ctx.recordTitle
                ? `Record: ${ctx.recordTitle} (#${ctx.recordId})`
                : `Record #${ctx.recordId}`;
        }
        if (alertBox) {
            alertBox.classList.add("d-none");
            alertBox.textContent = "";
        }
        if (bodyEl) {
            bodyEl.replaceChildren(createFieldControl(ctx));
        }

        activeModalInstance = globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl);
        if (activeModalInstance) {
            activeModalInstance.show();
        }
    }

    globalThis.AmmonlyQuickEditModal = {
        open: openModal,
        close: closeModal,
        getCsrfToken
    };
})();
