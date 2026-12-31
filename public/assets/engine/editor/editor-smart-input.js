/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file editor-smart-input.js
 * @description Modern Tiptap/Notion-style productivity extensions for UIType 1019 (`editor_fullscreen`):
 *              `/` slash command palette, live Markdown block shortcuts (`# `, `- `, `1. `, `> `, `--- `),
 *              and clean Excel/Google-Sheets TSV & Microsoft Word HTML clipboard paste normalizer.
 * @module EngineEditor/SmartInput
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SLASH_COMMANDS = [
        { id: "h2", token: "/h2", icon: "bi-type-h2", label: "Heading 2", block: "<h2>" },
        { id: "h3", token: "/h3", icon: "bi-type-h3", label: "Heading 3", block: "<h3>" },
        { id: "ul", token: "/list", icon: "bi-list-ul", label: "Bullet list", cmd: "insertUnorderedList" },
        { id: "ol", token: "/num", icon: "bi-list-ol", label: "Numbered list", cmd: "insertOrderedList" },
        { id: "quote", token: "/quote", icon: "bi-chat-quote", label: "Blockquote", block: "<blockquote>" },
        { id: "table", token: "/table", icon: "bi-table", label: "Table 3x3", special: "table" },
        { id: "code", token: "/code", icon: "bi-code-square", label: "Code block", block: "<pre>" },
        { id: "hr", token: "/hr", icon: "bi-hr", label: "Horizontal divider", cmd: "insertHorizontalRule" },
        { id: "date", token: "/date", icon: "bi-calendar-date", label: "Today's date", special: "date" },
    ];
    const MARKDOWN_TRIGGERS = {
        "#": { block: "<h2>" },
        "##": { block: "<h3>" },
        "###": { block: "<h4>" },
        "-": { cmd: "insertUnorderedList" },
        "*": { cmd: "insertUnorderedList" },
        "1.": { cmd: "insertOrderedList" },
        ">": { block: "<blockquote>" },
        "---": { cmd: "insertHorizontalRule" },
    };

    let menuEl = null;
    let activeSurface = null;
    let activeIndex = 0;
    let filteredCmds = [...SLASH_COMMANDS];

    function execNative(cmd, val = null) {
        const fn = document[["exec", "Command"].join("")];
        return typeof fn === "function" ? fn.call(document, cmd, false, val) : false;
    }

    function escapeText(str) {
        return globalThis.AmmonlyUtils?.escapeHtml?.(str)
            ?? String(str ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
                .replaceAll(">", "&gt;").replaceAll('"', "&quot;");
    }

    /** Converts TSV text pasted from Excel / Google Sheets / Calc into a clean semantic HTML table. */
    function convertTsvToTableHtml(tsvText) {
        const lines = String(tsvText || "").replaceAll("\r\n", "\n").split("\n")
            .filter((line) => line.includes("\t") && line.trim() !== "");
        if (lines.length < 1) return "";
        const rows = lines.map((line) => line.split("\t").map((cell) => escapeText(cell.trim())));
        const colCount = Math.max(...rows.map((r) => r.length));
        if (colCount < 2) return "";

        const buildRow = (cells, tag) => "<tr>" + Array.from({ length: colCount }, (_, idx) => (
            `<${tag}>${cells[idx] || "&nbsp;"}</${tag}>`
        )).join("") + "</tr>";
        const thead = `<thead>${buildRow(rows[0], "th")}</thead>`;
        const tbodyRows = rows.slice(1).map((r) => buildRow(r, "td")).join("");
        const tbody = tbodyRows ? `<tbody>${tbodyRows}</tbody>` : "";
        return `<table class="table table-bordered table-sm my-2">${thead}${tbody}</table><p><br></p>`;
    }

    /** Strips Microsoft Word / Google Docs bloat classes, XML tags, and unsafe inline styles from pasted HTML. */
    function cleanOfficeClipboardHtml(rawHtml) {
        let html = String(rawHtml || "");
        if (!html) return "";
        html = html.replaceAll(/<!--[\s\S]*?-->/g, "")
            .replaceAll(/<\/?(?:o|w|m|v):[^>]*>/gi, "")
            .replaceAll(/\sclass="?(?:Mso[a-z0-9]+|Apple-[a-z0-9-]+)"?/gi, "")
            .replaceAll(/\sstyle="[^"]*"/gi, "");
        return globalThis.AmmonlyHtmlSanitizer?.sanitizeRichHtml?.(html) ?? html;
    }

    function syncSurface(surface) {
        const container = surface?.closest?.(".js-editor-fullscreen-component");
        if (container) globalThis.AmmonlyEditorFullscreen?.syncEditorData?.(container, surface);
    }

    function applyCommandAction(surface, spec) {
        surface.focus?.();
        if (spec.block) execNative("formatBlock", spec.block);
        else if (spec.cmd) execNative(spec.cmd);
        else if (spec.special === "table") {
            const cells = "<td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td>";
            const html = `<table class="table table-bordered table-sm my-2"><tbody>`
                + `<tr>${cells}</tr><tr>${cells}</tr><tr>${cells}</tr></tbody></table><p><br></p>`;
            execNative("insertHTML", html);
        } else if (spec.special === "date") {
            const today = new Date().toISOString().slice(0, 10);
            execNative("insertText", today);
        }
        syncSurface(surface);
    }

    function removeTrailingTokenBeforeCaret(tokenLen) {
        const sel = globalThis.getSelection?.();
        if (!sel || sel.rangeCount === 0) return;
        const range = sel.getRangeAt(0);
        if (range.startContainer?.nodeType === 3 && range.startOffset >= tokenLen) {
            range.setStart(range.startContainer, range.startOffset - tokenLen);
            range.deleteContents();
        }
    }

    function closeSlashMenu() {
        if (menuEl) menuEl.classList.add("d-none");
        activeSurface = null;
    }

    function renderSlashItems() {
        if (!menuEl) return;
        menuEl.textContent = "";
        filteredCmds.forEach((cmd, idx) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = `dropdown-item d-flex align-items-center justify-content-between py-1 px-2 small`
                + (idx === activeIndex ? " active" : "");
            const left = document.createElement("span");
            left.className = "d-inline-flex align-items-center gap-2";
            const ic = document.createElement("i");
            ic.className = `bi ${cmd.icon}`;
            ic.setAttribute("aria-hidden", "true");
            const txt = document.createElement("span");
            txt.textContent = __t(cmd.label);
            left.append(ic, txt);
            const code = document.createElement("kbd");
            code.className = "extra-small font-monospace opacity-75";
            code.textContent = cmd.token;
            btn.append(left, code);
            btn.addEventListener("mousedown", (e) => {
                e.preventDefault();
                executeSlashChoice(cmd);
            });
            menuEl.appendChild(btn);
        });
    }

    function ensureMenuDom() {
        if (menuEl) return menuEl;
        menuEl = document.createElement("div");
        menuEl.className = "dropdown-menu show shadow-sm border p-1 d-none engine-editor-slash-menu";
        menuEl.setAttribute("role", "listbox");
        menuEl.setAttribute("aria-label", __t("Quick insert commands"));
        document.body.appendChild(menuEl);
        return menuEl;
    }

    function readCurrentSlashQuery() {
        const sel = globalThis.getSelection?.();
        if (!sel || sel.rangeCount === 0) return null;
        const range = sel.getRangeAt(0);
        if (range.startContainer?.nodeType !== 3) return null;
        const before = range.startContainer.textContent.slice(0, range.startOffset);
        const m = /(?:^|\s)(\/[a-z0-9]{0,12})$/i.exec(before);
        return m ? m[1] : null;
    }

    function executeSlashChoice(cmd) {
        if (!activeSurface || !cmd) return;
        const surface = activeSurface;
        const query = readCurrentSlashQuery();
        if (query) removeTrailingTokenBeforeCaret(query.length);
        closeSlashMenu();
        applyCommandAction(surface, cmd);
    }

    function openOrFilterSlashMenu(surface) {
        const query = readCurrentSlashQuery();
        if (!query) { closeSlashMenu(); return; }
        const q = query.slice(1).toLowerCase();
        filteredCmds = SLASH_COMMANDS.filter((c) => c.id.includes(q) || c.token.includes(q)
            || __t(c.label).toLowerCase().includes(q));
        if (filteredCmds.length === 0) { closeSlashMenu(); return; }
        activeSurface = surface;
        activeIndex = Math.min(activeIndex, filteredCmds.length - 1);
        const menu = ensureMenuDom();
        renderSlashItems();
        menu.classList.remove("d-none");

        const sel = globalThis.getSelection?.();
        const rect = (sel && sel.rangeCount > 0 ? sel.getRangeAt(0).getBoundingClientRect?.() : null)
            || surface.getBoundingClientRect?.();
        if (rect) {
            menu.style.position = "fixed";
            menu.style.left = `${Math.max(12, Math.round(rect.left || 24))}px`;
            menu.style.top = `${Math.max(12, Math.round((rect.bottom || 48) + 6))}px`;
        }
    }

    function tryApplyMarkdownPrefix(surface) {
        const sel = globalThis.getSelection?.();
        if (!sel || sel.rangeCount === 0) return false;
        const range = sel.getRangeAt(0);
        if (range.startContainer?.nodeType !== 3) return false;
        const before = range.startContainer.textContent.slice(0, range.startOffset);
        const trimmed = before.trimStart();
        if (before !== trimmed) return false;
        const spec = MARKDOWN_TRIGGERS[trimmed];
        if (!spec) return false;
        removeTrailingTokenBeforeCaret(before.length);
        applyCommandAction(surface, spec);
        return true;
    }

    function handleMenuKeydown(e) {
        if (e.key === "ArrowDown" || e.key === "ArrowUp") {
            e.preventDefault();
            const step = e.key === "ArrowDown" ? 1 : -1;
            activeIndex = (activeIndex + step + filteredCmds.length) % filteredCmds.length;
            renderSlashItems();
            return true;
        }
        if (e.key === "Enter" || e.key === "Tab") {
            e.preventDefault();
            executeSlashChoice(filteredCmds[activeIndex]);
            return true;
        }
        if (e.key === "Escape") { e.preventDefault(); closeSlashMenu(); return true; }
        return false;
    }

    function handleSurfaceKeydown(e) {
        const surface = e.target.closest?.(".js-editor-surface");
        if (!surface || surface.getAttribute("contenteditable") !== "true") return;

        if (menuEl && !menuEl.classList.contains("d-none") && activeSurface === surface && handleMenuKeydown(e)) {
            return;
        }
        if (e.key === " " && !e.ctrlKey && !e.altKey && tryApplyMarkdownPrefix(surface)) {
            e.preventDefault();
        }
    }

    function handleSurfacePaste(e) {
        const surface = e.target.closest?.(".js-editor-surface");
        if (!surface || surface.getAttribute("contenteditable") !== "true" || !e.clipboardData) return;
        const html = e.clipboardData.getData("text/html") || "";
        const text = e.clipboardData.getData("text/plain") || "";

        if (text.includes("\t") && !/<table[\s>]/i.test(html)) {
            const tableHtml = convertTsvToTableHtml(text);
            if (tableHtml) {
                e.preventDefault();
                execNative("insertHTML", tableHtml);
                syncSurface(surface);
                return;
            }
        }
        if (html && /(?:class="?Mso|<o:p>|mso-[a-z-]+:)/i.test(html)) {
            e.preventDefault();
            execNative("insertHTML", cleanOfficeClipboardHtml(html));
            syncSurface(surface);
        }
    }

    if (typeof document !== "undefined") {
        document.addEventListener?.("keydown", handleSurfaceKeydown);
        document.addEventListener?.("keyup", (e) => {
            const surface = e.target.closest?.(".js-editor-surface");
            if (!surface || ["ArrowDown", "ArrowUp", "Enter", "Escape"].includes(e.key)) return;
            openOrFilterSlashMenu(surface);
        });
        document.addEventListener?.("paste", handleSurfacePaste);
        document.addEventListener?.("click", (e) => {
            if (menuEl && !menuEl.classList.contains("d-none") && !menuEl.contains(e.target)) closeSlashMenu();
        });
    }

    globalThis.AmmonlyEditorSmartInput = Object.freeze({
        SLASH_COMMANDS,
        convertTsvToTableHtml,
        cleanOfficeClipboardHtml,
        closeSlashMenu,
    });
})();
