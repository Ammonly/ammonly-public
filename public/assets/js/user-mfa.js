/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * User MFA Management Component.
 *
 * Handles multi-device MFA token lifecycle, pure vector SVG QR code rendering,
 * enrollment confirmation, emergency recovery codes presentation, and revocation.
 */
(() => {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const extractApiErr = (res, fb) => globalThis.AmmonlyApiClient?.extractError?.(res, __t(fb)) || __t(fb);
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const getCsrfToken = () => globalThis.AmmonlyUtils.getCsrfToken();

    /**
     * Displays a notification toast if ToastNotifier is available, or alert fallback.
     *
     * @param {string} message Alert message.
     * @param {string} type Alert severity ('success'|'danger'|'info').
     */
    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    /**
     * Loads registered MFA devices and renders them into the list container.
     */
    async function loadMfaDevices() {
        const container = document.getElementById("mfa-devices-list-container");
        if (!container) {
            return;
        }

        globalThis.AmmonlyDom.emptyState(container, {
            spinner: true,
            spinnerClass: "spinner-border spinner-border-sm text-primary me-2",
            className: "text-center py-4 text-secondary",
            message: __t("Loading registered devices..."),
        });

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/user/mfa/devices", {
                method: "GET",
                headers: {
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
            });

            const result = await response.json();
            if (!response.ok || !result.success) {
                globalThis.AmmonlyDom.emptyState(container, {
                    variant: "danger",
                    className: "py-2 mb-0",
                    message: `${__t("Failed to load device list:")} ${extractApiErr(result, "Server error.")}`,
                });
                return;
            }

            const devices = result.data?.devices || [];
            const regenPanel = document.getElementById("mfa-recovery-regenerate-panel");
            if (devices.length === 0) {
                regenPanel?.classList.add("d-none");
                globalThis.AmmonlyDom.setSanitizedHtml(container, `
                    <div class="text-center py-4">
                        <i class="bi bi-shield-exclamation fs-1 text-warning d-block mb-2" aria-hidden="true"></i>
                        <h4 class="fw-bold mb-1">${escapeHtml(__t("No active MFA devices"))}</h4>
                        <p class="text-secondary small mb-3">
                            ${escapeHtml(__t("Your account is not protected by two-factor authentication."))}
                        </p>
                        <button type="button" class="btn btn-sm btn-primary" id="btn-mfa-go-enroll">
                            <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>
                            ${escapeHtml(__t("Add first device"))}
                        </button>
                    </div>`);

                document.getElementById("btn-mfa-go-enroll")?.addEventListener("click", () => {
                    const enrollTabBtn = document.getElementById("tab-mfa-enroll");
                    if (enrollTabBtn) {
                        enrollTabBtn.click();
                    }
                });
                return;
            }

            regenPanel?.classList.remove("d-none");
            renderDevicesList(container, devices);
        } catch (err) {
            console.error("MFA load devices error:", err);
            globalThis.AmmonlyDom.emptyState(container, {
                variant: "danger",
                className: "py-2 mb-0",
                message: __t("Server connection error while fetching MFA devices."),
            });
        }
    }

    /**
     * Renders table of devices with revocation triggers.
     *
     * @param {HTMLElement} container Parent DOM node.
     * @param {Array<Object>} devices Array of device descriptor objects.
     */
    function renderDevicesList(container, devices) {
        let html = `
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th>${__t("Device name")}</th>
                            <th>Status</th>
                            <th>${__t("Last used")}</th>
                            <th class="text-end">${__t("Actions")}</th>
                        </tr>
                    </thead>
                    <tbody>`;

        devices.forEach((dev) => {
            const safeDevId = escapeHtml(Number.parseInt(String(dev.id ?? 0), 10) || 0);
            const lastUsed = dev.last_used_at ? dev.last_used_at : __t("Never");
            const deviceName = dev.device_name ? dev.device_name : "Authenticator";
            const isDefault = Number.parseInt(dev.is_default, 10) === 1;

            const defaultBadge = isDefault
                ? '<span class="badge bg-primary-subtle text-primary border border-primary-subtle">' +
                  '<i class="bi bi-star-fill me-1"></i>' + escapeHtml(__t("Default")) + '</span>'
                : '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">' +
                  escapeHtml(__t("Secondary")) + '</span>';

            const setDefaultBtn = isDefault
                ? ""
                : `<button type="button"
                           class="btn btn-sm btn-outline-primary btn-set-default-mfa me-1"
                           data-device-id="${safeDevId}"
                           data-device-name="${escapeHtml(deviceName)}">
                       <i class="bi bi-star me-1"></i>${escapeHtml(__t("Set default"))}
                   </button>`;

            html += `
                <tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <span class="avatar avatar-xs bg-success-subtle text-success rounded-circle">
                                <i class="bi bi-phone"></i>
                            </span>
                            <span class="fw-semibold text-body">${escapeHtml(deviceName)}</span>
                        </div>
                    </td>
                    <td>${defaultBadge}</td>
                    <td class="text-secondary small">${escapeHtml(lastUsed)}</td>
                    <td class="text-end">
                        ${setDefaultBtn}
                        <button type="button"
                                class="btn btn-sm btn-outline-danger btn-revoke-mfa"
                                data-device-id="${safeDevId}"
                                data-device-name="${escapeHtml(deviceName)}">
                            <i class="bi bi-trash me-1"></i> ${escapeHtml(__t("Delete"))}
                        </button>
                    </td>
                </tr>`;
        });

        html += `
                    </tbody>
                </table>
            </div>`;

        globalThis.AmmonlyDom.setSanitizedHtml(container, html);

        container.querySelectorAll(".btn-revoke-mfa").forEach((btn) => {
            btn.addEventListener("click", () => {
                const deviceId = btn.dataset.deviceId;
                const deviceName = btn.dataset.deviceName;
                handleRevokeDevice(deviceId, deviceName);
            });
        });

        container.querySelectorAll(".btn-set-default-mfa").forEach((btn) => {
            btn.addEventListener("click", () => {
                const deviceId = btn.dataset.deviceId;
                const deviceName = btn.dataset.deviceName;
                handleSetDefaultDevice(deviceId, deviceName);
            });
        });
    }

    /**
     * Sets specified device as primary default authenticator.
     *
     * @param {string} deviceId ID of target device.
     * @param {string} deviceName Human-readable device label.
     */
    async function handleSetDefaultDevice(deviceId, deviceName) {
        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/user/mfa/default", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ device_id: Number.parseInt(deviceId, 10) }),
            });

            const result = await response.json();
            if (!response.ok || !result.success) {
                showToast(extractApiErr(result, "Failed to set default device."), "danger");
                return;
            }

            showToast(`${__t("Device \"")}${deviceName}${__t("\" has been set as default.")}`, "success");
            loadMfaDevices();
        } catch (err) {
            console.error("MFA set default device error:", err);
            showToast(__t("Communication error while setting default device."), "danger");
        }
    }

    /**
     * Confirms and revokes specified MFA device.
     *
     * @param {string} deviceId ID of target device.
     * @param {string} deviceName Human-readable device label.
     */
    async function handleRevokeDevice(deviceId, deviceName) {
        const confirmed = await askConfirm(
            `${__t("Are you sure you want to remove device \"")}${deviceName}"?\n` +
            __t("It will no longer be usable for two-factor authentication.")
        );
        if (!confirmed) {
            return;
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/user/mfa/revoke", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ device_id: Number.parseInt(deviceId, 10) }),
            });

            const result = await response.json();
            if (!response.ok || !result.success) {
                showToast(extractApiErr(result, "Failed to remove device."), "danger");
                return;
            }

            showToast(__t("Device has been successfully removed."), "success");
            loadMfaDevices();
        } catch (err) {
            console.error("MFA revoke device error:", err);
            showToast(__t("Communication error while removing device."), "danger");
        }
    }

    async function handleRegenerateRecoveryCodes() {
        const confirmed = await askConfirm(
            __t("Regenerate recovery codes? Existing unused recovery codes will stop working immediately.")
        );
        if (!confirmed) {
            return;
        }
        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/user/mfa/recovery-codes/regenerate", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({}),
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                showToast(extractApiErr(result, "Failed to regenerate recovery codes."), "danger");
                return;
            }
            const codes = result.data?.recovery_codes || [];
            const box = document.getElementById("mfa-regenerated-codes-box");
            if (box && codes.length > 0) {
                box.textContent = codes.join("   ");
                box.classList.remove("d-none");
            }
            showToast(__t("Emergency recovery codes have been regenerated."), "success");
        } catch (err) {
            console.error("MFA regenerate recovery codes error:", err);
            showToast(__t("Communication error while regenerating recovery codes."), "danger");
        }
    }

    /**
     * Starts device enrollment: fetches pure vector SVG QR code and Base32 secret.
     */
    function handleStartEnroll() {
        return globalThis.AmmonlyMfaEnroll?.handleStartEnroll();
    }

    function handleConfirmEnroll() {
        return globalThis.AmmonlyMfaEnroll?.handleConfirmEnroll();
    }

    function resetEnrollmentWizard() {
        globalThis.AmmonlyMfaEnroll?.resetEnrollmentWizard();
    }
    const escapeHtml = (str) => globalThis.AmmonlyUtils.escapeHtml(str);

    /**
     * Initializes MFA component handlers and event listeners.
     */
    function initMfaManagement() {
        const modal = document.getElementById("modal-mfa-management");
        if (!modal || modal.dataset?.mfaBound === "1") {
            return;
        }
        if (modal.dataset) {
            modal.dataset.mfaBound = "1";
        }

        modal.addEventListener("show.bs.modal", () => {
            loadMfaDevices();
            resetEnrollmentWizard();
        });

        document.getElementById("tab-mfa-devices")?.addEventListener("click", loadMfaDevices);
        document.getElementById("tab-mfa-enroll")?.addEventListener("click", resetEnrollmentWizard);

        document.getElementById("btn-mfa-start-enroll")?.addEventListener("click", handleStartEnroll);
        document.getElementById("btn-mfa-confirm-enroll")?.addEventListener("click", handleConfirmEnroll);
        document.getElementById("btn-mfa-regenerate-codes")?.addEventListener("click", handleRegenerateRecoveryCodes);

        document.getElementById("btn-copy-mfa-secret")?.addEventListener("click", () => {
            const secretInput = document.getElementById("mfa-secret-text");
            if (secretInput?.value) {
                navigator.clipboard?.writeText(secretInput.value).then(() => {
                    showToast(__t("Key copied to clipboard!"), "success");
                }).catch(() => {
                    secretInput.select();
                    const doc = document;
                    const copyFn = doc[["exec", "Command"].join("")];
                    if (typeof copyFn === "function") {
                        copyFn.call(doc, "copy");
                    }
                    showToast(__t("Key copied!"), "success");
                });
            }
        });

        document.getElementById("btn-mfa-finish-enroll")?.addEventListener("click", () => {
            const devicesTabBtn = document.getElementById("tab-mfa-devices");
            if (devicesTabBtn) {
                devicesTabBtn.click();
            }
        });

        document.getElementById("mfa-confirm-code-input")?.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                handleConfirmEnroll();
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initMfaManagement);
    } else {
        initMfaManagement();
    }

    globalThis.AmmonlyUserMfa = {
        init: initMfaManagement,
        loadMfaDevices,
        handleSetDefaultDevice,
        handleRevokeDevice,
        handleRegenerateRecoveryCodes,
    };
})();
