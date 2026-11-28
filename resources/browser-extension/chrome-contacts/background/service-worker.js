/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file background/service-worker.js
 * @description Cross-browser MV3 background coordinator (Chromium Service Worker & Firefox Event Page):
 * encrypted offline queue (AES-256-GCM), runtime `AMMONLY-BEXT-v1` pairing + dynamic content-script registration,
 * TTL retention cleanup, mutual HMAC handshake verification, signed purge, Vision snipping crop, and WebClip bridge.
 */
if (typeof importScripts === "function" && !globalThis.AmmonlyWebCryptoVault) {
    importScripts("../crypto/webcrypto-vault.js");
}

const extApi = globalThis.browser || globalThis.chrome;
const STORAGE_QUEUE_KEY = "ammonly_encrypted_queue_v1";
const STORAGE_PENDING_DRAFT_KEY = "ammonly_pending_draft_v1";
const STORAGE_PAIRING_KEY = "ammonly_pairing_config_v1";
const BRIDGE_SCRIPT_ID = "ammonly-crm-bridge";
const RETENTION_TTL_MS = 30 * 24 * 60 * 60 * 1000;
const RETENTION_ALARM = "ammonly-queue-retention-sweep";
const MAX_SNIP_BYTES = 512 * 1024;

let preconfigCache = null;

function isValidPairingConfig(cfg) {
    return Boolean(
        cfg && typeof cfg.crm_origin === "string" && /^https?:\/\/[^/]+$/i.test(cfg.crm_origin)
        && typeof cfg.pairing_id === "string" && cfg.pairing_id.length >= 12
        && typeof cfg.pairing_key === "string" && cfg.pairing_key.length >= 16
    );
}

async function loadPreconfig() {
    if (preconfigCache) return preconfigCache;
    const stored = await extApi.storage.local.get([STORAGE_PAIRING_KEY]);
    if (isValidPairingConfig(stored?.[STORAGE_PAIRING_KEY])) {
        preconfigCache = stored[STORAGE_PAIRING_KEY];
        return preconfigCache;
    }
    try {
        const res = await fetch(extApi.runtime.getURL("config/preconfig.json"));
        const fileCfg = await res.json();
        if (isValidPairingConfig(fileCfg)) {
            preconfigCache = fileCfg;
            return preconfigCache;
        }
    } catch (err) {
        if (err) preconfigCache = null;
    }
    return null;
}

async function injectBridgeIntoMatchingTabs(matchPattern) {
    try {
        const openTabs = await extApi.tabs.query({ url: matchPattern });
        for (const tab of openTabs || []) {
            if (tab?.id) {
                await extApi.scripting.executeScript({ target: { tabId: tab.id }, files: ["content/crm-bridge.js"] });
            }
        }
    } catch (err) {
        console.debug("[AmmonlySW] Active tab bridge injection skipped:", err);
    }
}

function trimTrailingSlashes(raw) {
    let s = String(raw || "");
    while (s.endsWith("/")) s = s.slice(0, -1);
    return s;
}

async function ensureBridgeContentScript(crmOrigin) {
    if (!crmOrigin || !/^https?:\/\/[^/]+$/i.test(crmOrigin) || !extApi.scripting?.registerContentScripts) return;
    const matchPattern = `${trimTrailingSlashes(crmOrigin)}/*`;
    try {
        await extApi.scripting.unregisterContentScripts({ ids: [BRIDGE_SCRIPT_ID] });
    } catch (err) {
        console.debug("[AmmonlySW] Unregister prior bridge skipped:", err);
    }
    try {
        await extApi.scripting.registerContentScripts([{
            id: BRIDGE_SCRIPT_ID,
            matches: [matchPattern],
            js: ["content/crm-bridge.js"],
            runAt: "document_idle",
            allFrames: false,
            persistAcrossSessions: true,
        }]);
    } catch (err) {
        console.warn("[AmmonlySW] Unable to register dynamic CRM bridge:", err);
    }
    await injectBridgeIntoMatchingTabs(matchPattern);
}

