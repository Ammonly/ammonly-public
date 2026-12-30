/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/user-profile.js
 * @description Manages centered user profile modal interactions, password change requests, and clipboard helpers.
 */

(function () {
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
     * Shows feedback toast or logs warning if copy fails.
     *
     * @param {HTMLElement} btn Target button.
     */
    function handleCopySuccess(btn) {
        const prevChildren = btn.childNodes ? Array.from(btn.childNodes).map((n) => n.cloneNode?.(true) || n) : [];
        globalThis.AmmonlyDom.setChildren(btn, [globalThis.AmmonlyDom.icon("bi bi-check text-success")]);
        setTimeout(() => {
            if (prevChildren.length > 0) {
                globalThis.AmmonlyDom.setChildren(btn, prevChildren);
            }
        }, 1500);

        if (globalThis.AmmToast && typeof globalThis.AmmToast.info === "function") {
            globalThis.AmmToast.info(t("copied"));
        }
    }

    /**
     * Copies string value to system clipboard.
     *
     * @param {HTMLElement} btn Button element clicked.
     * @param {string} textToCopy String to write to clipboard.
     */
    function copyToClipboard(btn, textToCopy) {
        if (globalThis.AmmonlyUtils?.copyToClipboard) {
            globalThis.AmmonlyUtils.copyToClipboard(textToCopy).then((ok) => {
                if (ok) handleCopySuccess(btn);
            });
            return;
        }
        if (!navigator.clipboard) {
            console.warn("Clipboard API not available in current environment");
            return;
        }

        navigator.clipboard
            .writeText(textToCopy)
            .then(() => handleCopySuccess(btn))
            .catch((err) => {
                console.warn("Clipboard copy operation was denied or failed:", err);
            });
    }

    /**
     * Initializes generic copy to clipboard buttons.
     */
    function initCopyButtons() {
        if (document.__ammonlyProfileCopyBound) {
            return;
        }
        document.__ammonlyProfileCopyBound = true;
        document.addEventListener("click", function (event) {
            const btn = event.target.closest("[data-copy-target]");
            if (!btn) {
                return;
            }
            const targetSelector = btn.dataset.copyTarget;
            if (!targetSelector) {
                return;
            }
            const targetEl = document.querySelector(targetSelector);
            if (!targetEl) {
                return;
            }

            const textToCopy = targetEl.value !== undefined ? targetEl.value : targetEl.textContent.trim();
            if (!textToCopy) {
                return;
            }

            copyToClipboard(btn, textToCopy);
        });
    }

    /**
     * Hides mobile sidebar offcanvas if currently open before showing the profile modal.
     */
    function hideMobileSidebarIfOpen() {
        const sidebarOffcanvas = document.getElementById("sidebar-menu-offcanvas");
        if (sidebarOffcanvas && globalThis.bootstrap?.Offcanvas) {
            const sidebarInst = globalThis.bootstrap.Offcanvas.getInstance(sidebarOffcanvas);
            if (sidebarInst) {
                sidebarInst.hide();
            }
        }
    }

    /**
     * Shows a Bootstrap modal element with non-Bootstrap DOM fallback.
     *
     * @param {HTMLElement} modalEl Modal element.
     * @param {() => void} onFallbackClose Callback for fallback backdrop dismissal.
     */
    function showModalElement(modalEl, onFallbackClose) {
        if (globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            return;
        }
        modalEl.classList.add("show");
        modalEl.style.display = "block";
        modalEl.removeAttribute("aria-hidden");
        let backdrop = document.querySelector(".modal-backdrop");
        if (!backdrop) {
            backdrop = document.createElement("div");
            backdrop.className = "modal-backdrop fade show";
            document.body.appendChild(backdrop);
            backdrop.addEventListener("click", onFallbackClose);
        }
    }

    /**
     * Hides a modal or legacy offcanvas element cleanly.
     *
     * @param {HTMLElement|null} panelEl Modal or offcanvas container element.
     */
    function dismissProfilePanel(panelEl) {
        if (!panelEl) {
            return;
        }
        if (globalThis.bootstrap?.Modal) {
            const modalInst = globalThis.bootstrap.Modal.getInstance(panelEl);
            if (modalInst) {
                modalInst.hide();
            }
        }
        if (globalThis.bootstrap?.Offcanvas) {
            const offInst = globalThis.bootstrap.Offcanvas.getInstance(panelEl);
            if (offInst) {
                offInst.hide();
            }
        }
        panelEl.classList.remove("show");
        panelEl.style.display = panelEl.classList.contains("modal") ? "none" : "";
        panelEl.style.visibility = "";
        if (!globalThis.bootstrap?.Modal) {
            document.querySelectorAll(".modal-backdrop, .offcanvas-backdrop").forEach((el) => el.remove());
        }
    }

    /**
     * Programmatically binds user profile modal trigger buttons.
     */
    function initProfileModalTriggers() {
        const profilePanelEl =
            document.getElementById("modal-user-profiles") || document.getElementById("offcanvas-user-profiles");
        if (!profilePanelEl) {
            return;
        }

        const closeProfile = () => dismissProfilePanel(profilePanelEl);
        const triggers = document.querySelectorAll(
            "#btn-open-user-profiles, #btn-topbar-profiles, #btn-topbar-user-profiles, "
            + "#btn-brand-user-profiles, #btn-mobile-user-settings, .topbar-profiles-btn, .sidebar-user-settings-btn"
        );
        triggers.forEach((btn) => {
            if (btn.dataset?.profileTriggerBound === "1") return;
            if (btn.dataset) btn.dataset.profileTriggerBound = "1";
            btn.addEventListener("click", () => {
                hideMobileSidebarIfOpen();
                if (btn.dataset.bsToggle === "modal" && globalThis.bootstrap?.Modal) {
                    return;
                }
                showModalElement(profilePanelEl, closeProfile);
            });
        });

        profilePanelEl
            .querySelectorAll('[data-bs-dismiss="modal"], [data-bs-dismiss="offcanvas"]')
            .forEach((closeBtn) => {
                if (closeBtn.dataset?.profileCloseBound === "1") return;
                if (closeBtn.dataset) closeBtn.dataset.profileCloseBound = "1";
                closeBtn.addEventListener("click", closeProfile);
            });
    }

    /**
     * Binds child modal trigger originating inside the user profile modal.
     *
     * @param {string} triggerBtnId Trigger button element ID.
     * @param {string} modalId Target modal element ID.
     * @param {HTMLElement|null} profilePanelEl Parent profile modal element.
     */
    function bindChildModalTrigger(triggerBtnId, modalId, profilePanelEl) {
        const btn = document.getElementById(triggerBtnId);
        const modalEl = document.getElementById(modalId);
        if (!btn || !modalEl || btn.dataset?.childModalBound === "1") {
            return;
        }
        if (btn.dataset) btn.dataset.childModalBound = "1";

        const closeChild = () => dismissProfilePanel(modalEl);
        btn.addEventListener("click", function () {
            dismissProfilePanel(profilePanelEl);
            if (btn.dataset.bsToggle === "modal" && globalThis.bootstrap?.Modal) {
                return;
            }
            showModalElement(modalEl, closeChild);
        });

        modalEl.querySelectorAll('[data-bs-dismiss="modal"]').forEach((dismissBtn) => {
            if (dismissBtn.dataset?.childCloseBound === "1") return;
            if (dismissBtn.dataset) dismissBtn.dataset.childCloseBound = "1";
            dismissBtn.addEventListener("click", closeChild);
        });
    }

    /**
     * Programmatically binds phone sync, language, MFA, and change password modal triggers.
     */
    function initModalTriggers() {
        const profilePanelEl =
            document.getElementById("modal-user-profiles") || document.getElementById("offcanvas-user-profiles");
        bindChildModalTrigger("btn-open-phone-sync-modal", "modal-phone-sync", profilePanelEl);
        bindChildModalTrigger("btn-open-change-password-modal", "modal-change-password", profilePanelEl);
        bindChildModalTrigger("btn-open-mfa-management-modal", "modal-mfa-management", profilePanelEl);
        bindChildModalTrigger("btn-open-language-modal", "languageModal", profilePanelEl);
        bindChildModalTrigger("btn-open-browser-extension-modal", "modal-browser-extension-setup", profilePanelEl);
        bindChildModalTrigger("btn-bext-profile-open-import", "modal-browser-extension-import", profilePanelEl);
    }

    function initPasswordToggle() {
        globalThis.AmmonlyPasswordChange?.initPasswordToggle();
    }

    function initPasswordChangeForm() {
        globalThis.AmmonlyPasswordChange?.initPasswordChangeForm();
    }

    function initAvatarSelector() {
        globalThis.AmmonlyAvatarSelector?.initAvatarSelector();
    }

    /**
     * Initializes user profile event listeners when DOM is loaded.
     */
    function initUserProfiles() {
        initProfileModalTriggers();
        initModalTriggers();
        initPasswordToggle();
        initPasswordChangeForm();
        initAvatarSelector();
        initCopyButtons();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initUserProfiles);
    } else {
        initUserProfiles();
    }
})();
