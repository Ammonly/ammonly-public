/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * Enterprise Safe URL Redirector.
 *
 * Protects against Open Redirect vulnerabilities and javascript: pseudo-protocol XSS
 * by enforcing strict same-origin and relative path validation.
 *
 * @package public/assets/shared/js
 */
(function () {
    "use strict";

    const DANGEROUS_PROTOCOLS = ["javascript:", "data:", "vbscript:", "blob:", "file:"];
    const CONTROL_OR_BACKSLASH_RE = /[\u0000-\u001F\u007F\\]/;
    const SAFE_RELATIVE_PATH_RE = /^\/(?![/\\])/;

    function isSafeRelativePath(candidate) {
        return typeof candidate === "string"
            && !CONTROL_OR_BACKSLASH_RE.test(candidate)
            && SAFE_RELATIVE_PATH_RE.test(candidate);
    }

    function hasBlockedUrlPrefix(trimmed) {
        const lower = trimmed.toLowerCase();
        if (DANGEROUS_PROTOCOLS.some((proto) => lower.startsWith(proto))) {
            return true;
        }
        return trimmed.startsWith("//") || trimmed.startsWith("/\\") || trimmed.startsWith("\\\\");
    }

    function resolveBaseOrigin() {
        if (globalThis.location?.origin && globalThis.location.origin !== "null") {
            return globalThis.location.origin;
        }
        if (globalThis.location?.href) {
            try {
                return new URL(globalThis.location.href).origin;
            } catch {
                return "";
            }
        }
        return "";
    }

    function resolveQueryBaseUrl(baseOrigin) {
        if (typeof globalThis.location?.href === "string" && globalThis.location.href !== "") {
            try {
                const current = new URL(globalThis.location.href);
                if (current.origin === baseOrigin && isSafeRelativePath(current.pathname)) {
                    return `${baseOrigin}${current.pathname}`;
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        if (isSafeRelativePath(globalThis.location?.pathname)) {
            return `${baseOrigin}${globalThis.location.pathname}`;
        }
        return baseOrigin;
    }

    function encodeSafeRelativeTarget(relUrl) {
        if (relUrl === "#") {
            return "#";
        }
        const rawRest = relUrl.slice(1).replace(/%(?![0-9A-Fa-f]{2})/g, "%25");
        try {
            return "/" + encodeURI(decodeURI(rawRest)).replace(/%25([0-9A-Fa-f]{2})/g, "%$1");
        } catch {
            return "/";
        }
    }

    /**
     * Sanitizes a candidate redirect URL ensuring it points strictly to the same origin or a valid relative path.
     *
     * @param {*} targetUrl Target URL candidate to sanitize.
     * @param {string} [defaultFallback='/'] Safe fallback path if candidate is invalid or untrusted.
     * @returns {string} Sanitized safe target URL string.
     */
    function sanitizeUrl(targetUrl, defaultFallback = "/") {
        const safeFallback = (defaultFallback === "#" || isSafeRelativePath(defaultFallback))
            ? encodeSafeRelativeTarget(defaultFallback)
            : "/";
        if (!targetUrl || typeof targetUrl !== "string" || CONTROL_OR_BACKSLASH_RE.test(targetUrl)) {
            return safeFallback;
        }

        const trimmed = targetUrl.trim();
        if (trimmed === "" || trimmed === "#" || hasBlockedUrlPrefix(trimmed)) {
            return safeFallback;
        }

        const baseOrigin = resolveBaseOrigin();
        if (!baseOrigin) {
            return safeFallback;
        }

        try {
            const baseUrl = trimmed.startsWith("?") ? resolveQueryBaseUrl(baseOrigin) : baseOrigin;
            const parsed = new URL(trimmed, baseUrl);
            const isSameOrigin = parsed.origin === baseOrigin;
            const isHttp = parsed.protocol === "http:" || parsed.protocol === "https:";

            if (isSameOrigin && isHttp && isSafeRelativePath(parsed.pathname)) {
                return encodeSafeRelativeTarget(`${parsed.pathname}${parsed.search}${parsed.hash}`);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        return safeFallback;
    }

    /**
     * Safely redirects the browser window to a validated target URL.
     *
     * @param {*} targetUrl Destination candidate.
     * @param {string} [defaultFallback='/'] Safe fallback path.
     */
    function safeRedirect(targetUrl, defaultFallback = "/") {
        const safe = sanitizeUrl(targetUrl, defaultFallback);
        globalThis.location.href = safe;
    }

    globalThis.AmmonlySafeRedirector = {
        sanitizeUrl: sanitizeUrl,
        safeRedirect: safeRedirect,
    };
})();
