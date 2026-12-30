/**
 * Ammonly Object-Oriented REST API Client
 * Single centralized browser HTTP transport: CSRF token attachment, managed-tier header,
 * tier path prefixing, response parsing, abort signals, and error envelope normalization.
 * All production frontend code MUST use this client instead of raw `fetch()` / `XMLHttpRequest`.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function () {
    const SAFE_METHODS = new Set(["GET", "HEAD", "OPTIONS"]);
    const ACCEPT_ANY = ["*", "*"].join("/");

    function readCsrfTokenFromDom() {
        const doc = globalThis.document || (typeof document === "undefined" ? null : document);
        const meta = doc?.querySelector?.('meta[name="csrf-token"]');
        const metaToken = meta?.getAttribute?.("content") || meta?.content || "";
        if (metaToken) return metaToken;
        const inputToken = doc?.querySelector?.('input[name="_csrf"], input[name="csrf_token"]')?.value
            || doc?.querySelector?.('input[name="_csrf"]')?.value
            || doc?.querySelector?.('input[name="csrf_token"]')?.value || "";
        if (inputToken) return String(inputToken);
        const bodyHeader = doc?.body?.getAttribute?.("hx-headers");
        if (bodyHeader) {
            try {
                const parsed = JSON.parse(bodyHeader);
                if (parsed["X-CSRF-Token"]) return parsed["X-CSRF-Token"];
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        return typeof globalThis.AmmonlyUtils?.getCsrfToken === "function"
            ? (globalThis.AmmonlyUtils.getCsrfToken() || "")
            : "";
    }

    function readManagedTier() {
        const doc = globalThis.document || (typeof document === "undefined" ? null : document);
        const tier = doc?.body?.dataset?.managedTier;
        return typeof tier === "string" ? tier.trim() : "";
    }

    function resolveEndpoint(endpoint) {
        return typeof globalThis.AmmonlyUtils?.prefixApiPath === "function"
            ? globalThis.AmmonlyUtils.prefixApiPath(endpoint)
            : endpoint;
    }

    function hasHeaderCaseInsensitive(headers, targetName) {
        const lower = targetName.toLowerCase();
        return Object.keys(headers).some((k) => k.toLowerCase() === lower);
    }

    function buildBaseHeaders(method, customHeaders, accept, tierOverride = "") {
        const headers = { "X-Requested-With": "XMLHttpRequest", ...customHeaders };
        if (accept && !hasHeaderCaseInsensitive(headers, "Accept")) {
            headers.Accept = accept;
        }
        const csrf = readCsrfTokenFromDom();
        if (csrf && !SAFE_METHODS.has(method) && !hasHeaderCaseInsensitive(headers, "X-CSRF-Token")) {
            headers["X-CSRF-Token"] = csrf;
        }
        const explicitTier = typeof tierOverride === "string" ? tierOverride.trim() : "";
        const tier = explicitTier !== "" ? explicitTier : readManagedTier();
        if (tier !== "" && !hasHeaderCaseInsensitive(headers, "X-Admin-Tier")) {
            headers["X-Admin-Tier"] = tier;
        }
        return headers;
    }

    function encodeBody(data, headers) {
        if (data === null || data === undefined) {
            return undefined;
        }
        if (typeof FormData !== "undefined" && data instanceof FormData) {
            return data;
        }
        if (typeof URLSearchParams !== "undefined" && data instanceof URLSearchParams) {
            if (!hasHeaderCaseInsensitive(headers, "Content-Type")) {
                headers["Content-Type"] = "application/x-www-form-urlencoded; charset=UTF-8";
            }
            return data;
        }
        if (typeof Blob !== "undefined" && data instanceof Blob) {
            return data;
        }
        if (typeof data === "string") {
            if (!hasHeaderCaseInsensitive(headers, "Content-Type")) {
                headers["Content-Type"] = "text/plain; charset=UTF-8";
            }
            return data;
        }
        if (!hasHeaderCaseInsensitive(headers, "Content-Type")) {
            headers["Content-Type"] = "application/json";
        }
        return JSON.stringify(data);
    }

    let isUpdatingCsrf = false;

    function updateCsrfTokenInDom(newToken) {
        if (isUpdatingCsrf || !newToken || typeof newToken !== "string" || newToken.includes("/")) return;
        isUpdatingCsrf = true;
        try {
            const doc = globalThis.document || (typeof document === "undefined" ? null : document);
            const meta = doc?.querySelector?.('meta[name="csrf-token"]');
            if (meta && typeof meta.setAttribute === "function") {
                meta.setAttribute("content", newToken);
            }
            doc?.querySelectorAll?.('input[name="_csrf"], input[name="csrf_token"]')?.forEach?.((inp) => {
                inp.value = newToken;
            });
            if (doc?.body?.hasAttribute?.("hx-headers")) {
                let payload = {};
                try {
                    payload = JSON.parse(doc.body.getAttribute("hx-headers") || "{}") || {};
                } catch {
                    payload = {};
                }
                payload["X-CSRF-Token"] = newToken;
                const appTier = doc.body.dataset?.appTier || "";
                if (appTier) payload["X-App-Tier"] = appTier;
                doc.body.setAttribute("hx-headers", JSON.stringify(payload));
            }
            if (typeof globalThis.AmmonlyCsrf?.updateToken === "function") {
                globalThis.AmmonlyCsrf.updateToken(newToken);
            }
        } finally {
            isUpdatingCsrf = false;
        }
    }

    function extractErrorCode(payload) {
        if (!payload || typeof payload !== "object") return null;
        if (typeof payload.error_code === "string" && payload.error_code !== "") {
            return payload.error_code;
        }
        if (payload.error_detail && typeof payload.error_detail.code === "string" && payload.error_detail.code !== "") {
            return payload.error_detail.code;
        }
        if (payload.error && typeof payload.error === "object" && typeof payload.error.code === "string") {
            return payload.error.code;
        }
        if (typeof payload.code === "string" && payload.code !== "") {
            return payload.code;
        }
        if (typeof payload.error === "string" && /^[A-Z][A-Z0-9_]{2,63}$/.test(payload.error)) {
            return payload.error;
        }
        return null;
    }

    function isGuestAuthEndpoint(url) {
        return /\/(?:auth\/login|login|mfa\/verify|webauthn\/authenticate|guest\/)/i.test(String(url || ""));
    }

    function pickPayloadErrorString(obj) {
        const nested = obj.error && typeof obj.error === "object" ? obj.error.message : obj.error;
        for (const cand of [nested, obj.message]) {
            if (typeof cand === "string" && cand !== "") return cand;
        }
        return "";
    }

    /**
     * Normalizes any error payload (`{error: {code, message}}`, `{error: "..."}`, `{message: "..."}`,
     * `{code, message}`, or plain string) into a localized human-readable string (never "[object Object]").
     */
    function resolvePayloadErrorText(payload, fallback = "") {
        const translate = (s) => (typeof globalThis.AmmonlyUtils?.t === "function" ? globalThis.AmmonlyUtils.t(s) : s);
        let raw = "";
        if (typeof payload === "string") raw = payload.trim();
        else if (payload && typeof payload === "object") raw = pickPayloadErrorString(payload);
        const chosen = raw || fallback;
        return chosen ? translate(chosen) : "";
    }

    function extractErrorMessage(payload, response) {
        const fallback = `HTTP ${response.status}${response.statusText ? ": " + response.statusText : ""}`;
        return payload && typeof payload === "object"
            ? resolvePayloadErrorText(payload, fallback)
            : fallback;
    }

    function buildHttpError(payload, response) {
        const error = new Error(extractErrorMessage(payload, response));
        error.status = response.status;
        error.data = payload;
        error.code = extractErrorCode(payload);
        error.response = response;
        return error;
    }

    function applyRawTransportSideEffects(response, url) {
        const rotatedCsrf = response?.headers?.get?.("X-CSRF-Token");
        if (rotatedCsrf) updateCsrfTokenInDom(rotatedCsrf);
        if (response?.status === 401 && !isGuestAuthEndpoint(url)) {
            globalThis.AmmonlyUtils?.markSessionExpired?.();
        }
        return response;
    }

    function handleResponseSideEffects(response, payload, url = "") {
        applyRawTransportSideEffects(response, url);
        if (response?.status === 401) {
            return;
        }
        if (response?.status === 409 && extractErrorCode(payload) === "TIER_CONTEXT_CHANGED") {
            const doc = globalThis.document || (typeof document === "undefined" ? null : document);
            const nextTier = typeof payload?.active_tier === "string" ? payload.active_tier.trim() : "";
            if (nextTier && doc?.body?.dataset) {
                doc.body.dataset.managedTier = nextTier;
            }
            const msg = extractErrorMessage(payload, response);
            globalThis.AmmonlyUtils?.showToast?.("warning", msg);
            if (typeof doc?.dispatchEvent === "function" && typeof CustomEvent === "function") {
                doc.dispatchEvent(new CustomEvent("ammonly:tier-context-changed", { detail: payload }));
            }
        }
    }

    async function parseBody(response, responseType) {
        if (responseType === "blob") {
            return response.blob();
        }
        if (responseType === "text") {
            return response.text();
        }
        if (response.status === 204) {
            return null;
        }
        const contentType = response.headers?.get?.("content-type") || "";
        if (contentType.includes("application/json")) {
            return response.json();
        }
        if (!contentType && typeof response.json === "function" && typeof response.text !== "function") {
            return response.json();
        }
        return typeof response.text === "function" ? response.text() : response.json();
    }

    class AmmonlyApiClient {
        /** @returns {string} CSRF token value or empty string. */
        static getCsrfToken() {
            return readCsrfTokenFromDom();
        }

        /** Propagates a rotated CSRF token across DOM meta, hidden inputs, and HTMX headers. */
        static updateCsrfToken(token) {
            updateCsrfTokenInDom(token);
        }

        /** @returns {string} Panel-managed tier from `<body data-managed-tier>` or empty string. */
        static getManagedTier() {
            return readManagedTier();
        }

        /** Low-level transport returning the raw `Response` (does NOT throw on non-2xx statuses). */
        static raw(endpoint, init = {}) {
            const method = String(init.method || "GET").toUpperCase();
            const headers = buildBaseHeaders(method, init.headers || {}, init.accept || ACCEPT_ANY, init.tier);
            const options = { method, headers, credentials: init.credentials || "same-origin" };
            if (!SAFE_METHODS.has(method)) {
                const body = encodeBody(init.body, headers);
                if (body !== undefined) options.body = body;
            }
            if (init.signal) options.signal = init.signal;
            if (init.keepalive) options.keepalive = true;
            if (init.cache) options.cache = init.cache;
            if (init.redirect) options.redirect = init.redirect;
            const fetchFn = globalThis.fetch || (typeof fetch === "function" ? fetch : null);
            const resolvedUrl = resolveEndpoint(endpoint);
            const pending = fetchFn(resolvedUrl, options);
            if (init.skipSideEffects || !pending) return pending;
            return typeof pending.then === "function"
                ? pending.then((res) => applyRawTransportSideEffects(res, resolvedUrl))
                : applyRawTransportSideEffects(pending, resolvedUrl);
        }

        /** Generic request dispatcher with response parsing and error normalization (throws on non-2xx). */
        static async request(endpoint, method, data = null, customHeaders = {}, options = {}) {
            let defaultAccept = "application/json";
            if (options.responseType === "text") {
                defaultAccept = `text/html, ${ACCEPT_ANY}`;
            } else if (options.responseType === "blob") {
                defaultAccept = ACCEPT_ANY;
            }
            const response = await this.raw(endpoint, {
                method,
                body: data,
                headers: customHeaders,
                signal: options.signal,
                accept: options.accept || defaultAccept,
                keepalive: options.keepalive,
                tier: options.tier,
                skipSideEffects: true,
            });
            const payload = await parseBody(response, options.responseType || "json");
            handleResponseSideEffects(response, payload, endpoint);
            if (!response.ok) {
                throw buildHttpError(payload, response);
            }
            return payload;
        }

        /** @returns {Promise<any>} */
        static get(endpoint, headers = {}, options = {}) {
            return this.request(endpoint, "GET", null, headers, options);
        }

        /** @returns {Promise<any>} */
        static post(endpoint, data = null, headers = {}, options = {}) {
            return this.request(endpoint, "POST", data, headers, options);
        }

        /** @returns {Promise<any>} */
        static put(endpoint, data = null, headers = {}, options = {}) {
            return this.request(endpoint, "PUT", data, headers, options);
        }

        /** @returns {Promise<any>} */
        static patch(endpoint, data = null, headers = {}, options = {}) {
            return this.request(endpoint, "PATCH", data, headers, options);
        }

        /** @returns {Promise<any>} */
        static delete(endpoint, headers = {}, options = {}) {
            return this.request(endpoint, "DELETE", null, headers, options);
        }

        /** Uploads multipart `FormData` (browser sets the multipart boundary). */
        static upload(endpoint, formData, headers = {}, options = {}) {
            return this.request(endpoint, options.method || "POST", formData, headers, options);
        }

        /** Submits `application/x-www-form-urlencoded` payload. */
        static postForm(endpoint, fields, headers = {}, options = {}) {
            let params = fields;
            if (!(fields instanceof URLSearchParams)) {
                params = new URLSearchParams();
                const entries = fields instanceof FormData ? fields.entries() : Object.entries(fields || {});
                for (const [key, value] of entries) {
                    if (Array.isArray(value)) {
                        value.forEach((v) => params.append(key, String(v ?? "")));
                    } else {
                        params.append(key, String(value ?? ""));
                    }
                }
            }
            return this.request(endpoint, options.method || "POST", params, headers, options);
        }

        /** Fetches an HTML fragment (HTMX partials, modals). Throws on non-2xx. */
        static fetchHtml(endpoint, init = {}) {
            return this.request(
                endpoint,
                init.method || "GET",
                init.body ?? null,
                { "HX-Request": "true", ...(init.headers || {}) },
                { signal: init.signal, responseType: "text", accept: "text/html" }
            );
        }

        /** Fetches a binary payload (downloads, previews). Throws on non-2xx. */
        static fetchBlob(endpoint, init = {}) {
            return this.request(
                endpoint,
                init.method || "GET",
                init.body ?? null,
                init.headers || {},
                { signal: init.signal, responseType: "blob", accept: init.accept || ACCEPT_ANY, tier: init.tier }
            );
        }

        /** Extracts localized human-readable error message from any API payload or error object. */
        static extractError(payload, fallback = "") {
            return resolvePayloadErrorText(payload, fallback);
        }

        /** Exposed for unit tests and shared error rendering. */
        static normalizeErrorMessage(payload, status = 500, statusText = "") {
            return extractErrorMessage(payload, { status, statusText });
        }
    }

    globalThis.AmmonlyApiClient = AmmonlyApiClient;
})();