async function saveRuntimePairingConfig(config) {
    if (!isValidPairingConfig(config)) return { ok: false, reason: "INVALID_CONFIG" };
    const cleanOrigin = trimTrailingSlashes(config.crm_origin);
    const normalized = {
        schema_version: 1,
        crm_origin: cleanOrigin,
        pairing_id: String(config.pairing_id).trim(),
        pairing_key: String(config.pairing_key).trim().toUpperCase(),
        key_hint: String(config.key_hint || ""),
        locale: config.locale === "en" ? "en" : "pl",
        paired_at: new Date().toISOString(),
    };
    await extApi.storage.local.set({ [STORAGE_PAIRING_KEY]: normalized });
    preconfigCache = normalized;
    await ensureBridgeContentScript(cleanOrigin);
    return { ok: true, config: normalized };
}

async function readRawEnvelopes() {
    const data = await extApi.storage.local.get([STORAGE_QUEUE_KEY]);
    return Array.isArray(data?.[STORAGE_QUEUE_KEY]) ? data[STORAGE_QUEUE_KEY] : [];
}

async function writeRawEnvelopes(envelopes) {
    await extApi.storage.local.set({ [STORAGE_QUEUE_KEY]: envelopes });
    const count = envelopes.length;
    if (extApi.action?.setBadgeText) {
        await extApi.action.setBadgeText({ text: count > 0 ? String(count) : "" });
    }
    if (count > 0 && extApi.action?.setBadgeBackgroundColor) {
        await extApi.action.setBadgeBackgroundColor({ color: "#206bc4" });
    }
}

async function sweepExpiredEnvelopes() {
    const cutoff = Date.now() - RETENTION_TTL_MS;
    const current = await readRawEnvelopes();
    const fresh = current.filter((env) => Number(env.captured_at || 0) >= cutoff);
    if (fresh.length !== current.length) await writeRawEnvelopes(fresh);
}

async function enqueueEncryptedContact(contactPayload) {
    const cfg = await loadPreconfig();
    if (!cfg?.pairing_key || !cfg?.pairing_id) return { ok: false, reason: "UNPAIRED" };
    const vault = globalThis.AmmonlyWebCryptoVault;
    const envelope = await vault.encryptContactItem(
        cfg.pairing_key,
        cfg.pairing_id,
        { ...contactPayload, captured_at: Date.now() }
    );
    const current = await readRawEnvelopes();
    current.push(envelope);
    await writeRawEnvelopes(current);
    return { ok: true, count: current.length, client_item_id: envelope.client_item_id };
}

async function decryptAllQueuedContacts() {
    const cfg = await loadPreconfig();
    if (!cfg?.pairing_key || !cfg?.pairing_id) return [];
    await sweepExpiredEnvelopes();
    const envelopes = await readRawEnvelopes();
    const vault = globalThis.AmmonlyWebCryptoVault;
    const items = [];
    for (const env of envelopes) {
        try {
            items.push(await vault.decryptContactItem(cfg.pairing_key, cfg.pairing_id, env));
        } catch (err) {
            console.warn("[AmmonlySW] Skipping unreadable queue envelope:", err);
        }
    }
    return items;
}

async function handleMutualHandshake(origin, offers) {
    const cfg = await loadPreconfig();
    const vault = globalThis.AmmonlyWebCryptoVault;
    if (!cfg?.crm_origin || origin !== cfg.crm_origin || !Array.isArray(offers)) return { matched: false };
    const matchingOffer = offers.find((o) => o?.pairing_id === cfg.pairing_id);
    if (!matchingOffer || !(await vault.verifyServerHello(cfg, matchingOffer))) return { matched: false };
    const items = await decryptAllQueuedContacts();
    if (items.length === 0) return { matched: false, empty: true };
    const proof = await vault.signClientProof(cfg, matchingOffer.server_nonce, items);
    return {
        matched: true,
        pairing_id: cfg.pairing_id,
        server_nonce: matchingOffer.server_nonce,
        ext_nonce: proof.ext_nonce,
        batch_sha256: proof.batch_sha256,
        client_proof_mac: proof.client_proof_mac,
        pending_count: items.length,
        items,
    };
}

