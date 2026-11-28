/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file AmmonlyUtils.js
 * @description Central frontend utility library providing shared DOM manipulation,
 * HTML escaping, CSRF extraction, debounce, and toast dispatch helpers.
 * @module Shared/AmmonlyUtils
 */

(function () {
    /**
     * Safely escapes untrusted strings for insertion into HTML markup.
     *
     * @param {unknown} value String or scalar to sanitize.
     * @returns {string} Sanitized HTML-safe string.
     */
    function escapeHtml(value) {
        if (value === null || value === undefined) {
            return '';
        }
        const str = String(value);
        return str
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    /**
     * Retrieves the current CSRF token from the DOM meta tag or global token holder.
     *
     * @returns {string} CSRF token value or empty string.
     */
    function getCsrfToken() {
        if (typeof globalThis.getCsrfToken === 'function' && globalThis.getCsrfToken !== getCsrfToken) {
            return globalThis.getCsrfToken();
        }
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            const content = meta.getAttribute('content') || meta.content || '';
            if (content) {
                return content;
            }
        }
        const bodyHeaders = document.body?.getAttribute?.('hx-headers');
        if (bodyHeaders) {
            try {
                const parsed = JSON.parse(bodyHeaders);
                return parsed['X-CSRF-Token'] || '';
            } catch {
                return '';
            }
        }
        return '';
    }

    /**
     * Dispatches a global toast notification.
     *
     * @param {string} type Notification style (success, danger, warning, info).
     * @param {string} message Primary notification message text.
     * @param {string} [title=''] Optional notification header title.
     * @returns {void}
     */
    function showToast(type, message, title = '') {
        if (typeof globalThis.showToastNotification === 'function') {
            globalThis.showToastNotification(type, message, title);
            return;
        }
        if (typeof globalThis.showToast === 'function' && globalThis.showToast !== showToast) {
            globalThis.showToast(type, message, title);
            return;
        }
        document.dispatchEvent(new CustomEvent('showToast', {
            detail: { type, message, title }
        }));
    }

    /**
     * Creates a debounced version of a function delayed by the specified timeout.
     *
     * @template {(...args: any[]) => void} T
     * @param {T} fn Function to debounce.
     * @param {number} delay Milliseconds delay before execution.
     * @returns {(...args: Parameters<T>) => void} Debounced wrapper function.
     */
    function debounce(fn, delay = 250) {
        let timer = null;
        return function (...args) {
            if (timer !== null) {
                clearTimeout(timer);
            }
            timer = setTimeout(() => {
                fn.apply(this, args);
            }, delay);
        };
    }

    /**
     * Copies text to the user's system clipboard using navigator.clipboard.
     *
     * @param {string} text Text string to copy.
     * @returns {Promise<boolean>} True if copy was successful.
     */
    async function copyToClipboard(text) {
        if (!navigator.clipboard) {
            return false;
        }
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            return false;
        }
    }

    let cachedI18nCatalog = null;

    /**
     * Loads and caches the page-level JSON translation catalog.
     *
     * @returns {Record<string, string>} Parsed key-value dictionary.
     */
    function getI18nCatalog() {
        if (globalThis.__AMMONLY_I18N__ && typeof globalThis.__AMMONLY_I18N__ === 'object') {
            return globalThis.__AMMONLY_I18N__;
        }
        if (cachedI18nCatalog !== null) {
            return cachedI18nCatalog;
        }
        const el = typeof document !== 'undefined'
            ? document.getElementById('ammonly-i18n-catalog')
            : null;
        if (!el || !el.textContent) {
            cachedI18nCatalog = {};
            return cachedI18nCatalog;
        }
        try {
            const parsed = JSON.parse(el.textContent);
            cachedI18nCatalog = (parsed && typeof parsed === 'object') ? parsed : {};
        } catch {
            cachedI18nCatalog = {};
        }
        return cachedI18nCatalog;
    }

    /**
     * Translates a message key or English UI phrase using the active locale dictionary.
     *
     * @param {string} key Translation key or default English text.
     * @param {Record<string, unknown>|string|null} [paramsOrFallback=null] Placeholder map or fallback text.
     * @param {Record<string, unknown>|null} [maybeParams=null] Placeholder map when 2nd arg is fallback text.
     * @returns {string} Localized and interpolated string.
     */
    function t(key, paramsOrFallback = null, maybeParams = null) {
        if (key === null || key === undefined || key === '') {
            return typeof paramsOrFallback === 'string' ? paramsOrFallback : '';
        }
        const strKey = String(key);
        const fallback = typeof paramsOrFallback === 'string' ? paramsOrFallback : strKey;
        const fallbackParams = (typeof maybeParams === 'object' && maybeParams !== null) ? maybeParams : null;
        const params = (typeof paramsOrFallback === 'object' && paramsOrFallback !== null)
            ? paramsOrFallback
            : fallbackParams;
        const catalog = getI18nCatalog();
        let msg = catalog[strKey] ?? catalog[strKey.toLowerCase()] ?? fallback;
        if (params) {
            for (const [k, v] of Object.entries(params)) {
                const val = String(v ?? '');
                msg = msg.replaceAll(`{${k}}`, val).replaceAll(`:${k}`, val);
            }
        }
        return msg;
    }

    /**
     * Resolves active tier base path prefix from body dataset or URL pathname.
     *
     * @returns {string} Tier prefix (e.g. '/crm', '/helpdesk', '/panel', '/shop') or ''.
     */
    function resolveBasePath() {
        if (typeof document !== 'undefined' && document.body?.dataset) {
            const hasAttr = Object.prototype.hasOwnProperty.call(document.body.dataset, 'basePath');
            if (hasAttr) {
                let bp = String(document.body.dataset.basePath || '');
                while (bp.endsWith('/')) bp = bp.slice(0, -1);
                return bp;
            }
        }
        const path = (typeof globalThis.location?.pathname === 'string') ? globalThis.location.pathname : '';
        const match = /^\/(panel|helpdesk|crm|shop)(?:\/|$)/.exec(path);
        return match ? `/${match[1]}` : '';
    }

    /**
     * Prefixes an internal root-relative path with the active tier base path when needed.
     *
     * @param {string} targetPath Root-relative URL path (e.g. '/companies/1').
     * @returns {string} Tier-aware path (e.g. '/crm/companies/1' or '/companies/1').
     */
    function prefixPath(targetPath) {
        const raw = String(targetPath || '');
        if (!raw.startsWith('/') || raw.startsWith('//')) {
            return raw;
        }
        const base = resolveBasePath();
        if (!base || raw === base || raw.startsWith(`${base}/`)) {
            return raw;
        }
        return `${base}${raw}`;
    }

    /**
     * Prefixes root-relative `/api/v1/*` and `/htmx/*` endpoints with the active tier base path,
     * preserving global telemetry endpoints (`/api/v1/logs/*`) and explicitly tier-scoped routes.
     *
     * @param {string} endpoint Target URL or path.
     * @returns {string} Tier-scoped endpoint URL.
     */
    function prefixApiPath(endpoint) {
        const raw = String(endpoint || '');
        if (!/^\/(?:htmx|api\/v1)\//.test(raw)) {
            return raw;
        }
        if (/^\/api\/v1\/(?:logs|panel|helpdesk|crm|shop)(?:\/|$|\?)/.test(raw)) {
            return raw;
        }
        return prefixPath(raw);
    }

    const AmmonlyUtils = Object.freeze({
        escapeHtml,
        getCsrfToken,
        showToast,
        debounce,
        copyToClipboard,
        resolveBasePath,
        prefixPath,
        prefixApiPath,
        t,
    });

    globalThis.AmmonlyUtils = AmmonlyUtils;
    if (typeof globalThis.t !== 'function') {
        globalThis.t = t;
    }
    if (typeof globalThis.escapeHtml !== 'function') {
        globalThis.escapeHtml = escapeHtml;
    }
    if (typeof globalThis.getCsrfToken !== 'function') {
        globalThis.getCsrfToken = getCsrfToken;
    }
})();
