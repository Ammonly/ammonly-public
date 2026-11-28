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
            if (cmd === "dirLtr" || cmd === "dirRtl") {
                ev.preventDefault();
                applyParagraphDirection(editor, cmd === "dirRtl" ? "rtl" : "ltr");
            }
        });

        if (editor) {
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

    function handleComposerFormSubmit(e, container) {
        const toTypeahead = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-to-typeahead"));
        const toWrapper = container.querySelector("#compose-to-chips-wrapper");
        const toHidden = /** @type {HTMLInputElement|null} */ (container.querySelector("#compose-to"));
        const rec = root.AmmonlyEmailComposerRecipients;
        if (toTypeahead && toWrapper && toHidden && toTypeahead.value.trim() && rec) {
            rec.addRecipientChip(toWrapper, toTypeahead.value.trim(), toHidden, toTypeahead);
        }

        syncComposeEditorInputs();

        if (toHidden && !toHidden.value.trim()) {
            e.preventDefault();
            e.stopImmediatePropagation();
            container.querySelector("#compose-to-box")?.classList.add("is-invalid");
            toTypeahead?.focus();
            root.showToast?.(__t("Specify at least one message recipient."), "warning");
        }
    }

    /**
     * Initializes composer controls, rich editor, recipient chips, autocomplete and modals.
     *
     * @param {HTMLElement} container Drawer wrapper container.
     */
    function initComposerControls(container) {
        if (!container || container.dataset.composerBound === "1") {
            return;
        }
        container.dataset.composerBound = "1";

        bindComposerEditorAndMailbox(container);
        container.querySelector("#webmail-compose-form")?.addEventListener("submit", function (e) {
            handleComposerFormSubmit(e, container);
        });

        root.AmmonlyEmailComposerRecipients?.initRecipientChips(container);
        root.AmmonlyEmailComposerAutocomplete?.initRecipientAutocomplete(container);
        root.AmmonlyEmailComposerAddressBook?.initAddressBookModal(container);
        root.AmmonlyEmailComposerRecipients?.updateExternalRecipientWarning(container);
    }

    root.AmmonlyEmailComposerForm = {
        setSanitizedHtml,
        sanitizeRichHtml,
        syncComposeEditorInputs,
        updateEditorSignature,
        focusFirstComposerField,
        initComposerControls,
        applyParagraphDirection,
    };
})(globalThis);
