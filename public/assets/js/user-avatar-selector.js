/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/user-avatar-selector.js
 * @description Handles user profile avatar preset selection and persistence.
 */
(() => {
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
        sessionExpired: "Session expired. Please sign in again.",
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

    function showAlert(alertEl, message, type) {
        if (!alertEl) {
            return;
        }
        alertEl.className = `alert alert-${type} mt-3 mb-0`;
        alertEl.textContent = message;
        alertEl.classList.remove("d-none");
    }

    /**
     * Sanitizes avatar URL ensuring only safe relative or HTTP(S) paths are permitted.
     *
     * @param {string} url Candidate avatar URL.
     * @returns {string} Sanitized URL or empty string.
     */
    function sanitizeAvatarUrl(url) {
        if (!url || typeof url !== "string") {
            return "";
        }
        const trimmed = url.trim();
        if (/^https?:\/\//i.test(trimmed) || /^\/(?!\/)/.test(trimmed)) {
            return trimmed;
        }
        return "";
    }

    function replaceAvatarImageNodes(selector, imgClassName, safeUrl) {
        document.querySelectorAll(selector).forEach((avatarEl) => {
            if (avatarEl instanceof HTMLImageElement) {
                avatarEl.src = safeUrl;
                return;
            }
            const wrapper = avatarEl.parentElement;
            if (!wrapper) {
                return;
            }
            const newImg = document.createElement("img");
            newImg.src = safeUrl;
            newImg.alt = "User Avatar";
            newImg.className = imgClassName;
            wrapper.replaceChildren(newImg);
        });
    }

    function applySelectedAvatarDom(safeUrl, activeBtn) {
        document.querySelectorAll(".btn-avatar-choice").forEach((b) => {
            b.classList.remove("border-primary", "shadow-sm", "active");
            b.classList.add("border-transparent");
        });
        activeBtn.classList.add("border-primary", "shadow-sm", "active");
        activeBtn.classList.remove("border-transparent");

        const heroImg = /** @type {HTMLImageElement|null} */ (
            document.getElementById("user-profiles-hero-avatar-img")
        );
        const heroSpan = document.getElementById("user-profiles-hero-avatar-span");
        if (heroImg) {
            heroImg.src = safeUrl;
            heroImg.classList.remove("d-none");
        }
        heroSpan?.classList.add("d-none");

        replaceAvatarImageNodes(
            ".topbar-user-avatar",
            "avatar avatar-sm rounded-circle shadow-sm border border-2 " +
                "border-primary-subtle object-cover topbar-user-avatar",
            safeUrl
        );
        replaceAvatarImageNodes(
            ".user-sidebar-avatar",
            "avatar avatar-md rounded-circle shadow-sm border border-2 border-primary user-sidebar-avatar object-cover",
            safeUrl
        );
    }

    /**
     * Sends avatar update request to the server and refreshes avatar elements.
     *
     * @param {string} avatarUrl
     * @param {HTMLElement} activeBtn
     */
    async function selectAvatar(avatarUrl, activeBtn) {
        const safeUrl = sanitizeAvatarUrl(avatarUrl);
        if (!safeUrl) {
            return;
        }

        const alertBox = document.getElementById("avatar-picker-alert");
        const csrfToken = globalThis.AmmonlyApiClient?.getCsrfToken?.() || "";

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/user/avatar", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrfToken,
                },
                body: JSON.stringify({ avatar_url: safeUrl }),
            });

            const data = await response.json();
            if (!response.ok) {
                const errMsg = response.status === 401
                    ? t("sessionExpired")
                    : (globalThis.AmmonlyApiClient?.extractError?.(data, t("avatarError")) || t("avatarError"));
                showAlert(alertBox, errMsg, "danger");
                if (response.status === 401 && typeof globalThis.AmmonlySafeRedirector?.safeRedirect === "function") {
                    const loginPath = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
                    setTimeout(() => globalThis.AmmonlySafeRedirector.safeRedirect(loginPath, loginPath), 900);
                }
                return;
            }

            applySelectedAvatarDom(safeUrl, activeBtn);
            const successMsg = data.message || t("avatarSuccess");
            showAlert(alertBox, successMsg, "success");
            if (typeof globalThis.AmmToast?.success === "function") {
                globalThis.AmmToast.success(successMsg);
            }
        } catch (err) {
            console.error("Avatar update error:", err);
            showAlert(alertBox, t("connectionError"), "danger");
        }
    }

    /**
     * Initializes avatar selection buttons.
     */
    function initAvatarSelector() {
        document.querySelectorAll(".btn-avatar-choice").forEach((btn) => {
            if (btn.dataset?.avatarBound === "1") {
                return;
            }
            if (btn.dataset) {
                btn.dataset.avatarBound = "1";
            }
            btn.addEventListener("click", function () {
                const avatarUrl = this.dataset.avatarUrl;
                if (avatarUrl) {
                    selectAvatar(avatarUrl, this);
                }
            });
        });
    }

    /**
     * Exported avatar selector namespace.
     */
    globalThis.AmmonlyAvatarSelector = {
        initAvatarSelector,
    };
})();
