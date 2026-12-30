/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-form.js
 * @description Rich editor synchronization and form inputs binding for Ammonly Email Composer.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Sanitizes raw HTML and inserts nodes directly into target container, preventing DOM XSS.
     *
     * @param {HTMLElement} targetEl Destination DOM element.
     * @param {string} rawHtml Raw HTML string.
     */
    function setSanitizedHtml(targetEl, rawHtml) {
        if (!targetEl) {
            return;
        }
        if (!rawHtml || typeof rawHtml !== "string") {
            targetEl.replaceChildren();
            return;
        }
        if (globalThis.AmmonlyHtmlSanitizer?.setSanitizedHtml) {
            globalThis.AmmonlyHtmlSanitizer.setSanitizedHtml(targetEl, rawHtml);
            return;
        }
        targetEl.textContent = rawHtml;
    }

    function sanitizeRichHtml(rawHtml) {
        if (globalThis.AmmonlyHtmlSanitizer?.sanitizeRichHtml) {
            return globalThis.AmmonlyHtmlSanitizer.sanitizeRichHtml(rawHtml);
        }
        const div = document.createElement("div");
        setSanitizedHtml(div, rawHtml);
        return div.innerHTML;
    }

    /**
     * Synchronizes editable HTML body with hidden form payload inputs.
     */
    function syncComposeEditorInputs() {
        const editor = /** @type {HTMLElement|null} */ (document.getElementById("compose-editor-body"));
        const source = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("compose-source-body"));
        const htmlInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-body-html"));
        const textInput = /** @type {HTMLInputElement|null} */ (document.getElementById("compose-body-text"));

        if (!editor || !htmlInput || !textInput) {
            return;
        }

        const isSourceVisible = source && !source.classList.contains("d-none");
        const contentHtml = isSourceVisible ? source.value : editor.innerHTML;

        htmlInput.value = contentHtml;
        textInput.value = editor.innerText || editor.textContent || "";
    }

    /**
     * Updates editor signature block when sender mailbox is changed.
     *
     * @param {string} signatureHtml New HTML signature.
     */
    function updateEditorSignature(signatureHtml) {
        const editor = document.getElementById("compose-editor-body");
        if (!editor) {
            return;
        }

        let sigEl = document.getElementById("compose-active-signature");
        if (!sigEl) {
            sigEl = document.createElement("div");
            sigEl.id = "compose-active-signature";
            sigEl.className = "webmail-signature-container";
            editor.appendChild(sigEl);
        }

        setSanitizedHtml(sigEl, signatureHtml || "");
        syncComposeEditorInputs();
    }

    /**
     * Applies optical focus to first relevant compose form field.
     *
     * @param {HTMLElement} container Form container element.
     */
    function focusFirstComposerField(container) {
        const toTypeahead = /** @type {HTMLInputElement|null} */ (
            container.querySelector("#compose-to-typeahead")
        );
        const toHidden = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-to"));
        const subjInput = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-subject"));
        const editorBody = /** @type {HTMLElement|null} */ (container.querySelector("#compose-editor-body"));

        if (toTypeahead && !toHidden?.value) {
            toTypeahead.focus();
        } else if (subjInput && !subjInput.value) {
            subjInput.focus();
        } else if (editorBody) {
            editorBody.focus();
        }
    }

    function resolveSelectionBlockElement(editor) {
        const sel = globalThis.getSelection?.();
        if (!sel || sel.rangeCount === 0) {
            return null;
        }
        let node = sel.anchorNode;
        if (node && node.nodeType === 3) {
            node = node.parentElement;
        }
        const blockTags = ["p", "div", "li", "blockquote", "pre", "h1", "h2", "h3", "h4", "h5", "h6"];
        while (node && node !== editor && node instanceof HTMLElement) {
            if (blockTags.includes(node.tagName.toLowerCase())) {
                return node;
            }
            node = node.parentElement;
        }
        return null;
    }

    function applyParagraphDirection(editor, dir) {
        if (!editor || (dir !== "ltr" && dir !== "rtl")) {
            return;
        }
        const target = resolveSelectionBlockElement(editor) || editor;
        target.setAttribute("dir", dir);
        target.style.textAlign = dir === "rtl" ? "right" : "left";
        syncComposeEditorInputs();
    }

    function bindComposerEditorAndMailbox(container) {
        const editor = /** @type {HTMLElement|null} */ (container.querySelector("#compose-editor-body"));
        const source = /** @type {HTMLTextAreaElement|null} */ (container.querySelector("#compose-source-body"));
        const fromSelect = /** @type {HTMLSelectElement|null} */ (container.querySelector("#compose-from-mailbox"));

        fromSelect?.addEventListener("change", function () {
            const opt = fromSelect.selectedOptions ? fromSelect.selectedOptions[0] : null;
            updateEditorSignature(opt?.dataset.signature || "");
        });

        container.addEventListener("click", function (ev) {
            const target = ev.target instanceof Element ? ev.target.closest("[data-command]") : null;
            const cmd = target?.getAttribute("data-command");
            if ((cmd === "dirLtr" || cmd === "dirRtl") && !ev.__ammonlyComposeDirHandled) {
                ev.__ammonlyComposeDirHandled = true;
                ev.preventDefault();
                applyParagraphDirection(editor, cmd === "dirRtl" ? "rtl" : "ltr");
            }
        });

        if (editor) {
            if (editor.getAttribute?.("data-readonly") !== "1") {
                editor.setAttribute?.("contenteditable", "true");
            }
            const initialBodyEl = /** @type {HTMLTextAreaElement|null} */ (
                container.querySelector("#compose-initial-body")
            );
            if (initialBodyEl && editor.dataset.hydrated !== "1") {
                editor.dataset.hydrated = "1";
                setSanitizedHtml(editor, initialBodyEl.value || "");
                syncComposeEditorInputs();
            }
            editor.addEventListener("input", syncComposeEditorInputs);
            editor.addEventListener("keyup", syncComposeEditorInputs);
        }

        source?.addEventListener("input", function () {
            if (editor) {
                setSanitizedHtml(editor, source.value);
            }
            syncComposeEditorInputs();
        });
    }

    function flushPendingRecipients(container, parameters = null) {
        const scope = container || document.getElementById("webmail-compose-drawer");
        if (!scope) return;
        const rec = root.AmmonlyEmailComposerRecipients;
        scope.querySelectorAll(".js-webmail-recipient-input").forEach(function (input) {
            const raw = (rec?.trimTrailingPunctuation ? rec.trimTrailingPunctuation(input.value) : input.value).trim();
            if (!raw) return;
            const wrapperId = input.dataset?.targetWrapper;
            const hiddenId = input.dataset?.hiddenTarget;
            const wrapper = wrapperId ? scope.querySelector("#" + wrapperId) : null;
            const hidden = hiddenId ? scope.querySelector("#" + hiddenId) : null;
            if (wrapper && hidden && rec?.addRecipientChip) {
                rec.addRecipientChip(wrapper, raw, hidden, input);
            } else if (hidden) {
                hidden.value = hidden.value.trim() ? `${hidden.value.trim()}, ${raw}` : raw;
                input.value = "";
            }
        });
        syncComposeEditorInputs();
        if (parameters && typeof parameters === "object") {
            [["#compose-to", "to"], ["#compose-cc", "cc"], ["#compose-bcc", "bcc"]].forEach(function ([sel, key]) {
                const el = scope.querySelector(sel);
                if (el && typeof el.value === "string") parameters[key] = el.value;
            });
        }
    }

    function handleComposerFormSubmit(e, container) {
        flushPendingRecipients(container);
        const toTypeahead = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-to-typeahead"));
        const toHidden = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-to"));

        if (toHidden && !toHidden.value.trim()) {
            e.preventDefault();
            e.stopImmediatePropagation();
            container.querySelector("#compose-to-box")?.classList.add("is-invalid");
            toTypeahead?.focus();
            root.showToast?.(__t("Specify at least one message recipient."), "warning");
        }
    }

    function mergeFallbackFiles(container, newFiles) {
        const fi = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-file-input"));
        if (!fi || !newFiles?.length || typeof DataTransfer !== "function") return;
        const dt = new DataTransfer();
        if (fi.files) Array.from(fi.files).forEach((f) => dt.items.add(f));
        Array.from(newFiles).forEach((f) => dt.items.add(f));
        fi.files = dt.files;
        fi.dispatchEvent(new Event("change", { bubbles: true }));
    }

    function renderFallbackAttachmentChips(container, fi) {
        const shelf = container.querySelector("#compose-attachments-shelf");
        const list = container.querySelector("#compose-attachments-list");
        if (!shelf || !list || !fi) return;
        list.querySelectorAll(".js-uploaded-att-chip").forEach((el) => el.remove());
        const files = fi.files ? Array.from(fi.files) : [];
        const total = list.querySelectorAll(".js-preloaded-att-chip").length + files.length;
        const cnt = container.querySelector("#compose-att-count");
        if (cnt) cnt.textContent = String(total);
        shelf.classList.toggle("d-none", total === 0);
        files.forEach((f, idx) => {
            const chip = Object.assign(document.createElement("div"), {
                className: "badge bg-body text-body border d-inline-flex align-items-center gap-1 p-1 px-2 "
                    + "js-uploaded-att-chip",
            });
            const nameEl = Object.assign(document.createElement("span"), {
                className: "text-truncate", textContent: f.name,
            });
            nameEl.style.maxWidth = "160px";
            const rm = Object.assign(document.createElement("button"), {
                type: "button", className: "btn btn-link btn-sm p-0 ms-1 text-danger text-decoration-none",
                textContent: "×",
            });
            rm.setAttribute("data-action", "remove-uploaded-chip");
            rm.setAttribute("data-file-index", String(idx));
            rm.setAttribute("title", __t("Remove attachment"));
            rm.setAttribute("aria-label", __t("Remove attachment"));
            chip.append(nameEl, rm);
            list.appendChild(chip);
        });
    }

    function removeFallbackUploadedFile(container, rmBtn) {
        const fi = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-file-input"));
        const idx = Number.parseInt(rmBtn.getAttribute("data-file-index") || "-1", 10);
        if (!fi?.files || typeof DataTransfer !== "function") return;
        const dt = new DataTransfer();
        Array.from(fi.files).forEach((f, i) => { if (i !== idx) dt.items.add(f); });
        fi.files = dt.files;
        renderFallbackAttachmentChips(container, fi);
    }

    function handleFallbackComposeClick(e, container) {
        const t = e.target instanceof Element ? e.target : null;
        if (!t) return;
        const rmBtn = t.closest("[data-action='remove-uploaded-chip']");
        if (rmBtn) {
            e.preventDefault();
            removeFallbackUploadedFile(container, rmBtn);
            return;
        }
        if (t.closest("#btn-clear-attachments")) {
            e.preventDefault();
            const fi = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-file-input"));
            if (fi) fi.value = "";
            container.querySelector("#compose-attachments-shelf")?.classList.add("d-none");
            container.querySelector("#compose-attachments-list")?.replaceChildren();
            return;
        }
        const toggles = [
            ["[data-action='toggle-cc']", "#compose-cc-row", "#btn-toggle-compose-cc", "#compose-cc-typeahead"],
            ["[data-action='toggle-bcc']", "#compose-bcc-row", "#btn-toggle-compose-bcc", "#compose-bcc-typeahead"],
            ["[data-action='toggle-reply-to']", "#compose-reply-to-row", "#btn-toggle-compose-reply-to",
                "#compose-reply-to-input"],
        ];
        for (const [sel, rowSel, btnSel, focusSel] of toggles) {
            if (t.closest(sel)) {
                e.preventDefault();
                const row = container.querySelector(rowSel);
                if (!row) return;
                const isHidden = row.classList.toggle("d-none");
                container.querySelector(btnSel)?.classList.toggle("d-none", !isHidden);
                if (!isHidden) container.querySelector(focusSel)?.focus?.();
                return;
            }
        }
    }

    function bindFallbackTogglesAndDropzone(container) {
        if (root.AmmonlyWebmailCompose) return;
        container.addEventListener("change", (e) => {
            if (e.target instanceof HTMLInputElement && e.target.id === "compose-file-input") {
                renderFallbackAttachmentChips(container, e.target);
            }
        });
        container.addEventListener("click", (e) => handleFallbackComposeClick(e, container));
        const dz = container.querySelector("#webmail-compose-dropzone");
        dz?.addEventListener("dragover", (e) => {
            if (Array.from(e.dataTransfer?.types || []).includes("Files")) {
                e.preventDefault();
                dz.classList.add("is-dragover");
            }
        });
        dz?.addEventListener("dragleave", (e) => {
            const rel = e.relatedTarget instanceof Node ? e.relatedTarget : null;
            if (!rel || !dz.contains(rel)) dz.classList.remove("is-dragover");
        });
        dz?.addEventListener("drop", (e) => {
            dz.classList.remove("is-dragover");
            if (!e._ammonlyComposeDropHandled && e.dataTransfer?.files?.length) {
                e._ammonlyComposeDropHandled = true;
                e.preventDefault();
                mergeFallbackFiles(container, e.dataTransfer.files);
            }
        });
    }

    /**
     * Initializes composer controls, rich editor, recipient chips, autocomplete and modals.
     *
     * @param {HTMLElement} container Drawer wrapper container.
     */
    function initComposerControls(container) {
        if (!container) {
            return;
        }
        const drawer = container.id === "webmail-compose-drawer"
            ? container
            : (container.querySelector?.("#webmail-compose-drawer") || null);
        if (!drawer || drawer.dataset.composerBound === "1") {
            return;
        }
        drawer.dataset.composerBound = "1";

        bindComposerEditorAndMailbox(drawer);
        bindFallbackTogglesAndDropzone(drawer);
        drawer.querySelector("#webmail-compose-form")?.addEventListener("submit", function (e) {
            handleComposerFormSubmit(e, drawer);
        });

        root.AmmonlyEmailComposerRecipients?.initRecipientChips(drawer);
        root.AmmonlyEmailComposerAutocomplete?.initRecipientAutocomplete(drawer);
        root.AmmonlyEmailComposerAddressBook?.initAddressBookModal(drawer);
        root.AmmonlyEmailComposerRecipients?.updateExternalRecipientWarning(drawer);
    }

    root.AmmonlyEmailComposerForm = {
        setSanitizedHtml,
        sanitizeRichHtml,
        syncComposeEditorInputs,
        flushPendingRecipients,
        updateEditorSignature,
        focusFirstComposerField,
        initComposerControls,
        applyParagraphDirection,
    };
})(globalThis);
