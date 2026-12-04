/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file google-tag-init.js
 * @description CSP-clean `<head>` bootstrapper for Google Tag (`gtag.js`) and Google Tag Manager (`gtm.js`)
 *              with optional live Google Consent Mode v2 synchronization from `shop-privacy.js`.
 * @module Shop/Analytics
 */
(function () {
    const SAFE_TAG_RE = /^(?:GTM|G|GT|AW|DC)-[A-Z0-9]{4,24}$/;
    const SAFE_LAYER_RE = /^[a-zA-Z_$][a-zA-Z0-9_$]{0,63}$/;
    const FORBIDDEN_LAYERS = new Set([
        "__proto__", "prototype", "constructor", "window", "document",
        "location", "top", "parent", "self", "globalThis", "eval", "Function",
    ]);

    function readBootstrapConfig() {
        const el = globalThis.document?.getElementById?.("ammonly-google-tag-config");
        const raw = el?.textContent || "";
        if (!raw) {
            return null;
        }
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === "object" ? parsed : null;
        } catch {
            return null;
        }
    }

    function toConsentFlag(granted) {
        return granted ? "granted" : "denied";
    }

    function buildConsentPayload(consent) {
        const analytics = Boolean(consent?.analytics);
        const marketing = Boolean(consent?.marketing);
        const functional = Boolean(consent?.functional);
        return {
            analytics_storage: toConsentFlag(analytics),
            ad_storage: toConsentFlag(marketing),
            ad_user_data: toConsentFlag(marketing),
            ad_personalization: toConsentFlag(marketing),
            functionality_storage: toConsentFlag(functional),
            security_storage: "granted",
        };
    }

    function initGoogleTag() {
        const cfg = readBootstrapConfig();
        const tagId = String(cfg?.tag_id || "").trim().toUpperCase();
        if (!SAFE_TAG_RE.test(tagId)) {
            return false;
        }

        const initialized = globalThis.__ammonlyGoogleTagsInitialized || new Set();
        globalThis.__ammonlyGoogleTagsInitialized = initialized;
        if (initialized.has(tagId)) {
            return false;
        }
        initialized.add(tagId);

        const rawLayer = String(cfg?.data_layer || "dataLayer").trim();
        const layerName = SAFE_LAYER_RE.test(rawLayer) && !FORBIDDEN_LAYERS.has(rawLayer)
            ? rawLayer
            : "dataLayer";

        if (!Array.isArray(globalThis[layerName])) {
            globalThis[layerName] = [];
        }
        const dataLayer = globalThis[layerName];
        if (typeof globalThis.gtag !== "function") {
            globalThis.gtag = function gtag() {
                dataLayer.push(arguments);
            };
        }

        if (cfg?.consent_mode) {
            globalThis.gtag("consent", "default", {
                ...buildConsentPayload(cfg.consent),
                wait_for_update: 500,
            });
            globalThis.document?.addEventListener?.("ammonly:privacy-consent-updated", (evt) => {
                globalThis.gtag?.("consent", "update", buildConsentPayload(evt?.detail));
            });
        }

        globalThis.gtag("js", new Date());
        if (cfg?.mode === "gtm") {
            dataLayer.push({ "gtm.start": Date.now(), event: "gtm.js" });
        } else {
            globalThis.gtag("config", tagId);
        }

        return true;
    }

    initGoogleTag();
    globalThis.AmmonlyGoogleTag = { initGoogleTag, buildConsentPayload };
})();
