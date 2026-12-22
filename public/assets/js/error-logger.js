/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file Client-Side Central Error, Resource & CSP Telemetry Collector.
 * @description Listens for window errors, unhandled rejections, resource loading failures,
 *              and Content Security Policy (CSP) violations, dispatching reports to backend.
 */

(function () {
    const recentErrors = new Set();
    const THROTTLE_MS = 5000;

    /**
     * Strips query string and fragment so one-time tokens from e-mail links never leave the browser in a report.
     *
     * @param {string} url Absolute or relative URL.
     * @returns {string} URL without `?…` and `#…`.
     */
    function withoutQuery(url) {
        return String(url || "").split(/[?#]/, 1)[0];
    }

    /** @returns {string} Current page URL without query string and fragment. */
    function currentPageUrl() {
        return withoutQuery(globalThis.location.href);
    }

    /**
     * Determines whether client debug telemetry is enabled based on DOM metadata.
     *
     * @returns {boolean} True if debug mode is active.
     */
    function isDebugEnabled() {
        const body = document.body;
        if (!body) {
            return false;
        }
        const isDebug = body.dataset.appDebug === "1";
        const isDev = body.dataset.appEnv === "dev";
        return isDebug || isDev;
    }

    /**
     * Renders a Bootstrap Toast inside #js-debug-container for DEV mode.
     * @param {string} type Error type (e.g. 'JS_ERROR', 'CSP_VIOLATION')
     * @param {string} message Error message
     * @param {string} url File URL
     * @param {number|string} line Line number
     * @param {string} stack Stack trace
     */
    function showDebugToast(type, message, url, line, stack) {
        if (!isDebugEnabled()) {
            return;
        }

        const container = document.getElementById("js-debug-container");
        if (!container) {
            return;
        }

        const isCsp = type === "CSP_VIOLATION";
        const title = isCsp ? "CSP Violation" : "JavaScript Error";
        const headerBg = isCsp ? "bg-warning text-dark" : "bg-danger text-white";
        const icon = isCsp ? "bi-shield-exclamation" : "bi-bug-fill";

        const randomArray = new Uint32Array(1);
        globalThis.crypto.getRandomValues(randomArray);
        const randomId = randomArray[0] % 10000;
        const toastId = `toast-debug-${Date.now()}-${randomId}`;
        const shortUrl = url ? url.split("/").pop() : "Unknown";

        const toast = document.createElement("div");
        toast.id = toastId;
        toast.className = "toast show";
        toast.setAttribute("role", "alert");
        toast.setAttribute("aria-live", "assertive");
        toast.setAttribute("aria-atomic", "true");
        toast.setAttribute("data-bs-autohide", "false");

        const header = document.createElement("div");
        header.className = `toast-header ${headerBg}`;

        const iconEl = document.createElement("i");
        iconEl.className = `bi ${icon} me-2`;

        const titleEl = document.createElement("strong");
        titleEl.className = "me-auto";
        titleEl.textContent = title;

        const metaEl = document.createElement("small");
        metaEl.textContent = `${shortUrl}:${line || 0}`;

        const closeBtn = document.createElement("button");
        closeBtn.type = "button";
        closeBtn.className = "btn-close btn-close-white ms-2";
        closeBtn.setAttribute("data-bs-dismiss", "toast");
        closeBtn.setAttribute("aria-label", "Close");

        header.append(iconEl, titleEl, metaEl, closeBtn);

        const body = document.createElement("div");
        body.className = "toast-body bg-body text-body font-monospace small";
        body.style.maxHeight = "250px";
        body.style.overflowY = "auto";

        const msgRow = document.createElement("div");
        const msgStrong = document.createElement("strong");
        msgStrong.textContent = "Message: ";
        msgRow.append(msgStrong, document.createTextNode(message));

        const urlRow = document.createElement("div");
        const urlStrong = document.createElement("strong");
        urlStrong.textContent = "URL: ";
        urlRow.append(urlStrong, document.createTextNode(url));

        body.append(msgRow, urlRow);

        if (stack) {
            const hr = document.createElement("hr");
            hr.className = "my-2";
            const stackLabel = document.createElement("strong");
            stackLabel.textContent = "Stack:";
            const pre = document.createElement("pre");
            pre.className = "m-0 p-1 bg-body-tertiary border rounded";
            pre.style.fontSize = "0.75rem";
            pre.textContent = stack;
            body.append(hr, stackLabel, pre);
        }

        toast.append(header, body);
        container.appendChild(toast);
    }

    function logSilentDebugError(err) {
        if (isDebugEnabled() && globalThis.console?.debug) {
            globalThis.console.debug("Error logger auxiliary failure:", err);
        }
    }

    document.addEventListener("click", function (event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const dismissBtn = target.closest('[data-bs-dismiss="toast"]');
        if (dismissBtn) {
            const toast = dismissBtn.closest(".toast");
            if (toast) {
                toast.remove();
            }
            return;
        }

        const copyBtn = /** @type {HTMLElement|null} */ (target.closest('[data-action="copy-report"]'));
        if (copyBtn) {
            const parent = copyBtn.closest(".alert, .card-body, .card, body") || copyBtn.parentElement;
            const reportEl = /** @type {HTMLTextAreaElement|HTMLInputElement|null} */ (
                parent ? parent.querySelector(".raw-error-report, #raw-error-report, textarea") : null
            );
            if (reportEl && reportEl.value && navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(reportEl.value).then(() => {
                    const orig = copyBtn.innerText;
                    copyBtn.innerText = "✅ Copied!";
                    setTimeout(() => {
                        copyBtn.innerText = orig;
                    }, 3000);
                }).catch(logSilentDebugError);
            }
        }
    });

    /**
     * Dispatches telemetry payload via sendBeacon, fetch, or XHR fallback.
     *
     * @param {string} endpoint Target API endpoint URL.
     * @param {Object} payload  Error or CSP report payload.
     */
    function sendPayload(endpoint, payload) {
        const dataStr = JSON.stringify(payload);
        const dedupeKey = `${endpoint}::${payload.message || payload.blockedURI || payload.url}`;

        if (recentErrors.has(dedupeKey)) {
            return;
        }
        recentErrors.add(dedupeKey);
        setTimeout(() => recentErrors.delete(dedupeKey), THROTTLE_MS);

        try {
            if (typeof navigator !== "undefined" && typeof navigator.sendBeacon === "function") {
                const blob = new Blob([dataStr], { type: "application/json" });
                if (navigator.sendBeacon(endpoint, blob)) {
                    return;
                }
            }

            // The logger may boot before the shared API client; telemetry is then silently skipped.
            const rawTransport = globalThis.AmmonlyApiClient?.raw;
            if (typeof rawTransport === "function") {
                Promise.resolve(rawTransport.call(globalThis.AmmonlyApiClient, endpoint, {
                    method: "POST",
                    body: payload,
                    keepalive: true
                })).catch(logSilentDebugError);
            }
        } catch (err) {
            // Log fallback error to debug console if available
            if (isDebugEnabled() && globalThis.console?.debug) {
                globalThis.console.debug("Telemetry dispatch error:", err);
            }
        }
    }

    // 1. Standard JavaScript Runtime Errors & Resource Load Failures (Capture phase)
    globalThis.addEventListener("error", function (event) {
        const target = event.target instanceof Element ? event.target : null;

        if (target && target.tagName) {
            const tagName = String(target.tagName).toLowerCase();
            let sourceUrl = "Unknown Resource";
            if (target instanceof HTMLImageElement || target instanceof HTMLScriptElement) {
                sourceUrl = withoutQuery(target.src);
            } else if (target instanceof HTMLLinkElement) {
                sourceUrl = withoutQuery(target.href);
            }
            const stackMsg = `Failed Element: <${tagName} src="${sourceUrl}">`;
            sendPayload("/api/v1/logs/js-error", {
                message: `Resource Load Failure: <${tagName}> failed to load [${sourceUrl}]`,
                url: currentPageUrl(),
                line: 0,
                column: 0,
                stack: stackMsg
            });
            showDebugToast(
                "JS_ERROR",
                `Resource failed to load: ${sourceUrl}`,
                currentPageUrl(),
                0,
                stackMsg
            );
            return;
        }

        const msg = event.message || "JavaScript Error";
        const url = withoutQuery(event.filename) || currentPageUrl();
        const line = event.lineno || 0;
        const stack = event.error?.stack ?? "";

        sendPayload("/api/v1/logs/js-error", {
            message: msg,
            url: url,
            line: line,
            column: event.colno || 0,
            stack: stack
        });
        showDebugToast("JS_ERROR", msg, url, line, stack);
    }, true);

    // 2. Unhandled Promise Rejections
    globalThis.addEventListener("unhandledrejection", function (event) {
        const reason = event.reason;
        const msg = reason?.message ?? "Unhandled Promise Rejection";
        const url = currentPageUrl();
        const stack = reason?.stack ?? String(reason);

        sendPayload("/api/v1/logs/js-error", {
            message: msg,
            url: url,
            line: 0,
            column: 0,
            stack: stack
        });
        showDebugToast("JS_ERROR", msg, url, 0, stack);
    });

    // 3. Content Security Policy (CSP) Violations
    document.addEventListener("securitypolicyviolation", function (event) {
        const payload = {
            "document-uri": withoutQuery(event.documentURI) || currentPageUrl(),
            "blocked-uri": withoutQuery(event.blockedURI) || "eval/inline",
            "violated-directive": event.violatedDirective || "unknown-directive",
            "effective-directive": event.effectiveDirective || "",
            "original-policy": event.originalPolicy || "",
            "source-file": withoutQuery(event.sourceFile),
            "line-number": event.lineNumber || 0,
            "column-number": event.columnNumber || 0,
            "status-code": event.statusCode || 200
        };

        if (isDebugEnabled()) {
            globalThis.console.warn(
                `[CSP VIOLATION] Blocked: "${payload["blocked-uri"]}" by directive: "${payload["violated-directive"]}"`
            );
            showDebugToast(
                "CSP_VIOLATION", 
                `Blocked: ${payload["blocked-uri"]} by directive: ${payload["violated-directive"]}`, 
                payload["document-uri"], 
                payload["line-number"], 
                `Original Policy: ${payload["original-policy"]}`
            );
        }

        sendPayload("/api/v1/logs/csp-violation", payload);
    });
})();