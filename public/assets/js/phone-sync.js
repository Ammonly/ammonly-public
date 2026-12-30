/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/phone-sync.js
 * @description Manages mobile DAV synchronization devices, pairing tokens, QR code generation and Apple profiles.
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const notifyToast = (type, msg) => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    /**
     * Copies setup URL to clipboard and handles UI feedback.
     *
     * @param {HTMLButtonElement} btn Target copy button.
     * @param {string} url Setup URL to copy.
     */
    function copySetupUrl(btn, url) {
        if (!navigator.clipboard) {
            console.warn("Clipboard API not available");
            return;
        }

        navigator.clipboard
            .writeText(url)
            .then(() => {
                globalThis.AmmonlyDom.setChildren(btn, [
                    globalThis.AmmonlyDom.icon("bi bi-check text-success me-1"),
                    __t("Copied"),
                ]);
                setTimeout(() => {
                    globalThis.AmmonlyDom.setChildren(btn, [
                        globalThis.AmmonlyDom.icon("bi bi-copy me-1"),
                        __t("Copy link"),
                    ]);
                }, 1500);
            })
            .catch((err) => {
                console.error("Failed to copy setup URL:", err);
            });
    }

    /**
     * Initializes phone sync modal controllers and listeners.
     */
    function initPhoneSync() {
        const modal = document.getElementById("modal-phone-sync");
        if (!modal) {
            return;
        }

        modal.addEventListener("show.bs.modal", loadDevicesList);

        const btnSwitchToAdd = document.getElementById("btn-switch-to-add-device");
        if (btnSwitchToAdd) {
            btnSwitchToAdd.addEventListener("click", () => {
                const newTab = document.getElementById("tab-devices-new");
                if (newTab && typeof bootstrap !== "undefined" && bootstrap.Tab) {
                    new bootstrap.Tab(newTab).show();
                }
            });
        }

        const btnGenerate = document.getElementById("btn-generate-device-qr");
        if (btnGenerate) {
            btnGenerate.addEventListener("click", handleGenerateDevice);
        }

        const btnBackToForm = document.getElementById("btn-back-to-device-form");
        if (btnBackToForm) {
            btnBackToForm.addEventListener("click", () => {
                document.getElementById("dav-device-qr-result-section")?.classList.add("d-none");
                document.getElementById("dav-add-device-form-section")?.classList.remove("d-none");
            });
        }

        const btnCopyUrl = document.getElementById("btn-copy-setup-url");
        if (btnCopyUrl) {
            btnCopyUrl.addEventListener("click", () => {
                const input = document.getElementById("input-sync-setup-url");
                if (input?.value) {
                    copySetupUrl(btnCopyUrl, input.value);
                }
            });
        }
    }

    /**
     * Builds device list card markup.
     *
     * @param {Array<object>} devices Paired devices array.
     * @returns {string} HTML markup.
     */
    function buildDeviceCardsHtml(devices) {
        let html = "";
        devices.forEach((device) => {
            const safeId = escapeHtml(device.id);
            const icon = getDeviceIcon(device.device_type);
            const platformLabel = escapeHtml(getPlatformLabel(device.device_type));
            const syncTime = device.last_sync_at
                ? escapeHtml((__t("Last sync:") + " ") + device.last_sync_at)
                : escapeHtml(__t("Waiting to start"));

            html += `
                <div class="card bg-dark-subtle border-secondary p-3 d-flex flex-row
                            align-items-center justify-content-between rounded-3 shadow-sm"
                     data-device-id="${safeId}">
                    <div class="d-flex align-items-center gap-3 min-w-0">
                        <span class="avatar avatar-md rounded-circle bg-dark text-white border border-secondary">
                            <i class="bi ${icon} fs-3"></i>
                        </span>
                        <div class="min-w-0">
                            <h4 class="text-white mb-0 text-truncate">${escapeHtml(device.device_name)}</h4>
                            <div class="d-flex align-items-center gap-2 small text-secondary">
                                <span class="badge bg-secondary-subtle text-secondary">${platformLabel}</span>
                                <span>&bull;</span>
                                <span>${syncTime}</span>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button"
                                class="btn btn-sm btn-outline-danger btn-delete-device"
                                data-id="${safeId}"
                                data-name="${escapeHtml(device.device_name)}"
                                title="${escapeHtml(__t("Disconnect synchronization"))}">
                            <i class="bi bi-trash3 me-1"></i>${escapeHtml(__t("Disconnect"))}
                        </button>
                    </div>
                </div>
            `;
        });
        return html;
    }

    /**
     * Loads list of active paired devices from REST API.
     */
    async function loadDevicesList() {
        const container = document.getElementById("dav-devices-list-container");
        if (!container) {
            return;
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/dav/devices");
            if (!response.ok) {
                globalThis.AmmonlyDom.emptyState(container, {
                    variant: "danger",
                    className: "",
                    message: __t("Error while loading device list."),
                });
                return;
            }

            const json = await response.json();
            const devices = Array.isArray(json.data) ? json.data : [];

            if (devices.length === 0) {
                globalThis.AmmonlyDom.setSanitizedHtml(container, `
                    <div class="card bg-dark-subtle border-secondary p-4 text-center">
                        <i class="bi bi-phone text-secondary fs-1 mb-2" aria-hidden="true"></i>
                        <h4 class="text-white mb-1">${escapeHtml(__t("No connected smartphones"))}</h4>
                        <p class="text-secondary small mb-3">
                            ${escapeHtml(
                                __t("You can connect your phone or tablet to synchronize contacts and calendar.")
                            )}
                        </p>
                        <div>
                            <button type="button" class="btn btn-primary btn-sm" id="btn-empty-add-device">
                                <i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>
                                ${escapeHtml(__t("Connect first device"))}
                            </button>
                        </div>
                    </div>
                `);
                document.getElementById("btn-empty-add-device")?.addEventListener("click", () => {
                    const newTab = document.getElementById("tab-devices-new");
                    if (newTab && typeof bootstrap !== "undefined" && bootstrap.Tab) {
                        new bootstrap.Tab(newTab).show();
                    }
                });
                return;
            }

            globalThis.AmmonlyDom.setSanitizedHtml(container, buildDeviceCardsHtml(devices));
            container.querySelectorAll(".btn-delete-device").forEach((btn) => {
                btn.addEventListener("click", function () {
                    const deviceId = Number.parseInt(this.dataset.id || "0", 10);
                    const deviceName = this.dataset.name || "device";
                    handleDeleteDevice(deviceId, deviceName);
                });
            });
        } catch (e) {
            console.error("Error loading paired DAV devices:", e);
            globalThis.AmmonlyDom.emptyState(container, {
                variant: "danger",
                className: "",
                message: __t("Network error while fetching device list."),
            });
        }
    }

    function resolveSafeProfileUrl(rawUrl) {
        if (typeof globalThis.AmmonlySafeRedirector?.sanitizeUrl === "function") {
            return globalThis.AmmonlySafeRedirector.sanitizeUrl(rawUrl, "#");
        }
        return /^\/(?![/\\])/.test(rawUrl) ? rawUrl : "#";
    }

    function renderGeneratedDeviceResult(device, nameInput) {
        document.getElementById("dav-add-device-form-section")?.classList.add("d-none");
        document.getElementById("dav-device-qr-result-section")?.classList.remove("d-none");

        const titleEl = document.getElementById("qr-result-device-title");
        if (titleEl) {
            titleEl.textContent = device.device_name;
        }

        const inputUrl = document.getElementById("input-sync-setup-url");
        if (inputUrl) {
            inputUrl.value = device.setup_url;
        }

        const appleBtn = document.getElementById("btn-download-apple-profiles");
        if (appleBtn) {
            appleBtn.setAttribute("href", resolveSafeProfileUrl(String(device.profile_url || "").trim()));
        }

        const qrContainer = document.getElementById("sync-qr-svg-container");
        if (qrContainer) {
            globalThis.AmmonlyDom.setSanitizedHtml(qrContainer, renderQrSvg(device.setup_url, 180));
        }

        if (nameInput) {
            nameInput.value = "";
        }
    }

    /**
     * Handles creating a new device pairing and displays generated QR code.
     */
    async function handleGenerateDevice() {
        const nameInput = document.getElementById("input-device-name");
        const typeSelect = document.getElementById("select-device-type");
        const btnGenerate = document.getElementById("btn-generate-device-qr");

        const deviceName = (nameInput?.value || "").trim() || "My Phone";
        const deviceTypee = typeSelect?.value || "ios";

        if (btnGenerate) {
            globalThis.AmmonlyDom.setButtonBusy(btnGenerate, __t("Generating connection..."));
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/dav/devices", {
                method: "POST",
                body: {
                    device_name: deviceName,
                    device_type: deviceTypee,
                },
            });

            const json = await response.json();
            if (!response.ok) {
                const errMsg = globalThis.AmmonlyApiClient.extractError(json, __t("Error while registering device."));
                notifyToast("danger", errMsg);
                return;
            }

            renderGeneratedDeviceResult(json.data, nameInput);
        } catch (e) {
            console.error("Device registration error:", e);
            notifyToast("danger", __t("Server connection error."));
        } finally {
            if (btnGenerate) {
                globalThis.AmmonlyDom.restoreButton(btnGenerate, [
                    globalThis.AmmonlyDom.icon("bi bi-qr-code me-1"),
                    " " + __t("Generate QR code and connection"),
                ]);
            }
        }
    }

    /**
     * Handles deleting/revoking a paired device.
     *
     * @param {number} deviceId Device identifier.
     * @param {string} deviceName Display name for confirmation.
     */
    async function handleDeleteDevice(deviceId, deviceName) {
        if (!(await askConfirm(__t("Are you sure you want to disconnect device '") + deviceName + "'?"))) {
            return;
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/dav/devices/" + deviceId, {
                method: "DELETE",
            });

            if (response.ok) {
                if (globalThis.AmmToast && typeof globalThis.AmmToast.success === "function") {
                    globalThis.AmmToast.success(__t("Device has been disconnected."));
                }
                loadDevicesList();
            } else {
                notifyToast("danger", __t("Failed to remove device."));
            }
        } catch (e) {
            console.error("Device revocation error:", e);
            notifyToast("danger", __t("Server connection error."));
        }
    }

    /**
     * Renders a lightweight self-contained vector QR code SVG string for a given text.
     *
     * @param {string} text Target URL or payload.
     * @param {number} size Pixel width and height.
     * @return {string} SVG markup.
     */
    function renderQrSvg(text, size) {
        if (globalThis.AmmonlyPhoneSyncQr) {
            return globalThis.AmmonlyPhoneSyncQr.renderQrSvg(text, size);
        }
        return "";
    }
    function getDeviceIcon(type) {
        switch (type) {
            case "ios":
                return "bi-apple";
            case "android":
                return "bi-android2";
            case "macos":
                return "bi-laptop";
            default:
                return "bi-display";
        }
    }

    /**
     * Maps device type to human-readable platform string.
     */
    function getPlatformLabel(type) {
        switch (type) {
            case "ios":
                return "Apple iOS";
            case "android":
                return "Android";
            case "macos":
                return "macOS";
            default:
                return __t("Computer / Other");
        }
    }

    const escapeHtml = (str) => globalThis.AmmonlyUtils.escapeHtml(str);

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initPhoneSync);
    } else {
        initPhoneSync();
    }
})();
