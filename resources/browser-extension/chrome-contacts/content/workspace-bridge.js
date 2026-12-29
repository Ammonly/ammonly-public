/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file content/workspace-bridge.js
 * @description Cross-browser isolated-world content script injected exclusively on the paired Workspace origin
 * (`all_frames: false`). Enforces OWASP ASVS 5.0.0 V3.5 top-frame origin isolation and private MessageChannel port.
 */
(function () {
    if (globalThis.top !== globalThis.self || globalThis.__ammonlyWorkspaceBridgeBound) {
        return;
    }
    globalThis.__ammonlyWorkspaceBridgeBound = true;

    const extApi = globalThis.browser || globalThis.chrome;
    let cachedOrigin = null;
    let activePort = null;

    function sendRuntimeMessage(payload) {
        if (globalThis.browser?.runtime?.sendMessage) {
            return globalThis.browser.runtime.sendMessage(payload).catch(() => null);
        }
        return new Promise((resolve) => {
            try {
                extApi.runtime.sendMessage(payload, (resp) => {
                    if (extApi.runtime?.lastError) {
                        resolve(null);
                        return;
                    }
                    resolve(resp ?? null);
                });
            } catch {
                resolve(null);
            }
        });
    }

    async function resolveAllowedOrigin() {
        if (cachedOrigin !== null) {
            return cachedOrigin;
        }
        const runtimeCfg = await sendRuntimeMessage({ type: "AMMONLY_GET_PAIRING_CONFIG" });
        if (typeof runtimeCfg?.config?.crm_origin === "string" && runtimeCfg.config.crm_origin) {
            cachedOrigin = runtimeCfg.config.crm_origin;
            return cachedOrigin;
        }
        try {
            const url = extApi.runtime.getURL("config/preconfig.json");
            const res = await fetch(url);
            const cfg = await res.json();
            cachedOrigin = typeof cfg?.crm_origin === "string" ? cfg.crm_origin : "";
        } catch {
            cachedOrigin = "";
        }
        return cachedOrigin;
    }

    function bindPrivatePort(port, expectedOrigin) {
        if (activePort) {
            try {
                activePort.close();
            } catch (err) {
                console.debug("[AmmonlyBridge] Closing stale port:", err);
            }
        }
        activePort = port;
        port.onmessage = async (portEvent) => {
            const msg = portEvent.data;
            if (!msg || typeof msg !== "object" || globalThis.location.origin !== expectedOrigin) {
                return;
            }
            if (msg.type === "AMMONLY_CRM_PURGE_REQUEST" && msg.purge_token) {
                const resp = await sendRuntimeMessage({
                    type: "AMMONLY_BEXT_VERIFY_AND_PURGE",
                    origin: globalThis.location.origin,
                    purge_token: msg.purge_token,
                });
                if (!resp) {
                    port.postMessage({ type: "AMMONLY_BEXT_PURGE_ACK", ok: false });
                    return;
                }
                port.postMessage({
                    type: "AMMONLY_BEXT_PURGE_ACK",
                    ok: Boolean(resp.ok),
                    remaining_count: Number(resp.remaining_count ?? 0),
                });
            }
        };
        port.start?.();
    }

    globalThis.addEventListener("message", async (event) => {
        if (event.source !== globalThis || !event.data || typeof event.data !== "object") {
            return;
        }
        if (event.data.source !== "ammonly-crm-host" || event.data.type !== "AMMONLY_CRM_HELLO_INIT") {
            return;
        }
        const transferredPort = event.ports?.[0];
        if (!transferredPort) {
            return;
        }

        const expectedOrigin = await resolveAllowedOrigin();
        if (!expectedOrigin || event.origin !== expectedOrigin || globalThis.location.origin !== expectedOrigin) {
            return;
        }

        const offers = Array.isArray(event.data.offers) ? event.data.offers : [];
        const response = await sendRuntimeMessage({
            type: "AMMONLY_BEXT_MUTUAL_HANDSHAKE",
            origin: event.origin,
            offers,
        });
        if (!response?.matched) {
            transferredPort.postMessage({ type: "AMMONLY_BEXT_NO_MATCH" });
            return;
        }
        bindPrivatePort(transferredPort, expectedOrigin);
        transferredPort.postMessage({
            type: "AMMONLY_BEXT_HANDSHAKE_PROOF",
            pairing_id: response.pairing_id,
            server_nonce: response.server_nonce,
            ext_nonce: response.ext_nonce,
            batch_sha256: response.batch_sha256,
            client_proof_mac: response.client_proof_mac,
            pending_count: response.pending_count,
            items: response.items,
        });
    });
})();
