/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file trusted-types-policy.js
 * @description Registers W3C Trusted Types policies for Ammonly to prevent DOM XSS at browser engine level.
 * @module Security/TrustedTypes
 */

(function () {
    if (typeof globalThis.trustedTypes === 'undefined' || !globalThis.trustedTypes.createPolicy) {
        return;
    }

    const DROP_TAGS = new Set([
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed',
        'applet', 'base', 'link', 'meta', 'svg', 'math', 'template', 'noscript',
    ]);

    const URL_ATTRS = new Set(['href', 'src', 'action', 'formaction', 'xlink:href', 'srcdoc']);
    const FORM_ACTION_ATTRS = new Set(['action', 'formaction']);
    const HTMX_WRAPPER_OPEN = '<body><template class="internal-htmx-wrapper">';
    const HTMX_WRAPPER_CLOSE = '</template></body>';
    const HTMX_PARSE_SINKS = new Set(['Document parseHTMLUnsafe', 'DOMParser parseFromString']);
    const SRCDOC_SINKS = new Set([
        'HTMLIFrameElement srcdoc', 'HTMLIFrameElement setAttribute', 'Element setAttribute',
    ]);
    const SAFE_IFRAME_SANDBOX_TOKENS = new Set([
        'allow-popups', 'allow-same-origin', 'allow-modals', 'allow-downloads',
    ]);
    const HTMX_URL_ATTRS = new Set([
        'hx-get', 'hx-post', 'hx-put', 'hx-patch', 'hx-delete',
        'data-hx-get', 'data-hx-post', 'data-hx-put', 'data-hx-patch', 'data-hx-delete',
    ]);
    const HTMX_JSON_ATTRS = new Set(['hx-vals', 'hx-headers', 'data-hx-vals', 'data-hx-headers']);
    const SAFE_HTMX_ATTRS = new Set([
        'hx-swap', 'hx-swap-oob', 'hx-target', 'hx-trigger', 'hx-select', 'hx-select-oob',
        'hx-include', 'hx-indicator', 'hx-sync', 'hx-push-url', 'hx-replace-url', 'hx-params',
        'hx-encoding', 'hx-boost', 'hx-confirm', 'hx-disabled-elt', 'hx-disinherit',
        'hx-inherit', 'hx-preserve', 'hx-validate',
        'data-hx-swap', 'data-hx-swap-oob', 'data-hx-target', 'data-hx-trigger', 'data-hx-select',
        'data-hx-select-oob', 'data-hx-include', 'data-hx-indicator', 'data-hx-sync',
        'data-hx-push-url', 'data-hx-replace-url', 'data-hx-params', 'data-hx-encoding',
        'data-hx-boost', 'data-hx-confirm', 'data-hx-disabled-elt', 'data-hx-disinherit',
        'data-hx-inherit', 'data-hx-preserve', 'data-hx-validate',
    ]);
    let isParsingInertDom = false;

    /** Checks whether an absolute URL matches the current document origin. */
    function isSameOriginUrl(rawUrl) {
        const origin = globalThis.location?.origin;
        if (!origin) {
            return false;
        }
        try {
            return new URL(rawUrl, origin).origin === origin;
        } catch {
            return false;
        }
    }

    /** Checks whether a URL attribute value uses a safe protocol (same-origin for form actions). */
    function isSafeAttributeUrl(attrName, rawValue) {
        const str = String(rawValue ?? '');
        if (attrName === 'srcdoc' || /[\u0000-\u001F\u007F\\]/.test(str)) {
            return false;
        }
        const normalized = str.trim().toLowerCase();
        const isSafeRel = normalized.startsWith('/') && !normalized.startsWith('//') && !normalized.startsWith('/\\');
        if (normalized === '' || normalized.startsWith('#') || isSafeRel) {
            return true;
        }
        if (FORM_ACTION_ATTRS.has(attrName)) {
            return (normalized.startsWith('https:') || normalized.startsWith('http:')) && isSameOriginUrl(str.trim());
        }
        return normalized.startsWith('https:')
            || normalized.startsWith('http:')
            || normalized.startsWith('mailto:')
            || normalized.startsWith('tel:')
            || /^data:image\/(?:png|jpeg|webp|gif);base64,/i.test(normalized);
    }

    const BAD_CSS_RE = /(expression|javascript\s*:|vbscript\s*:|@import|-moz-binding)/i;

    function escapeFallbackHtmlEntities(raw) {
        return raw.replace(/[<>&"']/g, function (ch) {
            return ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;', "'": '&#39;' })[ch] || ch;
        });
    }

    function isSafeSameOriginPath(rawValue) {
        const str = String(rawValue ?? '');
        if (/[\u0000-\u001F\u007F\\]/.test(str)) {
            return false;
        }
        const normalized = str.trim().toLowerCase();
        if (normalized.startsWith('/') && !normalized.startsWith('//') && !normalized.startsWith('/\\')) {
            return true;
        }
        return (normalized.startsWith('https:') || normalized.startsWith('http:')) && isSameOriginUrl(str.trim());
    }

    function isAllowedHtmxAttribute(lowerName, rawValue) {
        if (HTMX_URL_ATTRS.has(lowerName)) {
            return isSafeSameOriginPath(rawValue);
        }
        if (HTMX_JSON_ATTRS.has(lowerName)) {
            return /^\s*\{[\s\S]*\}\s*$/.test(String(rawValue ?? ''));
        }
        return SAFE_HTMX_ATTRS.has(lowerName);
    }

    function decodeHtmlAttrEntities(raw) {
        const entityRe = /&#(?:x([0-9a-f]+)|(\d+));|&(quot|apos|amp|lt|gt);/gi;
        return String(raw ?? '').replace(entityRe, function (m, hex, dec, named) {
            if (hex || dec) {
                const cp = Number.parseInt(hex || dec, hex ? 16 : 10);
                return cp > 0 && cp <= 0x10ffff ? String.fromCodePoint(cp) : m;
            }
            const map = { quot: '"', apos: "'", amp: '&', lt: '<', gt: '>' };
            return map[String(named).toLowerCase()] || m;
        });
    }

    function isSafeSandboxedSrcdoc(rawValue) {
        const str = String(rawValue ?? '');
        if (str === '' || str.includes('\u0000') || /<\s*(?:script|object|embed|applet|i?frame)\b/i.test(str)) {
            return false;
        }
        const cspMatch = str.match(/<meta\s+[^>]*http-equiv\s*=\s*["']Content-Security-Policy["'][^>]*>/i);
        if (!cspMatch) {
            return false;
        }
        const contentMatch = cspMatch[0].match(/\bcontent\s*=\s*(?:"([^"]*)"|'([^']*)')/i);
        const policy = decodeHtmlAttrEntities(contentMatch?.[1] ?? contentMatch?.[2] ?? '').toLowerCase();
        if (policy.includes('\u0000') || policy.includes('<') || policy.includes('>')) {
            return false;
        }
        const hasDefaultNone = /\bdefault-src\s+'none'/.test(policy);
        const scriptMatch = policy.match(/\bscript-src\s+([^;]+)/);
        const scriptLocked = !scriptMatch || scriptMatch[1].trim() === "'none'";
        return hasDefaultNone && scriptLocked;
    }

    function readElAttr(el, lowerName) {
        if (typeof el.getAttribute === 'function') {
            const val = el.getAttribute(lowerName);
            if (val !== null && val !== undefined) {
                return val;
            }
        }
        const found = Array.from(el.attributes || []).find((a) => a.name.toLowerCase() === lowerName);
        return found ? found.value : null;
    }

    function isSafeHtmxSandboxedIframe(el) {
        const rawSandbox = readElAttr(el, 'sandbox');
        if (rawSandbox === null) {
            return false;
        }
        const tokens = String(rawSandbox).trim().toLowerCase().split(/\s+/).filter(Boolean);
        if (tokens.some((tok) => !SAFE_IFRAME_SANDBOX_TOKENS.has(tok))) {
            return false;
        }
        const rawSrc = readElAttr(el, 'src');
        const rawSrcdoc = readElAttr(el, 'srcdoc');
        if (rawSrc !== null && !isSafeSameOriginPath(rawSrc)) {
            return false;
        }
        if (rawSrcdoc !== null && !isSafeSandboxedSrcdoc(rawSrcdoc)) {
            return false;
        }
        return rawSrc !== null || rawSrcdoc !== null;
    }

    function isForbiddenAttribute(lowerName, rawValue, allowSafeHtmx = false, allowSafeSrcdoc = false) {
        if (lowerName.startsWith('on')) {
            return true;
        }
        if (lowerName.startsWith('hx-') || lowerName.startsWith('data-hx-')) {
            return !(allowSafeHtmx && isAllowedHtmxAttribute(lowerName, rawValue));
        }
        if (lowerName === 'srcdoc') {
            return !(allowSafeSrcdoc && isSafeSandboxedSrcdoc(rawValue));
        }
        if (URL_ATTRS.has(lowerName) && !isSafeAttributeUrl(lowerName, rawValue)) {
            return true;
        }
        return lowerName === 'style' && BAD_CSS_RE.test(rawValue);
    }

    function sanitizeElementAttributes(el, allowSafeHtmx = false, allowSafeSrcdoc = false) {
        for (const attr of Array.from(el.attributes)) {
            const lowerName = attr.name.toLowerCase();
            if (isForbiddenAttribute(lowerName, attr.value, allowSafeHtmx, allowSafeSrcdoc)) {
                el.removeAttribute(attr.name);
            }
        }
    }

    const TABLE_CONTEXT_WRAPPERS = [
        { pattern: /^\s*<(?:thead|tbody|tfoot|caption|colgroup)\b/i, open: '<table>', close: '</table>', sel: 'table' },
        { pattern: /^\s*<tr\b/i, open: '<table><tbody>', close: '</tbody></table>', sel: 'tbody' },
        { pattern: /^\s*<(?:td|th)\b/i, open: '<table><tbody><tr>', close: '</tr></tbody></table>', sel: 'tr' },
        { pattern: /^\s*<col\b/i, open: '<table><colgroup>', close: '</colgroup></table>', sel: 'colgroup' },
    ];

    function resolveTableWrapper(raw) {
        for (const entry of TABLE_CONTEXT_WRAPPERS) {
            if (entry.pattern.test(raw)) {
                return entry;
            }
        }
        return null;
    }

    /**
     * Sanitizes an HTML string via native DOMParser allowlist traversal when DOMPurify is unavailable.
     * Preserves valid HTML5 table fragments (<tr>, <td>, <tbody>, etc.) by parsing inside a <table> context.
     *
     * @param {string} raw Untrusted HTML string.
     * @returns {string} Sanitized HTML string.
     */
    function sanitizeViaDomParser(raw, allowSafeHtmx = false) {
        if (typeof globalThis.DOMParser === 'undefined') {
            return escapeFallbackHtmlEntities(raw);
        }

        const wrapper = resolveTableWrapper(raw);
        const markup = wrapper ? `${wrapper.open}${raw}${wrapper.close}` : raw;
        const parser = new globalThis.DOMParser();
        let doc = null;
        isParsingInertDom = true;
        try {
            doc = parser.parseFromString(markup, 'text/html');
        } finally {
            isParsingInertDom = false;
        }
        if (!doc?.body) {
            return '';
        }

        const container = wrapper ? doc.body.querySelector(wrapper.sel) : doc.body;
        if (!container) {
            return '';
        }

        for (const el of Array.from(container.querySelectorAll('*'))) {
            const tag = el.tagName ? el.tagName.toLowerCase() : '';
            if (tag === 'iframe' && allowSafeHtmx && isSafeHtmxSandboxedIframe(el)) {
                sanitizeElementAttributes(el, allowSafeHtmx, true);
            } else if (DROP_TAGS.has(tag)) {
                el.remove();
            } else {
                sanitizeElementAttributes(el, allowSafeHtmx, false);
            }
        }

        return container.innerHTML;
    }

    /** Sanitizes HTML content using DOMPurify when available, or DOMParser allowlist fallback. */
    function sanitizeHTML(input) {
        const raw = String(input);
        if (isParsingInertDom) {
            return raw;
        }
        if (typeof globalThis.DOMPurify !== 'undefined' && globalThis.DOMPurify.sanitize) {
            return globalThis.DOMPurify.sanitize(raw, {
                ALLOW_DATA_ATTR: false,
                FORBID_TAGS: ['script', 'iframe', 'object', 'embed', 'form', 'base', 'meta', 'link'],
                FORBID_ATTR: [
                    'hx-get', 'hx-post', 'hx-put', 'hx-delete', 'hx-patch',
                    'hx-trigger', 'hx-on', 'hx-swap', 'hx-target', 'hx-vals', 'hx-headers',
                ],
            });
        }

        return sanitizeViaDomParser(raw, false);
    }

    /**
     * Default policy HTML sanitizer: preserves HTMX 2.0's internal `<template class="internal-htmx-wrapper">`
     * envelope on `Document.parseHTMLUnsafe`/`DOMParser.parseFromString` while sanitizing its inner fragment.
     *
     * @param {string} input Candidate HTML string.
     * @param {string} [_typeName] Trusted Types expected type name.
     * @param {string} [sinkName] Browser sink identifier (e.g. `Document parseHTMLUnsafe`, `Element innerHTML`).
     * @returns {string} Sanitized HTML string.
     */
    function sanitizeDefaultHTML(input, _typeName, sinkName) {
        const raw = String(input);
        if (isParsingInertDom) {
            return raw;
        }
        if (SRCDOC_SINKS.has(sinkName) && isSafeSandboxedSrcdoc(raw)) {
            return raw;
        }
        const isHtmxEnvelope = raw.startsWith(HTMX_WRAPPER_OPEN) && raw.endsWith(HTMX_WRAPPER_CLOSE);
        const sinkAllowed = typeof sinkName !== 'string' || sinkName === '' || HTMX_PARSE_SINKS.has(sinkName);
        if (isHtmxEnvelope && sinkAllowed) {
            const inner = raw.slice(HTMX_WRAPPER_OPEN.length, -HTMX_WRAPPER_CLOSE.length);
            return `${HTMX_WRAPPER_OPEN}${sanitizeViaDomParser(inner, true)}${HTMX_WRAPPER_CLOSE}`;
        }

        return sanitizeHTML(raw);
    }

    function parseTrustedScriptOrigins() {
        const origins = new Set();
        const raw = globalThis.document
            ?.querySelector?.('meta[name="ammonly-trusted-script-origins"]')
            ?.getAttribute?.('content') || '';
        for (const token of String(raw).split(/\s+/)) {
            const candidate = token.trim().toLowerCase();
            if (/^https:\/\/[a-z0-9.-]+(?::\d+)?$/.test(candidate)) {
                origins.add(candidate);
            }
        }
        return origins;
    }

    const TRUSTED_SCRIPT_ORIGINS = parseTrustedScriptOrigins();

    /**
     * Validates that script URLs are same-origin or match a server-declared HTTPS script origin.
     *
     * @param {string} input Candidate script URL.
     * @returns {string} Safe script URL.
     * @throws {TypeError} If URL is cross-origin and not server-authorized.
     */
    function sanitizeScriptURL(input) {
        const urlStr = String(input);
        try {
            const parsed = new URL(urlStr, globalThis.location.origin);
            if (
                parsed.origin === globalThis.location.origin ||
                (parsed.protocol === 'https:' && TRUSTED_SCRIPT_ORIGINS.has(parsed.origin.toLowerCase()))
            ) {
                return parsed.href;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        throw new TypeError('[TrustedTypes] Cross-origin script URL blocked: ' + urlStr);
    }

    /**
     * Blocks dynamic execution of raw script strings.
     *
     * @throws {TypeError}
     */
    function blockDynamicScript() {
        throw new TypeError('[TrustedTypes] Dynamic script string execution is blocked by policy.');
    }

    try {
        if (!globalThis.trustedTypes.defaultPolicy) {
            globalThis.trustedTypes.createPolicy('default', {
                createHTML: sanitizeDefaultHTML,
                createScript: blockDynamicScript,
                createScriptURL: sanitizeScriptURL,
            });
        }
    } catch (err) {
        console.warn('[TrustedTypes] Default policy initialization skipped:', err);
    }

    try {
        globalThis.trustedTypes.createPolicy('ammonly-policy', {
            createHTML: sanitizeHTML,
            createScript: blockDynamicScript,
            createScriptURL: sanitizeScriptURL,
        });
    } catch (err) {
        console.warn('[TrustedTypes] Ammonly policy initialization skipped:', err);
    }
})();
