/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/cms-content-enhancer.js
 * @description Progressive enhancer for Knowledge Base & CMS articles on Storefront:
 *   1. Pure-DOM syntax highlighting for source code & terminal/console blocks (`<pre><code>`),
 *      zero `.innerHTML` sinks (TrustedTypes & CSP safe).
 *   2. 1-click Copy Code button with automatic `$ ` / `PS> ` console prompt stripping.
 *   3. Click-to-activate Lite Video Facades (`.cms-video-embed[data-cms-video="1"]`).
 */
(function (root) {
    const KEYWORDS = new Set([
        "abstract", "and", "array", "as", "async", "await", " boolean", "break", "case", "catch",
        "class", "const", "continue", "create", "declare", "default", "delete", "do", "echo", "else",
        "elseif", "enum", "export", "extends", "false", "final", "finally", "fn", "for", "foreach",
        "from", "function", "if", "implements", "import", "in", "insert", "interface", "into", "join",
        "let", "match", "namespace", "new", "null", "or", "Order", "private", "protected", "public",
        "readonly", "return", "select", "set", "static", "switch", "table", "then", "throw", "true",
        "try", "type", "update", "use", "values", "var", "void", "where", "while", "yield",
        "SELECT", "FROM", "WHERE", "INSERT", "INTO", "UPDATE", "DELETE", "JOIN", "LEFT", "INNER",
        "CREATE", "ALTER", "TABLE", "INDEX", "AND", "OR", "NOT", "NULL", "VALUES", "SET", "LIMIT",
        "docker", "composer", "npm", "node", "php", "git", "sudo", "systemctl", "nginx", "curl",
    ]);

    const SHELL_LANGS = new Set(["console", "terminal", "shell", "sh", "bash", "zsh", "powershell", "ps1"]);
    const PROMPT_RE = /^(\s*(?:\$|PS(?: [A-Za-z]:[^\r\n>]*)?>|#)\s+)(.*)$/;

    const TOKEN_MASTER_RE = new RegExp(
        [
            "(?<comment>//[^\\n]*|#[^\\n]*|--\\s[^\\n]*|/\\*[\\s\\S]*?\\*/)",
            "(?<string>\"(?:\\\\.|[^\"\\\\])*\"|'(?:\\\\.|[^'\\\\])*'|`(?:\\\\.|[^`\\\\])*`)",
            "(?<variable>\\$[A-Za-z_][A-Za-z0-9_]*)",
            "(?<flag>(?:^|\\s)--?[A-Za-z0-9][A-Za-z0-9_-]*)",
            "(?<number>\\b\\d+(?:\\.\\d+)?\\b)",
            "(?<ident>\\b[A-Za-z_][A-Za-z0-9_]*\\b)",
        ].join("|"),
        "g"
    );

    const t = (key, fb) => {
        const out = root.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    function el(doc, tag, cls, text) {
        const node = doc.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function detectLanguage(preEl, codeEl) {
        const explicit = (preEl.getAttribute("data-code-lang") || "").trim().toLowerCase();
        if (explicit) return explicit;
        const cls = (codeEl?.className || preEl.className || "");
        const match = /\blanguage-([a-z0-9_+-]+)/i.exec(cls);
        return match ? match[1].toLowerCase() : "text";
    }

    function stripConsolePromptsForCopy(rawText, lang, hasExplicitPrompt) {
        const normalized = String(rawText ?? "").replaceAll("\r\n", "\n");
        const isPromptMode = hasExplicitPrompt || lang === "console" || lang === "terminal" || lang === "powershell";
        if (!isPromptMode && !SHELL_LANGS.has(lang)) {
            return normalized;
        }
        const lines = normalized.split("\n");
        const hasAnyPrompt = lines.some((line) => /^(?:\s*(?:\$|PS[^>]*>)\s+)/.test(line));
        if (!hasAnyPrompt) {
            return normalized;
        }
        return lines
            .map((line) => {
                const m = /^(?:\s*(?:\$|PS[^>]*>)\s+)(.*)$/.exec(line);
                return m ? m[1] : line;
            })
            .join("\n");
    }

    function trimOuterNewlines(str) {
        let start = 0;
        let end = str.length;
        while (start < end && str.charCodeAt(start) === 10) start += 1;
        while (end > start && str.charCodeAt(end - 1) === 10) end -= 1;
        return str.slice(start, end);
    }

    function classifyRegexToken(groups, rawToken) {
        if (groups.comment !== undefined) return "cms-tok-comment";
        if (groups.string !== undefined) return "cms-tok-string";
        if (groups.variable !== undefined) return "cms-tok-variable";
        if (groups.flag !== undefined) return "cms-tok-flag";
        if (groups.number !== undefined) return "cms-tok-number";
        if (groups.ident !== undefined && KEYWORDS.has(rawToken)) return "cms-tok-keyword";
        return "";
    }

    function appendHighlightedSegment(doc, frag, text, lang) {
        if (!text || lang === "text" || lang === "plaintext") {
            frag.appendChild(doc.createTextNode(text));
            return;
        }
        TOKEN_MASTER_RE.lastIndex = 0;
        let cursor = 0;
        let match;
        while ((match = TOKEN_MASTER_RE.exec(text)) !== null) {
            const groups = match.groups || {};
            const hasLeadingSpace = Boolean(groups.flag && match[0].startsWith(" "));
            const matchIdx = match.index + (hasLeadingSpace ? 1 : 0);
            const rawToken = hasLeadingSpace ? match[0].slice(1) : match[0];
            if (matchIdx > cursor) {
                frag.appendChild(doc.createTextNode(text.slice(cursor, matchIdx)));
            }
            const cls = classifyRegexToken(groups, rawToken);
            frag.appendChild(cls ? el(doc, "span", cls, rawToken) : doc.createTextNode(rawToken));
            cursor = matchIdx + rawToken.length;
        }
        if (cursor < text.length) {
            frag.appendChild(doc.createTextNode(text.slice(cursor)));
        }
    }

    function highlightCodeElement(codeEl, lang, defaultPrompt) {
        const doc = codeEl.ownerDocument || document;
        const raw = trimOuterNewlines((codeEl.textContent || "").replaceAll("\r\n", "\n"));
        const frag = doc.createDocumentFragment();
        const isConsole = lang === "console" || lang === "terminal" || lang === "powershell" || Boolean(defaultPrompt);

        if (!isConsole) {
            appendHighlightedSegment(doc, frag, raw, lang);
            codeEl.replaceChildren(frag);
            return raw;
        }

        const lines = raw.split("\n");
        lines.forEach((line, idx) => {
            const promptMatch = PROMPT_RE.exec(line);
            if (promptMatch) {
                const promptSpan = el(doc, "span", "cms-tok-prompt", promptMatch[1]);
                promptSpan.setAttribute("aria-hidden", "true");
                frag.appendChild(promptSpan);
                appendHighlightedSegment(doc, frag, promptMatch[2], lang);
            } else if (defaultPrompt && line.trim() !== "" && !line.trim().startsWith("#")) {
                const promptSpan = el(doc, "span", "cms-tok-prompt", `${defaultPrompt} `);
                promptSpan.setAttribute("aria-hidden", "true");
                frag.appendChild(promptSpan);
                appendHighlightedSegment(doc, frag, line, lang);
            } else {
                appendHighlightedSegment(doc, frag, line, lang);
            }
            if (idx < lines.length - 1) {
                frag.appendChild(doc.createTextNode("\n"));
            }
        });
        codeEl.replaceChildren(frag);
        return raw;
    }

    async function copyTextToClipboard(text) {
        if (root.navigator?.clipboard?.writeText) {
            await root.navigator.clipboard.writeText(text);
            return true;
        }
        const helper = document.createElement("textarea");
        helper.value = text;
        helper.setAttribute("readonly", "readonly");
        helper.style.position = "fixed";
        helper.style.opacity = "0";
        document.body?.appendChild(helper);
        helper.select?.();
        const ok = typeof document.execCommand === "function" && document.execCommand("copy");
        helper.remove();
        return Boolean(ok);
    }

    function enhancePreBlock(preEl) {
        if (!preEl || preEl.dataset.cmsEnhanced === "1" || preEl.closest(".cms-code-block")) return;
        preEl.dataset.cmsEnhanced = "1";

        const doc = preEl.ownerDocument || document;
        let codeEl = preEl.querySelector("code");
        if (!codeEl) {
            codeEl = el(doc, "code", "", preEl.textContent || "");
            preEl.replaceChildren(codeEl);
        }

        const lang = detectLanguage(preEl, codeEl);
        const title = (preEl.getAttribute("data-code-title") || "").trim();
        const explicitPrompt = (preEl.getAttribute("data-code-prompt") || "").trim();
        const rawCode = highlightCodeElement(codeEl, lang, explicitPrompt);
        const copyPayload = stripConsolePromptsForCopy(rawCode, lang, Boolean(explicitPrompt));

        const wrapper = el(doc, "div", `cms-code-block my-3.5${SHELL_LANGS.has(lang) ? " cms-code-block--shell" : ""}`);
        wrapper.setAttribute("data-code-lang", lang);

        const header = el(doc, "div", "cms-code-header d-flex align-items-center justify-content-between gap-2");
        const leftMeta = el(doc, "div", "d-flex align-items-center gap-2 min-w-0");
        const dots = el(doc, "span", "cms-code-dots d-inline-flex gap-1");
        dots.setAttribute("aria-hidden", "true");
        dots.append(el(doc, "span", "cms-code-dot"), el(doc, "span", "cms-code-dot"), el(doc, "span", "cms-code-dot"));
        const langBadge = el(doc, "span", "cms-code-lang-badge text-uppercase", lang);
        leftMeta.append(dots, langBadge);
        if (title) {
            leftMeta.appendChild(el(doc, "span", "cms-code-title text-truncate font-monospace", title));
        }

        const copyBtn = el(doc, "button", "cms-code-copy-btn d-inline-flex align-items-center gap-1.5");
        copyBtn.type = "button";
        const copyLabelText = t("kb_copy_code", "Copy");
        const copiedLabelText = t("kb_code_copied", "Copied!");
        copyBtn.setAttribute("aria-label", copyLabelText);
        copyBtn.setAttribute("title", copyLabelText);
        const icon = el(doc, "i", "bi bi-clipboard");
        icon.setAttribute("aria-hidden", "true");
        const btnText = el(doc, "span", "cms-code-copy-label", copyLabelText);
        btnText.setAttribute("aria-live", "polite");
        copyBtn.append(icon, btnText);

        copyBtn.addEventListener("click", async () => {
            try {
                await copyTextToClipboard(copyPayload);
                copyBtn.classList.add("is-copied");
                copyBtn.setAttribute("aria-label", copiedLabelText);
                copyBtn.setAttribute("title", copiedLabelText);
                icon.className = "bi bi-check2";
                btnText.textContent = copiedLabelText;
                root.setTimeout(() => {
                    copyBtn.classList.remove("is-copied");
                    copyBtn.setAttribute("aria-label", copyLabelText);
                    copyBtn.setAttribute("title", copyLabelText);
                    icon.className = "bi bi-clipboard";
                    btnText.textContent = copyLabelText;
                }, 2000);
            } catch {
                btnText.textContent = t("kb_copy_failed", "Failed");
            }
        });

        header.append(leftMeta, copyBtn);
        preEl.parentNode?.insertBefore(wrapper, preEl);
        preEl.classList.add("cms-code-pre", "mb-0");
        wrapper.append(header, preEl);
    }

    function activateVideoFacade(figureEl) {
        if (!figureEl || figureEl.dataset.cmsVideoLoaded === "1") return;
        const embedSrc = (figureEl.getAttribute("data-embed-src") || "").trim();
        const videoTitle = (figureEl.getAttribute("data-video-title") || "Video").trim();
        let parsed;
        try {
            parsed = new URL(embedSrc);
        } catch {
            return;
        }
        if (parsed.protocol !== "https:") return;

        const facade = figureEl.querySelector(".cms-video-facade");
        if (!facade) return;
        figureEl.dataset.cmsVideoLoaded = "1";
        const doc = figureEl.ownerDocument || document;
        const iframe = doc.createElement("iframe");
        iframe.src = parsed.toString();
        iframe.title = videoTitle;
        iframe.className = "w-100 h-100 border-0";
        iframe.setAttribute(
            "allow",
            "accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
        );
        iframe.setAttribute("allowfullscreen", "allowfullscreen");
        iframe.setAttribute("referrerpolicy", "strict-origin-when-cross-origin");
        facade.replaceChildren(iframe);
    }

    function bindVideoFacade(figureEl) {
        if (!figureEl || figureEl.dataset.cmsVideoBound === "1") return;
        figureEl.dataset.cmsVideoBound = "1";
        const trigger = figureEl.querySelector(".cms-video-play-btn") || figureEl;
        trigger.addEventListener("click", (ev) => {
            ev.preventDefault();
            activateVideoFacade(figureEl);
        });
    }

    const ARTICLE_PRE_SELECTOR = [
        ".shop-prose pre",
        ".cms-article-body pre",
        ".cms-blog-prose pre",
        ".tpl-article-content pre",
        "pre.cms-code-pre",
        "pre[data-code-lang]",
    ].join(", ");

    function enhanceAll(scope) {
        const container = scope && typeof scope.querySelectorAll === "function" ? scope : document;
        container.querySelectorAll(ARTICLE_PRE_SELECTOR).forEach(enhancePreBlock);
        container.querySelectorAll('.cms-video-embed[data-cms-video="1"]').forEach(bindVideoFacade);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => enhanceAll(document));
        } else {
            enhanceAll(document);
        }
        document.addEventListener("htmx:afterSwap", (ev) => enhanceAll(ev.target || document));
    }

    root.AmmonlyCmsContentEnhancer = {
        enhanceAll,
        enhancePreBlock,
        activateVideoFacade,
        stripConsolePromptsForCopy,
        detectLanguage,
    };
})(globalThis);
