/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Standalone Pop-up Window Record Creation Controller.
 *
 * Handles submission, client-side validation error mapping, and opener window
 * notification for records created in popup window mode.
 *
 * @package public/assets/engine/popup
 */

const __tPopup = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

function cssEscape(val) {
    const str = String(val ?? "");
    return typeof CSS !== "undefined" && typeof CSS.escape === "function"
        ? CSS.escape(str)
        : str.replaceAll(/([^\w-])/g, String.raw`\$1`);
}

function extractFormData(formEl) {
    const formData = new FormData(formEl);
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

    formEl.querySelectorAll('input[type="checkbox"]').forEach((checkbox) => {
        const name = checkbox.name;
        if (name && !name.startsWith('_') && !payload[name]) {
            payload[name] = '0';
        }
    });

    return payload;
}

document.addEventListener("DOMContentLoaded", function () {
    const form = document.getElementById("record-popup-form");
    if (!form) {
        return;
    }

    const moduleName = form.dataset.module || "";

    function clearValidationErrors() {
        form.querySelectorAll(".is-invalid").forEach((el) => el.classList.remove("is-invalid"));
        form.querySelectorAll(".invalid-feedback").forEach((el) => {
            el.textContent = "";
        });
    }

    function setButtonsDisabled(disabled) {
        const buttons = document.querySelectorAll(".btn-popup-submit-top, .btn-popup-submit-bottom");
        buttons.forEach((btn) => {
            btn.disabled = disabled;
        });
    }

    function notifyOpenerAndClose(recordData) {
        const recordId = typeof recordData === "object" && recordData !== null ? recordData.id : recordData;
        const recordLabel = typeof recordData === "object" && recordData !== null
            ? (recordData.label || recordData.name || recordData.title || recordData.subject || String(recordId || ""))
            : String(recordId || "");
        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        const returnField = urlParams.get("return_field") || "";

        if (globalThis.opener && !globalThis.opener.closed) {
            try {
                const origin = globalThis.location.origin;
                globalThis.opener.postMessage({
                    type: "ammonly:record_saved",
                    module: moduleName,
                    id: recordId || null
                }, origin);
                globalThis.opener.postMessage({
                    type: "ammonly:record_created",
                    moduleName,
                    recordId: recordId || null,
                    recordLabel,
                    returnField
                }, origin);
            } catch (e) {
                console.warn("Opener notification failed:", e);
            }
        }
        globalThis.close();
    }

    function applySingleFieldError(fieldKey, msg) {
        const safeKey = cssEscape(fieldKey);
        const input = form.querySelector(`[name="${safeKey}"]`) || document.getElementById(`field-${fieldKey}`);
        input?.classList.add("is-invalid");
        const errBox = document.getElementById(`error-${fieldKey}`);
        if (errBox) {
            errBox.textContent = Array.isArray(msg) ? msg[0] : msg;
        }
    }

    function renderFormErrors(errors, fallbackMessage) {
        if (errors && typeof errors === "object") {
            for (const [fieldKey, msg] of Object.entries(errors)) {
                applySingleFieldError(fieldKey, msg);
            }
            return;
        }

        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
            "danger",
            fallbackMessage || __tPopup("An error occurred while saving the record.")
        );
    }

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    const handleFormSubmit = async function () {
        clearValidationErrors();
        setButtonsDisabled(true);

        try {
            const payload = extractFormData(form);

            const mode = form.dataset.mode || "create";
            const recordId = form.dataset.recordId || "";
            const isEdit = mode === "edit" && recordId !== "";
            const rawApiUrl = isEdit
                ? `/api/v1/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}`
                : `/api/v1/engine/${encodeURIComponent(moduleName)}`;
            const apiUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawApiUrl) || rawApiUrl;
            const apiMethod = isEdit ? "PUT" : "POST";

            const response = await globalThis.AmmonlyApiClient.raw(apiUrl, {
                method: apiMethod,
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken()
                },
                body: JSON.stringify(payload)
            });

            const result = await response.json();
            if (response.ok && result?.success) {
                notifyOpenerAndClose(result.data);
                return;
            }

            setButtonsDisabled(false);
            renderFormErrors(result?.errors, result?.message);
        } catch (err) {
            setButtonsDisabled(false);
            console.error("Popup save failed:", err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "danger",
                __tPopup("A connection error occurred while saving the record.")
            );
        }
    };

    document.querySelectorAll(".btn-popup-submit-top, .btn-popup-submit-bottom").forEach((btn) => {
        btn.addEventListener("click", function (e) {
            e.preventDefault();
            handleFormSubmit();
        });
    });

    document.querySelectorAll(".btn-popup-close").forEach((btn) => {
        btn.addEventListener("click", function (e) {
            e.preventDefault();
            globalThis.close();
        });
    });

    document.querySelectorAll(".btn-toggle-create-mode").forEach((btn) => {
        btn.addEventListener("click", function (e) {
            globalThis.AmmonlyRecordFormWidgets?.cycleFieldsDisplayMode?.(btn, e);
        });
    });

    form.addEventListener("submit", function (e) {
        e.preventDefault();
        handleFormSubmit();
    });
});
