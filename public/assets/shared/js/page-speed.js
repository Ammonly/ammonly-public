/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Page Load Speed & REST / HTMX Performance Measurement Module.
 *
 * Measures true end-to-end page load duration using Browser Navigation Timing API
 * and dynamically reports real-time latency for asynchronous HTMX operations.
 *
 * @package App\Public\Assets
 */
(function () {
    "use strict";

    let initialPageDuration = 0;
    let initialServerDuration = 0;
    let htmxRequestStartTime = 0;

    function applyNavigationTimingMetrics() {
        const navEntries = performance.getEntriesByType("navigation");
        if (navEntries.length > 0) {
            const entry = navEntries[0];
            if (entry.duration > 0) {
                initialPageDuration = Math.round(entry.duration);
            }
            if (entry.responseEnd > 0 && entry.requestStart > 0) {
                initialServerDuration = Math.round(entry.responseEnd - entry.requestStart);
            }
            return;
        }
        const timing = globalThis.performance?.timing;
        if (!timing) {
            return;
        }
        if (timing.loadEventEnd > 0 && timing.navigationStart > 0) {
            initialPageDuration = timing.loadEventEnd - timing.navigationStart;
        }
        if (timing.responseEnd > 0 && timing.requestStart > 0) {
            initialServerDuration = timing.responseEnd - timing.requestStart;
        }
    }

    /**
     * Resolves Navigation Timing API metrics for initial page load.
     *
     * @returns {void}
     */
    function measureInitialNavigation() {
        const el = document.getElementById("footer-load-time");
        if (!el) {
            return;
        }

        applyNavigationTimingMetrics();
        if (initialPageDuration <= 0) {
            initialPageDuration = Math.round(performance.now());
        }
        initialPageDuration = Math.max(1, initialPageDuration);
        renderLoadTime(el, initialPageDuration, "page", initialServerDuration);
    }

    /**
     * Formats and displays the measured timing inside the footer element.
     *
     * @param {HTMLElement} el Footer element.
     * @param {number} durationMs Time in milliseconds.
     * @param {string} source Source type ('page' or 'htmx').
     * @param {number} serverMs Optional server response time.
     * @returns {void}
     */
    function renderLoadTime(el, durationMs, source, serverMs) {
        const safeDuration = Math.max(1, Math.round(durationMs));

        if (source === "htmx") {
            el.textContent = "HTMX: " + safeDuration + " ms";
            el.title = "Last HTMX action: " + safeDuration + " ms | Page load: "
                + initialPageDuration + " ms";
            return;
        }

        el.textContent = safeDuration + " ms";
        if (serverMs > 0) {
            const safeServer = Math.max(1, Math.round(serverMs));
            const clientMs = Math.max(0, safeDuration - safeServer);
            el.title = "Total: " + safeDuration + " ms (Backend: " + safeServer + " ms, Frontend: "
                + clientMs + " ms)";
        } else {
            el.title = "Page load: " + safeDuration + " ms";
        }
    }

    if (document.readyState === "complete") {
        setTimeout(measureInitialNavigation, 50);
    } else {
        if (document.readyState === "interactive") {
            measureInitialNavigation();
        } else {
            document.addEventListener("DOMContentLoaded", function () {
                measureInitialNavigation();
            });
        }

        globalThis.addEventListener("load", function () {
            setTimeout(measureInitialNavigation, 50);
        });
    }

    document.addEventListener("htmx:beforeRequest", function () {
        htmxRequestStartTime = performance.now();
    });

    document.addEventListener("htmx:afterOnLoad", function () {
        const el = document.getElementById("footer-load-time");
        if (!el || htmxRequestStartTime <= 0) {
            return;
        }

        const duration = Math.max(1, Math.round(performance.now() - htmxRequestStartTime));
        htmxRequestStartTime = 0;
        renderLoadTime(el, duration, "htmx", 0);
    });
})();
