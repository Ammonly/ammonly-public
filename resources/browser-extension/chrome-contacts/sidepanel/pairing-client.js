/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file sidepanel/pairing-client.js
 * @description Cross-browser WebExtensions runtime messenger and `AMMONLY-BEXT-v1:` pairing token client
 * enforcing HTTPS-only Ammonly origins and explicit host confirmation before creating or replacing pairings.
 */
(function (root) {
    const TOKEN_PREFIX = "AMMONLY-BEXT-v1:";
    const RESTRICTED_URL_RE = /^(?:chrome|edge|about|moz-extension|chrome-extension|view-source):/i;

    function getExtApi() {
        return root.browser || root.chrome;
    }

    function isRestrictedTabUrl(url) {
        const str = String(url || "").trim();
        return !str || RESTRICTED_URL_RE.test(str);
    }

    function sendRuntimeMessage(payload) {
        const api = getExtApi();
        if (!api?.runtime?.sendMessage) {
            return Promise.resolve(null);
        }
        if (root.browser?.runtime?.sendMessage) {
            return root.browser.runtime.sendMessage(payload).catch(() => null);
        }
        return new Promise((resolve) => {
            try {
                const maybePromise = api.runtime.sendMessage(payload, (resp) => {
                    if (api.runtime?.lastError) {
                        resolve(null);
                        return;
                    }
                    resolve(resp ?? null);
                });
                if (maybePromise && typeof maybePromise.then === "function") {
                    maybePromise.catch(() => resolve(null));
                }
            } catch {
                resolve(null);
            }
        });
    }

    function decodeBase64UrlUtf8(encoded) {
        const normalized = String(encoded || "").trim().replaceAll("-", "+").replaceAll("_", "/");
        const padded = normalized + "=".repeat((4 - (normalized.length % 4)) % 4);
        const binary = root.atob(padded);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.codePointAt(i) || 0;
        }
        return new TextDecoder("utf-8").decode(bytes);
    }

    function parsePairingToken(rawToken) {
        const trimmed = String(rawToken || "").trim();
        if (!trimmed.startsWith(TOKEN_PREFIX)) {
            return null;
        }
        try {
            const parsed = JSON.parse(decodeBase64UrlUtf8(trimmed.slice(TOKEN_PREFIX.length)));
            const urlObj = new URL(String(parsed?.crm_origin || ""));
            if (urlObj.protocol !== "https:") {
                return null;
            }
            const pairingId = String(parsed?.pairing_id || "").trim();
            const pairingKey = String(parsed?.pairing_key || "").trim().toUpperCase();
            if (!/^bext_[a-f\d]{24}$/.test(pairingId) || !/^AMMX-[A-Z\d-]{16,80}$/.test(pairingKey)) {
                return null;
            }
            return {
                schema_version: 2,
                crm_origin: urlObj.origin,
                pairing_id: pairingId,
                pairing_key: pairingKey,
                key_hint: String(parsed?.key_hint || `${pairingKey.slice(0, 9)}...${pairingKey.slice(-4)}`),
                locale: parsed?.locale === "en" ? "en" : "pl",
            };
        } catch {
            return null;
        }
    }

    function extractHostSafely(origin) {
        try {
            return new URL(String(origin)).host;
        } catch {
            return String(origin || "");
        }
    }

    async function confirmPairingHost(targetOrigin, alwaysPrompt) {
        const currentResp = await sendRuntimeMessage({ type: "AMMONLY_GET_PAIRING_CONFIG" });
        const existingOrigin = String(currentResp?.config?.crm_origin || "").trim();
        const needsConfirmation = Boolean(existingOrigin) || alwaysPrompt;
        if (!needsConfirmation) {
            return { ok: true };
        }
        if (typeof root.confirm !== "function") {
            return { ok: false, reason: "CONFIRMATION_REQUIRED" };
        }
        const targetHost = extractHostSafely(targetOrigin);
        let promptText = `Pair Ammonly browser extension with host "${targetHost}"?`;
        if (existingOrigin && existingOrigin !== targetOrigin) {
            promptText = `Replace existing Ammonly pairing (${extractHostSafely(existingOrigin)})`
                + ` with host "${targetHost}"?`;
        } else if (existingOrigin) {
            promptText = `Overwrite existing Ammonly pairing for host "${targetHost}"?`;
        }
        return root.confirm(promptText) ? { ok: true } : { ok: false, reason: "USER_CANCELLED" };
    }

    async function requestOriginPermission(crmOrigin) {
        const api = getExtApi();
        if (!api?.permissions?.request) {
            return true;
        }
        try {
            const granted = await api.permissions.request({ origins: [`${crmOrigin}/*`] });
            return Boolean(granted);
        } catch {
            return false;
        }
    }

    async function applyPairingToken(rawInput) {
        let candidate = String(rawInput || "").trim();
        if (!candidate && root.navigator?.clipboard?.readText) {
            try {
                candidate = String((await root.navigator.clipboard.readText()) || "").trim();
            } catch {
                candidate = "";
            }
        }
        const config = parsePairingToken(candidate);
        if (!config) {
            return { ok: false, reason: "INVALID_TOKEN" };
        }
        const confirmed = await confirmPairingHost(config.crm_origin, false);
        if (!confirmed.ok) {
            return confirmed;
        }
        const permOk = await requestOriginPermission(config.crm_origin);
        if (!permOk) {
            return { ok: false, reason: "PERMISSION_DENIED" };
        }
        const saved = await sendRuntimeMessage({ type: "AMMONLY_SAVE_PAIRING_CONFIG", config });
        if (!saved?.ok) {
            return { ok: false, reason: "SAVE_FAILED" };
        }
        return { ok: true, config: saved.config || config };
    }

    async function probeActiveTabForPairingOffer(tabId) {
        const api = getExtApi();
        if (!api?.scripting?.executeScript) {
            return "";
        }
        try {
            const results = await api.scripting.executeScript({
                target: { tabId },
                func: () => new Promise((resolve) => {
                    const ch = new MessageChannel();
                    const timer = setTimeout(() => {
                        ch.port1.close?.();
                        resolve("");
                    }, 2200);
                    ch.port1.onmessage = (ev) => {
                        clearTimeout(timer);
                        const isOffer = ev?.data?.type === "AMMONLY_CRM_PAIRING_OFFER";
                        const tok = isOffer ? String(ev.data.pairing_token || "") : "";
                        ch.port1.close?.();
                        resolve(tok);
                    };
                    globalThis.postMessage(
                        { source: "ammonly-bext-probe", type: "AMMONLY_BEXT_PAIRING_HANDSHAKE_REQ" },
                        globalThis.location.origin,
                        [ch.port2]
                    );
                }),
            });
            return String(results?.[0]?.result || "").trim();
        } catch {
            return "";
        }
    }

    async function pairWithActiveAmmonlyTab() {
        const api = getExtApi();
        if (!api?.tabs?.query) {
            return { ok: false, reason: "NO_TABS_API" };
        }
        const [tab] = await api.tabs.query({ active: true, currentWindow: true });
        if (!tab?.id || isRestrictedTabUrl(tab.url)) {
            return { ok: false, reason: "RESTRICTED_TAB" };
        }
        let tabUrl;
        try {
            tabUrl = new URL(String(tab.url));
        } catch {
            return { ok: false, reason: "INVALID_TAB_URL" };
        }
        if (tabUrl.protocol !== "https:") {
            return { ok: false, reason: "HTTPS_REQUIRED" };
        }
        const confirmed = await confirmPairingHost(tabUrl.origin, true);
        if (!confirmed.ok) {
            return confirmed;
        }
        const permOk = await requestOriginPermission(tabUrl.origin);
        if (!permOk) {
            return { ok: false, reason: "PERMISSION_DENIED" };
        }
        const offeredToken = await probeActiveTabForPairingOffer(tab.id);
        const config = parsePairingToken(offeredToken);
        if (!config || config.crm_origin !== tabUrl.origin) {
            return { ok: false, reason: "NO_ACTIVE_PAIRING_MODAL" };
        }
        const saved = await sendRuntimeMessage({ type: "AMMONLY_SAVE_PAIRING_CONFIG", config });
        if (!saved?.ok) {
            return { ok: false, reason: "SAVE_FAILED" };
        }
        return { ok: true, config: saved.config || config };
    }

    const exported = {
        TOKEN_PREFIX,
        isRestrictedTabUrl,
        sendRuntimeMessage,
        parsePairingToken,
        applyPairingToken,
        pairWithActiveAmmonlyTab,
    };

    root.AmmonlyPairingClient = exported;
    if (typeof module !== "undefined" && module.exports) {
        module.exports = exported;
    }
})(typeof globalThis !== "undefined" ? globalThis : self);
