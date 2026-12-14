/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file preference-manager.js
 * @description Client-side preference manager with device fingerprinting and asynchronous server sync.
 * @module Shared/PreferenceManager
 */

"use strict";

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const STORAGE_PREFIX = "ammonly_pref_";
    const DEVICE_ID_KEY = "ammonly_device_fingerprint";
    const API_ENDPOINT = "/api/v1/user/preferences";

    /**
     * Retrieves or generates a persistent device/browser fingerprint.
     *
     * @returns {string} Unique client device fingerprint.
     */
    function getDeviceFingerprint() {
        try {
            let deviceId = globalThis.localStorage?.getItem(DEVICE_ID_KEY);
            if (!deviceId) {
                const cookiePattern = /(?:^|;\s*)ammonly_device_fingerprint=([^;]*)/;
                const match = cookiePattern.exec(document.cookie);
                deviceId = match ? decodeURIComponent(match[1]) : null;
            }
            if (!deviceId) {
                const randomBytes = new Uint8Array(8);
                if (globalThis.crypto && typeof globalThis.crypto.getRandomValues === "function") {
                    globalThis.crypto.getRandomValues(randomBytes);
                }
                const randomHex = Array.from(randomBytes, (b) => b.toString(16).padStart(2, "0")).join("");
                deviceId = "dev_" + randomHex + Date.now().toString(36);
                globalThis.localStorage?.setItem(DEVICE_ID_KEY, deviceId);
            }
            const secureAttr = globalThis.location?.protocol === "https:" ? "; Secure" : "";
            document.cookie = `ammonly_device_fingerprint=${encodeURIComponent(deviceId)}; `
                + `path=/; max-age=31536000; SameSite=Lax${secureAttr}`;
            return deviceId;
        } catch {
            return "dev_fallback";
        }
    }

    /**
     * Resolves active application tier identifier.
     *
     * @returns {string} Tier identifier.
     */
    function resolveTier() {
        const fromDom = document.body?.dataset?.appTier
            || document.documentElement?.getAttribute?.("data-tier")
            || document.getElementById?.("sidebar-menu-accordion")?.dataset?.appTier;
        if (fromDom) {
            return fromDom;
        }
        const base = globalThis.AmmonlyUtils?.resolveBasePath?.() || "";
        if (base.startsWith("/") && base.length > 1) {
            return base.slice(1);
        }
        return "panel";
    }

    /**
     * Resolves API base endpoint according to base path.
     *
     * @returns {string} Versioned preferences endpoint.
     */
    function resolveApiEndpoint() {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(API_ENDPOINT);
        }
        const basePath = document.body?.dataset.basePath || "";
        return `${basePath}${API_ENDPOINT}`;
    }

    /**
     * Builds a localized local storage cache key.
     *
     * @param {string} key Preference key.
     * @param {string|null} moduleName Module name.
     * @returns {string} Cache storage key.
     */
    function buildStorageKey(key, moduleName) {
        const tier = resolveTier();
        return moduleName
            ? `${STORAGE_PREFIX}${tier}_${moduleName}_${key}`
            : `${STORAGE_PREFIX}${tier}_${key}`;
    }

    /**
     * Synchronously retrieves a preference value from local cache.
     *
     * @param {string} key Preference key name.
     * @param {Object} [options] Query options (module, defaultValue).
     * @returns {*} Cached preference value or fallback default.
     */
    function get(key, options = {}) {
        const moduleName = options.module || null;
        const defaultValue = options.defaultValue !== undefined ? options.defaultValue : null;
        const storageKey = buildStorageKey(key, moduleName);

        try {
            const raw = globalThis.localStorage.getItem(storageKey);
            if (raw === null) {
                return defaultValue;
            }
            return JSON.parse(raw);
        } catch {
            return defaultValue;
        }
    }

    /**
     * Saves a preference locally and synchronizes asynchronously with the backend database.
     *
     * @param {string} key Preference key name.
     * @param {*} value Preference value to store.
     * @param {Object} [options] Scope options (module, entityType, entityId, isDeviceSpecific).
     * @returns {Promise<boolean>} Resolves to true when synchronized.
     */
    async function set(key, value, options = {}) {
        const moduleName = options.module || null;
        const storageKey = buildStorageKey(key, moduleName);

        try {
            globalThis.localStorage.setItem(storageKey, JSON.stringify(value));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const payload = {
            preference_key: key,
            preference_value: value,
            module_name: moduleName,
            device_fingerprint: options.isDeviceSpecific !== false ? getDeviceFingerprint() : null,
            entity_type: options.entityType || null,
            entity_id: options.entityId || null,
        };

        if (globalThis.AmmonlyUtils?.isSessionExpired?.()) {
            return false;
        }

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
            const response = await globalThis.AmmonlyApiClient.raw(resolveApiEndpoint(), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrfToken,
                    "X-Device-Fingerprint": getDeviceFingerprint(),
                },
                body: JSON.stringify(payload),
            });
            if (response.status === 401) {
                globalThis.AmmonlyUtils?.markSessionExpired?.();
                return false;
            }

            return response.ok;
        } catch {
            return false;
        }
    }

    /**
     * Resets preferences for a given scope locally and on the server.
     *
     * @param {Object} [options] Scope options (module, key).
     * @returns {Promise<boolean>} Success status.
     */
    async function reset(options = {}) {
        const moduleName = options.module || null;
        const key = options.key || null;

        if (key) {
            try {
                globalThis.localStorage.removeItem(buildStorageKey(key, moduleName));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
            const params = new URLSearchParams();
            if (moduleName) {
                params.append("module", moduleName);
            }
            if (key) {
                params.append("key", key);
            }
            params.append("device", getDeviceFingerprint());

            const response = await globalThis.AmmonlyApiClient.raw(`${resolveApiEndpoint()}?${params.toString()}`, {
                method: "DELETE",
                headers: {
                    "X-CSRF-Token": csrfToken,
                },
            });

            return response.ok;
        } catch {
            return false;
        }
    }

    /**
     * Clears all preferences for currently logged-in user and flushes local storage cache.
     *
     * @returns {Promise<boolean>} Success status.
     */
    async function clearMyCache() {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        try {
            const response = await globalThis.AmmonlyApiClient.raw(`${resolveApiEndpoint()}/clear-my-cache`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrfToken,
                },
            });

            try {
                const keysToRemove = [];
                const len = globalThis.localStorage?.length || 0;
                for (let i = 0; i < len; i++) {
                    const k = globalThis.localStorage.key(i);
                    if (k && (k.startsWith(STORAGE_PREFIX)
                        || k.startsWith("ammonly_")
                        || k.startsWith("webmail_"))
                        && k !== "ammonly_device_fingerprint") {
                        keysToRemove.push(k);
                    }
                }
                keysToRemove.forEach((k) => globalThis.localStorage.removeItem(k));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }

            return response.ok;
        } catch {
            return false;
        }
    }

    /**
     * Compares app-schema-version from document meta tag with localStorage cache.
     * Silently invalidates stale cache if a new application schema is deployed.
     */
    function checkSchemaVersion() {
        try {
            if (typeof document === "undefined" || typeof document.querySelector !== "function") {
                return;
            }
            const metaVersion = document.querySelector('meta[name="app-schema-version"]')?.getAttribute("content");
            if (!metaVersion) {
                return;
            }
            const storedVersion = globalThis.localStorage?.getItem("ammonly_schema_version");
            if (storedVersion !== metaVersion) {
                const keysToRemove = [];
                const len = globalThis.localStorage?.length || 0;
                for (let i = 0; i < len; i++) {
                    const k = globalThis.localStorage.key(i);
                    if (k && k.startsWith("ammonly_") && k !== "ammonly_device_fingerprint") {
                        keysToRemove.push(k);
                    }
                }
                keysToRemove.forEach((k) => globalThis.localStorage.removeItem(k));
                globalThis.localStorage?.setItem("ammonly_schema_version", metaVersion);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    // Run schema check on initialization
    checkSchemaVersion();

    // Global listener for clear cache button in user profile offcanvas
    if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
        document.addEventListener("click", async (event) => {
            const btn = event.target?.closest ? event.target.closest(".btn-profile-clear-cache") : null;
            if (!btn) {
                return;
            }

        event.preventDefault();
        const icon = btn.querySelector("i");
        if (icon) {
            icon.classList.add("spin-icon");
        }
        btn.setAttribute("aria-busy", "true");

        try {
            const success = await clearMyCache();
            if (success) {
                if (typeof globalThis.showToast === "function") {
                    globalThis.showToast(__t("Cache and views have been reset."), "success");
                }
                setTimeout(() => {
                    globalThis.location.reload();
                }, 400);
            } else if (typeof globalThis.showToast === "function") {
                globalThis.showToast(__t("Failed to reset cache."), "danger");
            }
        } finally {
            if (icon) {
                icon.classList.remove("spin-icon");
            }
            btn.removeAttribute("aria-busy");
        }
        });
    }

    globalThis.AmmonlyPreferenceManager = {
        getDeviceFingerprint,
        get,
        set,
        reset,
        clearMyCache,
        checkSchemaVersion,
    };
})();
