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
        if (!rawHtml || typeof rawHtml !== "string") { targetEl.replaceChildren(); return; }
        if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
            globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawHtml);
        } else targetEl.textContent = rawHtml;
    }

    const sanitizeRichHtml = (rawHtml) => (
        globalThis.AmmonlyHtmlSanitizer?.sanitizeRichHtml
            ? globalThis.AmmonlyHtmlSanitizer.sanitizeRichHtml(rawHtml) : escapeHtml(rawHtml)
    );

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
            } catch { return ""; }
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
        if (sel && savedRange) { sel.removeAllRanges?.(); sel.addRange?.(savedRange); }
        document.execCommand("createLink", false, safeUrl);
        syncComposeEditorInputs();
        return true;
    }

    function openComposeLinkPopover(triggerBtn) {
        document.querySelectorAll?.(".js-compose-link-popover").forEach((el) => el.remove());
        const sel = globalThis.getSelection?.();
        const savedRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
        const popover = Object.assign(document.createElement("div"), {
            className: "js-compose-link-popover card shadow-sm border p-2 position-fixed",
        });
        const rect = triggerBtn?.getBoundingClientRect?.() || { bottom: 72, left: 72 };
        Object.assign(popover.style, {
            zIndex: "1085", width: "280px", top: `${Math.round(rect.bottom + 6)}px`, left: `${Math.round(rect.left)}px`,
        });
        const input = Object.assign(document.createElement("input"), {
            type: "url", className: "form-control form-control-sm mb-2 js-link-url-input", value: "https://",
        });
        input.setAttribute("aria-label", __t("Enter URL address:"));
        const actions = Object.assign(document.createElement("div"), { className: "d-flex justify-content-end gap-1" });
        const mkBtn = (cls, txt) => Object.assign(document.createElement("button"), {
            type: "button", className: cls, textContent: txt,
        });
        const cancelBtn = mkBtn("btn btn-sm btn-ghost-secondary js-link-cancel-btn", __t("Cancel"));
        const applyBtn = mkBtn("btn btn-sm btn-primary js-link-apply-btn", __t("Insert"));
        cancelBtn.addEventListener("click", () => popover.remove());
        applyBtn.addEventListener("click", () => { if (applyComposeLink(input.value, savedRange)) popover.remove(); });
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
        if (presetUrl) applyComposeLink(presetUrl); else openComposeLinkPopover(addLinkBtn);
    }

    function handleComposeInsertTable(e) {
        const tableBtn = e.target instanceof Element ? e.target.closest("[data-action='insert-table']") : null;
        if (!tableBtn) return;
        e.preventDefault();
        const rows = Number.parseInt(tableBtn.getAttribute("data-rows") || "2", 10);
        const cols = Number.parseInt(tableBtn.getAttribute("data-cols") || "2", 10);
        const cell = '<td style="border: 1px solid #ced4da; padding: 6px;">&nbsp;</td>'.repeat(cols);
        const tableHtml = '<table class="table table-bordered my-2" style="width: 100%; border-collapse: collapse;">'
            + "<tbody>" + ("<tr>" + cell + "</tr>").repeat(rows) + "</tbody></table><p><br></p>";
        document.getElementById("compose-editor-body")?.focus();
        document.execCommand("insertHTML", false, tableHtml);
        syncComposeEditorInputs();
    }

    function handleComposeInsertEmoji(e) {
        const emojiBtn = e.target instanceof Element ? e.target.closest("[data-action='insert-emoji']") : null;
        const emoji = emojiBtn?.getAttribute("data-emoji");
        if (!emojiBtn || !emoji) return;
        e.preventDefault();
        document.getElementById("compose-editor-body")?.focus();
        document.execCommand("insertText", false, emoji);
        syncComposeEditorInputs();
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
        if (anchor?.parentNode === editor) editor.insertBefore(frag, anchor); else editor.appendChild(frag);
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
        const code = tplBtn.getAttribute("data-template-code");
        const fallback = {
            TICKET_REPLY_CANNER: `<p>${__t("Dear Sir or Madam,")}</p><p>${
                __t("Thank you for contacting technical support.")
            }</p><div style='background-color:#f8fafc;border-left:4px solid #3b82f6;padding:12px;'>${
                __t("[Enter solution details here]")
            }</div><p>${__t("If you have any questions, please reply to this message.")}</p>`,
            ONBOARDING_WELCOME: `<p>${__t("Hello,")}</p><p>${
                __t("Welcome to our partner network! We look forward to working together.")
            }</p><p>${__t("Please let us know if you have any questions.")}</p>`,
            USER_WELCOME: `<p>${__t("Hello,")}</p><p>${
                __t("Your system account has been successfully activated.")
            }</p>`,
        };
        const tplHtml = tplBtn.getAttribute("data-template-html") || fallback[code]
            || `<p>${escapeHtml(__t("Selected template:"))} ${escapeHtml(code || "")}</p>`;
        insertEmailTemplate(tplHtml, tplBtn.getAttribute("data-template-subject") || "");
    }

    function handleComposeToggleSource(e) {
        const toggleBtn = e.target instanceof Element ? e.target.closest("[data-action='toggle-source-mode']") : null;
        const editor = toggleBtn ? document.getElementById("compose-editor-body") : null;
        const source = toggleBtn ? document.getElementById("compose-source-body") : null;
        if (!toggleBtn || !editor || !source) return;
        e.preventDefault();
        const showEditor = editor.classList.contains("d-none");
        if (showEditor) setSanitizedHtml(editor, source.value); else source.value = editor.innerHTML;
        source.classList.toggle("d-none", showEditor);
        editor.classList.toggle("d-none", !showEditor);
        toggleBtn.classList.toggle("btn-primary", !showEditor);
        toggleBtn.classList.toggle("btn-ghost-secondary", showEditor);
        (showEditor ? editor : source).focus();
        syncComposeEditorInputs();
    }

    function resetCollapsedRecipientRow(rowId) {
        if (rowId === "compose-cc-row" || rowId === "compose-bcc-row") {
            const prefix = rowId === "compose-cc-row" ? "compose-cc" : "compose-bcc";
            document.getElementById(prefix + "-chips-wrapper")?.replaceChildren?.();
            [prefix, prefix + "-typeahead"].forEach((id) => {
                const el = /** @type {HTMLInputElement|null} */ (document.getElementById(id));
                if (el) el.value = "";
            });
        } else if (rowId === "compose-reply-to-row") {
            const replyIn = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-reply-to-input"));
            if (replyIn) replyIn.value = "";
        }
    }

    function handleComposeToggleCcBcc(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        const map = [
            ["[data-action='toggle-cc']", "compose-cc-row", "btn-toggle-compose-cc", "compose-cc-typeahead"],
            ["[data-action='toggle-bcc']", "compose-bcc-row", "btn-toggle-compose-bcc", "compose-bcc-typeahead"],
            ["[data-action='toggle-reply-to']", "compose-reply-to-row", "btn-toggle-compose-reply-to",
                "compose-reply-to-input"],
        ];
        for (const [sel, rowId, btnId, focusId] of map) {
            if (target.closest(sel)) {
                e.preventDefault();
                const row = document.getElementById(rowId);
                if (!row) return;
                const isHidden = row.classList.toggle("d-none");
                document.getElementById(btnId)?.classList?.toggle?.("d-none", !isHidden);
                if (!isHidden) document.getElementById(focusId)?.focus?.(); else resetCollapsedRecipientRow(rowId);
                return;
            }
        }
    }

    function removeUploadedFileAtIndex(idx) {
        const fileInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-file-input"));
        if (!fileInput?.files) return;
        if (typeof DataTransfer === "function") {
            const dt = new DataTransfer();
            Array.from(fileInput.files).forEach((f, i) => { if (i !== idx) dt.items.add(f); });
            fileInput.files = dt.files;
        } else fileInput.value = "";
        renderComposeAttachmentChips(fileInput);
    }

    function handleComposeClearAttachments(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        const removeUploadedBtn = target.closest("[data-action='remove-uploaded-chip']");
        if (removeUploadedBtn) {
            e.preventDefault();
            removeUploadedFileAtIndex(Number.parseInt(removeUploadedBtn.getAttribute("data-file-index") || "-1", 10));
            return;
        }
        const removePreloadedBtn = target.closest("[data-action='remove-preloaded-chip']");
        if (removePreloadedBtn) {
            e.preventDefault();
            removePreloadedBtn.closest(".js-preloaded-att-chip")?.remove();
            const remaining = document.getElementById("compose-attachments-list")?.children.length ?? 0;
            const countEl = document.getElementById("compose-att-count");
            if (countEl) countEl.textContent = String(remaining);
            if (remaining === 0) document.getElementById("compose-attachments-shelf")?.classList.add("d-none");
            return;
        }
        if (target.closest("#btn-clear-attachments")) {
            e.preventDefault();
            const fileInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-file-input"));
            if (fileInput) fileInput.value = "";
            document.getElementById("compose-attachments-shelf")?.classList.add("d-none");
            document.getElementById("compose-attachments-list")?.replaceChildren();
        }
    }

    function hydrateComposeInitialBody() {
        const editor = document.getElementById("compose-editor-body");
        if (editor?.getAttribute?.("data-readonly") !== "1") editor?.setAttribute?.("contenteditable", "true");
        const initialBodyEl = document.getElementById("compose-initial-body");
        if (editor && initialBodyEl && editor.dataset.hydrated !== "1") {
            editor.dataset.hydrated = "1";
            lastEditorRange = null;
            setSanitizedHtml(editor, initialBodyEl.value || "");
            syncComposeEditorInputs();
        }
    }

    function buildAttachmentChip(file, idx) {
        const mk = (tag, props) => Object.assign(document.createElement(tag), props);
        const chip = mk("div", {
            className: "badge bg-body text-body border d-inline-flex align-items-center "
                + "gap-1 p-1 px-2 shadow-xs js-uploaded-att-chip",
        });
        const fileIcon = mk("i", { className: "bi bi-file-earmark text-primary" });
        const nameSpan = mk("span", { className: "text-truncate", textContent: file.name });
        nameSpan.style.maxWidth = "160px";
        const sizeSpan = mk("span", {
            className: "text-body-secondary extra-small", textContent: ` (${(file.size / 1048576).toFixed(2)} MB)`,
        });
        const rmBtn = mk("button", {
            type: "button", className: "btn btn-link btn-sm p-0 ms-1 text-danger text-decoration-none",
        });
        const rmLabel = __t("Remove attachment");
        [["data-action", "remove-uploaded-chip"], ["data-file-index", String(idx)],
            ["title", rmLabel], ["aria-label", rmLabel]].forEach(([k, v]) => rmBtn.setAttribute?.(k, v));
        const rmIcon = mk("i", { className: "bi bi-x-lg extra-small" });
        rmIcon.setAttribute?.("aria-hidden", "true");
        rmBtn.append?.(rmIcon);
        chip.append(fileIcon, nameSpan, sizeSpan, rmBtn);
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
        files.forEach((f, idx) => list.appendChild(buildAttachmentChip(f, idx)));
    }

    function initComposeDrawerControls() {
        hydrateComposeInitialBody();
        ["htmx:afterSwap", "htmx:load"].forEach((ev) => document.addEventListener(ev, hydrateComposeInitialBody));
        ["keyup", "mouseup"].forEach((ev) => document.addEventListener(ev, rememberEditorRange));
        document.addEventListener("click", (e) => [
            handleComposeAddLink, handleComposeInsertTable, handleComposeInsertEmoji, handleComposeInsertTemplate,
            handleComposeToggleSource, handleComposeToggleCcBcc, handleComposeClearAttachments,
        ].forEach((fn) => fn(e)));
        document.addEventListener("change", (e) => {
            const target = e.target instanceof Element ? e.target : null;
            const selectCmd = target?.closest("[data-select-command]");
            if (selectCmd) {
                const cmd = selectCmd.getAttribute("data-select-command");
                const editor = cmd && selectCmd.value ? document.getElementById("compose-editor-body") : null;
                if (!editor) return;
                editor.focus();
                document.execCommand(cmd, false, cmd === "formatBlock" ? `<${selectCmd.value}>` : selectCmd.value);
                syncComposeEditorInputs();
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
                if (!editor) return;
                editor.focus();
                document.execCommand(cmd, false, colorInput.value);
                syncComposeEditorInputs();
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
