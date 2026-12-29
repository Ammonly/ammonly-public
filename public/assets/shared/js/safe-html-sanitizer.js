/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/safe-html-sanitizer.js
 * @description State-machine allowlist HTML tokenizer, DOM node builder, and print/plain-text sanitizer.
 */

(function (root) {
    const CONTENT_TAGS = [
        "a", "abbr", "b", "bdi", "bdo", "blockquote", "br", "caption", "code", "col", "colgroup",
        "dd", "del", "details", "dfn", "div", "dl", "dt", "em", "figcaption", "figure",
        "h1", "h2", "h3", "h4", "h5", "h6", "hr", "i", "img", "ins", "kbd", "li", "mark",
        "ol", "p", "pre", "q", "s", "samp", "small", "span", "strong", "sub", "summary", "sup",
        "table", "tbody", "td", "tfoot", "th", "thead", "time", "tr", "u", "ul", "var", "wbr",
    ];
    const UI_EXTRA_TAGS = [
        "article", "aside", "button", "circle", "datalist", "fieldset", "footer", "form", "g",
        "header", "input", "label", "legend", "line", "main", "meter", "nav", "optgroup", "option",
        "output", "path", "polygon", "polyline", "progress", "rect", "section", "select", "svg", "textarea",
    ];
    const CONTENT_TAG_SET = new Set(CONTENT_TAGS);
    const UI_TAG_SET = new Set([...CONTENT_TAGS, ...UI_EXTRA_TAGS]);
    const SVG_TAGS = new Set(["circle", "g", "line", "path", "polygon", "polyline", "rect", "svg"]);
    const SVG_NS = "http://www.w3.org/2000/svg";
    const VOID_TAGS = new Set(["br", "col", "hr", "img", "input", "wbr"]);
    const DROP_SUBTREE_TAGS = new Set([
        "applet", "embed", "head", "iframe", "math", "noscript", "object", "script", "style", "template", "title",
    ]);
    const GLOBAL_SAFE_ATTRS = new Set([
        "align", "alt", "aria-label", "border", "cellpadding", "cellspacing", "class", "colspan", "datetime",
        "dir", "height", "lang", "open", "rel", "role", "rowspan", "scope", "style", "target", "title",
        "valign", "width",
    ]);
    const UI_SAFE_ATTRS = new Set([
        ...GLOBAL_SAFE_ATTRS, "accept", "action", "autocomplete", "checked", "cols", "contenteditable",
        "cx", "cy", "d", "disabled", "enctype", "fill", "for", "hidden", "id", "inputmode", "list",
        "max", "maxlength", "method", "min", "minlength", "multiple", "name", "novalidate", "pattern",
        "placeholder", "points", "r", "readonly", "required", "rows", "rx", "ry", "selected",
        "shape-rendering", "size", "spellcheck", "step", "stroke", "stroke-linecap", "stroke-linejoin",
        "stroke-width", "tabindex", "type", "value", "viewbox", "wrap", "x", "x1", "x2", "xmlns", "y", "y1", "y2",
    ]);
    const BOOLEAN_PROPS = new Map([
        ["checked", "checked"], ["disabled", "disabled"], ["hidden", "hidden"], ["multiple", "multiple"],
        ["novalidate", "noValidate"], ["open", "open"], ["readonly", "readOnly"],
        ["required", "required"], ["selected", "selected"],
    ]);
    const CLOBBER_IDS = new Set([
        "__proto__", "action", "ammonlyapiclients", "ammonlydom", "ammonlysafedirector", "ammonlytrustedtypes",
        "ammonlyutils", "attributes", "constructor", "createpolicy", "defaultpolicy", "document", "domparser",
        "dompurify", "elements", "fetch", "forms", "globalthis", "htmx", "innerhtml", "length", "location",
        "method", "nodetype", "origin", "outerhtml", "parentnode", "prototype", "remove", "reset", "self",
        "submit", "tagname", "target", "top", "trustedtypes", "window",
    ]);
    const PRE_SAFE_ATTRS = new Set(["data-code-lang", "data-code-title", "data-code-prompt"]);
    const SAFE_RASTER_DATA_RE = /^data:image\/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=\s]+$/i;
    const SAFE_HTTP_OR_MAIL_RE = /^(?:https?:\/\/|mailto:|tel:)[^\s"'<>]+$/i;
    const SAFE_CID_RE = /^cid:[^\s"'<>]+$/i;
    const BLOCKED_REMOTE_TOKEN = "__BLOCKED_REMOTE_MEDIA__";

    const escapeHtml = (val) => root.AmmonlyUtils?.escapeHtml
        ? root.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));
    const decodeEntities = (str) => String(str ?? "")
        .replaceAll("&nbsp;", " ").replaceAll("&mdash;", "—").replaceAll("&ndash;", "–")
        .replaceAll("&laquo;", "«").replaceAll("&raquo;", "»").replaceAll("&rarr;", "→")
        .replaceAll("&bull;", "•").replaceAll("&hellip;", "…")
        .replaceAll("&lt;", "<").replaceAll("&gt;", ">")
        .replaceAll("&quot;", '"').replaceAll("&#039;", "'").replaceAll("&#39;", "'").replaceAll("&amp;", "&");

    function sanitizeCssStyle(rawStyle) {
        const clean = String(rawStyle ?? "").replace(/[\u0000-\u001F\u007F]/g, "").trim();
        const unsafe = !clean || /\/\*|\*\/|\\|@import|image-set\s*\(|src\s*\(/i.test(clean)
            || /(?:expression\s*\(|-moz-binding|behavior\s*:|javascript:|vbscript:)/i.test(clean);
        return unsafe ? "" : clean.replace(
            /url\s*\(\s*(['"]?)\s*(?:https?:|\/\/|data:|javascript:|vbscript:)[^)]*\)/gi,
            'url("about:blank")'
        );
    }

    function isDangerousScheme(lowerVal, trimmedVal, attrName) {
        if (lowerVal.startsWith("javascript:") || lowerVal.startsWith("vbscript:") || lowerVal.startsWith("file:")) {
            return true;
        }
        if (lowerVal.startsWith("data:")) return !(attrName === "src" && SAFE_RASTER_DATA_RE.test(trimmedVal));
        return trimmedVal.includes("\\") || trimmedVal.startsWith("/\\");
    }

    function isAllowedUrlTarget(attrName, trimmed) {
        if (attrName === "action") {
            return (trimmed.startsWith("/") && !trimmed.startsWith("/\\")) || trimmed.startsWith("#");
        }
        const isAbs = (attrName === "src" && (SAFE_CID_RE.test(trimmed) || SAFE_RASTER_DATA_RE.test(trimmed)))
            || SAFE_HTTP_OR_MAIL_RE.test(trimmed);
        return isAbs || !trimmed.includes(":") || trimmed.startsWith("/") || trimmed.startsWith("#");
    }

    function sanitizeUrlValue(attrName, rawVal, blockRemoteMedia) {
        const trimmed = String(rawVal ?? "").replace(/[\u0000-\u0020\u007F]+/g, "");
        const lower = trimmed.toLowerCase();
        if (!trimmed || trimmed.includes("\\") || isDangerousScheme(lower, trimmed, attrName)) return null;
        const isRemote = lower.startsWith("http://") || lower.startsWith("https://") || trimmed.startsWith("//");
        if (blockRemoteMedia && attrName === "src" && isRemote) return BLOCKED_REMOTE_TOKEN;
        if (trimmed.startsWith("//")) return null;
        return isAllowedUrlTarget(attrName, trimmed) ? trimmed : null;
    }

    function readQuotedOrBareValue(chunk, startIdx) {
        const quote = chunk[startIdx];
        if (quote === '"' || quote === "'") {
            const endQuote = chunk.indexOf(quote, startIdx + 1);
            return endQuote === -1
                ? { value: chunk.slice(startIdx + 1), next: chunk.length }
                : { value: chunk.slice(startIdx + 1, endQuote), next: endQuote + 1 };
        }
        let cur = startIdx;
        while (cur < chunk.length && !/\s/.test(chunk[cur])) cur++;
        return { value: chunk.slice(startIdx, cur), next: cur };
    }

    function skipCharsWhile(str, startIdx, pattern) {
        let idx = startIdx;
        while (idx < str.length && pattern.test(str[idx])) idx++;
        return idx;
    }

    function readNextAttributePair(attrChunk, startIdx) {
        const nameStart = skipCharsWhile(attrChunk, startIdx, /[\s/]/);
        if (nameStart >= attrChunk.length) return null;
        const nameEnd = skipCharsWhile(attrChunk, nameStart, /[^\s=/]/);
        const name = attrChunk.slice(nameStart, nameEnd).toLowerCase();
        const afterName = skipCharsWhile(attrChunk, nameEnd, /\s/);
        if (attrChunk[afterName] !== "=") return { name, value: "", next: afterName };
        const parsed = readQuotedOrBareValue(attrChunk, skipCharsWhile(attrChunk, afterName + 1, /\s/));
        return { name, value: decodeEntities(parsed.value), next: parsed.next };
    }

    function parseAttributes(attrChunk) {
        const pairs = [];
        let pos = 0;
        while (pos < attrChunk.length) {
            const step = readNextAttributePair(attrChunk, pos);
            if (!step) break;
            if (step.name) pairs.push([step.name, step.value]);
            pos = step.next > pos ? step.next : pos + 1;
        }
        return pairs;
    }

    const isBlockedAttrName = (name) =>
        name.startsWith("on") || name.startsWith("hx-") || name.startsWith("data-hx-")
        || name === "data-auto-submit" || name === "formaction" || name === "srcdoc" || name === "srcset";

    function resolveSafeUrlAttrEntry(canonicalTag, name, val, blockRemoteMedia) {
        const isUrlTarget = (name === "href" && canonicalTag === "a")
            || (name === "src" && canonicalTag === "img")
            || (name === "action" && canonicalTag === "form");
        if (!isUrlTarget) return undefined;
        const safeUrl = sanitizeUrlValue(name, val, blockRemoteMedia);
        if (safeUrl === BLOCKED_REMOTE_TOKEN) return ["data-blocked-remote-src", "1"];
        return safeUrl !== null ? [name, safeUrl] : null;
    }

    function isAllowedAttrForMode(canonicalTag, name, val, allowUi) {
        if ((name === "id" || name === "name") && CLOBBER_IDS.has(String(val ?? "").trim().toLowerCase())) return false;
        if (name === "contenteditable") {
            return allowUi && ["", "true", "false", "plaintext-only"].includes(String(val ?? "").trim().toLowerCase());
        }
        if (name.startsWith("aria-")) return /^aria-[a-z0-9-]+$/.test(name);
        if (allowUi && name.startsWith("data-")) return /^data-[a-z0-9_:-]+$/.test(name);
        return (canonicalTag === "pre" && PRE_SAFE_ATTRS.has(name))
            || (allowUi ? UI_SAFE_ATTRS : GLOBAL_SAFE_ATTRS).has(name);
    }

    function resolveAllowedAttrEntry(canonicalTag, name, val, opts) {
        if (isBlockedAttrName(name)) return null;
        const urlEntry = resolveSafeUrlAttrEntry(canonicalTag, name, val, opts.blockRemoteMedia);
        if (urlEntry !== undefined) return urlEntry;
        if (name === "style") {
            const safeCss = sanitizeCssStyle(val);
            return safeCss ? ["style", safeCss] : null;
        }
        if (!isAllowedAttrForMode(canonicalTag, name, val, opts.allowUiControls)) return null;
        const outName = name === "viewbox" ? "viewBox" : name;
        return [outName, val];
    }

    function filterSafeAttributes(canonicalTag, rawPairs, opts) {
        const cleanAttrs = [];
        for (const [name, val] of rawPairs) {
            const entry = resolveAllowedAttrEntry(canonicalTag, name, val, opts);
            if (entry) cleanAttrs.push(entry);
        }
        return cleanAttrs;
    }

    function findTagEndIndex(html, startIdx) {
        let quote = "";
        for (let i = startIdx; i < html.length; i++) {
            const ch = html[i];
            if (quote) {
                if (ch === quote) quote = "";
            } else if (ch === '"' || ch === "'") {
                quote = ch;
            } else if (ch === ">") {
                return i;
            }
        }
        return -1;
    }

    function skipDroppedSubtree(html, lowerHtml, afterOpenIdx, tagLower) {
        const needle = `</${tagLower}`;
        let searchFrom = afterOpenIdx;
        while (searchFrom < lowerHtml.length) {
            const idx = lowerHtml.indexOf(needle, searchFrom);
            if (idx === -1) return html.length;
            const afterName = html[idx + needle.length];
            if (afterName === ">" || (afterName && /\s/.test(afterName))) {
                const closeGt = html.indexOf(">", idx + needle.length);
                return closeGt === -1 ? html.length : closeGt + 1;
            }
            searchFrom = idx + needle.length;
        }
        return html.length;
    }

    function readTagToken(html, ltIdx) {
        const isClose = html[ltIdx + 1] === "/";
        const nameStart = isClose ? ltIdx + 2 : ltIdx + 1;
        const cur = skipCharsWhile(html, nameStart, /[a-zA-Z0-9:-]/);
        const gtIdx = cur === nameStart ? -1 : findTagEndIndex(html, cur);
        if (gtIdx === -1) return null;
        const rawInside = html.slice(cur, gtIdx);
        return {
            isClose, selfClosing: !isClose && rawInside.trim().endsWith("/"),
            tagLower: html.slice(nameStart, cur).toLowerCase(), attrChunk: rawInside, nextIdx: gtIdx + 1,
        };
    }

    function popStackToTag(stack, tagLower) {
        for (let i = stack.length - 1; i > 0; i--) {
            if (stack[i].tag === tagLower) { stack.length = i; return; }
        }
    }

    function applyTagTokenToStack(tok, stack, html, lowerHtml, opts) {
        if (DROP_SUBTREE_TAGS.has(tok.tagLower) || (tok.tagLower === "svg" && !opts.allowUiControls)) {
            return tok.isClose || tok.selfClosing
                ? tok.nextIdx
                : skipDroppedSubtree(html, lowerHtml, tok.nextIdx, tok.tagLower);
        }
        if (!(opts.allowUiControls ? UI_TAG_SET : CONTENT_TAG_SET).has(tok.tagLower)) return tok.nextIdx;
        if (tok.isClose) { popStackToTag(stack, tok.tagLower); return tok.nextIdx; }
        const attrs = filterSafeAttributes(tok.tagLower, parseAttributes(tok.attrChunk), opts);
        const elNode = { type: "element", tag: tok.tagLower, attrs, children: [] };
        stack.at(-1).children.push(elNode);
        if (!VOID_TAGS.has(tok.tagLower) && !tok.selfClosing) stack.push(elNode);
        return tok.nextIdx;
    }

    function tokenizeSafeAst(rawHtml, options = {}) {
        const html = typeof rawHtml === "string" ? rawHtml : "";
        const lowerHtml = html.toLowerCase();
        const opts = {
            blockRemoteMedia: Boolean(options.blockRemoteMedia),
            allowUiControls: Boolean(options.allowUiControls),
        };
        const rootNode = { type: "root", tag: "root", attrs: [], children: [] };
        const stack = [rootNode];
        let pos = 0;
        while (pos < html.length) {
            const ltIdx = html.indexOf("<", pos);
            if (ltIdx === -1) {
                stack.at(-1).children.push({ type: "text", text: decodeEntities(html.slice(pos)) });
                break;
            }
            if (ltIdx > pos) stack.at(-1).children.push({ type: "text", text: decodeEntities(html.slice(pos, ltIdx)) });
            if (html.startsWith("<!--", ltIdx)) {
                const endC = html.indexOf("-->", ltIdx + 4);
                pos = endC === -1 ? html.length : endC + 3;
                continue;
            }
            const tok = readTagToken(html, ltIdx);
            if (!tok) { stack.at(-1).children.push({ type: "text", text: "<" }); pos = ltIdx + 1; continue; }
            pos = applyTagTokenToStack(tok, stack, html, lowerHtml, opts);
        }
        return rootNode.children;
    }

    function serializeAstNodes(nodes) {
        let out = "";
        for (const node of nodes) {
            if (node.type === "text") { out += escapeHtml(node.text); continue; }
            const attrStr = node.attrs.map(([k, v]) => ` ${k}="${escapeHtml(v)}"`).join("");
            out += VOID_TAGS.has(node.tag)
                ? `<${node.tag}${attrStr}>`
                : `<${node.tag}${attrStr}>${serializeAstNodes(node.children)}</${node.tag}>`;
        }
        return out;
    }

    function applyDomAttr(el, k, v, isSvg) {
        el.setAttribute?.(k, v);
        if (isSvg) return;
        if (k === "class") el.className = v;
        else if (k === "id") el.id = v;
        else if (k === "value" && "value" in el) el.value = v;
        else if (BOOLEAN_PROPS.has(k)) el[BOOLEAN_PROPS.get(k)] = true;
        else if (k.startsWith("data-") && el.dataset) {
            el.dataset[k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = v;
        }
    }

    function instantiateDomNode(doc, node) {
        if (node.type === "text") {
            if (typeof doc.createTextNode === "function") return doc.createTextNode(node.text);
            const span = doc.createElement("span");
            span.textContent = node.text;
            return span.childNodes?.[0] || span;
        }
        const isSvg = SVG_TAGS.has(node.tag);
        const el = isSvg && typeof doc.createElementNS === "function"
            ? doc.createElementNS(SVG_NS, node.tag)
            : doc.createElement(node.tag);
        for (const [k, v] of node.attrs) applyDomAttr(el, k, v, isSvg);
        for (const child of node.children) el.appendChild?.(instantiateDomNode(doc, child));
        if (node.tag === "textarea" && "value" in el && node.children.length > 0) {
            el.value = node.children.map((c) => c.text || "").join("");
        }
        return el;
    }

    const isNativeEl = (el) =>
        typeof root.HTMLElement === "function"
        && el instanceof root.HTMLElement
        && Function.prototype.toString.call(root.HTMLElement).includes("[native code]");

    function assignMockHtmlPreservingChildren(targetEl, html) {
        if (!("innerHTML" in targetEl)) return;
        const saved = Array.isArray(targetEl.children) ? [...targetEl.children] : null;
        const prevText = targetEl.textContent;
        targetEl.innerHTML = html;
        if (saved && targetEl.children?.length === 0) {
            targetEl.children.push(...saved);
            if (targetEl.textContent === html) targetEl.textContent = prevText;
        }
    }

    function mountMockSanitized(targetEl, doc, ast) {
        const domNodes = typeof doc?.createElement === "function" ? ast.map((n) => instantiateDomNode(doc, n)) : null;
        if (domNodes && typeof targetEl.replaceChildren === "function") {
            targetEl.replaceChildren(...domNodes);
        } else if (domNodes && typeof targetEl.appendChild === "function") {
            if (Array.isArray(targetEl.children)) targetEl.children.length = 0;
            domNodes.forEach((n) => targetEl.appendChild(n));
        }
        assignMockHtmlPreservingChildren(targetEl, serializeAstNodes(ast));
    }

    function setSanitizedHtml(targetEl, rawHtml, options = {}) {
        if (!targetEl) return;
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren?.();
            targetEl.textContent = "";
            if (!isNativeEl(targetEl) && "innerHTML" in targetEl) targetEl.innerHTML = "";
            return;
        }
        const ast = tokenizeSafeAst(rawHtml, options);
        const doc = targetEl.ownerDocument || root.document;
        if (!isNativeEl(targetEl)) { mountMockSanitized(targetEl, doc, ast); return; }
        targetEl.replaceChildren(...ast.map((n) => instantiateDomNode(doc, n)));
    }

    const sanitizeRichHtml = (rawHtml, options = {}) =>
        (rawHtml && typeof rawHtml === "string" ? serializeAstNodes(tokenizeSafeAst(rawHtml, options)) : "");
    const sanitizePrintHtml = (rawHtml, options = {}) =>
        sanitizeRichHtml(rawHtml, { blockRemoteMedia: options.blockRemoteMedia !== false });

    function collectPlainText(nodes, chunks) {
        for (const node of nodes) {
            if (node.type === "text") chunks.push(node.text);
            else { chunks.push(" "); collectPlainText(node.children, chunks); chunks.push(" "); }
        }
    }

    function stripHtmlToText(rawHtml) {
        if (!rawHtml || typeof rawHtml !== "string") return "";
        const chunks = [];
        collectPlainText(tokenizeSafeAst(rawHtml), chunks);
        return chunks.join("").replace(/\s{2,}/g, " ").trim();
    }

    root.AmmonlyHtmlSanitizer = { setSanitizedHtml, sanitizeRichHtml, sanitizePrintHtml, stripHtmlToText };
})(globalThis);
