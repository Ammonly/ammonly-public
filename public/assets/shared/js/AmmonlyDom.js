/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/AmmonlyDom.js
 * @description Three-sink DOM manipulation gateway (`ADR-0037`):
 *   1. `clear`, `setText`, `el`, `icon`, `setChildren`, `setButtonBusy`, `restoreButton`, `emptyState`
 *   2. `setRichHtml` & `setSanitizedHtml` (routed strictly through `AmmonlyHtmlSanitizer`)
 *   3. `swapServerFragment` & `replaceServerFragment` (server-rendered HTMX/Twig partials)
 */

(function (root) {
    const FULL_DOCUMENT_RE = /^\s*<!doctype\s+html\b|<html[\s>]/i;
    const VOID_HTML_TAGS = new Set(["br", "col", "hr", "img", "input", "wbr"]);
    const BOOL_DOM_PROPS = new Set(["checked", "disabled", "hidden", "multiple", "readOnly", "required", "selected"]);
    const MOCK_BOOL_ATTRS = ["disabled", "checked", "selected", "readonly", "required", "hidden"];
    const busySnapshots = new WeakMap();

    const escapeHtml = (val) => root.AmmonlyUtils?.escapeHtml
        ? root.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    const isNativeEl = (node) =>
        typeof root.HTMLElement === "function"
        && node instanceof root.HTMLElement
        && Function.prototype.toString.call(root.HTMLElement).includes("[native code]");
    const resolveDoc = (node) =>
        node?.ownerDocument || root.document || (typeof document !== "undefined" ? document : null);
    const toDataAttrName = (dk) => "data-" + dk.replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`);

    function stripExecutableScriptTags(rawHtml) {
        let out = rawHtml;
        const openNeedle = "<" + "script";
        const closeNeedle = "</" + "script";
        let lower = out.toLowerCase();
        let idx = lower.indexOf(openNeedle);
        while (idx !== -1) {
            const closeIdx = lower.indexOf(closeNeedle, idx + openNeedle.length);
            const cutEnd = closeIdx === -1
                ? out.indexOf(">", idx)
                : out.indexOf(">", closeIdx + closeNeedle.length);
            out = cutEnd === -1 ? out.slice(0, idx) : (out.slice(0, idx) + out.slice(cutEnd + 1));
            lower = out.toLowerCase();
            idx = lower.indexOf(openNeedle);
        }
        return out;
    }

    function createMockNode(tagName) {
        const attrs = new Map();
        return {
            tagName: String(tagName || "div").toUpperCase(),
            className: "", textContent: "", dataset: {}, style: {}, children: [], attributes: attrs,
            setAttribute(k, v) { attrs.set(String(k), String(v)); },
            getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
            appendChild(c) { this.children.push(c); return c; },
            addEventListener() {},
        };
    }

    function copyMapLikeEntries(cand, attrMap) {
        if (!cand || Array.isArray(cand) || typeof cand.entries !== "function") return false;
        for (const [k, v] of cand.entries()) attrMap.set(k, v);
        return true;
    }

    function copyRawMockAttributes(item, attrMap) {
        if (copyMapLikeEntries(item.attributes, attrMap) || copyMapLikeEntries(item.attrs, attrMap)) return;
        if (Array.isArray(item.attributes)) {
            item.attributes.forEach((a) => { if (a?.name) attrMap.set(a.name, a.value ?? ""); });
        } else if (item.attrs && typeof item.attrs === "object") {
            Object.entries(item.attrs).forEach(([k, v]) => attrMap.set(k, String(v)));
        }
    }

    function collectMockAttributes(item) {
        const attrMap = new Map();
        if (item.className) attrMap.set("class", item.className);
        if (item.id) attrMap.set("id", item.id);
        copyRawMockAttributes(item, attrMap);
        for (const [dk, dv] of Object.entries(item.dataset || {})) {
            const kebab = toDataAttrName(dk);
            if (!attrMap.has(kebab) && dv !== undefined && dv !== null) attrMap.set(kebab, String(dv));
        }
        for (const bp of MOCK_BOOL_ATTRS) {
            if (item[bp] === true && !attrMap.has(bp)) attrMap.set(bp, "");
        }
        return Array.from(attrMap.entries())
            .map(([k, v]) => (v === "" ? ` ${k}` : ` ${k}="${escapeHtml(v)}"`))
            .join("");
    }

    function resolveMockChildList(item) {
        if (Array.isArray(item.children) && item.children.length > 0) return item.children;
        if (Array.isArray(item.childNodes) && item.childNodes.length > 0) return item.childNodes;
        return null;
    }

    function serializeMockNode(item) {
        if (item === null || item === undefined || item === false) return "";
        if (typeof item === "string" || typeof item === "number") return escapeHtml(item);
        if (item.nodeType === 3) return escapeHtml(item.textContent ?? "");
        const tag = String(item.tagName || "span").toLowerCase();
        const attrStr = collectMockAttributes(item);
        if (VOID_HTML_TAGS.has(tag)) return `<${tag}${attrStr}>`;
        const childList = resolveMockChildList(item);
        const inner = childList ? childList.map(serializeMockNode).join("") : escapeHtml(item.textContent ?? "");
        return `<${tag}${attrStr}>${inner}</${tag}>`;
    }

    function clear(targetEl) {
        if (!targetEl) return;
        targetEl.replaceChildren?.();
        targetEl.textContent = "";
        if (!isNativeEl(targetEl) && typeof targetEl.innerHTML === "string" && targetEl.innerHTML !== "") {
            targetEl.innerHTML = "";
        }
        if (Array.isArray(targetEl.children)) targetEl.children.length = 0;
        if (Array.isArray(targetEl.childNodes)) targetEl.childNodes.length = 0;
    }
    const setText = (targetEl, text) => {
        if (targetEl) targetEl.textContent = text === null || text === undefined ? "" : String(text);
    };

    function applyDataset(node, datasetMap) {
        for (const [dk, dv] of Object.entries(datasetMap)) {
            if (dv === null || dv === undefined) continue;
            if (node.dataset) node.dataset[dk] = String(dv);
            node.setAttribute?.(toDataAttrName(dk), String(dv));
        }
    }

    const DIRECT_PROP_HANDLERS = {
        className(node, val) { node.className = String(val); node.setAttribute?.("class", String(val)); },
        class(node, val) { node.className = String(val); node.setAttribute?.("class", String(val)); },
        textContent(node, val) { node.textContent = String(val); },
        id(node, val) { node.id = String(val); node.setAttribute?.("id", String(val)); },
        colspan(node, val) { node.colSpan = Number(val); node.setAttribute?.("colspan", String(val)); },
        dataset(node, val) { if (typeof val === "object") applyDataset(node, val); },
        style(node, val) {
            if (typeof val === "object") { if (node.style) Object.assign(node.style, val); }
            else node.setAttribute?.("style", String(val));
        },
        value(node, val) {
            if ("value" in node) node.value = String(val);
            node.setAttribute?.("value", String(val));
        },
    };

    function applySingleProp(node, key, val) {
        if (val === null || val === undefined || val === false) return;
        if (DIRECT_PROP_HANDLERS[key]) {
            DIRECT_PROP_HANDLERS[key](node, val);
            return;
        }
        if (BOOL_DOM_PROPS.has(key)) {
            node[key] = true;
            node.setAttribute?.(key.toLowerCase(), "");
            return;
        }
        if (key.startsWith("on") && typeof val === "function") {
            node.addEventListener?.(key.slice(2).toLowerCase(), val);
            return;
        }
        node.setAttribute?.(key, val === true ? "" : String(val));
    }

    function createChildDomNode(doc, child) {
        if (child === null || child === undefined || child === false) return null;
        if (typeof child !== "string" && typeof child !== "number") return child;
        const str = String(child);
        if (typeof doc?.createTextNode === "function") return doc.createTextNode(str);
        if (typeof doc?.createElement === "function") {
            const s = doc.createElement("span");
            s.textContent = str;
            return s;
        }
        return { nodeType: 3, textContent: str };
    }

    function flattenChildren(input, acc = []) {
        if (Array.isArray(input)) {
            for (const item of input) flattenChildren(item, acc);
        } else if (input !== null && input !== undefined && input !== false) {
            acc.push(input);
        }
        return acc;
    }

    function el(tagName, props = {}, children = []) {
        const doc = resolveDoc(null);
        const node = typeof doc?.createElement === "function" ? doc.createElement(tagName) : createMockNode(tagName);
        const normProps = typeof props === "string" ? { className: props } : (props || {});
        for (const [key, val] of Object.entries(normProps)) applySingleProp(node, key, val);
        for (const child of flattenChildren(children)) {
            const domChild = createChildDomNode(doc, child);
            if (!domChild) continue;
            if (typeof node.appendChild === "function") node.appendChild(domChild);
            else if (typeof node.append === "function") node.append(domChild);
            else if (typeof child === "string" || typeof child === "number") node.textContent += String(child);
        }
        return node;
    }

    function icon(iconClass, extraProps = {}) {
        const safeCls = String(iconClass || "").replace(/[^a-zA-Z0-9 _-]/g, "").trim();
        return el("i", { "aria-hidden": "true", ...extraProps, className: safeCls });
    }

    function syncMockInnerHtml(targetEl, html) {
        if (!("innerHTML" in targetEl)) return;
        const saved = Array.isArray(targetEl.children) ? [...targetEl.children] : null;
        const prevText = targetEl.textContent;
        targetEl.innerHTML = html;
        if (saved && targetEl.children?.length === 0) {
            targetEl.children.push(...saved);
            if (targetEl.textContent === html) targetEl.textContent = prevText;
        }
    }

    function setChildren(targetEl, children) {
        if (!targetEl) return;
        const doc = resolveDoc(targetEl);
        const flat = flattenChildren(children);
        const domNodes = flat.map((c) => createChildDomNode(doc, c)).filter(Boolean);
        if (isNativeEl(targetEl)) { targetEl.replaceChildren(...domNodes); return; }
        if (typeof targetEl.replaceChildren === "function") targetEl.replaceChildren(...domNodes);
        else { clear(targetEl); domNodes.forEach((n) => targetEl.appendChild?.(n)); }
        syncMockInnerHtml(targetEl, flat.map(serializeMockNode).join(""));
    }

    function captureBusySnapshot(btn) {
        const cloned = typeof btn.cloneNode === "function" && btn.childNodes
            ? Array.from(btn.childNodes).map((n) => (typeof n.cloneNode === "function" ? n.cloneNode(true) : n))
            : null;
        return {
            nodes: cloned,
            mockHtml: !isNativeEl(btn) ? String(btn.innerHTML || "") : null,
            text: String(btn.textContent || ""),
            disabled: Boolean(btn.disabled),
        };
    }

    function setButtonBusy(btn, label = "", options = {}) {
        if (!btn) return;
        if (!busySnapshots.has(btn)) busySnapshots.set(btn, captureBusySnapshot(btn));
        if (options.disable !== false) btn.disabled = true;
        btn.setAttribute?.("aria-busy", "true");
        const spinCls = (options.spinnerClass || "spinner-border spinner-border-sm") + (label ? " me-1" : "");
        setChildren(btn, [
            el("span", { className: spinCls, role: "status", "aria-hidden": "true" }),
            label ? String(label) : null,
        ]);
    }

    function restoreButton(btn, fallbackContent = undefined) {
        if (!btn) return;
        const snap = busySnapshots.get(btn);
        busySnapshots.delete(btn);
        btn.disabled = snap ? snap.disabled : false;
        btn.removeAttribute?.("aria-busy");
        if (fallbackContent !== undefined) setChildren(btn, fallbackContent);
        else if (snap?.nodes && snap.nodes.length > 0) setChildren(btn, snap.nodes);
        else if (snap?.mockHtml) setSanitizedHtml(btn, snap.mockHtml);
        else if (snap) setText(btn, snap.text);
    }

    function buildEmptyStateInner(cfg, msg) {
        const inner = [];
        if (cfg.spinner) {
            inner.push(el("span", {
                className: cfg.spinnerClass || "spinner-border spinner-border-sm me-2",
                role: "status", "aria-hidden": "true",
            }));
        } else if (cfg.icon) {
            inner.push(icon(cfg.icon), msg && !cfg.title ? " " : null);
        }
        if (cfg.title) inner.push(el("div", { className: cfg.titleClass || "fw-semibold" }, [String(cfg.title)]));
        if (msg) inner.push(cfg.title ? el("div", { className: "small" }, [msg]) : msg);
        return inner;
    }

    function emptyState(targetEl, opts = {}) {
        const cfg = typeof opts === "string" ? { message: opts } : (opts || {});
        const inner = buildEmptyStateInner(cfg, String(cfg.message ?? cfg.text ?? ""));
        const cls = cfg.className || "text-center text-body-secondary py-4 small";
        let rootNode;
        if (cfg.colSpan) {
            const td = el("td", { colspan: String(cfg.colSpan), className: cls }, inner);
            rootNode = el("tr", cfg.rowClass || "", [td]);
        } else if (cfg.variant) {
            const alertCls = `alert alert-${cfg.variant} ${cfg.className || "mb-0 small"}`.trim();
            rootNode = el("div", { className: alertCls, role: "alert" }, inner);
        } else {
            rootNode = el("div", { className: cls }, inner);
        }
        if (targetEl) setChildren(targetEl, [rootNode]);
        return rootNode;
    }

    function setRichHtml(targetEl, rawRichHtml, options = {}) {
        if (!targetEl) return;
        if (typeof root.AmmonlyHtmlSanitizer?.setSanitizedHtml === "function") {
            root.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawRichHtml, { ...options, allowUiControls: false });
        } else setText(targetEl, rawRichHtml);
    }
    function setSanitizedHtml(targetEl, rawUiHtml, options = {}) {
        if (!targetEl) return;
        const allowUi = options.allowUiControls !== false;
        if (typeof root.AmmonlyHtmlSanitizer?.setSanitizedHtml === "function") {
            root.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawUiHtml, { ...options, allowUiControls: allowUi });
        } else setText(targetEl, rawUiHtml);
    }

    function unmountTarget(targetEl) {
        if (typeof root.AmmonlyLifecycle?.unmount === "function") root.AmmonlyLifecycle.unmount(targetEl);
        else if (typeof root.disposeBootstrapOverlays === "function") root.disposeBootstrapOverlays(targetEl);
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
        targetEl.dispatchEvent?.(ev);
        doc.body?.removeEventListener?.("htmx:afterSwap", onBody);
        doc.removeEventListener?.("htmx:afterSwap", onDoc);
        if (!reachedBody) doc.body?.dispatchEvent?.(ev);
        if (!reachedDoc) doc.dispatchEvent?.(ev);
    }

    function prepareTrustedServerFragment(serverFragmentHtml, options) {
        const html = typeof serverFragmentHtml === "string" ? serverFragmentHtml : "";
        if (FULL_DOCUMENT_RE.test(html)) {
            root.AmmonlyDebug?.("[AmmonlyDom] Rejected full HTML document in server fragment sink.");
            return null;
        }
        const safeFragment = options.allowScripts === true ? html : stripExecutableScriptTags(html);
        return typeof root.AmmonlyTrustedTypes?.createServerFragmentHTML === "function"
            ? root.AmmonlyTrustedTypes.createServerFragmentHTML(safeFragment)
            : safeFragment;
    }

    function activateSwappedScope(scopeEl, options) {
        if (!scopeEl) return;
        if (options.processHtmx !== false && typeof root.htmx?.process === "function") root.htmx.process(scopeEl);
        if (typeof root.AmmonlyLifecycle?.mount === "function") root.AmmonlyLifecycle.mount(scopeEl);
        if (options.dispatchAfterSwap !== false) dispatchAfterSwapLifecycle(scopeEl);
    }

    function swapServerFragment(targetEl, serverFragmentHtml, options = {}) {
        if (!targetEl) return false;
        const html = typeof serverFragmentHtml === "string" ? serverFragmentHtml : "";
        if (html.trim() === "") {
            unmountTarget(targetEl);
            clear(targetEl);
            return true;
        }
        const trustedFragment = prepareTrustedServerFragment(html, options);
        if (trustedFragment === null) return false;
        unmountTarget(targetEl);
        targetEl.innerHTML = trustedFragment;
        activateSwappedScope(targetEl, options);
        return true;
    }

    function replaceServerFragment(targetEl, serverFragmentHtml, options = {}) {
        if (!targetEl) return false;
        const trustedFragment = prepareTrustedServerFragment(serverFragmentHtml, options);
        if (trustedFragment === null) return false;
        const parent = targetEl.parentElement || targetEl.parentNode || null;
        unmountTarget(targetEl);
        const doc = resolveDoc(targetEl);
        if (isNativeEl(targetEl) && typeof targetEl.replaceWith === "function" && doc?.createElement) {
            const tpl = doc.createElement("template");
            tpl.innerHTML = trustedFragment;
            targetEl.replaceWith(...Array.from(tpl.content ? tpl.content.childNodes : tpl.childNodes));
        } else {
            targetEl.outerHTML = trustedFragment;
        }
        activateSwappedScope(parent || doc?.body || null, options);
        return true;
    }

    root.AmmonlyDom = Object.freeze({
        clear, setText, el, icon, setChildren, setButtonBusy, restoreButton, emptyState,
        setRichHtml, setSanitizedHtml, swapServerFragment, replaceServerFragment,
    });
})(globalThis);
