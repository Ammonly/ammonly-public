/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-compose.js
 * @description Compose drawer controls, HTML sanitizer, cursor-level template insertion, and WYSIWYG editor.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (str) => globalThis.AmmonlyUtils.escapeHtml(str);
    let lastEditorRange = null;

    function rememberEditorRange() {
        const editor = document.getElementById("compose-editor-body");
        const sel = globalThis.getSelection?.();
        if (editor && sel && sel.rangeCount > 0) {
            const range = sel.getRangeAt(0);
            if (editor.contains(range.commonAncestorContainer)) lastEditorRange = range.cloneRange();
        }
    }

    function setSanitizedHtml(targetEl, rawHtml) {
        if (!targetEl) return;
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren();
            return;
        }
        if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
            globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawHtml);
        } else {
            targetEl.textContent = rawHtml;
        }
    }

    function sanitizeRichHtml(rawHtml) {
        return globalThis.AmmonlyHtmlSanitizer?.sanitizeRichHtml
            ? globalThis.AmmonlyHtmlSanitizer.sanitizeRichHtml(rawHtml)
            : escapeHtml(rawHtml);
    }

    function syncComposeEditorInputs() {
        const editor = document.getElementById("compose-editor-body");
        const source = document.getElementById("compose-source-body");
        const plain = document.getElementById("compose-plaintext-body");
        const fmt = document.getElementById("compose-editor-format");
        const htmlInput = document.getElementById("compose-body-html");
        const textInput = document.getElementById("compose-body-text");
        if (!editor || !htmlInput || !textInput) return;
        if (fmt?.value === "text" && plain) {
            textInput.value = plain.value || "";
            htmlInput.value = escapeHtml(textInput.value).replaceAll("\n", "<br>");
            return;
        }
        if (editor.classList.contains("d-none") && source) setSanitizedHtml(editor, source.value);
        else if (source) source.value = editor.innerHTML;
        htmlInput.value = editor.innerHTML;
        textInput.value = editor.innerText || editor.textContent || "";
    }

    function sanitizeLinkUrl(rawUrl) {
        const trimmed = typeof rawUrl === "string" ? rawUrl.trim() : "";
        if (!trimmed || /[\u0000-\u001F\u007F\\]/.test(trimmed)) return "";
        if (/^\/(?![/\\])[^\u0000-\u001F\u007F\\]*$/.test(trimmed)) return trimmed;
        if (/^(?:mailto:[^\s<>]+|tel:[+\d().\-\s]+)$/i.test(trimmed)) return trimmed;
        if (/^https?:\/\//i.test(trimmed)) {
            try {
                const p = new URL(trimmed).protocol;
                return p === "https:" || p === "http:" ? trimmed : "";
            } catch {
                return "";
            }
        }
        return "";
    }

    function applyComposeLink(rawUrl, savedRange = null) {
        const safeUrl = sanitizeLinkUrl(rawUrl);
        if (!safeUrl) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "warning", __t("Invalid URL. Allowed: https://, http://, mailto:, tel:, or /path.")
            );
            return false;
        }
        document.getElementById("compose-editor-body")?.focus?.();
        const sel = savedRange && typeof globalThis.getSelection === "function" ? globalThis.getSelection() : null;
        if (sel && savedRange) {
            sel.removeAllRanges?.();
            sel.addRange?.(savedRange);
        }
        document.execCommand("createLink", false, safeUrl);
        syncComposeEditorInputs();
        return true;
    }

    function openComposeLinkPopover(triggerBtn) {
        document.querySelectorAll?.(".js-compose-link-popover").forEach((el) => el.remove());
        const sel = globalThis.getSelection?.();
        const savedRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
        const popover = document.createElement("div");
        popover.className = "js-compose-link-popover card shadow-sm border p-2 position-fixed";
        const rect = triggerBtn?.getBoundingClientRect?.() || { bottom: 72, left: 72 };
        Object.assign(popover.style, {
            zIndex: "1085", width: "280px",
            top: `${Math.round(rect.bottom + 6)}px`, left: `${Math.round(rect.left)}px`,
        });
        const input = Object.assign(document.createElement("input"), {
            type: "url", className: "form-control form-control-sm mb-2 js-link-url-input", value: "https://",
        });
        input.setAttribute("aria-label", __t("Enter URL address:"));
        const actions = Object.assign(document.createElement("div"), { className: "d-flex justify-content-end gap-1" });
        const cancelBtn = Object.assign(document.createElement("button"), {
            type: "button", className: "btn btn-sm btn-ghost-secondary js-link-cancel-btn", textContent: __t("Cancel"),
        });
        const applyBtn = Object.assign(document.createElement("button"), {
            type: "button", className: "btn btn-sm btn-primary js-link-apply-btn", textContent: __t("Insert"),
        });
        cancelBtn.addEventListener("click", () => popover.remove());
        applyBtn.addEventListener("click", () => {
            if (applyComposeLink(input.value, savedRange)) popover.remove();
        });
        actions.append(cancelBtn, applyBtn);
        popover.append(input, actions);
        document.body?.appendChild(popover);
        input.focus?.();
        return popover;
    }

    function handleComposeAddLink(e) {
        const addLinkBtn = e.target instanceof Element ? e.target.closest("#btn-compose-add-link") : null;
        if (!addLinkBtn) return;
        e.preventDefault();
        const presetUrl = addLinkBtn.getAttribute("data-link-url");
        if (presetUrl) applyComposeLink(presetUrl);
        else openComposeLinkPopover(addLinkBtn);
    }

    function handleComposeInsertTable(e) {
        const tableBtn = e.target instanceof Element ? e.target.closest("[data-action='insert-table']") : null;
        if (!tableBtn) return;
        e.preventDefault();
        const rows = Number.parseInt(tableBtn.getAttribute("data-rows") || "2", 10);
        const cols = Number.parseInt(tableBtn.getAttribute("data-cols") || "2", 10);
        const cell = '<td style="border: 1px solid #ced4da; padding: 6px;">&nbsp;</td>'.repeat(cols);
        const rowHtml = ("<tr>" + cell + "</tr>").repeat(rows);
        const tableHtml = '<table class="table table-bordered my-2" '
            + 'style="width: 100%; border-collapse: collapse;"><tbody>' + rowHtml + "</tbody></table><p><br></p>";
        document.getElementById("compose-editor-body")?.focus();
        document.execCommand("insertHTML", false, tableHtml);
        syncComposeEditorInputs();
    }

    function handleComposeInsertEmoji(e) {
        const emojiBtn = e.target instanceof Element ? e.target.closest("[data-action='insert-emoji']") : null;
        const emoji = emojiBtn?.getAttribute("data-emoji");
        if (emojiBtn && emoji) {
            e.preventDefault();
            document.getElementById("compose-editor-body")?.focus();
            document.execCommand("insertText", false, emoji);
            syncComposeEditorInputs();
        }
    }

    function insertTemplateHtmlAtCursorOrAboveSignature(editor, cleanHtml) {
        const holder = document.createElement("div");
        setSanitizedHtml(holder, cleanHtml);
        const frag = document.createDocumentFragment();
        while (holder.firstChild) frag.appendChild(holder.firstChild);

        if (lastEditorRange && editor.contains(lastEditorRange.commonAncestorContainer)) {
            lastEditorRange.deleteContents();
            lastEditorRange.insertNode(frag);
            lastEditorRange.collapse(false);
            return;
        }
        const anchor = editor.querySelector("#compose-active-signature, blockquote");
        if (anchor?.parentNode === editor) {
            editor.insertBefore(frag, anchor);
        } else {
            editor.appendChild(frag);
        }
    }

    function insertEmailTemplate(tplHtml, customSubj = "") {
        if (customSubj) {
            const subjInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-subject"));
            if (subjInput && !subjInput.value.trim()) subjInput.value = customSubj;
        }
        const fmt = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-editor-format"));
        const plain = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("compose-plaintext-body"));
        const cleanHtml = sanitizeRichHtml(tplHtml);
        if (fmt?.value === "text" && plain) {
            const tmp = document.createElement("div");
            setSanitizedHtml(tmp, cleanHtml);
            const txt = (tmp.textContent || "").trim();
            const start = typeof plain.selectionStart === "number" ? plain.selectionStart : 0;
            const end = typeof plain.selectionEnd === "number" ? plain.selectionEnd : start;
            plain.value = plain.value.slice(0, start) + txt + plain.value.slice(end);
            syncComposeEditorInputs();
            return;
        }
        const editor = document.getElementById("compose-editor-body");
        if (editor) {
            insertTemplateHtmlAtCursorOrAboveSignature(editor, cleanHtml);
            syncComposeEditorInputs();
        }
    }

    function handleComposeInsertTemplate(e) {
        const tplBtn = e.target instanceof Element ? e.target.closest(".btn-insert-email-template") : null;
        if (!tplBtn) return;
        e.preventDefault();
        const customHtml = tplBtn.getAttribute("data-template-html");
        const customSubj = tplBtn.getAttribute("data-template-subject") || "";
        const code = tplBtn.getAttribute("data-template-code");
        const fallbackTemplates = {
            TICKET_REPLY_CANNER:
                `<p>${__t("Dear Sir or Madam,")}</p><p>${__t("Thank you for contacting technical support.")}</p>`
                + `<div style='background-color:#f8fafc;border-left:4px solid #3b82f6;padding:12px;'>`
                + `${__t("[Enter solution details here]")}</div>`
                + `<p>${__t("If you have any questions, please reply to this message.")}</p>`,
            ONBOARDING_WELCOME:
                `<p>${__t("Hello,")}</p><p>${
                    __t("Welcome to our partner network! We look forward to working together.")
                }</p><p>${__t("Please let us know if you have any questions.")}</p>`,
            USER_WELCOME:
                `<p>${__t("Hello,")}</p><p>${__t("Your system account has been successfully activated.")}</p>`,
        };
        const tplHtml = customHtml
            || fallbackTemplates[code]
            || `<p>${escapeHtml(__t("Selected template:"))} ${escapeHtml(code || "")}</p>`;
        insertEmailTemplate(tplHtml, customSubj);
    }

    function handleComposeToggleSource(e) {
        const toggleBtn = e.target instanceof Element ? e.target.closest("[data-action='toggle-source-mode']") : null;
        const editor = toggleBtn ? document.getElementById("compose-editor-body") : null;
        const source = toggleBtn ? document.getElementById("compose-source-body") : null;
        if (!toggleBtn || !editor || !source) return;
        e.preventDefault();
        const showEditor = editor.classList.contains("d-none");
        if (showEditor) setSanitizedHtml(editor, source.value);
        else source.value = editor.innerHTML;
        source.classList.toggle("d-none", showEditor);
        editor.classList.toggle("d-none", !showEditor);
        toggleBtn.classList.toggle("btn-primary", !showEditor);
        toggleBtn.classList.toggle("btn-ghost-secondary", showEditor);
        (showEditor ? editor : source).focus();
        syncComposeEditorInputs();
    }

    function handleComposeToggleCcBcc(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        const map = [
            ["[data-action='toggle-cc']", "compose-cc-row", "compose-cc-typeahead", "compose-cc"],
            ["[data-action='toggle-bcc']", "compose-bcc-row", "compose-bcc-typeahead", "compose-bcc"],
            [
                "[data-action='toggle-reply-to']",
                "compose-reply-to-row",
                "compose-reply-to-input",
                "compose-reply-to-input",
            ],
        ];
        for (const [sel, rowId, typeId, fbId] of map) {
            if (target.closest(sel)) {
                e.preventDefault();
                const row = document.getElementById(rowId);
                if (row && !row.classList.toggle("d-none")) {
                    (document.getElementById(typeId) || document.getElementById(fbId))?.focus();
                }
                return;
            }
        }
    }

    function handleComposeClearAttachments(e) {
        const target = e.target instanceof Element ? e.target : null;
        const removePreloadedBtn = target ? target.closest("[data-action='remove-preloaded-chip']") : null;
        if (removePreloadedBtn) {
            e.preventDefault();
            removePreloadedBtn.closest(".js-preloaded-att-chip")?.remove();
            const list = document.getElementById("compose-attachments-list");
            const countEl = document.getElementById("compose-att-count");
            const remaining = list ? list.children.length : 0;
            if (countEl) countEl.textContent = String(remaining);
            if (remaining === 0) document.getElementById("compose-attachments-shelf")?.classList.add("d-none");
            return;
        }
        if (target?.closest("#btn-clear-attachments")) {
            e.preventDefault();
            const fileInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-file-input"));
            if (fileInput) fileInput.value = "";
            document.getElementById("compose-attachments-shelf")?.classList.add("d-none");
            document.getElementById("compose-attachments-list")?.replaceChildren();
        }
    }

    function hydrateComposeInitialBody() {
        const editor = document.getElementById("compose-editor-body");
        const initialBodyEl = document.getElementById("compose-initial-body");
        if (editor && initialBodyEl && editor.dataset.hydrated !== "1") {
            editor.dataset.hydrated = "1";
            lastEditorRange = null;
            setSanitizedHtml(editor, initialBodyEl.value || "");
            syncComposeEditorInputs();
        }
    }

    function applyComposeSelectCommand(selectCmd) {
        const cmd = selectCmd.getAttribute("data-select-command");
        const val = selectCmd.value;
        const editor = cmd && val ? document.getElementById("compose-editor-body") : null;
        if (!editor) return;
        editor.focus();
        document.execCommand(cmd, false, cmd === "formatBlock" ? "<" + val + ">" : val);
        syncComposeEditorInputs();
    }

    function buildAttachmentChip(file) {
        const chip = Object.assign(document.createElement("div"), {
            className: "badge bg-body text-body border d-inline-flex align-items-center "
                + "gap-1.5 p-1.5 px-2 shadow-xs js-uploaded-att-chip",
        });
        const fileIcon = Object.assign(document.createElement("i"), { className: "bi bi-file-earmark text-primary" });
        const nameSpan = Object.assign(document.createElement("span"), {
            className: "text-truncate", textContent: file.name,
        });
        nameSpan.style.maxWidth = "160px";
        const sizeSpan = Object.assign(document.createElement("span"), {
            className: "text-muted extra-small", textContent: ` (${(file.size / (1024 * 1024)).toFixed(2)} MB)`,
        });
        chip.append(fileIcon, nameSpan, sizeSpan);
        return chip;
    }

    function renderComposeAttachmentChips(fileInput) {
        const shelf = document.getElementById("compose-attachments-shelf");
        const list = document.getElementById("compose-attachments-list");
        if (!shelf || !list) return;
        list.querySelectorAll(".js-uploaded-att-chip").forEach((el) => el.remove());
        const files = fileInput.files ? Array.from(fileInput.files) : [];
        const total = list.querySelectorAll(".js-preloaded-att-chip").length + files.length;
        const countEl = document.getElementById("compose-att-count");
        if (countEl) countEl.textContent = String(total);
        shelf.classList.toggle("d-none", total === 0);
        files.forEach((f) => list.appendChild(buildAttachmentChip(f)));
    }

    function initComposeDrawerControls() {
        hydrateComposeInitialBody();
        ["htmx:afterSwap", "htmx:load"].forEach((ev) => document.addEventListener(ev, hydrateComposeInitialBody));
        ["keyup", "mouseup"].forEach((ev) => document.addEventListener(ev, rememberEditorRange));
        document.addEventListener("click", (e) => {
            [
                handleComposeAddLink, handleComposeInsertTable, handleComposeInsertEmoji,
                handleComposeInsertTemplate, handleComposeToggleSource, handleComposeToggleCcBcc,
                handleComposeClearAttachments,
            ].forEach((fn) => fn(e));
        });
        document.addEventListener("change", (e) => {
            const target = e.target instanceof Element ? e.target : null;
            const selectCmd = target?.closest("[data-select-command]");
            if (selectCmd) {
                applyComposeSelectCommand(selectCmd);
                return;
            }
            const fileInput = target?.closest("#compose-file-input");
            if (fileInput) renderComposeAttachmentChips(fileInput);
        });
        document.addEventListener("input", (e) => {
            const target = e.target instanceof Element ? e.target : null;
            const colorInput = target?.closest("[data-color-command]");
            if (colorInput) {
                const cmd = colorInput.getAttribute("data-color-command");
                const editor = cmd && colorInput.value ? document.getElementById("compose-editor-body") : null;
                if (editor) {
                    editor.focus();
                    document.execCommand(cmd, false, colorInput.value);
                    syncComposeEditorInputs();
                }
                return;
            }
            if (target?.id === "compose-editor-body" || target?.id === "compose-source-body") syncComposeEditorInputs();
        });
    }

    root.AmmonlyWebmailCompose = {
        escapeHtml, setSanitizedHtml, sanitizeRichHtml, sanitizeLinkUrl,
        applyComposeLink, openComposeLinkPopover, insertEmailTemplate,
        hydrateComposeInitialBody, syncComposeEditorInputs,
        syncInputs: syncComposeEditorInputs, initComposeDrawerControls, init: initComposeDrawerControls,
    };
})(globalThis);
