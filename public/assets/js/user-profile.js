/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/user-profiles.js
 * @description Manages user profiles interactions, password change requests, and clipboard copy helpers.
 */
"use strict";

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
     * @param {string} textToCopy Copied text.
     */
    function handleCopySuccess(btn, textToCopy) {
        const originalHtml = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check text-success" aria-hidden="true"></i>';
        setTimeout(() => {
            btn.innerHTML = originalHtml;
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
        if (!navigator.clipboard) {
            console.warn("Clipboard API not available in current environment");
            return;
        }

        navigator.clipboard
            .writeText(textToCopy)
            .then(() => handleCopySuccess(btn, textToCopy))
            .catch((err) => {
                console.warn("Clipboard copy operation was denied or failed:", err);
            });
    }

    /**
     * Initializes generic copy to clipboard buttons.
     */
    function initCopyButtons() {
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
     * Programmatically binds offcanvas trigger buttons with robust fallback.
     */
    function initOffcanvasTriggers() {
        const offcanvasEl = document.getElementById("offcanvas-user-profiles");
        if (!offcanvasEl) {
            return;
        }

        const openOffcanvas = () => {
            const sidebarOffcanvas = document.getElementById("sidebar-menu-offcanvas");
            if (sidebarOffcanvas && globalThis.bootstrap?.Offcanvas) {
                const sidebarInst = globalThis.bootstrap.Offcanvas.getInstance(sidebarOffcanvas);
                if (sidebarInst) {
                    sidebarInst.hide();
                }
            }
            if (globalThis.bootstrap?.Offcanvas) {
                globalThis.bootstrap.Offcanvas.getOrCreateInstance(offcanvasEl).show();
                return;
            }
            offcanvasEl.classList.add("show");
            offcanvasEl.style.visibility = "visible";
            let backdrop = document.querySelector(".offcanvas-backdrop");
            if (!backdrop) {
                backdrop = document.createElement("div");
                backdrop.className = "offcanvas-backdrop fade show";
                document.body.appendChild(backdrop);
                backdrop.addEventListener("click", closeOffcanvas);
            }
        };

        const closeOffcanvas = () => {
            if (globalThis.bootstrap?.Offcanvas) {
                const inst = globalThis.bootstrap.Offcanvas.getInstance(offcanvasEl);
                if (inst) {
                    inst.hide();
                }
            }
            offcanvasEl.classList.remove("show");
            offcanvasEl.style.visibility = "";
            const backdrop = document.querySelector(".offcanvas-backdrop");
            if (backdrop) {
                backdrop.remove();
            }
        };

        const triggers = document.querySelectorAll("#btn-open-user-profiles, #btn-topbar-profiles");
        triggers.forEach((btn) => {
            btn.addEventListener("click", openOffcanvas);
        });

        const closeBtn = offcanvasEl.querySelector('[data-bs-dismiss="offcanvas"]');
        if (closeBtn) {
            closeBtn.addEventListener("click", closeOffcanvas);
        }
    }

    /**
     * Hides offcanvas panel and removes lingering backdrop.
     *
     * @param {HTMLElement|null} offcanvasEl Offcanvas container element.
     */
    function dismissOffcanvas(offcanvasEl) {
        if (!offcanvasEl) {
            return;
        }
        if (globalThis.bootstrap?.Offcanvas) {
            const inst = globalThis.bootstrap.Offcanvas.getInstance(offcanvasEl);
            if (inst) {
                inst.hide();
            }
        }
        offcanvasEl.classList.remove("show");
        offcanvasEl.style.visibility = "";
        const offcanvasBackdrop = document.querySelector(".offcanvas-backdrop");
        if (offcanvasBackdrop) {
            offcanvasBackdrop.remove();
        }
    }

    /**
     * Binds modal trigger button originating inside offcanvas drawer.
     *
     * @param {string} triggerBtnId Trigger button element ID.
     * @param {string} modalId Target modal element ID.
     * @param {HTMLElement|null} offcanvasEl Offcanvas container element.
     */
    function bindOffcanvasModalTrigger(triggerBtnId, modalId, offcanvasEl) {
        const btn = document.getElementById(triggerBtnId);
        const modalEl = document.getElementById(modalId);
        if (!btn || !modalEl) {
            return;
        }

        const closeModal = () => {
            if (globalThis.bootstrap?.Modal) {
                const inst = globalThis.bootstrap.Modal.getInstance(modalEl);
                if (inst) {
                    inst.hide();
                }
            }
            modalEl.classList.remove("show");
            modalEl.style.display = "none";
            const backdrop = document.querySelector(".modal-backdrop");
            if (backdrop) {
                backdrop.remove();
            }
        };

        btn.addEventListener("click", function () {
            dismissOffcanvas(offcanvasEl);

            if (globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                return;
            }
            modalEl.classList.add("show");
            modalEl.style.display = "block";
            let modalBackdrop = document.querySelector(".modal-backdrop");
            if (!modalBackdrop) {
                modalBackdrop = document.createElement("div");
                modalBackdrop.className = "modal-backdrop fade show";
                document.body.appendChild(modalBackdrop);
                modalBackdrop.addEventListener("click", closeModal);
            }
        });

        const dismissBtns = modalEl.querySelectorAll('[data-bs-dismiss="modal"]');
        dismissBtns.forEach((dismissBtn) => {
            dismissBtn.addEventListener("click", closeModal);
        });
    }

    /**
     * Programmatically binds phone sync and change password modal triggers.
     */
    function initModalTriggers() {
        const offcanvasEl = document.getElementById("offcanvas-user-profiles");
        bindOffcanvasModalTrigger("btn-open-phone-sync-modal", "modal-phone-sync", offcanvasEl);
        bindOffcanvasModalTrigger("btn-open-change-password-modal", "modal-change-password", offcanvasEl);
        bindOffcanvasModalTrigger("btn-open-mfa-management-modal", "modal-mfa-management", offcanvasEl);
    }

    /**
     * Initializes toggle visibility for password inputs.
     */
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
     * Initializes user profiles event listeners when DOM is loaded.
     */
    function initUserProfilese() {
        initOffcanvasTriggers();
        initModalTriggers();
        initPasswordToggle();
        initPasswordChangeForm();
        initAvatarSelector();
        initCopyButtons();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initUserProfilese);
    } else {
        initUserProfilese();
    }
})();
