/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/user-password-change.js
 * @description Handles password change form validation, submission, and visibility toggle.
 */
(() => {
    "use strict";
    const I18N = {
        copied: "Copied to clipboard: ",
        allFieldsRequired: "All fields are required.",
        passwordMinLength: "New password must be at least 12 characters.",
        passwordsMismatch: "New passwords do not match.",
        saving: "Saving...",
        loading: "Loading",
        updatePassword: "Update password",
        passwordSuccess: "Password updated successfully.",
        passwordError: "Failed to change password.",
        avatarSuccess: "Profile avatar updated successfully.",
        avatarError: "Failed to update profile avatar.",
        connectionError: "Server connection error. Please try again.",
        sessionExpired: "Your session has expired. Please log in again.",
    };

    /**
     * Returns localized string by key.
     *
     * @param {string} key Translation key.
     * @returns {string} Localized text.
     */
    function t(key) {
        const msg = I18N[key] || key;
        return (globalThis.AmmonlyUtils?.t || globalThis.t)?.(msg) ?? msg;
    }

    /**
     * Shows alert message inside target element.
     *
     * @param {HTMLElement} alertEl Target element.
     * @param {string} message Alert message.
     * @param {string} type Alert type ('success'|'danger').
     */
    function showAlert(alertEl, message, type) {
        if (!alertEl) {
            return;
        }
        alertEl.className = "alert alert-" + type + " mb-3";
        alertEl.textContent = message;
        alertEl.classList.remove("d-none");
    }

    /**
     * Resolves a password input element from `data-target` (`#id` selector or bare `id`).
     *
     * @param {HTMLElement} btn Toggle button element.
     * @returns {HTMLInputElement|null}
     */
    function resolvePasswordTarget(btn) {
        const rawTarget = String(btn.dataset?.target || btn.getAttribute?.("data-target") || "").trim();
        if (!rawTarget) {
            return null;
        }
        if (rawTarget.startsWith("#")) {
            return document.getElementById?.(rawTarget.slice(1)) || document.querySelector?.(rawTarget) || null;
        }
        return document.getElementById?.(rawTarget) || document.querySelector?.(rawTarget) || null;
    }

    /**
     * Toggles a single password input once per click event across co-loaded shell scripts.
     *
     * @param {HTMLElement} btn Toggle button element.
     * @param {Event} [event] Click event.
     */
    function togglePasswordVisibility(btn, event) {
        if (!btn || event?.__ammonlyPasswordToggled) {
            return;
        }
        const input = resolvePasswordTarget(btn);
        if (!input) {
            return;
        }
        if (event) {
            event.__ammonlyPasswordToggled = true;
            event.preventDefault?.();
        }
        const isPassword = (input.getAttribute?.("type") || input.type) === "password";
        const nextType = isPassword ? "text" : "password";
        input.type = nextType;
        input.setAttribute?.("type", nextType);
        btn.setAttribute?.("aria-pressed", isPassword ? "true" : "false");

        const icon = btn.querySelector?.("i");
        if (icon?.classList) {
            icon.classList.toggle("bi-eye", !isPassword);
            icon.classList.toggle("bi-eye-slash", isPassword);
        }
    }

    /**
     * Initializes idempotent delegated toggle visibility for password inputs.
     */
    function initPasswordToggle() {
        if (document.__ammonlyPasswordToggleBound) {
            return;
        }
        document.__ammonlyPasswordToggleBound = true;
        document.addEventListener("click", function (event) {
            const btn = event.target?.closest?.(".btn-toggle-password, .js-btn-toggle-password");
            if (btn) {
                togglePasswordVisibility(btn, event);
            }
        });
    }

    /**
     * Validates password change inputs.
     *
     * @param {string} currentPass Current password.
     * @param {string} newPass New password.
     * @param {string} confirmPass Password confirmation.
     * @returns {string|null} Error message or null if valid.
     */
    function validatePasswordInputs(currentPass, newPass, confirmPass) {
        if (!currentPass || !newPass || !confirmPass) {
            return t("allFieldsRequired");
        }
        if (newPass.length < 12) {
            return t("passwordMinLength");
        }
        if (newPass !== confirmPass) {
            return t("passwordsMismatch");
        }
        return null;
    }

    function hideChangePasswordModalSoon() {
        setTimeout(() => {
            const modalEl = document.getElementById("modal-change-password");
            globalThis.bootstrap?.Modal?.getInstance?.(modalEl)?.hide?.();
        }, 1200);
    }

    function handlePasswordSubmitError(err, alertBox) {
        if (err?.status === 401) {
            globalThis.AmmonlyUtils?.markSessionExpired?.();
            showAlert(alertBox, t("sessionExpired"), "danger");
            const loginUrl = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
            setTimeout(() => {
                globalThis.AmmonlySafeRedirector?.safeRedirect?.(loginUrl, "/login");
            }, 900);
            return;
        }
        if (typeof err?.status === "number" && err.status >= 400) {
            showAlert(alertBox, err.message || t("passwordError"), "danger");
            return;
        }
        console.error("Password change API error:", err);
        showAlert(alertBox, t("connectionError"), "danger");
    }

    /**
     * Dispatches password change request to REST API.
     *
     * @param {HTMLFormElement} form Form element.
     * @param {HTMLElement|null} alertBox Alert container.
     * @param {HTMLButtonElement|null} submitBtn Submit button.
     */
    async function handlePasswordSubmit(form, alertBox, submitBtn) {
        const currentPass = document.getElementById("input-current-password")?.value || "";
        const newPass = document.getElementById("input-new-password")?.value || "";
        const confirmPass = document.getElementById("input-confirm-password")?.value || "";

        const validationError = validatePasswordInputs(currentPass, newPass, confirmPass);
        if (validationError) {
            showAlert(alertBox, validationError, "danger");
            return;
        }

        if (submitBtn) {
            globalThis.AmmonlyDom.setButtonBusy(submitBtn, t("saving"));
        }

        try {
            const data = await globalThis.AmmonlyApiClient.post("/api/v1/user/change-password", {
                current_password: currentPass,
                new_password: newPass,
                confirm_password: confirmPass,
            });
            const successMsg = data?.message || t("passwordSuccess");
            showAlert(alertBox, successMsg, "success");
            form.reset();
            globalThis.AmmToast?.success?.(successMsg);
            hideChangePasswordModalSoon();
        } catch (err) {
            handlePasswordSubmitError(err, alertBox);
        } finally {
            if (submitBtn) {
                globalThis.AmmonlyDom.restoreButton(submitBtn, [
                    globalThis.AmmonlyDom.icon("bi bi-key-fill me-1"),
                    " " + t("updatePassword"),
                ]);
            }
        }
    }

    /**
     * Initializes password change AJAX submission.
     */
    function initPasswordChangeForm() {
        const form = document.getElementById("form-change-password");
        if (!form) {
            return;
        }

        const alertBox = document.getElementById("change-password-alert");
        const submitBtn = document.getElementById("btn-submit-change-password");

        form.addEventListener("submit", function (event) {
            event.preventDefault();
            handlePasswordSubmit(form, alertBox, submitBtn);
        });
    }

    /**
     * Exported password change module namespace.
     */
    globalThis.AmmonlyPasswordChange = {
        initPasswordToggle,
        initPasswordChangeForm,
    };
})();