async function handleSignedPurge(origin, purgeToken) {
    const cfg = await loadPreconfig();
    const vault = globalThis.AmmonlyWebCryptoVault;
    if (!cfg?.crm_origin || origin !== cfg.crm_origin || !(await vault.verifySignedPurgeToken(cfg, purgeToken))) {
        return { ok: false, remaining_count: -1 };
    }
    if (purgeToken.mode === "all") {
        await writeRawEnvelopes([]);
        await extApi.storage.local.remove([STORAGE_PENDING_DRAFT_KEY]);
        return { ok: true, remaining_count: 0 };
    }
    const removeSet = new Set(Array.isArray(purgeToken.client_item_ids) ? purgeToken.client_item_ids : []);
    const remaining = (await readRawEnvelopes()).filter((env) => !removeSet.has(env.client_item_id));
    await writeRawEnvelopes(remaining);
    return { ok: true, remaining_count: remaining.length };
}

async function blobToDataUrl(blob) {
    const bytes = new Uint8Array(await blob.arrayBuffer());
    let bin = "";
    for (const byte of bytes) bin += String.fromCodePoint(byte);
    return `data:${blob.type || "image/png"};base64,${globalThis.btoa(bin)}`;
}

function computeCropBounds(bitmap, rect) {
    const dpr = Number(rect?.dpr || 1);
    const sx = rect ? Math.max(0, Math.round(rect.x * dpr)) : 0;
    const sy = rect ? Math.max(0, Math.round(rect.y * dpr)) : 0;
    const sw = rect ? Math.min(bitmap.width - sx, Math.round(rect.width * dpr)) : bitmap.width;
    const sh = rect ? Math.min(bitmap.height - sy, Math.round(rect.height * dpr)) : bitmap.height;
    return { sx, sy, sw, sh };
}

async function cropDataUrlRegion(dataUrl, rect) {
    if (!dataUrl || typeof OffscreenCanvas === "undefined" || typeof createImageBitmap === "undefined") {
        return dataUrl && dataUrl.length <= MAX_SNIP_BYTES ? dataUrl : "";
    }
    try {
        const bitmap = await createImageBitmap(await (await fetch(dataUrl)).blob());
        try {
            const { sx, sy, sw, sh } = computeCropBounds(bitmap, rect);
            if (sw <= 4 || sh <= 4) return "";
            const scale = Math.min(1, 1024 / Math.max(sw, sh));
            const dw = Math.max(1, Math.round(sw * scale));
            const dh = Math.max(1, Math.round(sh * scale));
            const canvas = new OffscreenCanvas(dw, dh);
            canvas.getContext("2d").drawImage(bitmap, sx, sy, sw, sh, 0, 0, dw, dh);
            const outBlob = await canvas.convertToBlob({ type: "image/webp", quality: 0.84 });
            return outBlob.size <= MAX_SNIP_BYTES ? await blobToDataUrl(outBlob) : "";
        } finally {
            bitmap.close();
        }
    } catch (err) {
        console.debug("[AmmonlySW] Crop fallback:", err);
        return "";
    }
}

