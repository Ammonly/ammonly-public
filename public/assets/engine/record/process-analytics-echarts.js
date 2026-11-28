/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file process-analytics-echarts.js
 * @description Hydrates `[data-process-analytics-widget="1"]` cards using Apache ECharts (`globalThis.echarts`),
 *              lazy-loading `/assets/vendor/echarts/echarts.min.js` when needed and re-binding on HTMX swaps.
 */
(() => {
    let loadingPromise = null;

    function prefixPath(path) {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(path);
        }
        let base = String(document.body?.dataset?.basePath || "");
        while (base.endsWith("/")) base = base.slice(0, -1);
        return (!base || path.startsWith(base + "/")) ? path : base + path;
    }

    function ensureEchartsLoaded() {
        if (typeof globalThis.echarts?.init === "function") {
            return Promise.resolve(globalThis.echarts);
        }
        if (loadingPromise) {
            return loadingPromise;
        }
        loadingPromise = new Promise((resolve) => {
            if (!document.createElement || !document.head) {
                resolve(null);
                return;
            }
            const script = document.createElement("script");
            script.src = prefixPath("/assets/vendor/echarts/echarts.min.js");
            script.defer = true;
            script.addEventListener("load", () => resolve(globalThis.echarts || null));
            script.addEventListener("error", () => resolve(null));
            document.head.appendChild(script);
        });
        return loadingPromise;
    }

    function parseChartOption(widgetEl) {
        const raw = widgetEl?.dataset?.echartsOption || "";
        if (!raw) {
            return null;
        }
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === "object" ? parsed : null;
        } catch {
            return null;
        }
    }

    function mountWidgetSync(widgetEl, echartsLib) {
        if (!widgetEl || typeof echartsLib?.init !== "function") {
            return null;
        }
        const option = parseChartOption(widgetEl);
        const canvasEl = widgetEl.querySelector?.('[data-analytics-role="canvas"]');
        if (!option || !canvasEl) {
            return null;
        }
        if (canvasEl.style && !canvasEl.style.minHeight) {
            canvasEl.style.minHeight = "220px";
        }
        echartsLib.getInstanceByDom?.(canvasEl)?.dispose?.();
        const instance = echartsLib.init(canvasEl);
        instance?.setOption?.(option);
        widgetEl.dataset.echartsMounted = "1";
        return instance;
    }

    async function mountWidget(widgetEl) {
        const echartsLib = await ensureEchartsLoaded();
        return mountWidgetSync(widgetEl, echartsLib);
    }

    async function mountAll(scopeRoot = document) {
        const widgets = [...(scopeRoot?.querySelectorAll?.('[data-process-analytics-widget="1"]') || [])];
        if (widgets.length === 0) {
            return [];
        }
        const echartsLib = await ensureEchartsLoaded();
        if (!echartsLib) {
            return [];
        }
        return widgets.map((el) => mountWidgetSync(el, echartsLib)).filter(Boolean);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => { mountAll(document); });
    } else {
        mountAll(document);
    }
    document.addEventListener("htmx:afterSwap", (evt) => {
        mountAll(evt?.detail?.elt || document);
    });

    globalThis.AmmonlyProcessAnalyticsCharts = {
        mountWidget,
        mountAll,
        parseChartOption,
    };
})();
