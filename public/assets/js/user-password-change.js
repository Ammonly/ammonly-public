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
     * Initializes toggle visibility for password inputs.
     */
    function initPasswordToggle() {
        const toggleButtons = document.querySelectorAll(".btn-toggle-password");
        toggleButtons.forEach((btn) => {
            btn.addEventListener("click", function () {
                const targetSelector = btn.dataset.target;
                if (!targetSelector) {
                    return;
                }
                const input = document.querySelector(targetSelector);
                if (!input) {
                    return;
                }
                const isPassword = input.getAttribute("type") === "password";
                input.setAttribute("type", isPassword ? "text" : "password");

                const icon = btn.querySelector("i");
                if (icon) {
                    icon.classList.toggle("bi-eye", !isPassword);
                    icon.classList.toggle("bi-eye-slash", isPassword);
                }
            });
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
            submitBtn.disabled = true;
            submitBtn.innerHTML =
                '<output class="spinner-border spinner-border-sm me-1" aria-label="' +
                t("loading") + '"></output> ' + t("saving");
        }

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/user/change-password", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrfToken,
                },
                body: JSON.stringify({
                    current_password: currentPass,
                    new_password: newPass,
                    confirm_password: confirmPass,
                }),
            });

            const data = await response.json();
            if (!response.ok) {
                const errorMsg = data.error || data.message || t("passwordError");
                showAlert(alertBox, errorMsg, "danger");
                return;
            }

            showAlert(alertBox, data.message || t("passwordSuccess"), "success");
            form.reset();

            if (globalThis.AmmToast && typeof globalThis.AmmToast.success === "function") {
                globalThis.AmmToast.success(data.message || t("passwordSuccess"));
            }

            setTimeout(() => {
                const modalEl = document.getElementById("modal-change-password");
                if (modalEl && globalThis.bootstrap?.Modal) {
                    const inst = globalThis.bootstrap.Modal.getInstance(modalEl);
                    if (inst) {
                        inst.hide();
                    }
                }
            }, 1200);
        } catch (err) {
            console.error("Password change API error:", err);
            showAlert(alertBox, t("connectionError"), "danger");
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerHTML =
                    '<i class="bi bi-key-fill me-1" aria-hidden="true"></i> ' + t("updatePassword");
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
