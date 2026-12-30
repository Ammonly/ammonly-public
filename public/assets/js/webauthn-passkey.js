/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webauthn-passkey.js
 * @description FIDO2 / WebAuthn Level 3 Passkey enrollment, passwordless login, MFA, and step-up verification.
 */
(() => {
    function resolveCsrfToken(explicitToken) {
        if (explicitToken) return String(explicitToken);
        if (typeof globalThis.AmmonlyUtils?.getCsrfToken === "function") {
            return String(globalThis.AmmonlyUtils.getCsrfToken() || "");
        }
        return (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || "";
    }

    /** Checks whether WebAuthn PublicKeyCredential APIs are available in the current browser context. */
    function isSupported() {
        return Boolean(
            globalThis.PublicKeyCredential
            && globalThis.navigator?.credentials
            && typeof globalThis.navigator.credentials.create === "function"
            && typeof globalThis.navigator.credentials.get === "function"
        );
    }

    function toUint8Bytes(buffer) {
        if (buffer instanceof Uint8Array) {
            return buffer;
        }
        if (buffer instanceof ArrayBuffer) {
            return new Uint8Array(buffer);
        }
        if (ArrayBuffer.isView(buffer)) {
            return new Uint8Array(buffer.buffer, buffer.byteOffset, buffer.byteLength);
        }
        return new Uint8Array([]);
    }

    /** Converts an ArrayBuffer or TypedArray into RFC 4648 Base64URL without padding. */
    function bufferToBase64Url(buffer) {
        const bytes = toUint8Bytes(buffer);
        let binary = "";
        for (let i = 0; i < bytes.byteLength; i += 1) {
            binary += String.fromCodePoint(bytes[i]);
        }
        const base64 = typeof globalThis.btoa === "function"
            ? globalThis.btoa(binary)
            : globalThis.Buffer.from(bytes).toString("base64");
        let urlSafe = base64.replaceAll("+", "-").replaceAll("/", "_");
        while (urlSafe.endsWith("=")) {
            urlSafe = urlSafe.slice(0, -1);
        }
        return urlSafe;
    }

    /** Converts an RFC 4648 Base64URL string into an ArrayBuffer. */
    function base64UrlToBuffer(base64url) {
        const normalized = String(base64url || "").replaceAll("-", "+").replaceAll("_", "/");
        const padLength = (4 - (normalized.length % 4)) % 4;
        const padded = normalized + "=".repeat(padLength);
        const binary = typeof globalThis.atob === "function"
            ? globalThis.atob(padded)
            : globalThis.Buffer.from(padded, "base64").toString("binary");
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.codePointAt(i) ?? 0;
        }
        return bytes.buffer;
    }

    /** Transforms JSON PublicKeyCredentialCreationOptions into browser-native ArrayBuffer fields. */
    function prepareCreationOptions(rawOptions) {
        const source = rawOptions?.publicKey ?? rawOptions ?? {};
        const publicKey = {
            ...source,
            challenge: base64UrlToBuffer(source.challenge),
            user: {
                ...source.user,
                id: base64UrlToBuffer(source.user?.id || ""),
            },
        };
        if (Array.isArray(source.excludeCredentials)) {
            publicKey.excludeCredentials = source.excludeCredentials.map((cred) => ({
                ...cred,
                id: base64UrlToBuffer(cred.id),
            }));
        }
        return publicKey;
    }

    /** Transforms JSON PublicKeyCredentialRequestOptions into browser-native ArrayBuffer fields. */
    function prepareRequestOptions(rawOptions) {
        const source = rawOptions?.publicKey ?? rawOptions ?? {};
        const publicKey = {
            ...source,
            challenge: base64UrlToBuffer(source.challenge),
        };
        if (Array.isArray(source.allowCredentials)) {
            publicKey.allowCredentials = source.allowCredentials.map((cred) => ({
                ...cred,
                id: base64UrlToBuffer(cred.id),
            }));
        }
        return publicKey;
    }

    async function postJson(url, payload, csrfToken) {
        const response = await globalThis.AmmonlyApiClient.raw(url, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const body = await response.json();
        if (!response.ok || body?.success === false) {
            const error = new Error(
                globalThis.AmmonlyApiClient.extractError(body, "WebAuthn ceremony request failed.")
            );
            error.status = response.status;
            error.payload = body;
            throw error;
        }
        return body;
    }

    /**
     * Executes full WebAuthn passkey registration ceremony (`navigator.credentials.create`).
     *
     * @param {Object} [params]
     * @returns {Promise<Object>} Verification API response payload.
     */
    async function registerPasskey(params = {}) {
        if (!isSupported()) {
            throw new Error("WebAuthn passkeys are not supported in this browser.");
        }
        const {
            deviceName = "Passkey",
            password = "",
            mfaCode = "",
            csrfToken = "",
            optionsUrl = "/api/v1/user/webauthn/register/options",
            verifyUrl = "/api/v1/user/webauthn/register/verify",
        } = params;
        const token = resolveCsrfToken(csrfToken);

        const optionsEnvelope = await postJson(
            optionsUrl,
            { password, mfa_code: mfaCode },
            token
        );
        const publicKey = prepareCreationOptions(optionsEnvelope.data || optionsEnvelope);
        const credential = await globalThis.navigator.credentials.create({ publicKey });
        if (!credential?.response) {
            throw new Error("Passkey creation was cancelled or returned an empty credential.");
        }

        const transports = typeof credential.response.getTransports === "function"
            ? credential.response.getTransports()
            : [];

        return postJson(
            verifyUrl,
            {
                device_name: deviceName,
                client_data_json: bufferToBase64Url(credential.response.clientDataJSON),
                attestation_object: bufferToBase64Url(credential.response.attestationObject),
                transports: Array.isArray(transports) ? transports : [],
                password,
                mfa_code: mfaCode,
            },
            token
        );
    }

    /**
     * Executes WebAuthn assertion ceremony (`navigator.credentials.get`) for passwordless login or MFA.
     *
     * @param {Object} [params]
     * @returns {Promise<Object>} Verification API response payload.
     */
    async function authenticatePasskey(params = {}) {
        if (!isSupported()) {
            throw new Error("WebAuthn passkeys are not supported in this browser.");
        }
        const {
            email = "",
            mfaTicket = "",
            csrfToken = "",
            autoRedirect = true,
            optionsUrl = "/api/v1/auth/webauthn/options",
            verifyUrl = "",
        } = params;
        const token = resolveCsrfToken(csrfToken);

        const optionsEnvelope = await postJson(optionsUrl, { email }, token);
        const publicKey = prepareRequestOptions(optionsEnvelope.data || optionsEnvelope);
        const credential = await globalThis.navigator.credentials.get({ publicKey });
        if (!credential?.response) {
            throw new Error("Passkey authentication was cancelled or returned an empty assertion.");
        }

        const credentialId = credential.rawId
            ? bufferToBase64Url(credential.rawId)
            : String(credential.id || "");
        const assertionPayload = {
            credential_id: credentialId,
            client_data_json: bufferToBase64Url(credential.response.clientDataJSON),
            authenticator_data: bufferToBase64Url(credential.response.authenticatorData),
            signature: bufferToBase64Url(credential.response.signature),
        };
        if (mfaTicket) {
            assertionPayload.mfa_ticket = mfaTicket;
        }

        const resolvedVerifyUrl = verifyUrl || (mfaTicket ? "/api/v1/auth/mfa/verify" : "/api/v1/auth/webauthn/verify");
        const result = await postJson(resolvedVerifyUrl, assertionPayload, token);
        const redirectTarget = result?.data?.mfa_enrollment_url || result?.data?.redirect_url || "";
        if (autoRedirect && redirectTarget && typeof globalThis.AmmonlySafeRedirector?.safeRedirect === "function") {
            globalThis.AmmonlySafeRedirector.safeRedirect(redirectTarget, "/");
        }

        return result;
    }

    /** Performs step-up re-authentication using an enrolled WebAuthn passkey without page redirect. */
    async function verifyStepUpPasskey(params = {}) {
        return authenticatePasskey({
            ...params,
            autoRedirect: false,
        });
    }

    globalThis.AmmonlyWebAuthnPasskey = {
        isSupported,
        bufferToBase64Url,
        base64UrlToBuffer,
        prepareCreationOptions,
        prepareRequestOptions,
        registerPasskey,
        authenticatePasskey,
        verifyStepUpPasskey,
    };
})();
