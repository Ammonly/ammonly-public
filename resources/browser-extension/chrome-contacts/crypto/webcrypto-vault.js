/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file crypto/webcrypto-vault.js
 * @description OWASP ASVS 5.0.0 V11/V14 WebCrypto vault: HKDF-SHA256 key separation (K_enc / K_mac),
 * non-extractable AES-256-GCM pairing secret wrapping, encrypted client queue with per-item IV + AAD,
 * mutual HMAC handshake, and signed purge.
 */
(function (root) {
    const HKDF_HANDSHAKE_INFO = "ammonly-bext-v1-handshake-hmac";
    const HKDF_STORAGE_INFO = "ammonly-bext-v1-storage-aes256gcm";
    const MAX_CLOCK_SKEW_SECONDS = 90;
    const USED_NONCE_LIMIT = 64;
    const DERIVED_KEY_CACHE_LIMIT = 4;
    const WRAP_DB_NAME = "ammonly_bext_keystore_v1";
    const WRAP_STORE_NAME = "wrap_keys";
    const WRAP_KEY_ID = "pairing_master_wrap_v1";
    const usedPurgeNonces = new Set();
    const derivedKeyCache = new Map();
    let volatileWrapKeyPromise = null;

    function cacheDerivedKey(cacheId, keyPromise) {
        if (derivedKeyCache.has(cacheId)) return derivedKeyCache.get(cacheId);
        if (derivedKeyCache.size >= DERIVED_KEY_CACHE_LIMIT) {
            derivedKeyCache.delete(derivedKeyCache.keys().next().value);
        }
        const safePromise = keyPromise.catch((err) => {
            derivedKeyCache.delete(cacheId);
            throw err;
        });
        derivedKeyCache.set(cacheId, safePromise);
        return safePromise;
    }

    function getSubtle() {
        const subtle = root.crypto?.subtle;
        if (!subtle) throw new Error("WebCrypto SubtleCrypto API is unavailable.");
        return subtle;
    }

    function utf8Bytes(text) {
        return new TextEncoder().encode(String(text));
    }

    function bytesToHex(buffer) {
        const arr = new Uint8Array(buffer);
        let out = "";
        for (let i = 0; i < arr.length; i += 1) out += arr[i].toString(16).padStart(2, "0");
        return out;
    }

    function hexToBytes(hex) {
        const clean = String(hex || "").trim().toLowerCase();
        if (!/^[a-f\d]{64}$/.test(clean)) return null;
        const out = new Uint8Array(32);
        for (let i = 0; i < 64; i += 2) out[i / 2] = Number.parseInt(clean.slice(i, i + 2), 16);
        return out;
    }

    function bytesToBase64(bytes) {
        const arr = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
        let bin = "";
        for (let i = 0; i < arr.length; i += 1) bin += String.fromCodePoint(arr[i]);
        return btoa(bin);
    }

    function base64ToBytes(b64) {
        const bin = atob(String(b64 || ""));
        const out = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i += 1) out[i] = bin.codePointAt(i) || 0;
        return out;
    }

    function openWrapKeyDb() {
        if (!root.indexedDB?.open) return Promise.resolve(null);
        return new Promise((resolve) => {
            try {
                const req = root.indexedDB.open(WRAP_DB_NAME, 1);
                req.onupgradeneeded = () => {
                    if (!req.result.objectStoreNames.contains(WRAP_STORE_NAME)) {
                        req.result.createObjectStore(WRAP_STORE_NAME);
                    }
                };
                req.onerror = () => resolve(null);
                req.onsuccess = () => resolve(req.result);
            } catch {
                resolve(null);
            }
        });
    }

    async function getOrCreateNonExtractableWrapKey() {
        if (volatileWrapKeyPromise) return volatileWrapKeyPromise;
        volatileWrapKeyPromise = (async () => {
            const db = await openWrapKeyDb();
            if (db) {
                const existing = await new Promise((resolve) => {
                    const store = db.transaction(WRAP_STORE_NAME, "readonly").objectStore(WRAP_STORE_NAME);
                    const getReq = store.get(WRAP_KEY_ID);
                    getReq.onsuccess = () => resolve(getReq.result || null);
                    getReq.onerror = () => resolve(null);
                });
                if (existing) {
                    db.close?.();
                    return existing;
                }
            }
            const generated = await getSubtle().generateKey(
                { name: "AES-GCM", length: 256 }, false, ["encrypt", "decrypt"]
            );
            if (db) {
                await new Promise((resolve) => {
                    const tx = db.transaction(WRAP_STORE_NAME, "readwrite");
                    tx.objectStore(WRAP_STORE_NAME).put(generated, WRAP_KEY_ID);
                    tx.oncomplete = () => resolve(true);
                    tx.onerror = () => resolve(false);
                });
                db.close?.();
            }
            return generated;
        })().catch((err) => {
            volatileWrapKeyPromise = null;
            throw err;
        });
        return volatileWrapKeyPromise;
    }

    async function wrapPairingSecret(rawPairingKey, pairingId) {
        const normalized = String(rawPairingKey || "").trim().toUpperCase();
        const normId = String(pairingId || "").trim();
        if (!normalized || !normId) throw new Error("Missing pairing secret or pairing ID for key wrapping.");
        const wrapKey = await getOrCreateNonExtractableWrapKey();
        const iv = root.crypto.getRandomValues(new Uint8Array(12));
        const ct = await getSubtle().encrypt(
            { name: "AES-GCM", iv, additionalData: utf8Bytes(`bext-pairing-wrap:${normId}`), tagLength: 128 },
            wrapKey,
            utf8Bytes(normalized)
        );
        return { iv: bytesToBase64(iv), ct: bytesToBase64(ct) };
    }

    async function unwrapPairingSecret(wrappedEnvelope, pairingId) {
        if (!wrappedEnvelope?.iv || !wrappedEnvelope?.ct || !pairingId) {
            throw new Error("Malformed wrapped pairing key envelope.");
        }
        const wrapKey = await getOrCreateNonExtractableWrapKey();
        const plainBuf = await getSubtle().decrypt(
            {
                name: "AES-GCM",
                iv: base64ToBytes(wrappedEnvelope.iv),
                additionalData: utf8Bytes(`bext-pairing-wrap:${String(pairingId).trim()}`),
                tagLength: 128,
            },
            wrapKey,
            base64ToBytes(wrappedEnvelope.ct)
        );
        return new TextDecoder().decode(plainBuf);
    }

    const SESSION_PAIRING_SLOT = "ammonly_bext_pairing_slot_v1";

    async function persistProtectedPairing(extApi, storageKey, config) {
        let cleanOrigin = String(config.crm_origin || "");
        while (cleanOrigin.endsWith("/")) cleanOrigin = cleanOrigin.slice(0, -1);
        const pairingId = String(config.pairing_id).trim();
        const pairingKey = String(config.pairing_key).trim().toUpperCase();
        const keyHint = String(config.key_hint || `${pairingKey.slice(0, 9)}...${pairingKey.slice(-4)}`);
        const wrapped = await wrapPairingSecret(pairingKey, pairingId);
        const storedRecord = {
            schema_version: 2, crm_origin: cleanOrigin, pairing_id: pairingId, key_hint: keyHint,
            locale: config.locale === "en" ? "en" : "pl",
            paired_at: config.paired_at || new Date().toISOString(),
            wrapped_pairing_key: wrapped,
        };
        await extApi.storage.local.set({ [storageKey]: storedRecord });
        try {
            await extApi.storage?.session?.setAccessLevel?.({ accessLevel: "TRUSTED_CONTEXTS" });
            await extApi.storage?.session?.set?.({
                [SESSION_PAIRING_SLOT]: { pairing_id: pairingId, pairing_key: pairingKey },
            });
        } catch (err) {
            root.console?.debug?.("[AmmonlyVault] Session cache set skipped:", err);
        }
        return { ...storedRecord, pairing_key: pairingKey };
    }

    async function unwrapStoredPairing(extApi, stored) {
        let sessionKey = "";
        try {
            const entry = (await extApi.storage?.session?.get?.([SESSION_PAIRING_SLOT]))?.[SESSION_PAIRING_SLOT];
            if (entry?.pairing_id === stored.pairing_id && typeof entry.pairing_key === "string") {
                sessionKey = entry.pairing_key;
            }
        } catch (err) {
            root.console?.debug?.("[AmmonlyVault] Session cache get skipped:", err);
        }
        const rawKey = sessionKey || await unwrapPairingSecret(stored.wrapped_pairing_key, stored.pairing_id);
        if (!sessionKey && rawKey && extApi.storage?.session?.set) {
            try {
                await extApi.storage.session.set({
                    [SESSION_PAIRING_SLOT]: { pairing_id: stored.pairing_id, pairing_key: rawKey },
                });
            } catch (err) {
                root.console?.debug?.("[AmmonlyVault] Session cache backfill skipped:", err);
            }
        }
        return { ...stored, pairing_key: rawKey };
    }

    async function importMasterIkms(rawPairingKey) {
        const normalized = String(rawPairingKey || "").trim().toUpperCase();
        if (!normalized) throw new Error("Missing pairing key.");
        return getSubtle().importKey("raw", utf8Bytes(normalized), "HKDF", false, ["deriveKey", "deriveBits"]);
    }

    async function deriveStorageKey(rawPairingKey, pairingId) {
        const normKey = String(rawPairingKey || "").trim().toUpperCase();
        const normId = String(pairingId || "").trim();
        return cacheDerivedKey(`aes:${normId}:${normKey}`, async function buildAes() {
            const ikm = await importMasterIkms(normKey);
            return getSubtle().deriveKey(
                { name: "HKDF", hash: "SHA-256", salt: utf8Bytes(normId), info: utf8Bytes(HKDF_STORAGE_INFO) },
                ikm, { name: "AES-GCM", length: 256 }, false, ["encrypt", "decrypt"]
            );
        }());
    }

    async function deriveHandshakeMacKey(rawPairingKey, pairingId) {
        const normKey = String(rawPairingKey || "").trim().toUpperCase();
        const normId = String(pairingId || "").trim();
        return cacheDerivedKey(`mac:${normId}:${normKey}`, async function buildMac() {
            const ikm = await importMasterIkms(normKey);
            return getSubtle().deriveKey(
                { name: "HKDF", hash: "SHA-256", salt: utf8Bytes(normId), info: utf8Bytes(HKDF_HANDSHAKE_INFO) },
                ikm, { name: "HMAC", hash: "SHA-256", length: 256 }, false, ["sign", "verify"]
            );
        }());
    }

    async function deriveHandshakeKeyHexForTest(rawPairingKey, pairingId) {
        const ikm = await importMasterIkms(rawPairingKey);
        const bits = await getSubtle().deriveBits(
            {
                name: "HKDF", hash: "SHA-256",
                salt: utf8Bytes(String(pairingId || "").trim()), info: utf8Bytes(HKDF_HANDSHAKE_INFO),
            },
            ikm, 256
        );
        return bytesToHex(bits);
    }

    async function sha256Hex(text) {
        return bytesToHex(await getSubtle().digest("SHA-256", utf8Bytes(text)));
    }

    function buildItemAad(pairingId, clientItemId) {
        return utf8Bytes(`bext-item:${pairingId}:${clientItemId}`);
    }

    async function encryptContactItem(rawPairingKey, pairingId, itemObj) {
        const clientItemId = String(itemObj.client_item_id || crypto.randomUUID());
        const normalizedItem = { ...itemObj, client_item_id: clientItemId };
        const aesKey = await deriveStorageKey(rawPairingKey, pairingId);
        const iv = root.crypto.getRandomValues(new Uint8Array(12));
        const ciphertext = await getSubtle().encrypt(
            { name: "AES-GCM", iv, additionalData: buildItemAad(pairingId, clientItemId), tagLength: 128 },
            aesKey, utf8Bytes(JSON.stringify(normalizedItem))
        );
        return {
            client_item_id: clientItemId,
            captured_at: Number(normalizedItem.captured_at || Date.now()),
            iv: bytesToBase64(iv),
            ct: bytesToBase64(ciphertext),
        };
    }

    async function decryptContactItem(rawPairingKey, pairingId, envelope) {
        if (!envelope?.client_item_id || !envelope.iv || !envelope.ct) {
            throw new Error("Malformed encrypted queue envelope.");
        }
        const aesKey = await deriveStorageKey(rawPairingKey, pairingId);
        const plainBuf = await getSubtle().decrypt(
            {
                name: "AES-GCM", iv: base64ToBytes(envelope.iv),
                additionalData: buildItemAad(pairingId, envelope.client_item_id), tagLength: 128,
            },
            aesKey, base64ToBytes(envelope.ct)
        );
        return JSON.parse(new TextDecoder().decode(plainBuf));
    }

    async function computeBatchDigest(items) {
        const canonical = items
            .map((it) => [
                it.client_item_id, it.first_name || it.c_o || "",
                it.last_name || it.subject || "", it.email || it.detected_nip || "",
            ].join(":"))
            .sort((a, b) => a.localeCompare(b))
            .join("|");
        return sha256Hex(canonical);
    }

    async function verifyServerHello(preconfig, offer, nowUnixSeconds = Math.floor(Date.now() / 1000)) {
        if (!preconfig?.pairing_id || !preconfig?.pairing_key || !preconfig?.crm_origin) return false;
        if (!offer || offer.pairing_id !== preconfig.pairing_id || !offer.server_nonce) return false;
        const issuedAt = Number(offer.issued_at || 0);
        const macBytes = hexToBytes(offer.server_hello_mac);
        if (!macBytes || !Number.isFinite(issuedAt) || Math.abs(nowUnixSeconds - issuedAt) > MAX_CLOCK_SKEW_SECONDS) {
            return false;
        }
        const macKey = await deriveHandshakeMacKey(preconfig.pairing_key, preconfig.pairing_id);
        const canonical = [
            "SRV_HELLO", "v1", preconfig.pairing_id, preconfig.crm_origin, String(offer.server_nonce), String(issuedAt),
        ].join("|");
        return getSubtle().verify("HMAC", macKey, macBytes, utf8Bytes(canonical));
    }

    async function signClientProof(preconfig, serverNonce, items) {
        const extNonce = bytesToHex(root.crypto.getRandomValues(new Uint8Array(16)));
        const batchSha256 = await computeBatchDigest(items);
        const macKey = await deriveHandshakeMacKey(preconfig.pairing_key, preconfig.pairing_id);
        const canonical = [
            "EXT_PROOF", "v1", preconfig.pairing_id, preconfig.crm_origin, String(serverNonce), extNonce, batchSha256,
        ].join("|");
        const sig = await getSubtle().sign("HMAC", macKey, utf8Bytes(canonical));
        return { ext_nonce: extNonce, batch_sha256: batchSha256, client_proof_mac: bytesToHex(sig) };
    }

    async function verifySignedPurgeToken(preconfig, token, nowUnixSeconds = Math.floor(Date.now() / 1000)) {
        if (!token || token.pairing_id !== preconfig?.pairing_id || !token.purge_nonce) return false;
        if (usedPurgeNonces.has(token.purge_nonce)) return false;
        const issuedAt = Number(token.issued_at || 0);
        const macBytes = hexToBytes(token.purge_mac);
        if (!macBytes || !Number.isFinite(issuedAt) || Math.abs(nowUnixSeconds - issuedAt) > MAX_CLOCK_SKEW_SECONDS) {
            return false;
        }
        const mode = token.mode === "all" ? "all" : "selected";
        const idsList = Array.isArray(token.client_item_ids)
            ? token.client_item_ids.map((v) => String(v).trim()).filter(Boolean).sort((a, b) => a.localeCompare(b))
            : [];
        const expectedIdsSha = await sha256Hex(mode === "all" ? "*" : idsList.join(","));
        if (expectedIdsSha !== String(token.ids_sha256 || "").toLowerCase()) return false;
        const macKey = await deriveHandshakeMacKey(preconfig.pairing_key, preconfig.pairing_id);
        const canonical = [
            "EXT_PURGE", "v1", preconfig.pairing_id, preconfig.crm_origin,
            String(token.purge_nonce), mode, expectedIdsSha, String(issuedAt),
        ].join("|");
        const valid = await getSubtle().verify("HMAC", macKey, macBytes, utf8Bytes(canonical));
        if (valid) {
            if (usedPurgeNonces.size >= USED_NONCE_LIMIT) {
                usedPurgeNonces.delete(usedPurgeNonces.values().next().value);
            }
            usedPurgeNonces.add(token.purge_nonce);
        }
        return valid;
    }

    const api = {
        HKDF_HANDSHAKE_INFO,
        HKDF_STORAGE_INFO,
        deriveHandshakeKeyHexForTest,
        wrapPairingSecret,
        unwrapPairingSecret,
        persistProtectedPairing,
        unwrapStoredPairing,
        encryptContactItem,
        decryptContactItem,
        computeBatchDigest,
        verifyServerHello,
        signClientProof,
        verifySignedPurgeToken,
        sha256Hex,
    };

    root.AmmonlyWebCryptoVault = api;
    if (typeof module !== "undefined" && module.exports) module.exports = api;
})(typeof globalThis !== "undefined" ? globalThis : self);