async function decodeDataUrlQr(dataUrl, rect = null) {
    if (extApi.offscreen?.createDocument) {
        if (!(await extApi.offscreen.hasDocument())) {
            await extApi.offscreen.createDocument({
                url: "offscreen/vision-worker.html",
                reasons: ["BLOBS"],
                justification: "Decode QR code contact cards on volatile OffscreenCanvas.",
            });
        }
        return extApi.runtime.sendMessage({ target: "offscreen", type: "DECODE_QR_IMAGE", dataUrl, rect });
    }
    if (typeof BarcodeDetector === "undefined" || typeof OffscreenCanvas === "undefined") {
        return { ok: false, reason: "BARCODE_DETECTOR_UNAVAILABLE" };
    }
    const bitmap = await createImageBitmap(await (await fetch(dataUrl)).blob());
    try {
        const { sx, sy, sw, sh } = computeCropBounds(bitmap, rect);
        if (sw <= 4 || sh <= 4) return { ok: false, reason: "EMPTY_REGION" };
        const canvas = new OffscreenCanvas(sw, sh);
        canvas.getContext("2d", { willReadFrequently: true }).drawImage(bitmap, sx, sy, sw, sh, 0, 0, sw, sh);
        const rawVal = (await new BarcodeDetector({ formats: ["qr_code"] }).detect(canvas))?.[0]?.rawValue;
        return rawVal ? { ok: true, rawValue: String(rawVal) } : { ok: false, reason: "NO_QR" };
    } finally {
        bitmap.close();
    }
}

async function handleSnipRectSelected(msg, sender) {
    const dataUrl = await extApi.tabs.captureVisibleTab(sender.tab?.windowId, { format: "png" });
    const [qrRes, snipImageBase64] = await Promise.all([
        decodeDataUrlQr(dataUrl, msg.rect),
        cropDataUrlRegion(dataUrl, msg.rect),
    ]);
    await extApi.storage.local.set({
        [STORAGE_PENDING_DRAFT_KEY]: {
            qr_result: qrRes, snip_image_base64: snipImageBase64,
            source_url: String(sender.tab?.url || ""), ts: Date.now(),
        },
    });
    try { await extApi.runtime.sendMessage({ type: "AMMONLY_SIDEPANEL_REFRESH_DRAFT" }); }
    catch (err) { console.debug("[AmmonlySW] Sidepanel draft refresh skipped:", err); }
    return { ...qrRes, has_snip_image: Boolean(snipImageBase64) };
}

function waitForTabComplete(tabId, timeoutMs = 4500) {
    if (!extApi.tabs?.onUpdated?.addListener) return Promise.resolve();
    return new Promise((resolve) => {
        const finish = () => { clearTimeout(timer); extApi.tabs.onUpdated.removeListener?.(listener); resolve(); };
        const listener = (id, info) => { if (id === tabId && info?.status === "complete") finish(); };
        const timer = setTimeout(finish, timeoutMs);
        extApi.tabs.onUpdated.addListener(listener);
    });
}

async function handleSendWebClipToCopilot(msg) {
    const cfg = await loadPreconfig();
    if (!cfg?.crm_origin) return { ok: false, reason: "UNPAIRED" };
    const matchPattern = `${cfg.crm_origin}/*`;
    let tabs = await extApi.tabs.query({ url: matchPattern });
    let openedNewTab = false;
    if ((!tabs || tabs.length === 0) && extApi.tabs?.create) {
        const created = await extApi.tabs.create({ url: `${cfg.crm_origin}/`, active: true });
        tabs = created ? [created] : [];
        openedNewTab = Boolean(created?.id);
    }
    const targetTab = tabs?.[0];
    if (!targetTab?.id) return { ok: false, reason: "NO_AMMONLY_TAB" };
    if (openedNewTab || targetTab.status === "loading") await waitForTabComplete(targetTab.id);
    await extApi.tabs.update?.(targetTab.id, { active: true });
    if (extApi.scripting?.executeScript) {
        await extApi.scripting.executeScript({
            target: { tabId: targetTab.id },
            func: (clipPayload, expectedOrigin) => {
                if (globalThis.location.origin === expectedOrigin) {
                    globalThis.postMessage(
                        { source: "ammonly-bext-bridge", type: "AMMONLY_BEXT_LIVE_WEBCLIP", clip: clipPayload },
                        expectedOrigin
                    );
                }
            },
            args: [msg.clip, cfg.crm_origin],
        });
    }
    return { ok: true, tab_id: targetTab.id };
}

