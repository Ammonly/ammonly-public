/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/user-mfa-enroll.js
 * @description MFA device enrollment wizard and recovery codes presentation.
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const renderStartEnrollButtonHtml = () =>
        `<i class="bi bi-qr-code me-2"></i> ${__t("Generate QR code and key")}`;
    let currentEnrollSecret = "";

    const getCsrfToken = () => globalThis.AmmonlyUtils.getCsrfToken();

    function showToast(message, type = "info") {
        if (typeof globalThis.ToastNotifier?.show === "function") {
            globalThis.ToastNotifier.show(message, type);
        } else if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        } else if (typeof globalThis.AmmToast?.[type] === "function") {
            globalThis.AmmToast[type](message);
        }
    }

    function restoreStartEnrollBtn(startBtn) {
        if (!startBtn) {
            return;
        }
        startBtn.disabled = false;
        startBtn.innerHTML = renderStartEnrollButtonHtml();
    }

    function renderQrCodeImage(qrContainer, qrSvg) {
        if (!qrContainer) {
            return;
        }
        if (qrSvg.startsWith("<svg") || qrSvg.startsWith("<?xml")) {
            const blob = new Blob([qrSvg], { type: "image/svg+xml" });
            const blobUrl = URL.createObjectURL(blob);
            const img = document.createElement("img");
            img.onload = () => URL.revokeObjectURL(blobUrl);
            img.onerror = () => URL.revokeObjectURL(blobUrl);
            img.src = blobUrl;
            img.alt = "MFA QR Code";
            img.classList.add("img-fluid");
            img.width = 200;
            img.height = 200;
            qrContainer.replaceChildren(img);
        } else {
            qrContainer.replaceChildren();
        }
    }

    function showConfirmEnrollError(errorBox, confirmBtn, msg) {
        if (errorBox) {
            errorBox.textContent = msg;
            errorBox.classList.remove("d-none");
        }
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.textContent = __t("Activate device");
        }
    }

    async function handleStartEnroll() {
        const labelInput = document.getElementById("mfa-device-label-input");
        const startBtn = document.getElementById("btn-mfa-start-enroll");
        const deviceName = labelInput?.value.trim() || "Google Authenticator";

        if (startBtn) {
            startBtn.disabled = true;
            startBtn.innerHTML = `
                <div class="spinner-border spinner-border-sm me-2" role="status"></div>
                <span>${__t("Generating keys...")}</span>`;
        }

        try {
            const response = await fetch("/api/v1/user/mfa/enroll", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ device_name: deviceName }),
            });

            const result = await response.json();
            if (!response.ok || !result.success) {
                showToast(result.message || __t("Error while generating MFA key."), "danger");
                restoreStartEnrollBtn(startBtn);
                return;
            }

            currentEnrollSecret = result.data?.secret || "";
            const qrSvg = result.data?.qr_svg || result.data?.qr_code_svg || "";
            renderQrCodeImage(document.getElementById("mfa-qr-container"), qrSvg);

            const secretInput = document.getElementById("mfa-secret-text");
            if (secretInput) {
                secretInput.value = currentEnrollSecret;
            }

            document.getElementById("mfa-enroll-step-1")?.classList.add("d-none");
            document.getElementById("mfa-enroll-step-2")?.classList.remove("d-none");
            document.getElementById("mfa-confirm-code-input")?.focus();
        } catch (err) {
            console.error("MFA enroll start error:", err);
            showToast(__t("Error connecting to MFA server."), "danger");
            restoreStartEnrollBtn(startBtn);
        }
    }

    function normalizeTotpDigits(raw) {
        return String(raw || "").replace(/[\s-]+/g, "").replace(/\D/g, "").slice(0, 6);
    }

    /**
     * Submits 6-digit TOTP verification code to confirm enrollment.
     */
    async function handleConfirmEnroll() {
        const codeInput = document.getElementById("mfa-confirm-code-input");
        const confirmBtn = document.getElementById("btn-mfa-confirm-enroll");
        const errorBox = document.getElementById("mfa-enroll-error");
        const labelInput = document.getElementById("mfa-device-label-input");
        const code = normalizeTotpDigits(codeInput?.value);
        if (codeInput && code !== "") {
            codeInput.value = code;
        }
        const deviceName = labelInput?.value.trim() || "Google Authenticator";

        if (code.length < 6) {
            if (errorBox) {
                errorBox.textContent = __t("Enter the full 6-digit code from your app.");
                errorBox.classList.remove("d-none");
            }
            return;
        }

        errorBox?.classList.add("d-none");
        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.innerHTML = `
                <div class="spinner-border spinner-border-sm me-1" role="status"></div>
                ${__t("Verifying...")}`;
        }

        try {
            const response = await fetch("/api/v1/user/mfa/confirm", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    device_name: deviceName,
                    secret: currentEnrollSecret,
                    code: code,
                }),
            });

            const result = await response.json();
            if (!response.ok || !result.success) {
                showConfirmEnrollError(
                    errorBox,
                    confirmBtn,
                    result.message || __t("Invalid TOTP verification code.")
                );
                return;
            }

            renderRecoveryCodes(result.data?.recovery_codes || []);
            document.getElementById("mfa-enroll-step-2")?.classList.add("d-none");
            document.getElementById("mfa-enroll-step-3")?.classList.remove("d-none");
            showToast(__t("Device has been successfully activated!"), "success");
        } catch (err) {
            console.error("MFA confirm code error:", err);
            showConfirmEnrollError(
                errorBox,
                confirmBtn,
                __t("Communication error while verifying code.")
            );
        }
    }

    /**
     * Renders emergency recovery codes in grid display.
     *
     * @param {Array<string>} codes Recovery codes.
     */
    function renderRecoveryCodes(codes) {
        const display = document.getElementById("mfa-recovery-codes-display");
        if (!display) {
            return;
        }

        if (!codes || codes.length === 0) {
            display.innerHTML = '<span class="text-secondary small">' +
                __t("Backup codes have not been generated.") + '</span>';
            return;
        }

        let gridHtml = '<div class="row row-cols-2 g-2 text-start">';
        codes.forEach((c) => {
            const escaped = escapeHtml(c);
            gridHtml += `<div class="col"><span class="badge bg-dark text-light p-2 w-100">${escaped}</span></div>`;
        });
        gridHtml += "</div>";
        display.innerHTML = gridHtml;
    }

    /**
     * Resets the enrollment stepper back to initial state.
     */
    function resetEnrollmentWizard() {
        currentEnrollSecret = "";
        const labelInput = document.getElementById("mfa-device-label-input");
        const codeInput = document.getElementById("mfa-confirm-code-input");
        const startBtn = document.getElementById("btn-mfa-start-enroll");
        const confirmBtn = document.getElementById("btn-mfa-confirm-enroll");
        const errorBox = document.getElementById("mfa-enroll-error");

        if (labelInput) {
            labelInput.value = "Google Authenticator";
        }
        if (codeInput) {
            codeInput.value = "";
        }
        if (errorBox) {
            errorBox.classList.add("d-none");
            errorBox.textContent = "";
        }
        if (startBtn) {
            startBtn.disabled = false;
            startBtn.innerHTML = renderStartEnrollButtonHtml();
        }
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.textContent = __t("Activate device");
        }

        document.getElementById("mfa-enroll-step-1")?.classList.remove("d-none");
        document.getElementById("mfa-enroll-step-2")?.classList.add("d-none");
        document.getElementById("mfa-enroll-step-3")?.classList.add("d-none");
    }

    const escapeHtml = (str) => globalThis.AmmonlyUtils.escapeHtml(str);

    globalThis.AmmonlyMfaEnroll = {
        handleStartEnroll,
        handleConfirmEnroll,
        renderRecoveryCodes,
        resetEnrollmentWizard,
    };
})();
