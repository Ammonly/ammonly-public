/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-compose.js
 * @description Compose drawer controls, HTML sanitizer, cursor-level template insertion, and WYSIWYG editor.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (str) => globalThis.AmmonlyUtils.escapeHtml(str);
    const byId = (id) => document.getElementById(id);
    let lastEditorRange = null;

    function rememberEditorRange() {
        const editor = byId("compose-editor-body");
        const sel = globalThis.getSelection?.();
        if (editor && sel && sel.rangeCount > 0) {
            const r = sel.getRangeAt(0);
            if (editor.contains(r.commonAncestorContainer)) lastEditorRange = r.cloneRange();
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
        const [editor, source, plain] = [
            byId("compose-editor-body"), byId("compose-source-body"), byId("compose-plaintext-body"),
        ];
        const [fmt, htmlInput, textInput] = [
            byId("compose-editor-format"), byId("compose-body-html"), byId("compose-body-text"),
        ];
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

    function resolveOwningVisualEditor(triggerEl) {
        const richWrap = triggerEl?.closest?.(".js-webmail-rich-editor") || null;
        const editor = richWrap
            ? richWrap.querySelector?.("[data-rich-visual]") : document.getElementById("compose-editor-body");
        const sync = richWrap
            ? () => root.AmmonlyWebmailAppearance?.syncRichEditor?.(richWrap) : syncComposeEditorInputs;
        return { editor, sync };
    }

    function applyComposeLink(rawUrl, savedRange = null, targetEditor = null, onSync = null) {
        const safeUrl = sanitizeLinkUrl(rawUrl);
        if (!safeUrl) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "warning", __t("Invalid URL. Allowed: https://, http://, mailto:, tel:, or /path.")
            );
            return false;
        }
        (targetEditor || document.getElementById("compose-editor-body"))?.focus?.();
        const sel = savedRange && typeof globalThis.getSelection === "function" ? globalThis.getSelection() : null;
        if (sel && savedRange) { sel.removeAllRanges?.(); sel.addRange?.(savedRange); }
        document.execCommand("createLink", false, safeUrl);
        (onSync || syncComposeEditorInputs)();
        return true;
    }

    function openComposeLinkPopover(triggerBtn, targetEditor = null, onSync = null) {
        document.querySelectorAll?.(".js-compose-link-popover").forEach((el) => el.remove());
        const sel = globalThis.getSelection?.();
        const savedRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
        const mk = (tag, props) => Object.assign(document.createElement(tag), props);
        const popover = mk("div", { className: "js-compose-link-popover card shadow-sm border p-2 position-fixed" });
        const rect = triggerBtn?.getBoundingClientRect?.() || { bottom: 72, left: 72 };
        Object.assign(popover.style, {
            zIndex: "1085", width: "280px", top: `${Math.round(rect.bottom + 6)}px`, left: `${Math.round(rect.left)}px`,
        });
        const input = mk("input", {
            type: "url", className: "form-control form-control-sm mb-2 js-link-url-input", value: "https://",
        });
        input.setAttribute("aria-label", __t("Enter URL address:"));
        const actions = mk("div", { className: "d-flex justify-content-end gap-1" });
        const cancelBtn = mk("button", {
            type: "button", className: "btn btn-sm btn-ghost-secondary js-link-cancel-btn", textContent: __t("Cancel"),
        });
        const applyBtn = mk("button", {
            type: "button", className: "btn btn-sm btn-primary js-link-apply-btn", textContent: __t("Insert"),
        });
        cancelBtn.addEventListener("click", () => popover.remove());
        applyBtn.addEventListener("click", () => {
            if (applyComposeLink(input.value, savedRange, targetEditor, onSync)) popover.remove();
        });
        actions.append(cancelBtn, applyBtn);
        popover.append(input, actions);
        document.body?.appendChild(popover);
        input.focus?.();
        return popover;
    }

    function handleComposeAddLink(e) {
        const target = e.target instanceof Element ? e.target : null;
        const addLinkBtn = target?.closest("#btn-compose-add-link, [data-action='rich-insert-link']") || null;
        if (!addLinkBtn) return;
        e.preventDefault();
        const { editor, sync } = resolveOwningVisualEditor(addLinkBtn);
        if (!editor || editor.classList?.contains?.("d-none")) return;
        const presetUrl = addLinkBtn.getAttribute("data-link-url");
        if (presetUrl) applyComposeLink(presetUrl, null, editor, sync);
        else openComposeLinkPopover(addLinkBtn, editor, sync);
    }

    function handleComposeInsertTable(e) {
        const tableBtn = e.target instanceof Element ? e.target.closest("[data-action='insert-table']") : null;
        if (!tableBtn) return;
        e.preventDefault();
        const { editor, sync } = resolveOwningVisualEditor(tableBtn);
        if (!editor || editor.classList?.contains?.("d-none")) return;
        const rows = Number.parseInt(tableBtn.getAttribute("data-rows") || "2", 10);
        const cols = Number.parseInt(tableBtn.getAttribute("data-cols") || "2", 10);
        const cell = '<td style="border: 1px solid #ced4da; padding: 6px;">&nbsp;</td>'.repeat(cols);
        const tableHtml = '<table class="table table-bordered my-2" style="width: 100%; border-collapse: collapse;">'
            + "<tbody>" + ("<tr>" + cell + "</tr>").repeat(rows) + "</tbody></table><p><br></p>";
        editor.focus?.();
        document.execCommand("insertHTML", false, tableHtml);
        sync();
    }

    function handleComposeInsertEmoji(e) {
        const emojiBtn = e.target instanceof Element ? e.target.closest("[data-action='insert-emoji']") : null;
        const emoji = emojiBtn?.getAttribute("data-emoji");
        if (!emojiBtn || !emoji) return;
        e.preventDefault();
        const { editor, sync } = resolveOwningVisualEditor(emojiBtn);
        if (!editor || editor.classList?.contains?.("d-none")) return;
        editor.focus?.();
        document.execCommand("insertText", false, emoji);
        sync();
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
        const subjInput = customSubj ? /** @type {HTMLInputElement|null} */ (byId("compose-subject")) : null;
        if (subjInput && !subjInput.value.trim()) subjInput.value = customSubj;
        const [fmt, plain] = [byId("compose-editor-format"), byId("compose-plaintext-body")];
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
        const editor = byId("compose-editor-body");
        if (editor) { insertTemplateHtmlAtCursorOrAboveSignature(editor, cleanHtml); syncComposeEditorInputs(); }
    }

    function handleComposeInsertTemplate(e) {
        const tplBtn = e.target instanceof Element ? e.target.closest(".btn-insert-email-template") : null;
        if (!tplBtn) return;
        e.preventDefault();
        const code = tplBtn.getAttribute("data-template-code");
        const boxStyle = "background-color:#f8fafc;border-left:4px solid #3b82f6;padding:12px;";
        const fallback = {
            TICKET_REPLY_CANNER: `<p>${__t("Dear Sir or Madam,")}</p><p>${
                __t("Thank you for contacting technical support.")}</p><div style='${boxStyle}'>${
                __t("[Enter solution details here]")}</div><p>${
                __t("If you have any questions, please reply to this message.")}</p>`,
            ONBOARDING_WELCOME: `<p>${__t("Hello,")}</p><p>${
                __t("Welcome to our partner network! We look forward to working together.")}</p><p>${
                __t("Please let us know if you have any questions.")}</p>`,
            USER_WELCOME: `<p>${__t("Hello,")}</p><p>${
                __t("Your system account has been successfully activated.")}</p>`,
        };
        const tplHtml = tplBtn.getAttribute("data-template-html") || fallback[code]
            || `<p>${escapeHtml(__t("Selected template:"))} ${escapeHtml(code || "")}</p>`;
        insertEmailTemplate(tplHtml, tplBtn.getAttribute("data-template-subject") || "");
    }

    function handleComposeToggleSource(e) {
        const toggleBtn = e.target instanceof Element ? e.target.closest("[data-action='toggle-source-mode']") : null;
        const [editor, source] = toggleBtn ? [byId("compose-editor-body"), byId("compose-source-body")] : [null, null];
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
        if (rowId === "compose-reply-to-row") {
            const replyIn = /** @type {HTMLInputElement|null} */ (byId("compose-reply-to-input"));
            if (replyIn) replyIn.value = "";
            return;
        }
        const prefix = rowId === "compose-cc-row" ? "compose-cc" : "compose-bcc";
        byId(prefix + "-chips-wrapper")?.replaceChildren?.();
        [prefix, prefix + "-typeahead"].forEach((id) => {
            const el = /** @type {HTMLInputElement|null} */ (byId(id));
            if (el) el.value = "";
        });
    }

    function handleComposeToggleCcBcc(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;
        for (const [sel, rowId, btnId, focusId] of [
            ["[data-action='toggle-cc']", "compose-cc-row", "btn-toggle-compose-cc", "compose-cc-typeahead"],
            ["[data-action='toggle-bcc']", "compose-bcc-row", "btn-toggle-compose-bcc", "compose-bcc-typeahead"],
            ["[data-action='toggle-reply-to']", "compose-reply-to-row", "btn-toggle-compose-reply-to",
                "compose-reply-to-input"],
        ]) {
            if (!target.closest(sel)) continue;
            e.preventDefault();
            const row = document.getElementById(rowId);
            if (!row) return;
            const isHidden = row.classList.toggle("d-none");
            document.getElementById(btnId)?.classList?.toggle?.("d-none", !isHidden);
            if (!isHidden) document.getElementById(focusId)?.focus?.(); else resetCollapsedRecipientRow(rowId);
            return;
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
        const rmUp = target?.closest("[data-action='remove-uploaded-chip']");
        if (rmUp) {
            e.preventDefault();
            removeUploadedFileAtIndex(Number.parseInt(rmUp.getAttribute("data-file-index") || "-1", 10));
            return;
        }
        const rmPre = target?.closest("[data-action='remove-preloaded-chip']");
        if (rmPre) {
            e.preventDefault();
            rmPre.closest(".js-preloaded-att-chip")?.remove();
            const rem = byId("compose-attachments-list")?.children.length ?? 0;
            const countEl = byId("compose-att-count");
            if (countEl) countEl.textContent = String(rem);
            if (rem === 0) byId("compose-attachments-shelf")?.classList.add("d-none");
            return;
        }
        if (target?.closest("#btn-clear-attachments")) {
            e.preventDefault();
            const fileInput = /** @type {HTMLInputElement|null} */ (byId("compose-file-input"));
            if (fileInput) fileInput.value = "";
            byId("compose-attachments-shelf")?.classList.add("d-none");
            byId("compose-attachments-list")?.replaceChildren();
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
        chip.append(mk("i", { className: "bi bi-file-earmark text-primary" }), nameSpan, sizeSpan, rmBtn);
        return chip;
    }

    function renderComposeAttachmentChips(fileInput) {
        const [shelf, list] = [byId("compose-attachments-shelf"), byId("compose-attachments-list")];
        if (!shelf || !list) return;
        list.querySelectorAll(".js-uploaded-att-chip").forEach((el) => el.remove());
        const files = fileInput.files ? Array.from(fileInput.files) : [];
        const total = list.querySelectorAll(".js-preloaded-att-chip").length + files.length;
        const countEl = byId("compose-att-count");
        if (countEl) countEl.textContent = String(total);
        shelf.classList.toggle("d-none", total === 0);
        files.forEach((f, idx) => list.appendChild(buildAttachmentChip(f, idx)));
    }

    function runRichControlCommand(el, attrName) {
        const cmd = el?.getAttribute(attrName);
        if (!cmd || !el.value) return false;
        const { editor, sync } = resolveOwningVisualEditor(el);
        if (!editor || editor.classList?.contains?.("d-none")) return true;
        editor.focus?.();
        document.execCommand(cmd, false, cmd === "formatBlock" ? `<${el.value}>` : el.value);
        sync?.();
        return true;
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
            const t = e.target instanceof Element ? e.target : null;
            if (runRichControlCommand(t?.closest("[data-select-command]"), "data-select-command")) return;
            const fileInput = t?.closest("#compose-file-input");
            if (fileInput) renderComposeAttachmentChips(fileInput);
        });
        document.addEventListener("input", (e) => {
            const t = e.target instanceof Element ? e.target : null;
            if (runRichControlCommand(t?.closest("[data-color-command]"), "data-color-command")) return;
            if (t?.id === "compose-editor-body" || t?.id === "compose-source-body") syncComposeEditorInputs();
        });
    }

    root.AmmonlyWebmailCompose = {
        escapeHtml, setSanitizedHtml, sanitizeRichHtml, sanitizeLinkUrl, applyComposeLink, openComposeLinkPopover,
        insertEmailTemplate, hydrateComposeInitialBody, syncComposeEditorInputs, syncInputs: syncComposeEditorInputs,
        initComposeDrawerControls, init: initComposeDrawerControls,
    };
})(globalThis);
