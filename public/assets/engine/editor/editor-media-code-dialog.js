/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/editor/editor-media-code-dialog.js
 * @description Accessible, pure-DOM Bootstrap modal dialogs for inserting syntax-highlighted Code / Console
 *              blocks, YouTube Lite Video shortcodes, and validated URLs into WYSIWYG & CMS Studio editors.
 *              Zero blocking prompt()/alert() calls and zero innerHTML sinks.
 */
(function (root) {
    const LANGUAGES = [
        ["console", "Console / Terminal ($ prompt)", "$"],
        ["powershell", "PowerShell (PS> prompt)", "PS>"],
        ["bash", "Bash / Shell Script", ""],
        ["php", "PHP", ""],
        ["javascript", "JavaScript", ""],
        ["typescript", "TypeScript", ""],
        ["sql", "SQL / MariaDB", ""],
        ["json", "JSON", ""],
        ["yaml", "YAML", ""],
        ["nginx", "Nginx / Server Config", ""],
        ["dockerfile", "Dockerfile / Compose", ""],
        ["html", "HTML / Twig", ""],
        ["css", "CSS", ""],
        ["text", "Plain Text", ""],
    ];

    const t = (key, fb) => {
        const out = root.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    function el(tag, cls, text) {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    const escapeHtml = (val) => {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        const box = { innerHTML: "" };
        globalThis.AmmonlyDom.setChildren(box, [String(val ?? "")]);
        return box.innerHTML;
    };

    function parseDurationSeconds(rawVal) {
        const str = String(rawVal || "").trim().toLowerCase();
        if (!str) return 0;
        if (/^\d+$/.test(str)) return Math.min(86400, Number.parseInt(str, 10));
        const match = /^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s?)?$/.exec(str);
        if (!match) return 0;
        const total = (Number(match[1] || 0) * 3600) + (Number(match[2] || 0) * 60) + Number(match[3] || 0);
        return Math.min(86400, Math.max(0, total));
    }

    function extractVideoIdAndStart(rawInput) {
        const trimmed = String(rawInput || "").trim();
        if (/^[A-Za-z0-9_-]{11}$/.test(trimmed)) {
            return { id: trimmed, start: 0 };
        }
        try {
            const parsed = new URL(trimmed);
            if (parsed.protocol !== "https:" && parsed.protocol !== "http:") return null;
            const queryId = parsed.searchParams.get("v") || "";
            const segments = parsed.pathname.split("/").filter(Boolean);
            let candidate = /^[A-Za-z0-9_-]{11}$/.test(queryId) ? queryId : "";
            if (!candidate && segments.length >= 2 && ["embed", "shorts", "v", "live"].includes(segments[0])) {
                candidate = segments[1];
            } else if (!candidate && segments.length === 1) {
                candidate = segments[0];
            }
            if (!/^[A-Za-z0-9_-]{11}$/.test(candidate)) return null;
            const rawStart = parsed.searchParams.get("start") || parsed.searchParams.get("t") || "";
            return { id: candidate, start: parseDurationSeconds(rawStart) };
        } catch {
            return null;
        }
    }

    function buildCodeBlockHtml({ lang, title, code }) {
        const entry = LANGUAGES.find((item) => item[0] === lang) || LANGUAGES[0];
        const cleanLang = entry[0];
        const promptTok = entry[2];
        const cleanTitle = String(title || "").trim().replace(/[^\p{L}\p{N}\s._/:+-]/gu, "").slice(0, 100);
        const titleAttr = cleanTitle !== "" ? ` data-code-title="${escapeHtml(cleanTitle)}"` : "";
        const promptAttr = promptTok !== "" ? ` data-code-prompt="${escapeHtml(promptTok)}"` : "";
        const escapedCode = escapeHtml(String(code || "").replaceAll("\r\n", "\n"));
        return `<pre class="cms-code-pre" data-code-lang="${cleanLang}"${titleAttr}${promptAttr}>`
            + `<code class="language-${cleanLang}">${escapedCode}</code></pre><p><br></p>`;
    }

    function buildVideoShortcodeHtml({ id, title, start }) {
        if (!/^[A-Za-z0-9_-]{11}$/.test(String(id || ""))) return "";
        const cleanTitle = String(title || "")
            .replaceAll('"', "'")
            .replace(/[{}<>]/g, "")
            .trim()
            .slice(0, 140) || "Video tutorial";
        const startNum = Math.max(0, Math.min(86400, Number.parseInt(String(start || "0"), 10) || 0));
        const startPart = startNum > 0 ? ` start=${startNum}` : "";
        return `<p>{{ video:youtube id="${id}" title="${escapeHtml(cleanTitle)}"${startPart} }}</p>`;
    }

    function mountDialogShell(dialogTitle, bodyNodes, submitLabel, onSubmit) {
        document.querySelectorAll(".js-ammonly-editor-dialog").forEach((n) => n.remove());
        const backdrop = el(
            "div",
            "modal fade show d-block js-ammonly-editor-dialog bg-dark bg-opacity-50"
        );
        backdrop.tabIndex = -1;
        backdrop.setAttribute("role", "dialog");
        backdrop.setAttribute("aria-modal", "true");

        const dialog = el("div", "modal-dialog modal-dialog-centered");
        const content = el("div", "modal-content shadow-lg");
        const header = el("div", "modal-header py-2.5");
        const h5 = el("h5", "modal-title h6 fw-bold mb-0", dialogTitle);
        const closeBtn = el("button", "btn-close");
        closeBtn.type = "button";
        closeBtn.setAttribute("aria-label", t("Close", "Close"));
        header.append(h5, closeBtn);

        const body = el("div", "modal-body");
        const errAlert = el("div", "alert alert-danger py-1.5 px-2.5 small d-none mb-2");
        body.append(errAlert, ...bodyNodes);

        const footer = el("div", "modal-footer py-2");
        const cancelBtn = el("button", "btn btn-sm btn-ghost-secondary", t("Cancel", "Cancel"));
        cancelBtn.type = "button";
        const okBtn = el("button", "btn btn-sm btn-primary", submitLabel);
        okBtn.type = "button";
        footer.append(cancelBtn, okBtn);

        const close = () => backdrop.remove();
        const showError = (msg) => {
            errAlert.textContent = msg;
            errAlert.classList.remove("d-none");
        };
        closeBtn.addEventListener("click", close);
        cancelBtn.addEventListener("click", close);
        backdrop.addEventListener("click", (ev) => {
            if (ev.target === backdrop) close();
        });
        backdrop.addEventListener("keydown", (ev) => {
            if (ev.key === "Escape") {
                ev.preventDefault();
                close();
            }
        });
        okBtn.addEventListener("click", () => {
            if (onSubmit(showError) !== false) close();
        });

        content.append(header, body, footer);
        dialog.appendChild(content);
        backdrop.appendChild(dialog);
        document.body?.appendChild(backdrop);
        return backdrop;
    }

    function labeledField(labelText, controlEl) {
        const wrap = el("div", "mb-2.5");
        const lbl = el("label", "form-label small fw-semibold mb-1", labelText);
        wrap.append(lbl, controlEl);
        return wrap;
    }

    function openCodeBlockDialog(onInsertHtml) {
        const langSelect = el("select", "form-select form-select-sm js-code-lang");
        LANGUAGES.forEach(([code, label]) => {
            const opt = el("option", "", t(label, label));
            opt.value = code;
            langSelect.appendChild(opt);
        });
        const titleInput = el("input", "form-control form-control-sm js-code-title");
        titleInput.type = "text";
        titleInput.placeholder = t("Optional filename or caption (e.g. bin/install)", "Optional filename or caption");

        const codeArea = el("textarea", "form-control font-monospace small js-code-body");
        codeArea.rows = 8;
        codeArea.placeholder = "$ php bin/install --profile=shop";

        const modal = mountDialogShell(
            t("Insert Code or Console Block", "Insert Code or Console Block"),
            [
                labeledField(t("Syntax / Mode", "Syntax / Mode"), langSelect),
                labeledField(t("Header / Filename (optional)", "Header / Filename (optional)"), titleInput),
                labeledField(t("Source Code or Terminal Commands", "Source Code or Terminal Commands"), codeArea),
            ],
            t("Insert Code Block", "Insert Code Block"),
            (showError) => {
                if (codeArea.value.trim() === "") {
                    showError(t("Please paste or type code before inserting.", "Please enter code."));
                    codeArea.focus();
                    return false;
                }
                onInsertHtml(buildCodeBlockHtml({
                    lang: langSelect.value,
                    title: titleInput.value,
                    code: codeArea.value,
                }));
                return true;
            }
        );
        codeArea.focus?.();
        return modal;
    }

    function openYoutubeDialog(onInsertHtml) {
        const urlInput = el("input", "form-control form-control-sm js-yt-url");
        urlInput.type = "text";
        urlInput.placeholder = t("Paste YouTube video link or 11-character ID", "Paste video link or 11-char ID");

        const titleInput = el("input", "form-control form-control-sm js-yt-title");
        titleInput.type = "text";
        titleInput.placeholder = t("Accessible video title (for screen readers & Google SEO)", "Video title");

        const startInput = el("input", "form-control form-control-sm js-yt-start");
        startInput.type = "number";
        startInput.min = "0";
        startInput.max = "86400";
        startInput.value = "0";

        const modal = mountDialogShell(
            t("Insert YouTube Video (Lite GDPR Facade)", "Insert YouTube Video (Lite GDPR Facade)"),
            [
                labeledField(t("YouTube URL or Video ID", "YouTube URL or Video ID"), urlInput),
                labeledField(t("Video Title", "Video Title"), titleInput),
                labeledField(t("Start at second (optional)", "Start at second (optional)"), startInput),
            ],
            t("Insert Video", "Insert Video"),
            (showError) => {
                const parsed = extractVideoIdAndStart(urlInput.value);
                if (!parsed) {
                    showError(t("Enter a valid YouTube link or 11-character video ID.", "Invalid YouTube ID."));
                    urlInput.focus();
                    return false;
                }
                const manualStart = Number.parseInt(startInput.value || "0", 10) || 0;
                onInsertHtml(buildVideoShortcodeHtml({
                    id: parsed.id,
                    title: titleInput.value,
                    start: manualStart > 0 ? manualStart : parsed.start,
                }));
                return true;
            }
        );
        urlInput.focus?.();
        return modal;
    }

    function openUrlDialog(opts, onConfirmUrl) {
        const urlInput = el("input", "form-control form-control-sm js-url-dialog-input");
        urlInput.type = "text";
        urlInput.value = opts?.initialValue || "https://";
        const modal = mountDialogShell(
            opts?.title || t("Insert URL", "Insert URL"),
            [labeledField(opts?.label || t("Target URL", "Target URL"), urlInput)],
            t("Insert", "Insert"),
            (showError) => {
                const val = urlInput.value.trim();
                if (!val) {
                    showError(t("Please enter a valid URL.", "Please enter a valid URL."));
                    return false;
                }
                return onConfirmUrl(val, showError) !== false;
            }
        );
        urlInput.focus?.();
        return modal;
    }

    root.AmmonlyEditorMediaDialogs = {
        LANGUAGES,
        extractVideoIdAndStart,
        buildCodeBlockHtml,
        buildVideoShortcodeHtml,
        openCodeBlockDialog,
        openYoutubeDialog,
        openUrlDialog,
    };
})(globalThis);
