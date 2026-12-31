/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file trusted-types-policy.js
 * @description Registers W3C Trusted Types allowlist policies for Ammonly to prevent DOM XSS and DOM clobbering.
 */
(function () {
    if (typeof globalThis.trustedTypes === 'undefined' || !globalThis.trustedTypes.createPolicy) return;

    const CONTENT_ALLOWED_TAGS = new Set([
        'a', 'abbr', 'b', 'bdi', 'bdo', 'blockquote', 'br', 'caption', 'code', 'col', 'colgroup', 'dd', 'del',
        'details', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr',
        'i', 'img', 'ins', 'kbd', 'li', 'mark', 'ol', 'p', 'pre', 'q', 's', 'samp', 'section', 'small', 'span',
        'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'u', 'ul',
        'var', 'wbr',
    ]);
    const UI_ALLOWED_TAGS = new Set([
        ...CONTENT_ALLOWED_TAGS, 'article', 'aside', 'button', 'datalist', 'fieldset', 'footer', 'form', 'header',
        'input', 'label', 'legend', 'main', 'meter', 'nav', 'optgroup', 'option', 'output', 'progress', 'select',
        'textarea',
    ]);
    const CONTENT_ALLOWED_ATTRS = new Set([
        'alt', 'class', 'colspan', 'datetime', 'dir', 'height', 'href', 'lang', 'rel', 'role', 'rowspan', 'scope',
        'src', 'style', 'target', 'title', 'width',
    ]);
    const UI_ALLOWED_ATTRS = new Set([
        ...CONTENT_ALLOWED_ATTRS, 'accept', 'action', 'autocomplete', 'checked', 'cols', 'contenteditable', 'disabled',
        'enctype', 'for', 'hidden', 'id', 'inputmode', 'list', 'max', 'maxlength', 'method', 'min', 'minlength',
        'multiple', 'name', 'novalidate', 'open', 'pattern', 'placeholder', 'readonly', 'required', 'rows', 'sandbox',
        'selected', 'size', 'spellcheck', 'step', 'tabindex', 'type', 'value', 'wrap',
    ]);
    const SAFE_EDITABLE_VALUES = new Set(['', 'true', 'false', 'plaintext-only']);
    const SAFE_SPELLCHECK_VALUES = new Set(['', 'true', 'false']);
    const RESERVED_CLOBBER_NAMES = new Set([
        '__proto__', 'action', 'ammonlydebug', 'ammonlydom', 'ammonlyhtmxbridge', 'ammonlysafedirector',
        'ammonlytrustedtypes', 'ammonlyutils', 'attributes', 'checkvalidity', 'constructor', 'createpolicy',
        'defaultpolicy', 'document', 'domparser', 'dompurify', 'elements', 'fetch', 'forms', 'getcsrftoken',
        'globalthis', 'htmx', 'innerhtml', 'length', 'location', 'method', 'nodetype', 'origin', 'outerhtml',
        'parentnode', 'prototype', 'remove', 'removeattribute', 'reportvalidity', 'reset', 'sanitize', 'self',
        'submit', 'tagname', 'target', 'top', 'trustedtypes', 'window',
    ]);
    const SAFE_CSS_PROPS = new Set([
        'align-items', 'background', 'background-color', 'border', 'border-bottom', 'border-color', 'border-left',
        'border-radius', 'border-right', 'border-style', 'border-top', 'border-width', 'color', 'cursor', 'display',
        'flex', 'flex-direction', 'flex-grow', 'flex-shrink', 'flex-wrap', 'font-family', 'font-size', 'font-style',
        'font-weight', 'gap', 'grid-column', 'grid-row', 'height', 'justify-content', 'letter-spacing', 'line-height',
        'list-style', 'margin', 'margin-bottom', 'margin-left', 'margin-right', 'margin-top', 'max-height',
        'max-width', 'min-height', 'min-width', 'object-fit', 'opacity', 'overflow', 'overflow-wrap', 'overflow-x',
        'overflow-y', 'padding', 'padding-bottom', 'padding-left', 'padding-right', 'padding-top', 'table-layout',
        'text-align', 'text-decoration', 'text-overflow', 'text-transform', 'vertical-align', 'white-space', 'width',
        'word-break',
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
        'hx-swap', 'hx-swap-oob', 'hx-target', 'hx-trigger', 'hx-select', 'hx-select-oob', 'hx-include',
        'hx-indicator', 'hx-sync', 'hx-push-url', 'hx-replace-url', 'hx-params', 'hx-encoding', 'hx-boost',
        'hx-confirm', 'hx-disabled-elt', 'hx-disinherit', 'hx-inherit', 'hx-preserve', 'hx-validate',
        'data-hx-swap', 'data-hx-swap-oob', 'data-hx-target', 'data-hx-trigger', 'data-hx-select',
        'data-hx-select-oob', 'data-hx-include', 'data-hx-indicator', 'data-hx-sync', 'data-hx-push-url',
        'data-hx-replace-url', 'data-hx-params', 'data-hx-encoding', 'data-hx-boost', 'data-hx-confirm',
        'data-hx-disabled-elt', 'data-hx-disinherit', 'data-hx-inherit', 'data-hx-preserve', 'data-hx-validate',
    ]);
    const BAD_CSS_VALUE_RE = /(expression|url\s*\(|javascript\s*:|vbscript\s*:|@import|-moz-binding)/i;
    let isParsingInertDom = false;
    let allowServerFragmentContext = false;
    let defaultPolicyRef = null;

    function captureTrustedDomPurifyRef() {
        const desc = Object.getOwnPropertyDescriptor(globalThis, 'DOMPurify');
        const cand = desc && Object.prototype.hasOwnProperty.call(desc, 'value') ? desc.value : null;
        if (!cand || (typeof cand !== 'object' && typeof cand !== 'function')) return null;
        const isDomNode = typeof cand.nodeType === 'number'
            || typeof cand.tagName === 'string'
            || (typeof globalThis.Element === 'function' && cand instanceof globalThis.Element)
            || (typeof globalThis.HTMLCollection === 'function' && cand instanceof globalThis.HTMLCollection);
        return !isDomNode && typeof cand.sanitize === 'function' ? cand : null;
    }

    const TRUSTED_DOMPURIFY = captureTrustedDomPurifyRef();

    function isSameOriginUrl(rawUrl) {
        const origin = globalThis.location?.origin;
        if (!origin) return false;
        try { return new URL(rawUrl, origin).origin === origin; } catch { return false; }
    }

    function isSafeAttributeUrl(attrName, rawValue) {
        const str = String(rawValue ?? '');
        if (attrName === 'srcdoc' || attrName === 'formaction' || /[\u0000-\u001F\u007F\\]/.test(str)) return false;
        const normalized = str.trim().toLowerCase();
        const isSafeRel = normalized.startsWith('/') && !normalized.startsWith('//') && !normalized.startsWith('/\\');
        if (normalized === '' || normalized.startsWith('#') || isSafeRel) return true;
        if (FORM_ACTION_ATTRS.has(attrName)) {
            return (normalized.startsWith('https:') || normalized.startsWith('http:')) && isSameOriginUrl(str.trim());
        }
        return normalized.startsWith('https:')
            || normalized.startsWith('http:')
            || normalized.startsWith('mailto:')
            || normalized.startsWith('tel:')
            || /^data:image\/(?:png|jpeg|webp|gif);base64,/i.test(normalized);
    }

    function isAllowedInlineStyle(rawStyle) {
        const text = String(rawStyle ?? '').trim();
        if (text === '') return true;
        if (/[\u0000-\u001F\u007F\\]/.test(text) || BAD_CSS_VALUE_RE.test(text)) return false;
        for (const decl of text.split(';').map((d) => d.trim()).filter(Boolean)) {
            const colonIdx = decl.indexOf(':');
            const prop = colonIdx > 0 ? decl.slice(0, colonIdx).trim().toLowerCase() : '';
            if (!prop || (!prop.startsWith('--') && !SAFE_CSS_PROPS.has(prop))) return false;
        }
        return true;
    }

    function escapeFallbackHtmlEntities(raw) {
        return raw.replace(/[<>&"']/g, (ch) => (
            ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;', "'": '&#39;' })[ch] || ch
        ));
    }

    function isSafeSameOriginPath(rawValue) {
        const str = String(rawValue ?? '');
        if (/[\u0000-\u001F\u007F\\]/.test(str)) return false;
        const normalized = str.trim().toLowerCase();
        if (normalized.startsWith('/') && !normalized.startsWith('//') && !normalized.startsWith('/\\')) return true;
        return (normalized.startsWith('https:') || normalized.startsWith('http:')) && isSameOriginUrl(str.trim());
    }

    function isAllowedHtmxAttribute(lowerName, rawValue) {
        if (HTMX_URL_ATTRS.has(lowerName)) return isSafeSameOriginPath(rawValue);
        if (HTMX_JSON_ATTRS.has(lowerName)) return /^\s*\{[\s\S]*\}\s*$/.test(String(rawValue ?? ''));
        return SAFE_HTMX_ATTRS.has(lowerName);
    }

    function decodeHtmlAttrEntities(raw) {
        const entityRe = /&#(?:x([0-9a-f]+)|(\d+));|&(quot|apos|amp|lt|gt);/gi;
        return String(raw ?? '').replace(entityRe, function (m, hex, dec, named) {
            if (hex || dec) {
                const cp = Number.parseInt(hex || dec, hex ? 16 : 10);
                return cp > 0 && cp <= 0x10ffff ? String.fromCodePoint(cp) : m;
            }
            return ({ quot: '"', apos: "'", amp: '&', lt: '<', gt: '>' })[String(named).toLowerCase()] || m;
        });
    }

    function extractActiveSrcdocHead(str) {
        if (str.includes('<!--') && !/<!--[\s\S]*?-->/.test(str)) return null;
        const noComments = str.replaceAll(/<!--[\s\S]*?-->/g, '');
        const badTagRe = /<\s*\/?\s*(?:script|object|embed|applet|i?frame|base)\b/i;
        if (noComments.includes('<!--') || badTagRe.test(noComments)) return null;
        const noRcdata = noComments.replaceAll(/<\s*(title|style|textarea|xmp)\b[^>]*>[\s\S]*?<\s*\/\s*\1\s*>/gi, '');
        const headOpen = /<\s*head\b[^>]*>/i.exec(noRcdata);
        const bodyIdx = noRcdata.search(/<\s*body\b/i);
        if (!headOpen || (bodyIdx !== -1 && bodyIdx < headOpen.index)) return null;
        const afterHead = noRcdata.slice(headOpen.index + headOpen[0].length);
        const endRel = afterHead.search(/<\s*(?:\/\s*head|body)\b/i);
        return endRel === -1 ? afterHead : afterHead.slice(0, endRel);
    }

    function isSafeSandboxedSrcdoc(rawValue) {
        const str = String(rawValue ?? '');
        if (str === '' || str.includes('\u0000')) return false;
        const headHtml = extractActiveSrcdocHead(str);
        if (!headHtml) return false;
        const cspMatch = headHtml.match(/<meta\s+[^>]*http-equiv\s*=\s*["']Content-Security-Policy["'][^>]*>/i);
        if (!cspMatch) return false;
        const contentMatch = cspMatch[0].match(/\bcontent\s*=\s*(?:"([^"]*)"|'([^']*)')/i);
        const policy = decodeHtmlAttrEntities(contentMatch?.[1] ?? contentMatch?.[2] ?? '').toLowerCase();
        if (policy.includes('\u0000') || policy.includes('<') || policy.includes('>')) return false;
        const scriptDirectives = Array.from(policy.matchAll(/\bscript-src(?:-(?:elem|attr))?\s+([^;]+)/g));
        return /\bdefault-src\s+'none'/.test(policy)
            && scriptDirectives.every((m) => m[1].trim() === "'none'");
    }

    function readElAttr(el, lowerName) {
        if (typeof el.getAttribute === 'function') {
            const val = el.getAttribute(lowerName);
            if (val !== null && val !== undefined) return val;
        }
        const found = Array.from(el.attributes || []).find((a) => a.name.toLowerCase() === lowerName);
        return found ? found.value : null;
    }

    function isSafeHtmxSandboxedIframe(el) {
        const rawSandbox = readElAttr(el, 'sandbox');
        if (rawSandbox === null) return false;
        const tokens = String(rawSandbox).trim().toLowerCase().split(/\s+/).filter(Boolean);
        if (tokens.some((tok) => !SAFE_IFRAME_SANDBOX_TOKENS.has(tok))) return false;
        const rawSrc = readElAttr(el, 'src');
        const rawSrcdoc = readElAttr(el, 'srcdoc');
        const srcOk = rawSrc === null || isSafeSameOriginPath(rawSrc);
        const srcdocOk = rawSrcdoc === null || isSafeSandboxedSrcdoc(rawSrcdoc);
        return srcOk && srcdocOk && (rawSrc !== null || rawSrcdoc !== null);
    }

    function isClobberingIdentifier(lowerName, rawValue) {
        if (lowerName !== 'id' && lowerName !== 'name') return false;
        const normalized = String(rawValue ?? '').trim().toLowerCase();
        return normalized === '' || RESERVED_CLOBBER_NAMES.has(normalized);
    }

    function isAllowedBaseAttrName(lowerName, allowUiControls, allowSafeHtmx) {
        if (lowerName.startsWith('aria-')) return /^aria-[a-z0-9-]+$/.test(lowerName);
        if (lowerName.startsWith('data-') && !lowerName.startsWith('data-hx-')) {
            if (!allowUiControls || (!allowSafeHtmx && lowerName === 'data-auto-submit')) return false;
            return /^data-[a-z0-9_:-]+$/.test(lowerName);
        }
        return (allowUiControls ? UI_ALLOWED_ATTRS : CONTENT_ALLOWED_ATTRS).has(lowerName);
    }

    function isValidEnumeratedUiAttr(lowerName, rawValue) {
        const normalized = String(rawValue ?? '').trim().toLowerCase();
        if (lowerName === 'contenteditable') return SAFE_EDITABLE_VALUES.has(normalized);
        if (lowerName === 'spellcheck') return SAFE_SPELLCHECK_VALUES.has(normalized);
        return true;
    }

    function isAllowedAttribute(lowerName, rawValue, opts) {
        if (lowerName.startsWith('on')) return false;
        if (lowerName.startsWith('hx-') || lowerName.startsWith('data-hx-')) {
            return Boolean(opts.allowSafeHtmx && isAllowedHtmxAttribute(lowerName, rawValue));
        }
        if (lowerName === 'srcdoc') return Boolean(opts.allowSafeSrcdoc && isSafeSandboxedSrcdoc(rawValue));
        const baseOk = isAllowedBaseAttrName(lowerName, opts.allowUiControls, opts.allowSafeHtmx)
            && isValidEnumeratedUiAttr(lowerName, rawValue)
            && !isClobberingIdentifier(lowerName, rawValue)
            && (!URL_ATTRS.has(lowerName) || isSafeAttributeUrl(lowerName, rawValue));
        return baseOk && (lowerName !== 'style' || isAllowedInlineStyle(rawValue));
    }

    function sanitizeElementAttributes(el, opts) {
        for (const attr of Array.from(el.attributes)) {
            if (!isAllowedAttribute(attr.name.toLowerCase(), attr.value, opts)) {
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

    function sanitizeViaDomParser(raw, allowSafeHtmx = false, allowUiControls = false) {
        if (typeof globalThis.DOMParser === 'undefined') return escapeFallbackHtmlEntities(raw);
        const wrapper = TABLE_CONTEXT_WRAPPERS.find((entry) => entry.pattern.test(raw)) || null;
        const markup = wrapper ? `${wrapper.open}${raw}${wrapper.close}` : raw;
        const parser = new globalThis.DOMParser();
        let doc = null;
        isParsingInertDom = true;
        try {
            doc = parser.parseFromString(markup, 'text/html');
        } finally {
            isParsingInertDom = false;
        }
        const container = wrapper ? doc?.body?.querySelector(wrapper.sel) : doc?.body;
        if (!container) return '';
        const allowedTags = allowUiControls ? UI_ALLOWED_TAGS : CONTENT_ALLOWED_TAGS;
        for (const el of Array.from(container.querySelectorAll('*'))) {
            const tag = el.tagName ? el.tagName.toLowerCase() : '';
            if (tag === 'iframe' && allowSafeHtmx && isSafeHtmxSandboxedIframe(el)) {
                sanitizeElementAttributes(el, { allowUiControls: true, allowSafeHtmx, allowSafeSrcdoc: true });
            } else if (!allowedTags.has(tag)) {
                el.remove();
            } else {
                sanitizeElementAttributes(el, { allowUiControls, allowSafeHtmx, allowSafeSrcdoc: false });
            }
        }
        return container.innerHTML;
    }

    function runPurifySanitize(raw, allowUiControls) {
        return TRUSTED_DOMPURIFY.sanitize(raw, {
            ALLOWED_TAGS: Array.from(allowUiControls ? UI_ALLOWED_TAGS : CONTENT_ALLOWED_TAGS),
            ALLOWED_ATTR: Array.from(allowUiControls ? UI_ALLOWED_ATTRS : CONTENT_ALLOWED_ATTRS),
            ALLOW_ARIA_ATTR: true,
            ALLOW_DATA_ATTR: false,
            FORBID_TAGS: ['script', 'iframe', 'object', 'embed', 'base', 'meta', 'link'],
            FORBID_ATTR: [
                'formaction', 'hx-get', 'hx-post', 'hx-put', 'hx-delete', 'hx-patch',
                'hx-trigger', 'hx-on', 'hx-swap', 'hx-target', 'hx-vals', 'hx-headers',
            ],
        });
    }

    function sanitizeHTML(input) {
        const raw = String(input);
        if (isParsingInertDom) return raw;
        return TRUSTED_DOMPURIFY ? runPurifySanitize(raw, false) : sanitizeViaDomParser(raw, false, false);
    }

    function sanitizeDefaultHTML(input, _typeName, sinkName) {
        const raw = String(input);
        if (isParsingInertDom || (SRCDOC_SINKS.has(sinkName) && isSafeSandboxedSrcdoc(raw))) return raw;
        if (allowServerFragmentContext) return sanitizeViaDomParser(raw, true, true);
        const isHtmxEnvelope = raw.startsWith(HTMX_WRAPPER_OPEN) && raw.endsWith(HTMX_WRAPPER_CLOSE);
        const sinkAllowed = typeof sinkName !== 'string' || sinkName === '' || HTMX_PARSE_SINKS.has(sinkName);
        if (isHtmxEnvelope && sinkAllowed) {
            const inner = raw.slice(HTMX_WRAPPER_OPEN.length, -HTMX_WRAPPER_CLOSE.length);
            return `${HTMX_WRAPPER_OPEN}${sanitizeViaDomParser(inner, true, true)}${HTMX_WRAPPER_CLOSE}`;
        }
        return TRUSTED_DOMPURIFY ? runPurifySanitize(raw, true) : sanitizeViaDomParser(raw, false, true);
    }

    function createServerFragmentHTML(input) {
        const raw = String(input ?? '');
        const policy = defaultPolicyRef || globalThis.trustedTypes?.defaultPolicy;
        if (!policy || typeof policy.createHTML !== 'function') return sanitizeViaDomParser(raw, true, true);
        allowServerFragmentContext = true;
        try { return policy.createHTML(raw); } finally { allowServerFragmentContext = false; }
    }

    function parseTrustedScriptOrigins(targetSet) {
        const origins = targetSet || new Set();
        const doc = globalThis.document;
        const metas = typeof doc?.querySelectorAll === 'function'
            ? Array.from(doc.querySelectorAll('meta[name="ammonly-trusted-script-origins"]'))
            : [doc?.querySelector?.('meta[name="ammonly-trusted-script-origins"]')].filter(Boolean);
        for (const meta of metas) {
            for (const token of String(meta?.getAttribute?.('content') || '').split(/\s+/)) {
                const candidate = token.trim().toLowerCase();
                if (/^https:\/\/[a-z0-9.-]+(?::\d+)?$/.test(candidate)) origins.add(candidate);
            }
        }
        return origins;
    }

    const TRUSTED_SCRIPT_ORIGINS = parseTrustedScriptOrigins();

    function isTrustedHttpsScriptOrigin(origin) {
        const normalized = String(origin || '').toLowerCase();
        return TRUSTED_SCRIPT_ORIGINS.has(normalized)
            || parseTrustedScriptOrigins(TRUSTED_SCRIPT_ORIGINS).has(normalized);
    }

    function sanitizeScriptURL(input) {
        const urlStr = String(input);
        try {
            const parsed = new URL(urlStr, globalThis.location.origin);
            if (parsed.origin === globalThis.location.origin
                || (parsed.protocol === 'https:' && isTrustedHttpsScriptOrigin(parsed.origin))) {
                return parsed.href;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        throw new TypeError('[TrustedTypes] Cross-origin script URL blocked: ' + urlStr);
    }

    function blockDynamicScript() {
        throw new TypeError('[TrustedTypes] Dynamic script string execution is blocked by policy.');
    }

    try {
        defaultPolicyRef = globalThis.trustedTypes.defaultPolicy || globalThis.trustedTypes.createPolicy('default', {
            createHTML: sanitizeDefaultHTML, createScript: blockDynamicScript, createScriptURL: sanitizeScriptURL,
        });
    } catch (err) { console.warn('[TrustedTypes] Default policy initialization skipped:', err); }
    try {
        Object.defineProperty(globalThis, 'AmmonlyTrustedTypes', {
            value: Object.freeze({ createServerFragmentHTML }), writable: false, configurable: false,
        });
    } catch (err) { globalThis.AmmonlyDebug?.(err); }
    try {
        globalThis.trustedTypes.createPolicy('ammonly-policy', {
            createHTML: sanitizeHTML, createScript: blockDynamicScript, createScriptURL: sanitizeScriptURL,
        });
    } catch (err) { console.warn('[TrustedTypes] Ammonly policy initialization skipped:', err); }
})();
