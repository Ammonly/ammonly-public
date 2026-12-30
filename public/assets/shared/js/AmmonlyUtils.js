/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file AmmonlyUtils.js
 * @description Central frontend utility library providing HTML escaping, CSRF extraction,
 * debounce, toast dispatch, i18n lookup, and SSR-driven tier routing.
 * @module Shared/AmmonlyUtils
 */

(function () {
    if (typeof globalThis.bootstrap === 'undefined' && globalThis.tabler) {
        globalThis.bootstrap = globalThis.tabler.bootstrap || globalThis.tabler;
    }

    function escapeHtml(value) {
        if (value === null || value === undefined) return '';
        return String(value)
            .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;').replaceAll("'", '&#039;');
    }
    function getCsrfToken() {
        if (typeof globalThis.getCsrfToken === 'function' && globalThis.getCsrfToken !== getCsrfToken) {
            return globalThis.getCsrfToken();
        }
        const doc = globalThis.document || (typeof document !== 'undefined' ? document : null);
        const meta = doc?.querySelector?.('meta[name="csrf-token"]');
        const content = meta ? (meta.getAttribute?.('content') || meta.content || '') : '';
        if (content) return content;
        const bodyHeaders = doc?.body?.getAttribute?.('hx-headers');
        if (!bodyHeaders) return '';
        try { return JSON.parse(bodyHeaders)['X-CSRF-Token'] || ''; } catch { return ''; }
    }
    function pickObjectErrorText(obj) {
        const nested = obj.error && typeof obj.error === 'object' ? obj.error.message : obj.error;
        for (const cand of [nested, obj.message]) {
            if (typeof cand === 'string' && cand !== '') return cand;
        }
        return '';
    }
    function extractError(val, fallback = '') {
        if (typeof val === 'string') return val || fallback;
        if (val && typeof val === 'object') return pickObjectErrorText(val) || fallback;
        const scalar = val === null || val === undefined ? '' : String(val);
        return scalar || fallback;
    }
    const KNOWN_TOAST_TYPES = new Set(['success', 'danger', 'warning', 'info', 'error']);
    function normalizeToastTuple(arg1, arg2, arg3) {
        const s1 = extractError(arg1), s2 = extractError(arg2), s3 = extractError(arg3);
        const l1 = s1.toLowerCase(), l2 = s2.toLowerCase();
        if (KNOWN_TOAST_TYPES.has(l1) && s2 !== '') {
            return { type: l1 === 'error' ? 'danger' : l1, message: s2, title: s3 };
        }
        if (KNOWN_TOAST_TYPES.has(l2) && s1 !== '') {
            return { type: l2 === 'error' ? 'danger' : l2, message: s1, title: s3 };
        }
        const normL1 = l1 === 'error' ? 'danger' : l1;
        return { type: KNOWN_TOAST_TYPES.has(l1) ? normL1 : 'info', message: s1 || s2, title: s3 };
    }
    function showToast(arg1, arg2 = '', arg3 = '') {
        const { type, message, title } = normalizeToastTuple(arg1, arg2, arg3);
        if (!message) return;
        const notify = globalThis.showToastNotification;
        if (typeof notify === 'function') return notify(type, message, title);
        const ext = globalThis.showToast;
        if (typeof ext === 'function' && ext !== showToast) return ext(type, message, title);
        const doc = globalThis.document || (typeof document !== 'undefined' ? document : null);
        if (typeof doc?.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
            doc.dispatchEvent(new CustomEvent('showToast', { detail: { type, message, title } }));
        }
    }
    function debounce(fn, delay = 250) {
        let timer = null;
        return function (...args) {
            if (timer !== null) clearTimeout(timer);
            timer = setTimeout(() => { fn.apply(this, args); }, delay);
        };
    }
    async function copyToClipboard(text) {
        if (!text || !navigator.clipboard) return false;
        try { await navigator.clipboard.writeText(text); return true; } catch { return false; }
    }

    let cachedI18nCatalog = null;
    function getI18nCatalog() {
        const gCat = globalThis.__AMMONLY_I18N__;
        if (gCat && typeof gCat === 'object') return gCat;
        if (cachedI18nCatalog !== null) return cachedI18nCatalog;
        const el = typeof document !== 'undefined' ? document?.getElementById?.('ammonly-i18n-catalog') : null;
        if (!el || !el.textContent) { cachedI18nCatalog = {}; return cachedI18nCatalog; }
        try {
            const parsed = JSON.parse(el.textContent);
            cachedI18nCatalog = (parsed && typeof parsed === 'object') ? parsed : {};
        } catch { cachedI18nCatalog = {}; }
        return cachedI18nCatalog;
    }

    function lookupCatalogValue(catalog, strKey) {
        const direct = catalog[strKey] ?? catalog[strKey.toLowerCase()];
        if (direct !== undefined) return direct;
        const dotIdx = strKey.indexOf('.');
        if (dotIdx <= 0) return undefined;
        const rawKey = strKey.slice(dotIdx + 1);
        return catalog[rawKey] ?? catalog[rawKey.toLowerCase()];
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
    function t(key, paramsOrFallback = null, maybeParams = null) {
        if (key === null || key === undefined || key === '') {
            return typeof paramsOrFallback === 'string' ? paramsOrFallback : '';
        }
        const strKey = String(key);
        const fallback = typeof paramsOrFallback === 'string' ? paramsOrFallback : strKey;
        const fbParams = (typeof maybeParams === 'object' && maybeParams !== null) ? maybeParams : null;
        const isObj = typeof paramsOrFallback === 'object' && paramsOrFallback !== null;
        const hit = lookupCatalogValue(getI18nCatalog(), strKey) ?? fallback;
        return interpolateParams(hit, isObj ? paramsOrFallback : fbParams);
    }
    function resolvePluralSuffix(count, locale = null) {
        const rawLoc = locale || (typeof document !== 'undefined' ? document?.documentElement?.lang : '') || 'en';
        const lang = String(rawLoc).trim().toLowerCase().slice(0, 2);
        const num = Number(count);
        if (!Number.isFinite(num) || !Number.isInteger(num)) return 'many';
        const abs = Math.abs(num);
        if (abs === 1) return 'one';
        if (lang === 'pl' || lang === 'cs' || lang === 'sk' || lang === 'uk') {
            const mod10 = abs % 10, mod100 = abs % 100;
            if (mod10 >= 2 && mod10 <= 4 && !(mod100 >= 12 && mod100 <= 14)) return 'few';
        }
        return 'many';
    }
    function tp(baseKey, count, params = null, fallback = null) {
        if (baseKey === null || baseKey === undefined || baseKey === '') return '';
        const strBase = String(baseKey);
        const suffix = resolvePluralSuffix(count);
        const merged = { count, ...(params && typeof params === 'object' ? params : {}) };
        const catalog = getI18nCatalog();
        for (const cand of [`${strBase}_${suffix}`, `${strBase}_many`, strBase]) {
            const hit = lookupCatalogValue(catalog, cand);
            if (hit !== undefined) return interpolateParams(hit, merged);
        }
        return interpolateParams(typeof fallback === 'string' ? fallback : strBase, merged);
    }

    const TIER_SLUG_RE = /^[a-z][a-z0-9_-]{1,31}$/;
    function stripTrailingSlash(val) {
        let out = String(val || '').trim();
        while (out.endsWith('/')) out = out.slice(0, -1);
        return out;
    }
    function stripOuterSlashes(val) {
        let out = stripTrailingSlash(val);
        while (out.startsWith('/')) out = out.slice(1);
        return out;
    }
    function formatTierPrefix(rawPrefix, id) {
        const clean = String(rawPrefix || '').trim().toLowerCase();
        if (clean !== '') return clean.endsWith('_') ? clean : `${clean}_`;
        return id !== '' ? `t${id}_` : '';
    }

    function normalizeTierEntry(entry, fallbackSlug = '') {
        if (!entry || typeof entry !== 'object') return null;
        const slug = String(entry.slug || entry.name || fallbackSlug || '').trim().toLowerCase();
        if (!TIER_SLUG_RE.test(slug)) return null;
        const rawId = String(entry.id ?? '').trim();
        const id = /^[1-9]\d*$/.test(rawId) ? rawId : '';
        const folder = stripOuterSlashes(entry.folder || entry.folderName || slug) || slug;
        const hasBase = entry.basePath !== undefined && entry.basePath !== null;
        const caps = Array.isArray(entry.capabilities)
            ? entry.capabilities.map((c) => String(c || '').trim().toLowerCase()).filter(Boolean) : [];
        return {
            slug, id, prefix: formatTierPrefix(entry.prefix, id),
            basePath: hasBase ? stripTrailingSlash(entry.basePath) : `/${folder}`, folder,
            label: String(entry.label || entry.displayName || slug).trim(),
            icon: String(entry.icon || entry.iconClass || 'bi bi-layers').trim(),
            capabilities: caps,
        };
    }

    function readSsrTierContract() {
        if (globalThis.__AMMONLY_TIERS__ && typeof globalThis.__AMMONLY_TIERS__ === 'object') {
            return globalThis.__AMMONLY_TIERS__;
        }
        if (typeof document === 'undefined') return null;
        const raw = document.body?.dataset?.ammonlyTiers || document.body?.getAttribute?.('data-ammonly-tiers')
            || document.documentElement?.dataset?.ammonlyTiers
            || document.documentElement?.getAttribute?.('data-ammonly-tiers') || '';
        if (!raw || typeof raw !== 'string') return null;
        try {
            const parsed = JSON.parse(raw);
            return (parsed && typeof parsed === 'object') ? parsed : null;
        } catch { return null; }
    }

    function mergeTierRecord(bySlug, candidate) {
        if (!candidate) return;
        const prev = bySlug.get(candidate.slug);
        if (!prev) { bySlug.set(candidate.slug, candidate); return; }
        const id = candidate.id || prev.id;
        bySlug.set(candidate.slug, {
            slug: candidate.slug, id,
            prefix: candidate.prefix || prev.prefix || (id ? `t${id}_` : ''),
            basePath: candidate.basePath !== undefined ? candidate.basePath : prev.basePath,
            folder: candidate.folder || prev.folder, label: candidate.label || prev.label,
            icon: candidate.icon || prev.icon,
            capabilities: candidate.capabilities.length > 0 ? candidate.capabilities : prev.capabilities,
        });
    }

    function hydrateContractTiers(bySlug, contract) {
        if (!contract) return;
        const rawTiers = (contract.tiers && typeof contract.tiers === 'object') ? contract.tiers : contract;
        if (Array.isArray(rawTiers)) {
            rawTiers.forEach((item) => mergeTierRecord(bySlug, normalizeTierEntry(item)));
        } else {
            for (const [k, item] of Object.entries(rawTiers)) {
                if (k !== 'active') mergeTierRecord(bySlug, normalizeTierEntry(item, k));
            }
        }
        if (contract.active) mergeTierRecord(bySlug, normalizeTierEntry(contract.active));
    }

    function hydrateSwitcherOptions(bySlug) {
        const options = document.getElementById?.('sidebar-tier-switcher')?.options;
        if (!options) return;
        for (const opt of Array.from(options)) {
            mergeTierRecord(bySlug, normalizeTierEntry({
                slug: opt?.value, id: opt?.dataset?.tierId,
                prefix: opt?.dataset?.tierPrefix, label: opt?.textContent,
            }));
        }
    }

    function hydrateDocumentTierAttrs(bySlug) {
        const ds = document.body?.dataset || {};
        const htmlEl = document.documentElement;
        const htmlSlug = htmlEl?.dataset?.tier || htmlEl?.getAttribute?.('data-tier') || '';
        const isHtmlReg = htmlEl?.dataset?.registeredTier === '1'
            || htmlEl?.getAttribute?.('data-registered-tier') === '1';
        mergeTierRecord(bySlug, normalizeTierEntry({
            slug: ds.appTier, id: ds.activeTierId, prefix: ds.tierPrefix, basePath: ds.basePath,
        }));
        mergeTierRecord(bySlug, normalizeTierEntry({ slug: ds.managedTier }));
        if (isHtmlReg) mergeTierRecord(bySlug, normalizeTierEntry({ slug: htmlSlug }));
        const bpSeg = stripOuterSlashes(ds.basePath).toLowerCase();
        if (TIER_SLUG_RE.test(bpSeg) && !bySlug.has(bpSeg)) {
            mergeTierRecord(bySlug, normalizeTierEntry({ slug: bpSeg, basePath: `/${bpSeg}` }));
        }
    }

    function collectTierCatalog() {
        const bySlug = new Map();
        hydrateContractTiers(bySlug, readSsrTierContract());
        if (typeof document !== 'undefined') {
            hydrateSwitcherOptions(bySlug);
            hydrateDocumentTierAttrs(bySlug);
        }
        return Array.from(bySlug.values());
    }

    function getTierMeta(raw) {
        const clean = String(raw ?? '').trim().toLowerCase();
        if (clean === '') return null;
        const pfx = clean.endsWith('_') ? clean : '';
        return collectTierCatalog().find((x) => (
            x.slug === clean || x.folder === clean
            || (x.id !== '' && x.id === clean) || (pfx !== '' && x.prefix === pfx)
        )) || null;
    }

    function firstPathSegment(pathname) {
        return stripOuterSlashes(pathname).split('/')[0]?.trim().toLowerCase() || '';
    }

    function resolveActiveTierSlug() {
        const activeSlug = String(readSsrTierContract()?.active?.slug || '').trim().toLowerCase();
        if (TIER_SLUG_RE.test(activeSlug)) return activeSlug;
        if (typeof document === 'undefined') return '';
        const candidates = [
            document.body?.dataset?.appTier, document.documentElement?.dataset?.tier,
            document.documentElement?.getAttribute?.('data-tier'),
            document.getElementById?.('sidebar-menu-accordion')?.dataset?.appTier,
            document.querySelector?.('.dashboard-section[data-tier], .engine-module-section[data-tier]')?.dataset?.tier,
        ];
        for (const raw of candidates) {
            const slug = String(raw || '').trim().toLowerCase();
            if (TIER_SLUG_RE.test(slug)) return slug;
        }
        const seg = firstPathSegment(globalThis.location?.pathname);
        return (seg && getTierMeta(seg)?.slug) || '';
    }

    function tierHasCapability(capability, rawTier = null) {
        const cap = String(capability || '').trim().toLowerCase();
        if (cap === '') return false;
        const hasRaw = rawTier !== null && rawTier !== undefined && String(rawTier).trim() !== '';
        return Boolean(getTierMeta(hasRaw ? rawTier : resolveActiveTierSlug())?.capabilities.includes(cap));
    }
    function isValidTierSlug(raw) {
        const slug = String(raw || '').trim().toLowerCase();
        if (!TIER_SLUG_RE.test(slug)) return false;
        if (collectTierCatalog().some((item) => item.slug === slug || item.folder === slug)) return true;
        const htmlEl = typeof document !== 'undefined' ? document.documentElement : null;
        const reg = htmlEl?.dataset?.registeredTier || htmlEl?.getAttribute?.('data-registered-tier') || '';
        return reg === '1' && resolveActiveTierSlug() === slug;
    }
    function extractTierFromPath(pathname) {
        const seg = firstPathSegment(pathname);
        return (seg && isValidTierSlug(seg)) ? (getTierMeta(seg)?.slug || seg) : '';
    }
    function resolveTierSlug(raw, fallback = '') {
        const clean = String(raw ?? '').trim().toLowerCase();
        if (clean === '') return fallback;
        return getTierMeta(clean)?.slug || (TIER_SLUG_RE.test(clean) ? clean : fallback);
    }
    function resolveTierId(raw, fallback = '1') {
        const clean = String(raw ?? '').trim().toLowerCase();
        if (clean === '') return fallback;
        if (/^[1-9]\d*$/.test(clean)) return clean;
        const matched = getTierMeta(clean);
        return (matched && matched.id !== '') ? matched.id : fallback;
    }
    function resolveTierPrefix(raw, fallback = '') {
        const clean = String(raw ?? '').trim().toLowerCase();
        if (clean === '') return fallback;
        if (/^t[1-9]\d*_$/.test(clean)) return clean;
        const matched = getTierMeta(clean);
        if (matched && matched.prefix !== '') return matched.prefix;
        return /^[1-9]\d*$/.test(clean) ? `t${clean}_` : fallback;
    }
    function resolveTierBasePath(raw, fallback = '') {
        const hasRaw = raw !== null && raw !== undefined && String(raw).trim() !== '';
        const matched = getTierMeta(hasRaw ? raw : resolveActiveTierSlug());
        return matched ? matched.basePath : fallback;
    }
    function resolveBasePath() {
        if (typeof document !== 'undefined' && document.body?.dataset && document.body.dataset.basePath !== undefined) {
            return stripTrailingSlash(document.body.dataset.basePath);
        }
        const contract = readSsrTierContract();
        if (contract?.active && contract.active.basePath !== undefined && contract.active.basePath !== null) {
            return stripTrailingSlash(contract.active.basePath);
        }
        const path = typeof globalThis.location?.pathname === 'string' ? globalThis.location.pathname : '';
        const tierSlug = resolveActiveTierSlug();
        if (tierSlug && (path === `/${tierSlug}` || path.startsWith(`/${tierSlug}/`))) return `/${tierSlug}`;
        const firstSeg = firstPathSegment(path);
        return (firstSeg && isValidTierSlug(firstSeg)) ? `/${firstSeg}` : '';
    }
    function prefixPath(targetPath) {
        const raw = String(targetPath || '');
        if (!raw.startsWith('/') || raw.startsWith('//')) return raw;
        const base = resolveBasePath();
        return (!base || raw === base || raw.startsWith(`${base}/`)) ? raw : `${base}${raw}`;
    }
    function prefixApiPath(endpoint) {
        const raw = String(endpoint || '');
        if (!/^\/(?:htmx|api\/v1)\//.test(raw)) return raw;
        const apiMatch = /^\/api\/v1\/([a-z][a-z0-9_-]{1,31})(?:\/|$|\?)/.exec(raw);
        return (apiMatch && (apiMatch[1] === 'logs' || isValidTierSlug(apiMatch[1]))) ? raw : prefixPath(raw);
    }

    let sessionExpired = false;
    function markSessionExpired() {
        if (sessionExpired) return;
        sessionExpired = true;
        if (typeof globalThis.CustomEvent === 'function' && typeof globalThis.dispatchEvent === 'function') {
            globalThis.dispatchEvent(new globalThis.CustomEvent('ammonly:session-expired'));
        }
    }
    const isSessionExpired = () => sessionExpired;
    const confirmAction = (input) => (typeof globalThis.AmmonlyModal?.confirm === 'function'
        ? globalThis.AmmonlyModal.confirm(input) : Promise.resolve(true));

    const AmmonlyUtils = Object.freeze({
        escapeHtml, extractError, getCsrfToken, showToast, debounce, copyToClipboard, confirm: confirmAction,
        getTierCatalog: collectTierCatalog, getTierMeta, tierHasCapability, extractTierFromPath,
        resolveActiveTierSlug, isValidTierSlug, resolveTierSlug, resolveTierId, resolveTierPrefix,
        resolveTierBasePath, resolveBasePath, prefixPath, prefixApiPath, markSessionExpired, isSessionExpired,
        resolvePluralSuffix, t, tp,
    });
    globalThis.AmmonlyUtils = AmmonlyUtils;
    if (typeof globalThis.t !== 'function') globalThis.t = t;
    if (typeof globalThis.tp !== 'function') globalThis.tp = tp;
    if (typeof globalThis.escapeHtml !== 'function') globalThis.escapeHtml = escapeHtml;
    if (typeof globalThis.getCsrfToken !== 'function') globalThis.getCsrfToken = getCsrfToken;
    if (typeof globalThis.debounce !== 'function') globalThis.debounce = debounce;
})();
