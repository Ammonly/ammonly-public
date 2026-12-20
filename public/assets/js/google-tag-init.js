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

    function hasTrackingConsent(consent) {
        return Boolean(consent?.analytics) || Boolean(consent?.marketing);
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

    function isValidLoaderUrl(rawUrl, rawOrigin) {
        if (typeof rawUrl !== "string" || typeof rawOrigin !== "string" || !rawUrl || !rawOrigin) {
            return false;
        }
        try {
            const urlCtor = globalThis.URL;
            if (typeof urlCtor !== "function") {
                return false;
            }
            const parsed = new urlCtor(rawUrl);
            const originParsed = new urlCtor(rawOrigin);
            if (parsed.protocol !== "https:" || originParsed.protocol !== "https:") {
                return false;
            }
            if (parsed.username !== "" || parsed.password !== "" || parsed.origin !== originParsed.origin) {
                return false;
            }
            return parsed.pathname.endsWith("/gtm.js") || parsed.pathname.endsWith("/gtag/js");
        } catch {
            return false;
        }
    }

    function resolveScriptNonce(doc) {
        const cur = doc?.currentScript;
        if (cur?.nonce) {
            return cur.nonce;
        }
        const attr = cur?.getAttribute?.("nonce");
        if (attr) {
            return attr;
        }
        const existing = doc?.querySelector?.("script[nonce]");
        return existing?.nonce || existing?.getAttribute?.("nonce") || "";
    }

    function injectLoaderScript(cfg, state) {
        if (state.loaderInjected || !isValidLoaderUrl(cfg?.loader_url, cfg?.script_origin)) {
            return false;
        }
        const doc = globalThis.document;
        if (typeof doc?.createElement !== "function") {
            return false;
        }
        const script = doc.createElement("script");
        script.async = true;
        script.src = cfg.loader_url;
        const nonce = resolveScriptNonce(doc);
        if (nonce) {
            script.nonce = nonce;
        }
        const target = doc.head || doc.documentElement;
        if (typeof target?.appendChild !== "function") {
            return false;
        }
        target.appendChild(script);
        state.loaderInjected = true;
        return true;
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

        const doc = globalThis.document;
        const isShop = doc?.body?.dataset?.shopConsentDecided !== undefined;
        const effectiveConsentMode = Boolean(cfg?.consent_mode) || isShop;
        const state = { activated: false, loaderInjected: false };

        function activate() {
            if (state.activated) {
                return false;
            }
            state.activated = true;
            globalThis.gtag("js", new Date());
            if (cfg?.mode === "gtm") {
                dataLayer.push({ "gtm.start": Date.now(), event: "gtm.js" });
            } else {
                globalThis.gtag("config", tagId);
            }
            return injectLoaderScript(cfg, state);
        }

        if (effectiveConsentMode) {
            globalThis.gtag("consent", "default", {
                ...buildConsentPayload(cfg?.consent),
                wait_for_update: 500,
            });
        }

        doc?.addEventListener?.("ammonly:privacy-consent-updated", (evt) => {
            const detail = evt?.detail;
            if (effectiveConsentMode || state.activated) {
                globalThis.gtag?.("consent", "update", buildConsentPayload(detail));
            }
            if (hasTrackingConsent(detail)) {
                activate();
            }
        });

        if (hasTrackingConsent(cfg?.consent)) {
            activate();
        }

        return true;
    }

    initGoogleTag();
    globalThis.AmmonlyGoogleTag = { initGoogleTag, buildConsentPayload, hasTrackingConsent, isValidLoaderUrl };
})();
