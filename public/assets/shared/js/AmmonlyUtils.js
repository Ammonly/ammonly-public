/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file AmmonlyUtils.js
 * @description Central frontend utility library providing shared DOM manipulation,
 * HTML escaping, CSRF extraction, debounce, and toast dispatch helpers.
 * @module Shared/AmmonlyUtils
 */

(function () {
    if (typeof globalThis.bootstrap === 'undefined' && globalThis.tabler) {
        globalThis.bootstrap = globalThis.tabler.bootstrap || globalThis.tabler;
    }

    /** Safely escapes untrusted strings for insertion into HTML markup. */
    function escapeHtml(value) {
        if (value === null || value === undefined) return '';
        return String(value)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    /** Retrieves the current CSRF token from the DOM meta tag or HTMX body header. */
    function getCsrfToken() {
        if (typeof globalThis.getCsrfToken === 'function' && globalThis.getCsrfToken !== getCsrfToken) {
            return globalThis.getCsrfToken();
        }
        const doc = globalThis.document || (typeof document !== 'undefined' ? document : null);
        const meta = doc?.querySelector?.('meta[name="csrf-token"]');
        if (meta) {
            const content = meta.getAttribute?.('content') || meta.content || '';
            if (content) {
                return content;
            }
        }
        const bodyHeaders = doc?.body?.getAttribute?.('hx-headers');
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

    const KNOWN_TOAST_TYPES = new Set(['success', 'danger', 'warning', 'info', 'error']);

    function normalizeToastTuple(arg1, arg2, arg3) {
        const s1 = typeof arg1 === 'string' ? arg1 : String(arg1 ?? '');
        const s2 = typeof arg2 === 'string' ? arg2 : String(arg2 ?? '');
        const s3 = typeof arg3 === 'string' ? arg3 : String(arg3 ?? '');
        const l1 = s1.toLowerCase();
        const l2 = s2.toLowerCase();
        if (KNOWN_TOAST_TYPES.has(l1) && s2 !== '') {
            return { type: l1 === 'error' ? 'danger' : l1, message: s2, title: s3 };
        }
        if (KNOWN_TOAST_TYPES.has(l2) && s1 !== '') {
            return { type: l2 === 'error' ? 'danger' : l2, message: s1, title: s3 };
        }
        const normL1 = l1 === 'error' ? 'danger' : l1;
        const resolvedType = KNOWN_TOAST_TYPES.has(l1) ? normL1 : 'info';
        return { type: resolvedType, message: s1 || s2, title: s3 };
    }

    /** Dispatches a global toast notification (accepting `(type, message)` or `(message, type)`). */
    function showToast(arg1, arg2 = '', arg3 = '') {
        const { type, message, title } = normalizeToastTuple(arg1, arg2, arg3);
        if (!message) {
            return;
        }
        if (typeof globalThis.showToastNotification === 'function') {
            globalThis.showToastNotification(type, message, title);
            return;
        }
        if (typeof globalThis.showToast === 'function' && globalThis.showToast !== showToast) {
            globalThis.showToast(type, message, title);
            return;
        }
        const doc = globalThis.document || (typeof document !== 'undefined' ? document : null);
        if (typeof doc?.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
            doc.dispatchEvent(new CustomEvent('showToast', {
                detail: { type, message, title }
            }));
        }
    }

    /** Creates a debounced version of a function delayed by the specified timeout. */
    function debounce(fn, delay = 250) {
        let timer = null;
        return function (...args) {
            if (timer !== null) clearTimeout(timer);
            timer = setTimeout(() => { fn.apply(this, args); }, delay);
        };
    }

    /** Copies text to the user's system clipboard using navigator.clipboard. */
    async function copyToClipboard(text) {
        if (!navigator.clipboard) return false;
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            return false;
        }
    }

    let cachedI18nCatalog = null;

    /** Loads and caches the page-level JSON translation catalog. */
    function getI18nCatalog() {
        if (globalThis.__AMMONLY_I18N__ && typeof globalThis.__AMMONLY_I18N__ === 'object') {
            return globalThis.__AMMONLY_I18N__;
        }
        if (cachedI18nCatalog !== null) {
            return cachedI18nCatalog;
        }
        const el = typeof document !== 'undefined'
            ? document?.getElementById?.('ammonly-i18n-catalog')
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

    function lookupCatalogValue(catalog, strKey) {
        const direct = catalog[strKey] ?? catalog[strKey.toLowerCase()];
        if (direct !== undefined) return direct;
        const dotIdx = strKey.indexOf('.');
        if (dotIdx > 0) {
            const rawKey = strKey.slice(dotIdx + 1);
            return catalog[rawKey] ?? catalog[rawKey.toLowerCase()];
        }
        return undefined;
    }

    function interpolateParams(template, params) {
        let msg = String(template ?? '');
        if (!params) return msg;
        for (const [k, v] of Object.entries(params)) {
            const val = String(v ?? '');
            msg = msg.replaceAll(`{${k}}`, val).replaceAll(`:${k}`, val);
        }
        return msg;
    }

    /** Translates a message key or English UI phrase using the active locale dictionary. */
    function t(key, paramsOrFallback = null, maybeParams = null) {
        if (key === null || key === undefined || key === '') {
            return typeof paramsOrFallback === 'string' ? paramsOrFallback : '';
        }
        const strKey = String(key);
        const fallback = typeof paramsOrFallback === 'string' ? paramsOrFallback : strKey;
        const fallbackParams = (typeof maybeParams === 'object' && maybeParams !== null) ? maybeParams : null;
        const params = (typeof paramsOrFallback === 'object' && paramsOrFallback !== null)
            ? paramsOrFallback : fallbackParams;
        const msg = lookupCatalogValue(getI18nCatalog(), strKey) ?? fallback;
        return interpolateParams(msg, params);
    }

    /** Resolves CLDR plural suffix (`one`, `few`, `many`) for Slavic (`pl`) and Germanic (`en`) locales. */
    function resolvePluralSuffix(count, locale = null) {
        const rawLoc = locale || (typeof document !== 'undefined' ? document?.documentElement?.lang : '') || 'en';
        const lang = String(rawLoc).trim().toLowerCase().slice(0, 2);
        const num = Number(count);
        if (!Number.isFinite(num) || !Number.isInteger(num)) return 'many';
        const abs = Math.abs(num);
        if (abs === 1) return 'one';
        if (lang === 'pl' || lang === 'cs' || lang === 'sk' || lang === 'uk') {
            const mod10 = abs % 10;
            const mod100 = abs % 100;
            if (mod10 >= 2 && mod10 <= 4 && !(mod100 >= 12 && mod100 <= 14)) return 'few';
        }
        return 'many';
    }

    /** Translates a pluralized message key (`{baseKey}_{one|few|many}`) with `{count}` interpolation. */
    function tp(baseKey, count, params = null, fallback = null) {
        if (baseKey === null || baseKey === undefined || baseKey === '') return '';
        const strBase = String(baseKey);
        const suffix = resolvePluralSuffix(count);
        const safeParams = (params && typeof params === 'object') ? params : {};
        const merged = { count, ...safeParams };
        const catalog = getI18nCatalog();
        for (const cand of [`${strBase}_${suffix}`, `${strBase}_many`, strBase]) {
            const hit = lookupCatalogValue(catalog, cand);
            if (hit !== undefined) return interpolateParams(hit, merged);
        }
        return interpolateParams(typeof fallback === 'string' ? fallback : strBase, merged);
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

    function resolveActiveTierSlug() {
        if (typeof document === 'undefined') return '';
        const candidates = [
            document.body?.dataset?.appTier,
            document.documentElement?.getAttribute?.('data-tier'),
            document.getElementById?.('sidebar-menu-accordion')?.dataset?.appTier,
            document.querySelector?.('.dashboard-section[data-tier], .engine-module-section[data-tier]')?.dataset?.tier,
        ];
        for (const raw of candidates) {
            const slug = String(raw || '').trim().toLowerCase();
            if (TIER_SLUG_RE.test(slug)) return slug;
        }
        return '';
    }

    function isValidTierSlug(raw) {
        const slug = String(raw || '').trim().toLowerCase();
        if (!TIER_SLUG_RE.test(slug)) return false;
        if (collectTierCatalog().some((item) => item.slug === slug)) return true;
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
        if (sessionExpired) return;
        sessionExpired = true;
        if (typeof globalThis.CustomEvent === 'function' && typeof globalThis.dispatchEvent === 'function') {
            globalThis.dispatchEvent(new globalThis.CustomEvent('ammonly:session-expired'));
        }
    }
    function isSessionExpired() { return sessionExpired; }
    function confirmAction(input) {
        if (typeof globalThis.AmmonlyModal?.confirm === 'function') return globalThis.AmmonlyModal.confirm(input);
        return Promise.resolve(true);
    }

    const AmmonlyUtils = Object.freeze({
        escapeHtml, getCsrfToken, showToast, debounce, copyToClipboard, confirm: confirmAction,
        resolveActiveTierSlug, isValidTierSlug, resolveTierSlug, resolveTierId, resolveTierPrefix,
        resolveBasePath, prefixPath, prefixApiPath, markSessionExpired, isSessionExpired,
        resolvePluralSuffix, t, tp,
    });

    globalThis.AmmonlyUtils = AmmonlyUtils;
    if (typeof globalThis.t !== 'function') globalThis.t = t;
    if (typeof globalThis.tp !== 'function') globalThis.tp = tp;
    if (typeof globalThis.escapeHtml !== 'function') globalThis.escapeHtml = escapeHtml;
    if (typeof globalThis.getCsrfToken !== 'function') globalThis.getCsrfToken = getCsrfToken;
    if (typeof globalThis.debounce !== 'function') globalThis.debounce = debounce;
})();
