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

    const CORE_TIER_META = Object.freeze([
        { slug: 'panel', id: '1', prefix: 'p_' },
        { slug: 'helpdesk', id: '2', prefix: 'h_' },
        { slug: 'crm', id: '3', prefix: 'c_' },
        { slug: 'shop', id: '4', prefix: 's_' },
    ]);
    const TIER_SLUG_RE = /^[a-z][a-z0-9_-]{1,31}$/;

    function collectTierCatalog() {
        const bySlug = new Map(CORE_TIER_META.map((item) => [item.slug, { ...item }]));
        if (typeof document === 'undefined') {
            return Array.from(bySlug.values());
        }
        const switcher = document.getElementById?.('sidebar-tier-switcher');
        const options = switcher?.options ? Array.from(switcher.options) : [];
        options.forEach((opt) => {
            const slug = String(opt?.value || '').trim().toLowerCase();
            if (!TIER_SLUG_RE.test(slug)) return;
            const prev = bySlug.get(slug) || { slug, id: '', prefix: `${slug[0]}_` };
            const id = String(opt?.dataset?.tierId || prev.id || '').trim();
            const prefix = String(opt?.dataset?.tierPrefix || prev.prefix || `${slug[0]}_`).trim().toLowerCase();
            bySlug.set(slug, { slug, id, prefix });
        });
        const bodyDs = document.body?.dataset || {};
        const bodySlug = String(bodyDs.appTier || '').trim().toLowerCase();
        if (TIER_SLUG_RE.test(bodySlug)) {
            const prev = bySlug.get(bodySlug) || { slug: bodySlug, id: '', prefix: `${bodySlug[0]}_` };
            bySlug.set(bodySlug, {
                slug: bodySlug,
                id: String(bodyDs.activeTierId || prev.id || '').trim(),
                prefix: String(bodyDs.tierPrefix || prev.prefix || `${bodySlug[0]}_`).trim().toLowerCase(),
            });
        }
        return Array.from(bySlug.values());
    }

    /**
     * Resolves active tier slug from DOM runtime attributes.
     *
     * @returns {string} Canonical tier slug or ''.
     */
    function resolveActiveTierSlug() {
        if (typeof document === 'undefined') {
            return '';
        }
        const candidates = [
            document.body?.dataset?.appTier,
            document.documentElement?.getAttribute?.('data-tier'),
            document.getElementById?.('sidebar-menu-accordion')?.dataset?.appTier,
            document.querySelector?.('.dashboard-section[data-tier], .engine-module-section[data-tier]')?.dataset?.tier,
        ];
        for (const raw of candidates) {
            const slug = String(raw || '').trim().toLowerCase();
            if (TIER_SLUG_RE.test(slug)) {
                return slug;
            }
        }
        return '';
    }

    function isValidTierSlug(raw) {
        const slug = String(raw || '').trim().toLowerCase();
        if (!TIER_SLUG_RE.test(slug)) {
            return false;
        }
        if (collectTierCatalog().some((t) => t.slug === slug)) {
            return true;
        }
        const regAttr = typeof document !== 'undefined'
            ? (document.documentElement?.dataset?.registeredTier
                || document.documentElement?.getAttribute?.('data-registered-tier') || '')
            : '';
        return regAttr === '1' && resolveActiveTierSlug() === slug;
    }

    function resolveTierSlug(raw, fallback = 'panel') {
        const clean = String(raw ?? '').trim().toLowerCase();
        if (clean === '') return fallback;
        const aliases = { admin: 'panel', platform: 'panel', tenant: 'helpdesk', user: 'crm', client: 'crm' };
        if (aliases[clean]) return aliases[clean];
        const catalog = collectTierCatalog();
        const byId = catalog.find((item) => item.id !== '' && item.id === clean);
        if (byId) return byId.slug;
        const bySlug = catalog.find((item) => item.slug === clean);
        if (bySlug) return bySlug.slug;
        return TIER_SLUG_RE.test(clean) ? clean : fallback;
    }

    function resolveTierId(raw, fallback = '1') {
        const clean = String(raw ?? '').trim().toLowerCase();
        if (clean === '') return fallback;
        const catalog = collectTierCatalog();
        if (/^\d+$/.test(clean)) {
            return clean;
        }
        const slug = resolveTierSlug(clean, '');
        const matched = catalog.find((item) => item.slug === slug && item.id !== '');
        return matched ? matched.id : fallback;
    }

    function resolveTierPrefix(raw, fallback = 'c_') {
        const slug = resolveTierSlug(raw, '');
        if (slug === '') return fallback;
        const matched = collectTierCatalog().find((item) => item.slug === slug && item.prefix !== '');
        return matched ? matched.prefix : fallback;
    }

    function resolveBasePath() {
        if (typeof document !== 'undefined' && document.body?.dataset && document.body.dataset.basePath !== undefined) {
            let bp = String(document.body.dataset.basePath || '').trim();
            while (bp.endsWith('/')) bp = bp.slice(0, -1);
            return bp;
        }
        const path = (typeof globalThis.location?.pathname === 'string') ? globalThis.location.pathname : '';
        const tierSlug = resolveActiveTierSlug();
        if (tierSlug && (path === `/${tierSlug}` || path.startsWith(`/${tierSlug}/`))) {
            return `/${tierSlug}`;
        }
        const firstSeg = path.replace(/^\/+/, '').split('/')[0]?.toLowerCase() || '';
        if (firstSeg && collectTierCatalog().some((item) => item.slug === firstSeg)) {
            return `/${firstSeg}`;
        }
        return '';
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
        const apiMatch = /^\/api\/v1\/([a-z][a-z0-9_-]{1,31})(?:\/|$|\?)/.exec(raw);
        if (apiMatch) {
            const seg = apiMatch[1];
            if (seg === 'logs' || isValidTierSlug(seg)) {
                return raw;
            }
        }
        return prefixPath(raw);
    }

    let sessionExpired = false;

    function markSessionExpired() {
        if (sessionExpired) {
            return;
        }
        sessionExpired = true;
        if (typeof globalThis.CustomEvent === 'function' && typeof globalThis.dispatchEvent === 'function') {
            globalThis.dispatchEvent(new globalThis.CustomEvent('ammonly:session-expired'));
        }
    }

    function isSessionExpired() {
        return sessionExpired;
    }

    const AmmonlyUtils = Object.freeze({
        escapeHtml,
        getCsrfToken,
        showToast,
        debounce,
        copyToClipboard,
        resolveActiveTierSlug,
        isValidTierSlug,
        resolveTierSlug,
        resolveTierId,
        resolveTierPrefix,
        resolveBasePath,
        prefixPath,
        prefixApiPath,
        markSessionExpired,
        isSessionExpired,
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
