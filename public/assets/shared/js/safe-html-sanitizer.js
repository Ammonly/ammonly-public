/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/safe-html-sanitizer.js
 * @description State-machine allowlist HTML tokenizer, DOM node builder, and print/plain-text sanitizer.
 *              Eliminates DOMParser HTML sinks, .innerHTML assignments, and bypassable regex tag filters.
 */

(function (root) {
    const SAFE_TAG_MAP = Object.freeze({
        a: "a", abbr: "abbr", b: "b", bdi: "bdi", bdo: "bdo", blockquote: "blockquote",
        br: "br", caption: "caption", code: "code", col: "col", colgroup: "colgroup",
        dd: "dd", del: "del", details: "details", div: "div", dl: "dl", dt: "dt",
        em: "em", figcaption: "figcaption", figure: "figure", h1: "h1", h2: "h2",
        h3: "h3", h4: "h4", h5: "h5", h6: "h6", hr: "hr", i: "i", img: "img",
        li: "li", mark: "mark", ol: "ol", p: "p", pre: "pre", s: "s", small: "small",
        span: "span", strong: "strong", sub: "sub", summary: "summary", sup: "sup",
        table: "table", tbody: "tbody", td: "td", tfoot: "tfoot", th: "th",
        thead: "thead", time: "time", tr: "tr", u: "u", ul: "ul", wbr: "wbr",
    });

    const VOID_TAGS = new Set(["br", "col", "hr", "img", "wbr"]);
    const DROP_SUBTREE_TAGS = new Set([
        "applet", "embed", "head", "iframe", "math", "noscript",
        "object", "script", "style", "svg", "template", "title",
    ]);
    const GLOBAL_SAFE_ATTRS = new Set([
        "align", "alt", "aria-label", "border", "cellpadding", "cellspacing",
        "class", "colspan", "datetime", "dir", "height", "lang", "open", "rel", "role",
        "rowspan", "style", "target", "title", "valign", "width",
    ]);
    const PRE_SAFE_ATTRS = new Set(["data-code-lang", "data-code-title", "data-code-prompt"]);
    const SAFE_RASTER_DATA_RE = /^data:image\/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=\s]+$/i;
    const SAFE_HTTP_OR_MAIL_RE = /^(?:https?:\/\/|mailto:|tel:)[^\s"'<>]+$/i;
    const SAFE_CID_RE = /^cid:[^\s"'<>]+$/i;
    const BLOCKED_REMOTE_TOKEN = "__BLOCKED_REMOTE_MEDIA__";

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function decodeEntities(str) {
        return String(str ?? "").replaceAll("&nbsp;", " ").replaceAll("&lt;", "<").replaceAll("&gt;", ">")
            .replaceAll("&quot;", '"').replaceAll("&#039;", "'").replaceAll("&#39;", "'").replaceAll("&amp;", "&");
    }

    function sanitizeCssStyle(rawStyle) {
        const clean = String(rawStyle ?? "").replace(/[\u0000-\u001F\u007F]/g, "").trim();
        if (
            !clean
            || /\/\*|\*\/|\\|@import|image-set\s*\(|src\s*\(/i.test(clean)
            || /(?:expression\s*\(|-moz-binding|behavior\s*:|javascript:|vbscript:)/i.test(clean)
        ) {
            return "";
        }
        return clean.replace(
            /url\s*\(\s*(['"]?)\s*(?:https?:|\/\/|data:|javascript:|vbscript:)[^)]*\)/gi,
            'url("about:blank")'
        );
    }

    function isDangerousScheme(lowerVal, trimmedVal, attrName) {
        if (lowerVal.startsWith("javascript:") || lowerVal.startsWith("vbscript:") || lowerVal.startsWith("file:")) {
            return true;
        }
        if (lowerVal.startsWith("data:")) {
            return !(attrName === "src" && SAFE_RASTER_DATA_RE.test(trimmedVal));
        }
        return trimmedVal.includes("\\") || trimmedVal.startsWith("/\\");
    }

    function sanitizeUrlValue(attrName, rawVal, blockRemoteMedia) {
        const trimmed = String(rawVal ?? "").replace(/[\u0000-\u0020\u007F]+/g, "");
        const lower = trimmed.toLowerCase();
        if (!trimmed || trimmed.includes("\\") || isDangerousScheme(lower, trimmed, attrName)) {
            return null;
        }
        const isRemote = lower.startsWith("http://") || lower.startsWith("https://") || trimmed.startsWith("//");
        if (blockRemoteMedia && attrName === "src" && isRemote) {
            return BLOCKED_REMOTE_TOKEN;
        }
        if (trimmed.startsWith("//")) {
            return null;
        }
        const isAllowedAbsolute =
            (attrName === "src" && (SAFE_CID_RE.test(trimmed) || SAFE_RASTER_DATA_RE.test(trimmed))) ||
            SAFE_HTTP_OR_MAIL_RE.test(trimmed);
        const isAllowedRelative = !trimmed.includes(":") || trimmed.startsWith("/") || trimmed.startsWith("#");
        return isAllowedAbsolute || isAllowedRelative ? trimmed : null;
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
        while (cur < chunk.length && !/\s/.test(chunk[cur])) {
            cur++;
        }
        return { value: chunk.slice(startIdx, cur), next: cur };
    }

    function skipCharsWhile(str, startIdx, pattern) {
        let idx = startIdx;
        while (idx < str.length && pattern.test(str[idx])) {
            idx++;
        }
        return idx;
    }

    function readNextAttributePair(attrChunk, startIdx) {
        const nameStart = skipCharsWhile(attrChunk, startIdx, /[\s/]/);
        if (nameStart >= attrChunk.length) {
            return null;
        }
        const nameEnd = skipCharsWhile(attrChunk, nameStart, /[^\s=/]/);
        const name = attrChunk.slice(nameStart, nameEnd).toLowerCase();
        const afterName = skipCharsWhile(attrChunk, nameEnd, /\s/);
        if (attrChunk[afterName] !== "=") {
            return { name, value: "", next: afterName };
        }
        const valStart = skipCharsWhile(attrChunk, afterName + 1, /\s/);
        const parsed = readQuotedOrBareValue(attrChunk, valStart);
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

    function isBlockedAttrName(name) {
        return name.startsWith("on") || name.startsWith("hx-") || name.startsWith("data-hx-") || name === "srcset";
    }

    function resolveSafeUrlAttrEntry(canonicalTag, name, val, blockRemoteMedia) {
        const isUrlTarget = (name === "href" && canonicalTag === "a") || (name === "src" && canonicalTag === "img");
        if (!isUrlTarget) {
            return undefined;
        }
        const safeUrl = sanitizeUrlValue(name, val, blockRemoteMedia);
        if (safeUrl === BLOCKED_REMOTE_TOKEN) {
            return ["data-blocked-remote-src", "1"];
        }
        return safeUrl !== null ? [name, safeUrl] : null;
    }

    function resolveAllowedAttrEntry(canonicalTag, name, val, blockRemoteMedia) {
        if (isBlockedAttrName(name)) {
            return null;
        }
        const urlEntry = resolveSafeUrlAttrEntry(canonicalTag, name, val, blockRemoteMedia);
        if (urlEntry !== undefined) {
            return urlEntry;
        }
        let allowed = null;
        if (name === "style") {
            const safeCss = sanitizeCssStyle(val);
            allowed = safeCss ? ["style", safeCss] : null;
        } else if (GLOBAL_SAFE_ATTRS.has(name) || (canonicalTag === "pre" && PRE_SAFE_ATTRS.has(name))) {
            allowed = [name, val];
        }
        return allowed;
    }

    function filterSafeAttributes(canonicalTag, rawPairs, blockRemoteMedia) {
        const cleanAttrs = [];
        for (const [name, val] of rawPairs) {
            const entry = resolveAllowedAttrEntry(canonicalTag, name, val, blockRemoteMedia);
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
            if (idx === -1) {
                return html.length;
            }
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
        let cur = nameStart;
        while (cur < html.length && /[a-zA-Z0-9:-]/.test(html[cur])) {
            cur++;
        }
        if (cur === nameStart) {
            return null;
        }
        const gtIdx = findTagEndIndex(html, cur);
        if (gtIdx === -1) {
            return null;
        }
        const rawInside = html.slice(cur, gtIdx);
        const selfClosing = !isClose && rawInside.trim().endsWith("/");
        return {
            isClose,
            selfClosing,
            tagLower: html.slice(nameStart, cur).toLowerCase(),
            attrChunk: rawInside,
            nextIdx: gtIdx + 1,
        };
    }

    function popStackToTag(stack, tagLower) {
        for (let i = stack.length - 1; i > 0; i--) {
            if (stack[i].tag === tagLower) {
                stack.length = i;
                return;
            }
        }
    }

    function tokenizeSafeAst(rawHtml, options = {}) {
        const html = typeof rawHtml === "string" ? rawHtml : "";
        const lowerHtml = html.toLowerCase();
        const blockRemoteMedia = Boolean(options.blockRemoteMedia);
        const rootNode = { type: "root", tag: "root", attrs: [], children: [] };
        const stack = [rootNode];
        let pos = 0;

        while (pos < html.length) {
            const ltIdx = html.indexOf("<", pos);
            if (ltIdx === -1) {
                stack.at(-1).children.push({ type: "text", text: decodeEntities(html.slice(pos)) });
                break;
            }
            if (ltIdx > pos) {
                stack.at(-1).children.push({ type: "text", text: decodeEntities(html.slice(pos, ltIdx)) });
            }
            if (html.startsWith("<!--", ltIdx)) {
                const endComment = html.indexOf("-->", ltIdx + 4);
                pos = endComment === -1 ? html.length : endComment + 3;
                continue;
            }
            const tok = readTagToken(html, ltIdx);
            if (!tok) {
                stack.at(-1).children.push({ type: "text", text: "<" });
                pos = ltIdx + 1;
                continue;
            }
            pos = applyTagTokenToStack(tok, stack, html, lowerHtml, blockRemoteMedia);
        }
        return rootNode.children;
    }

    function applyTagTokenToStack(tok, stack, html, lowerHtml, blockRemoteMedia) {
        if (DROP_SUBTREE_TAGS.has(tok.tagLower)) {
            return tok.isClose || tok.selfClosing
                ? tok.nextIdx
                : skipDroppedSubtree(html, lowerHtml, tok.nextIdx, tok.tagLower);
        }
        const canonicalTag = SAFE_TAG_MAP[tok.tagLower];
        if (!canonicalTag) {
            return tok.nextIdx;
        }
        if (tok.isClose) {
            popStackToTag(stack, canonicalTag);
            return tok.nextIdx;
        }
        const attrs = filterSafeAttributes(canonicalTag, parseAttributes(tok.attrChunk), blockRemoteMedia);
        const elNode = { type: "element", tag: canonicalTag, attrs, children: [] };
        stack.at(-1).children.push(elNode);
        if (!VOID_TAGS.has(canonicalTag) && !tok.selfClosing) {
            stack.push(elNode);
        }
        return tok.nextIdx;
    }

    function serializeAstNodes(nodes) {
        let out = "";
        for (const node of nodes) {
            if (node.type === "text") {
                out += escapeHtml(node.text);
                continue;
            }
            const attrStr = node.attrs.map(([k, v]) => ` ${k}="${escapeHtml(v)}"`).join("");
            out += VOID_TAGS.has(node.tag)
                ? `<${node.tag}${attrStr}>`
                : `<${node.tag}${attrStr}>${serializeAstNodes(node.children)}</${node.tag}>`;
        }
        return out;
    }

    function instantiateDomNode(doc, node) {
        if (node.type === "text") {
            if (typeof doc.createTextNode === "function") return doc.createTextNode(node.text);
            const span = doc.createElement("span");
            span.textContent = node.text;
            return span.childNodes?.[0] || span;
        }
        const el = doc.createElement(node.tag);
        for (const [k, v] of node.attrs) el.setAttribute(k, v);
        for (const child of node.children) el.appendChild(instantiateDomNode(doc, child));
        return el;
    }

    function setSanitizedHtml(targetEl, rawHtml, options = {}) {
        if (!targetEl) return;
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren();
            return;
        }
        const doc = targetEl.ownerDocument || globalThis.document;
        targetEl.replaceChildren(...tokenizeSafeAst(rawHtml, options).map((n) => instantiateDomNode(doc, n)));
    }

    function sanitizeRichHtml(rawHtml, options = {}) {
        return rawHtml && typeof rawHtml === "string" ? serializeAstNodes(tokenizeSafeAst(rawHtml, options)) : "";
    }

    function sanitizePrintHtml(rawHtml, options = {}) {
        const blockRemoteMedia = options.blockRemoteMedia !== false;
        return sanitizeRichHtml(rawHtml, { blockRemoteMedia });
    }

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