const MESSAGE_DISPATCH_MAP = {
    AMMONLY_GET_PAIRING_CONFIG: async () => ({ ok: true, config: await loadPreconfig() }),
    AMMONLY_SAVE_PAIRING_CONFIG: (msg) => saveRuntimePairingConfig(msg.config),
    AMMONLY_BEXT_MUTUAL_HANDSHAKE: (msg) => handleMutualHandshake(msg.origin, msg.offers),
    AMMONLY_BEXT_VERIFY_AND_PURGE: (msg) => handleSignedPurge(msg.origin, msg.purge_token),
    AMMONLY_QUEUE_ADD: (msg) => enqueueEncryptedContact(msg.item),
    AMMONLY_QUEUE_LIST: async () => ({ ok: true, items: await decryptAllQueuedContacts() }),
    AMMONLY_QUEUE_CLEAR_LOCAL: async () => {
        await writeRawEnvelopes([]);
        return { ok: true, remaining_count: 0 };
    },
    AMMONLY_DECODE_IMAGE_DATAURL: (msg) => decodeDataUrlQr(msg.dataUrl),
    AMMONLY_SNIP_RECT_SELECTED: (msg, sender) => handleSnipRectSelected(msg, sender),
    AMMONLY_SEND_WEBCLIP_TO_COPILOT: (msg) => handleSendWebClipToCopilot(msg),
};

async function initializeExtensionRuntime() {
    if (extApi.sidePanel?.setPanelBehavior) {
        await extApi.sidePanel.setPanelBehavior({ openPanelOnActionClick: true });
    }
    if (extApi.contextMenus?.removeAll) {
        extApi.contextMenus.removeAll(() => {
            extApi.contextMenus.create({
                id: "ammonly-capture-selection",
                title: "Ammonly: Capture selected text",
                contexts: ["selection"],
            });
        });
    }
    extApi.alarms?.create(RETENTION_ALARM, { periodInMinutes: 360 });
    const cfg = await loadPreconfig();
    if (cfg?.crm_origin) await ensureBridgeContentScript(cfg.crm_origin);
    await writeRawEnvelopes(await readRawEnvelopes());
}

extApi.runtime.onInstalled.addListener(() => {
    initializeExtensionRuntime().catch((err) => console.warn("[AmmonlySW] Init error:", err));
});
extApi.runtime.onStartup?.addListener(() => {
    initializeExtensionRuntime().catch((err) => console.warn("[AmmonlySW] Startup error:", err));
});
extApi.alarms?.onAlarm.addListener((alarm) => {
    if (alarm.name === RETENTION_ALARM) {
        sweepExpiredEnvelopes().catch((err) => console.warn("[AmmonlySW] Retention sweep error:", err));
    }
});

extApi.contextMenus?.onClicked.addListener(async (info, tab) => {
    if (info.menuItemId !== "ammonly-capture-selection" || !info.selectionText) return;
    await extApi.storage.local.set({
        [STORAGE_PENDING_DRAFT_KEY]: {
            raw_text: String(info.selectionText), source_url: String(tab?.url || ""), ts: Date.now(),
        },
    });
    if (tab?.windowId && extApi.sidePanel?.open) await extApi.sidePanel.open({ windowId: tab.windowId });
    else if (globalThis.browser?.sidebarAction?.open) await globalThis.browser.sidebarAction.open();
});

extApi.runtime.onMessage.addListener((msg, sender, sendResponse) => {
    const handler = msg && typeof msg === "object" ? MESSAGE_DISPATCH_MAP[msg.type] : null;
    if (!handler) return false;
    handler(msg, sender)
        .then(sendResponse)
        .catch((err) => sendResponse({ ok: false, matched: false, err: String(err) }));
    return true;
});
