/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/AmmonlyDom.js
 * @description Three-sink DOM manipulation gateway (`ADR-0037`):
 *   1. `clear` / `setText` / `el` — pure DOM node construction (zero HTML parsing).
 *   2. `setRichHtml` — untrusted rich-text rendering via `AmmonlyHtmlSanitizer.setSanitizedHtml`.
 *   3. `swapServerFragment` — single sanctioned sink for server-rendered HTMX/Twig partials
 *      returned by `AmmonlyApiClient.fetchHtml()`, rejecting full-page `<!DOCTYPE html>` leaks,
 *      stripping `<script>` tags by default, disposing Bootstrap overlays, and activating
 *      `htmx.process(el)` + `AmmonlyLifecycle.mount(el)`.
 */

(function (root) {
    const FULL_DOCUMENT_RE = /^\s*<!doctype\s+html\b|<html[\s>]/i;

    function stripExecutableScriptTags(rawHtml) {
        let out = rawHtml;
        const openNeedle = "<" + "script";
        const closeNeedle = "</" + "script";
        let lower = out.toLowerCase();
        let idx = lower.indexOf(openNeedle);
        while (idx !== -1) {
            const closeIdx = lower.indexOf(closeNeedle, idx + openNeedle.length);
            if (closeIdx === -1) {
                const tagGt = out.indexOf(">", idx);
                out = tagGt === -1 ? out.slice(0, idx) : (out.slice(0, idx) + out.slice(tagGt + 1));
            } else {
                const endGt = out.indexOf(">", closeIdx + closeNeedle.length);
                out = endGt === -1 ? out.slice(0, idx) : (out.slice(0, idx) + out.slice(endGt + 1));
            }
            lower = out.toLowerCase();
            idx = lower.indexOf(openNeedle);
        }
        return out;
    }

    function resolveDoc(targetEl) {
        return targetEl?.ownerDocument || root.document || (typeof document !== "undefined" ? document : null);
    }

    /**
     * Clears all child nodes from a target element without invoking an HTML parser.
     *
     * @param {Element|null|undefined} targetEl
     */
    function clear(targetEl) {
        if (!targetEl) return;
        if (typeof targetEl.replaceChildren === "function") {
            targetEl.replaceChildren();
        }
        targetEl.textContent = "";
        if (typeof targetEl.innerHTML === "string" && targetEl.innerHTML !== "") {
            targetEl.innerHTML = "";
        }
        if (Array.isArray(targetEl.children) && targetEl.children.length > 0) {
            targetEl.children.length = 0;
        }
        if (Array.isArray(targetEl.childNodes) && targetEl.childNodes.length > 0) {
            targetEl.childNodes.length = 0;
        }
    }

    /**
     * Assigns plain text safely via `textContent`.
     *
     * @param {Element|null|undefined} targetEl
     * @param {unknown} text
     */
    function setText(targetEl, text) {
        if (!targetEl) return;
        targetEl.textContent = text === null || text === undefined ? "" : String(text);
    }

    function applyDataset(node, datasetMap) {
        if (!node.dataset) return;
        for (const [dk, dv] of Object.entries(datasetMap)) {
            if (dv !== null && dv !== undefined) node.dataset[dk] = String(dv);
        }
    }

    function applySingleProp(node, key, val) {
        if (val === null || val === undefined || val === false) return;
        if (key === "className") node.className = String(val);
        else if (key === "textContent") node.textContent = String(val);
        else if (key === "dataset" && typeof val === "object") applyDataset(node, val);
        else if (key.startsWith("on") && typeof val === "function") {
            node.addEventListener(key.slice(2).toLowerCase(), val);
        } else {
            node.setAttribute(key, val === true ? "" : String(val));
        }
    }

    function appendChildItem(doc, node, child) {
        if (child === null || child === undefined || child === false) return;
        if (typeof child !== "string" && typeof child !== "number") {
            node.appendChild(child);
            return;
        }
        if (typeof doc.createTextNode === "function") {
            node.appendChild(doc.createTextNode(String(child)));
            return;
        }
        const span = doc.createElement("span");
        span.textContent = String(child);
        node.appendChild(span);
    }

    /**
     * Creates a DOM element with attributes, dataset entries, event listeners, and child nodes/strings.
     *
     * @param {string} tagName
     * @param {Record<string, any>} [props={}]
     * @param {Array<Node|string|number|null|undefined|false>} [children=[]]
     * @returns {HTMLElement}
     */
    function el(tagName, props = {}, children = []) {
        const doc = resolveDoc(null);
        const node = doc.createElement(tagName);
        for (const [key, val] of Object.entries(props || {})) {
            applySingleProp(node, key, val);
        }
        const list = Array.isArray(children) ? children : [children];
        for (const child of list) {
            appendChildItem(doc, node, child);
        }
        return node;
    }

    /**
     * Sink 2: Renders untrusted rich-text HTML using the state-machine allowlist sanitizer.
     *
     * @param {Element|null|undefined} targetEl
     * @param {string} rawRichHtml
     * @param {{blockRemoteMedia?: boolean}} [options={}]
     */
    function setRichHtml(targetEl, rawRichHtml, options = {}) {
        if (!targetEl) return;
        if (typeof root.AmmonlyHtmlSanitizer?.setSanitizedHtml === "function") {
            root.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawRichHtml, options);
            return;
        }
        setText(targetEl, rawRichHtml);
    }

    function dispatchAfterSwapLifecycle(targetEl) {
        const doc = resolveDoc(targetEl);
        if (!doc || typeof root.CustomEvent !== "function") return;
        let reachedBody = false;
        let reachedDoc = false;
        const onBody = () => { reachedBody = true; };
        const onDoc = () => { reachedDoc = true; };
        doc.body?.addEventListener?.("htmx:afterSwap", onBody);
        doc.addEventListener?.("htmx:afterSwap", onDoc);
        const ev = new root.CustomEvent("htmx:afterSwap", {
            bubbles: true, detail: { elt: targetEl, target: targetEl },
        });
        if (typeof targetEl.dispatchEvent === "function") targetEl.dispatchEvent(ev);
        doc.body?.removeEventListener?.("htmx:afterSwap", onBody);
        doc.removeEventListener?.("htmx:afterSwap", onDoc);
        if (!reachedBody) doc.body?.dispatchEvent?.(ev);
        if (!reachedDoc) doc.dispatchEvent?.(ev);
    }

    /**
     * Sink 3: Swaps a trusted server-rendered Twig/HTMX HTML fragment into `targetEl`.
     * Rejects full HTML documents (`<!DOCTYPE html>`), strips `<script>` tags unless
     * `options.allowScripts === true`, disposes existing overlays/listeners, and runs
     * `htmx.process(targetEl)` + `AmmonlyLifecycle.mount(targetEl)` + `htmx:afterSwap`.
     *
     * @param {Element|null|undefined} targetEl
     * @param {string} serverFragmentHtml
     * @param {{allowScripts?: boolean, processHtmx?: boolean, dispatchAfterSwap?: boolean}} [options={}]
     * @returns {boolean} True when the fragment was swapped; false if rejected.
     */
    function swapServerFragment(targetEl, serverFragmentHtml, options = {}) {
        if (!targetEl) return false;
        const html = typeof serverFragmentHtml === "string" ? serverFragmentHtml : "";
        if (html.trim() === "") {
            if (typeof root.AmmonlyLifecycle?.unmount === "function") {
                root.AmmonlyLifecycle.unmount(targetEl);
            } else if (typeof root.disposeBootstrapOverlays === "function") {
                root.disposeBootstrapOverlays(targetEl);
            }
            clear(targetEl);
            return true;
        }
        if (FULL_DOCUMENT_RE.test(html)) {
            root.AmmonlyDebug?.("[AmmonlyDom] Rejected full HTML document in swapServerFragment.");
            return false;
        }
        if (typeof root.AmmonlyLifecycle?.unmount === "function") {
            root.AmmonlyLifecycle.unmount(targetEl);
        } else if (typeof root.disposeBootstrapOverlays === "function") {
            root.disposeBootstrapOverlays(targetEl);
        }
        const safeFragment = options.allowScripts === true ? html : stripExecutableScriptTags(html);
        const trustedFragment = typeof root.AmmonlyTrustedTypes?.createServerFragmentHTML === "function"
            ? root.AmmonlyTrustedTypes.createServerFragmentHTML(safeFragment)
            : safeFragment;
        targetEl.innerHTML = trustedFragment;
        if (options.processHtmx !== false && typeof root.htmx?.process === "function") {
            root.htmx.process(targetEl);
        }
        if (typeof root.AmmonlyLifecycle?.mount === "function") {
            root.AmmonlyLifecycle.mount(targetEl);
        }
        if (options.dispatchAfterSwap !== false) {
            dispatchAfterSwapLifecycle(targetEl);
        }
        return true;
    }

    root.AmmonlyDom = Object.freeze({
        clear,
        setText,
        el,
        setRichHtml,
        swapServerFragment,
    });
})(globalThis);
