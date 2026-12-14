/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-compose-extras.js
 * @description Drag-and-drop / clipboard paste attachments, attachment reminder,
 *              60s draft auto-save, HTML/Plain-text toggle, and Canned Responses.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const AUTOSAVE_INTERVAL_MS = 60000;
    const BASE_ATTACHMENT_KEYWORDS = ["attachment", "attached", "enclosed", "find attached"];

    function resolveAttachmentKeywords() {
        const csvRaw = __t("mail_attachment_keywords_csv");
        const csvList = csvRaw && csvRaw !== "mail_attachment_keywords_csv"
            ? String(csvRaw).split(",").map((w) => w.trim().toLowerCase())
            : [];
        const localized = [__t("Attachment"), __t("Attachments"), ...csvList]
            .map((w) => String(w || "").trim().toLowerCase())
            .filter((w) => w.length >= 4);
        return Array.from(new Set([...BASE_ATTACHMENT_KEYWORDS, ...localized]));
    }

    let isDirtyDraft = false;
    let autosaveTimer = null;

    function mergeFilesIntoComposeInput(newFiles) {
        const fileInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-file-input"));
        if (!fileInput || !newFiles?.length || typeof DataTransfer === "undefined") return;
        const dt = new DataTransfer();
        if (fileInput.files) Array.from(fileInput.files).forEach((f) => dt.items.add(f));
        Array.from(newFiles).forEach((f) => dt.items.add(f));
        fileInput.files = dt.files;
        fileInput.dispatchEvent(new Event("change", { bubbles: true }));
    }

    function initDragDropAndClipboardAttachments() {
        document.addEventListener("dragover", function (e) {
            const dz = e.target instanceof Element ? e.target.closest("#webmail-compose-dropzone") : null;
            if (dz && e.dataTransfer?.types?.includes("Files")) {
                e.preventDefault();
                dz.classList.add("border", "border-primary");
            }
        });
        document.addEventListener("dragleave", function (e) {
            const dz = e.target instanceof Element ? e.target.closest("#webmail-compose-dropzone") : null;
            dz?.classList.remove("border", "border-primary");
        });
        document.addEventListener("drop", function (e) {
            const dz = e.target instanceof Element ? e.target.closest("#webmail-compose-dropzone") : null;
            if (dz && e.dataTransfer?.files?.length) {
                e.preventDefault();
                dz.classList.remove("border", "border-primary");
                mergeFilesIntoComposeInput(e.dataTransfer.files);
            }
        });
        document.addEventListener("paste", function (e) {
            const editor = e.target instanceof Element ? e.target.closest("#compose-editor-body") : null;
            if (editor && e.clipboardData?.files?.length) {
                e.preventDefault();
                mergeFilesIntoComposeInput(e.clipboardData.files);
            }
        });
    }

    function stripQuotedTextFromHtml(html) {
        if (!html) return "";
        const tmp = document.createElement("div");
        root.AmmonlyWebmailCompose?.setSanitizedHtml?.(tmp, html);
        tmp.querySelectorAll("blockquote, .webmail-signature-container").forEach((el) => el.remove());
        return (tmp.textContent || "").toLowerCase();
    }

    function countActiveAttachments(form) {
        const fileInput = /** @type {HTMLInputElement|null} */ (form.querySelector("#compose-file-input"));
        const uploaded = fileInput?.files ? fileInput.files.length : 0;
        const preloaded = form.querySelectorAll("input[name='preloaded_attachment_tokens[]']").length;
        return uploaded + preloaded;
    }

    function shouldWarnMissingAttachment(form) {
        if (countActiveAttachments(form) > 0) {
            return false;
        }
        const fmtInput = /** @type {HTMLInputElement|null} */ (form.querySelector("#compose-editor-format"));
        const isPlain = fmtInput?.value === "text";
        const plainArea = /** @type {HTMLTextAreaElement|null} */ (form.querySelector("#compose-plaintext-body"));
        const editor = form.querySelector("#compose-editor-body");
        const authoredText = isPlain
            ? (plainArea?.value || "").toLowerCase()
            : stripQuotedTextFromHtml(editor?.innerHTML || "");

        return resolveAttachmentKeywords().some((kw) => authoredText.includes(kw));
    }

    function initAttachmentReminder() {
        document.addEventListener("htmx:beforeRequest", function (evt) {
            const elt = evt.detail?.elt;
            if (!elt || elt.id !== "webmail-compose-form") {
                return;
            }
            root.AmmonlyWebmailCompose?.syncInputs?.();
            if (elt.dataset?.skipAttWarn !== "1" && shouldWarnMissingAttachment(elt)) {
                evt.preventDefault();
                if (elt.dataset) {
                    elt.dataset.skipAttWarn = "1";
                }
                (root.AmmonlyUtils?.showToast || root.showToast)?.(
                    "warning",
                    __t("No file attached. Attach a file or click Send again to send without attachments.")
                );
            } else if (elt.dataset) {
                delete elt.dataset.skipAttWarn;
            }
        });
    }

    function toggleComposeFormat() {
        const fmtInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-editor-format"));
        const editor = document.getElementById("compose-editor-body");
        const plainArea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("compose-plaintext-body"));
        const sourceArea = document.getElementById("compose-source-body");
        const toolbar = document.getElementById("webmail-compose-editor-toolbar");
        const toggleBtn = document.getElementById("btn-compose-toggle-format");
        const textHidden = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-body-text"));
        const htmlHidden = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-body-html"));

        if (!fmtInput || !editor || !plainArea) {
            return;
        }

        const richControlsSel = "[data-command], [data-select-command], [data-color-command], "
            + "[data-action='toggle-source-mode'], #btn-compose-add-link, [data-action='insert-table'], "
            + "[data-action='insert-emoji']";
        if (fmtInput.value !== "text") {
            root.AmmonlyWebmailCompose?.syncInputs?.();
            plainArea.value = textHidden?.value || editor.innerText || "";
            fmtInput.value = "text";
            editor.classList.add("d-none");
            sourceArea?.classList.add("d-none");
            plainArea.classList.remove("d-none");
            toggleBtn?.classList.replace("btn-ghost-secondary", "btn-primary");
            toolbar?.querySelectorAll(richControlsSel).forEach((b) => {
                b.setAttribute("disabled", "disabled");
            });
            root.AmmonlyWebmailCompose?.syncInputs?.();
            plainArea.focus();
        } else {
            const escaped = (root.AmmonlyUtils?.escapeHtml || String)(plainArea.value).replaceAll("\n", "<br>");
            root.AmmonlyWebmailCompose?.setSanitizedHtml?.(editor, escaped);
            fmtInput.value = "html";
            plainArea.classList.add("d-none");
            editor.classList.remove("d-none");
            toggleBtn?.classList.replace("btn-primary", "btn-ghost-secondary");
            toolbar?.querySelectorAll(richControlsSel).forEach((b) => {
                b.removeAttribute("disabled");
            });
            if (htmlHidden) {
                htmlHidden.value = editor.innerHTML;
            }
            editor.focus();
        }
    }

    function extractAuthoredHtmlForTemplate(rawHtml) {
        if (!rawHtml) return "";
        const tmp = document.createElement("div");
        if (root.AmmonlyWebmailCompose?.setSanitizedHtml) root.AmmonlyWebmailCompose.setSanitizedHtml(tmp, rawHtml);
        else tmp.textContent = rawHtml;
        tmp.querySelectorAll(
            "blockquote, .gmail_quote, details.mail-quote-details, "
            + "#compose-active-signature, .webmail-signature-container"
        ).forEach((el) => el.remove());
        return tmp.innerHTML.trim();
    }

    function saveCurrentAsCannedResponse() {
        root.AmmonlyWebmailCompose?.syncInputs?.();
        const htmlHidden = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-body-html"));
        const plainArea = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("compose-plaintext-body"));
        const fmtInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-editor-format"));
        const rawBody = fmtInput?.value === "text"
            ? (root.AmmonlyUtils?.escapeHtml || String)(plainArea?.value || "").replaceAll("\n", "<br>")
            : extractAuthoredHtmlForTemplate(htmlHidden?.value || "");
        if (!rawBody.trim()) {
            return;
        }

        const subjInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-subject"));
        const rawTitle = (subjInput?.value?.trim() || __t("Canned response")).slice(0, 120);
        const csrf = root.AmmonlyWebmailTree?.getCsrfToken?.()
            || document.querySelector("input[name='_csrf']")?.getAttribute("value")
            || "";
        const url = globalThis.AmmonlyUtils?.prefixPath?.("/htmx/mail/templates/quick-save")
            || "/htmx/mail/templates/quick-save";

        const fd = new FormData();
        fd.append("name", rawTitle);
        fd.append("subject", subjInput?.value?.trim() || rawTitle);
        fd.append("body_html", rawBody);

        globalThis.AmmonlyApiClient.raw(url, {
            method: "POST",
            headers: { "X-CSRF-Token": csrf },
            body: fd,
        }).then((resp) => {
            if (!resp.ok) {
                throw new Error("quick_save_denied");
            }
            return resp.text();
        }).then((btnHtml) => {
            const list = document.getElementById("webmail-compose-templates-list")
                || document.getElementById("webmail-canned-responses-list");
            if (list && btnHtml.trim()) {
                const holder = document.createElement("div");
                if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
                    globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(holder, btnHtml);
                }
                const firstBtn = holder.querySelector(".btn-insert-email-template");
                if (firstBtn) {
                    list.prepend(firstBtn);
                }
            }
            (root.AmmonlyUtils?.showToast || root.showToast)?.("success", __t("Canned response saved."));
        }).catch((err) => {
            root.AmmonlyDebug?.(err);
            (root.AmmonlyUtils?.showToast || root.showToast)?.("danger", __t("Failed to save quick response."));
        });
    }

    function initDraftAutosave() {
        document.addEventListener("input", function (e) {
            const t = e.target;
            if (t instanceof HTMLElement && t.closest("#webmail-compose-form")) {
                isDirtyDraft = true;
                if (t.id === "compose-plaintext-body" && t instanceof HTMLTextAreaElement) {
                    const textHidden = /** @type {HTMLInputElement|null} */ (
                        document.getElementById("compose-body-text")
                    );
                    if (textHidden) textHidden.value = t.value;
                }
            }
        });
        if (autosaveTimer) clearInterval(autosaveTimer);
        autosaveTimer = setInterval(function () {
            const draftBtn = document.getElementById("webmail-compose-save-draft-btn");
            if (!draftBtn || !isDirtyDraft || !root.htmx) return;
            isDirtyDraft = false;
            root.AmmonlyWebmailCompose?.syncInputs?.();
            root.htmx.trigger(draftBtn, "click");
        }, AUTOSAVE_INTERVAL_MS);
    }

    function applySignatureHtmlToEditor(editor, rawSig) {
        if (!editor) return;
        let sigBox = editor.querySelector("#compose-active-signature");
        if (!String(rawSig || "").trim()) {
            sigBox?.remove();
            root.AmmonlyWebmailCompose?.syncInputs?.();
            return;
        }
        if (!sigBox) {
            sigBox = document.createElement("div");
            sigBox.id = "compose-active-signature";
            sigBox.className = "webmail-signature-container";
            const quoteAnchor = editor.querySelector?.("blockquote, .gmail_quote, details.mail-quote-details");
            if (quoteAnchor?.parentNode === editor && typeof editor.insertBefore === "function") {
                editor.insertBefore(sigBox, quoteAnchor);
            } else {
                editor.append(document.createElement("br"), sigBox);
            }
        }
        root.AmmonlyWebmailCompose?.setSanitizedHtml?.(sigBox, rawSig);
        root.AmmonlyWebmailCompose?.syncInputs?.();
    }

    function resolveSelectedComposeSignature() {
        const selectEl = document.getElementById("compose-from-mailbox");
        if (selectEl instanceof HTMLSelectElement) {
            const opt = selectEl.selectedOptions?.[0];
            return { mailboxId: selectEl.value || "", rawSig: opt?.getAttribute("data-signature") || "" };
        }
        return { mailboxId: "", rawSig: "" };
    }

    function openComposeSignatureSettings() {
        const { mailboxId } = resolveSelectedComposeSignature();
        const fallbackId = document.querySelector("input[name='mailbox_id']")?.getAttribute("value") || "";
        const id = mailboxId || fallbackId;
        if (!id || !root.htmx?.ajax) return;
        const rawUrl = "/htmx/mail/settings?mailbox_id=" + encodeURIComponent(id) + "&tab=signature";
        const url = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
        root.htmx.ajax("GET", url, { target: "#webmail-settings-modal-container", swap: "innerHTML" });
    }

    function toggleComposeSignature() {
        const editor = document.getElementById("compose-editor-body");
        if (!editor) return;
        const existing = editor.querySelector("#compose-active-signature");
        if (existing) {
            existing.remove();
            root.AmmonlyWebmailCompose?.syncInputs?.();
            return;
        }
        const { rawSig } = resolveSelectedComposeSignature();
        if (!rawSig.trim()) {
            openComposeSignatureSettings();
            return;
        }
        applySignatureHtmlToEditor(editor, rawSig);
    }

    function syncMailboxSignatureOnSelect(selectEl) {
        if (!(selectEl instanceof HTMLSelectElement)) return;
        const opt = selectEl.selectedOptions?.[0];
        const rawSig = opt ? (opt.getAttribute("data-signature") || "") : "";
        const hasSmime = opt?.getAttribute("data-has-smime") === "1";
        const smimeDef = opt?.getAttribute("data-smime-default") === "1";
        document.getElementById("compose-smime-controls")?.classList.toggle("d-none", !hasSmime);
        const smimePresent = /** @type {HTMLInputElement|null} */ (
            document.getElementById("compose-smime-sign-present")
        );
        const smimeCb = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-smime-sign"));
        if (smimePresent) smimePresent.disabled = !hasSmime;
        if (smimeCb) smimeCb.checked = hasSmime && smimeDef;
        applySignatureHtmlToEditor(document.getElementById("compose-editor-body"), rawSig);
    }

    function handleMailSettingsSaved(evt) {
        const detail = evt?.detail || {};
        const mboxId = detail.mailbox_id ? String(detail.mailbox_id) : "";
        const newSig = typeof detail.signature_html === "string" ? detail.signature_html : "";
        if (!mboxId) return;
        const selectEl = document.getElementById("compose-from-mailbox");
        if (selectEl instanceof HTMLSelectElement) {
            const matchingOpt = selectEl.querySelector?.('option[value="' + mboxId + '"]');
            matchingOpt?.setAttribute?.("data-signature", newSig);
            if (String(selectEl.value) === mboxId) {
                applySignatureHtmlToEditor(document.getElementById("compose-editor-body"), newSig);
            }
        }
    }

    function init() {
        initDragDropAndClipboardAttachments();
        initAttachmentReminder();
        initDraftAutosave();
        document.body?.addEventListener("mailSettingsSaved", handleMailSettingsSaved);

        document.addEventListener("htmx:afterRequest", function (e) {
            const elt = e.detail?.elt;
            if (elt instanceof Element && elt.getAttribute("hx-post")?.endsWith("/htmx/mail/messages/import")) {
                const fileIn = /** @type {HTMLInputElement|null} */ (elt.querySelector("input[name='eml_files[]']"));
                if (fileIn) fileIn.value = "";
            }
        });
        document.addEventListener("change", function (e) {
            if (e.target instanceof Element && e.target.id === "compose-from-mailbox") {
                syncMailboxSignatureOnSelect(/** @type {HTMLSelectElement} */ (e.target));
            }
        });
        document.addEventListener("click", function (e) {
            const target = e.target instanceof Element ? e.target : null;
            if (!target) return;
            const actions = [
                ["[data-action='toggle-compose-format']", toggleComposeFormat],
                ["[data-action='save-canned-response']", saveCurrentAsCannedResponse],
                ["[data-action='toggle-compose-signature']", toggleComposeSignature],
                ["[data-action='open-compose-signature-settings']", openComposeSignatureSettings],
            ];
            for (const [sel, handler] of actions) {
                if (target.closest(sel)) {
                    e.preventDefault();
                    handler();
                    return;
                }
            }
        });
    }

    root.AmmonlyWebmailComposeExtras = {
        init,
        shouldWarnMissingAttachment,
        toggleComposeFormat,
        toggleComposeSignature,
        openComposeSignatureSettings,
        extractAuthoredHtmlForTemplate,
        saveCurrentAsCannedResponse,
    };
})(globalThis);
