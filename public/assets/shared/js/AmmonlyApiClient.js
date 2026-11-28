/**
 * Ammonly Object-Oriented REST API Client
 * Centralizes HTTP requests, CSRF token attachment, response parsing, and error normalization.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function () {
    function readCsrfTokenFromDom() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta?.content) {
            return meta.content;
        }
        const bodyHeader = document.body?.getAttribute("hx-headers");
        if (!bodyHeader) {
            return "";
        }
        try {
            const parsed = JSON.parse(bodyHeader);
            return parsed["X-CSRF-Token"] || "";
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return "";
        }
    }

    function buildFetchOptions(method, data, customHeaders, csrf) {
        const upperMethod = method.toUpperCase();
        const isSafeRead = upperMethod === "GET" || upperMethod === "HEAD";
        const headers = { Accept: "application/json", ...customHeaders };
        if (csrf && !isSafeRead) {
            headers["X-CSRF-Token"] = csrf;
        }
        const options = { method: upperMethod, headers };
        if (data !== null && !isSafeRead) {
            headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(data);
        }
        return options;
    }

    class AmmonlyApiClient {
        /**
         * Resolves current CSRF token from DOM meta-tag or body attribute.
         *
         * @returns {string} CSRF token value or empty string.
         */
        static getCsrfToken() {
            return readCsrfTokenFromDom();
        }

        /**
         * Internal generic HTTP request dispatcher.
         *
         * @param {string} endpoint Target API URL.
         * @param {string} method HTTP Verb (GET, POST, PUT, DELETE, PATCH).
         * @param {Record<string, any>|null} [data=null] Request body payload.
         * @param {Record<string, string>} [customHeaders={}] Additional request headers.
         * @returns {Promise<any>} Parsed JSON response.
         */
        static async request(endpoint, method, data = null, customHeaders = {}) {
            const options = buildFetchOptions(method, data, customHeaders, this.getCsrfToken());
            options.credentials = "same-origin";
            const resolvedEndpoint = typeof globalThis.AmmonlyUtils?.prefixApiPath === "function"
                ? globalThis.AmmonlyUtils.prefixApiPath(endpoint)
                : endpoint;
            const response = await fetch(resolvedEndpoint, options);
            const contentType = response.headers.get("content-type") || "";
            const isJson = contentType.includes("application/json");
            const responseData = isJson ? await response.json() : await response.text();

            if (!response.ok) {
                const message = (isJson && responseData.error)
                    ? responseData.error
                    : `HTTP ${response.status}: ${response.statusText}`;
                const error = new Error(message);
                error.status = response.status;
                error.data = responseData;
                throw error;
            }

            return responseData;
        }

        /**
         * Executes HTTP GET request.
         *
         * @param {string} endpoint Target URL.
         * @param {Record<string, string>} [headers={}] Optional headers.
         * @returns {Promise<any>}
         */
        static get(endpoint, headers = {}) {
            return this.request(endpoint, "GET", null, headers);
        }

        /**
         * Executes HTTP POST request.
         *
         * @param {string} endpoint Target URL.
         * @param {Record<string, any>} data Request body.
         * @param {Record<string, string>} [headers={}] Optional headers.
         * @returns {Promise<any>}
         */
        static post(endpoint, data, headers = {}) {
            return this.request(endpoint, "POST", data, headers);
        }

        /**
         * Executes HTTP PUT request.
         *
         * @param {string} endpoint Target URL.
         * @param {Record<string, any>} data Request body.
         * @param {Record<string, string>} [headers={}] Optional headers.
         * @returns {Promise<any>}
         */
        static put(endpoint, data, headers = {}) {
            return this.request(endpoint, "PUT", data, headers);
        }

        /**
         * Executes HTTP DELETE request.
         *
         * @param {string} endpoint Target URL.
         * @param {Record<string, string>} [headers={}] Optional headers.
         * @returns {Promise<any>}
         */
        static delete(endpoint, headers = {}) {
            return this.request(endpoint, "DELETE", null, headers);
        }
    }

    globalThis.AmmonlyApiClient = AmmonlyApiClient;
})();
