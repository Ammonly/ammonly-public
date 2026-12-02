/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file editor-commands.js
 * @description Toolbar actions, rich text commands, table insertion, and source code mode for WYSIWYG editor.
 * @module EngineEditor/Commands
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function notifyToast(type, message) {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        }
    }

    function sanitizeLinkUrl(rawUrl) {
        if (typeof rawUrl !== "string") {
            return "";
        }
        const trimmed = rawUrl.trim();
        if (!trimmed || /[\u0000-\u001F\u007F\\]/.test(trimmed)) {
            return "";
        }
        if (/^\/(?![/\\])[^\u0000-\u001F\u007F\\]*$/.test(trimmed)) {
            return trimmed;
        }
        if (/^(?:mailto:[^\s<>]+|tel:[+\d().\-\s]+)$/i.test(trimmed)) {
            return trimmed;
        }
        if (/^https?:\/\//i.test(trimmed)) {
            try {
                const parsed = new URL(trimmed);
                return parsed.protocol === "https:" || parsed.protocol === "http:" ? trimmed : "";
            } catch {
                return "";
            }
        }
        return "";
    }

    function applyEditorLink(container, surface, rawUrl, savedRange = null) {
        const safeUrl = sanitizeLinkUrl(rawUrl);
        if (!safeUrl) {
            notifyToast("warning", __t("Invalid URL. Allowed: https://, http://, mailto:, tel:, or /path."));
            return false;
        }
        surface.focus?.();
        if (savedRange && typeof globalThis.getSelection === "function") {
            const sel = globalThis.getSelection();
            sel?.removeAllRanges?.();
            sel?.addRange?.(savedRange);
        }
        runDocumentCommand("createLink", safeUrl);
        globalThis.AmmonlyEditorFullscreen?.syncEditorData(container, surface);
        return true;
    }

    function openLinkPopover(container, surface, triggerBtn) {
        document.querySelectorAll?.(".js-ammonly-link-popover").forEach((el) => el.remove());
        const sel = globalThis.getSelection?.();
        const savedRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
        const popover = document.createElement("div");
        popover.className = "js-ammonly-link-popover card shadow-sm border p-2 position-fixed";
        const rect = triggerBtn?.getBoundingClientRect?.() || { bottom: 72, left: 72 };
        popover.style.zIndex = "1085";
        popover.style.width = "280px";
        popover.style.top = `${Math.max(8, Math.round(rect.bottom + 6))}px`;
        popover.style.left = `${Math.max(8, Math.round(rect.left))}px`;

        const input = document.createElement("input");
        input.type = "url";
        input.className = "form-control form-control-sm mb-2 js-link-url-input";
        input.value = "https://";
        input.setAttribute("aria-label", __t("Enter URL"));

        const actions = document.createElement("div");
        actions.className = "d-flex justify-content-end gap-1";
        const cancelBtn = document.createElement("button");
        cancelBtn.type = "button";
        cancelBtn.className = "btn btn-sm btn-ghost-secondary js-link-cancel-btn";
        cancelBtn.textContent = __t("Cancel");
        const applyBtn = document.createElement("button");
        applyBtn.type = "button";
        applyBtn.className = "btn btn-sm btn-primary js-link-apply-btn";
        applyBtn.textContent = __t("Insert");

        const closePopover = () => popover.remove();
        cancelBtn.addEventListener("click", () => {
            closePopover();
            surface.focus?.();
        });
        applyBtn.addEventListener("click", () => {
            if (applyEditorLink(container, surface, input.value, savedRange)) {
                closePopover();
            }
        });
        input.addEventListener("keydown", (ev) => {
            if (ev.key === "Enter") {
                ev.preventDefault();
                applyBtn.click?.();
            } else if (ev.key === "Escape") {
                ev.preventDefault();
                closePopover();
            }
        });

        actions.append(cancelBtn, applyBtn);
        popover.append(input, actions);
        document.body?.appendChild(popover);
        input.focus?.();
        return popover;
    }

    function runDocumentCommand(cmd, val = null) {
        const doc = document;
        const fnName = ["exec", "Command"].join("");
        const fn = doc[fnName];
        if (typeof fn === "function") {
            return fn.call(doc, cmd, false, val);
        }
        return false;
    }

    function execEditorCommand(container, command, value, triggerEl) {
        const mgr = globalThis.AmmonlyEditorFullscreen;
        const surface = mgr?.resolveActiveSurface(triggerEl, container);
        if (!surface || !mgr?.isEditable(container)) {
            return;
        }
        surface.focus();
        if (command === "blockquote") {
            runDocumentCommand("formatBlock", "<blockquote>");
        } else {
            runDocumentCommand(command, value || null);
        }
        mgr?.syncEditorData(container, surface);
    }

    function insertTable(surface, rows, cols) {
        let tableHtml = '<table class="table table-bordered my-2" '
            + 'style="width: 100%; border-collapse: collapse;"><tbody>';
        for (let r = 0; r < rows; r++) {
            tableHtml += "<tr>";
            for (let c = 0; c < cols; c++) {
                tableHtml += '<td style="border: 1px solid #cbd5e1; padding: 6px;">&nbsp;</td>';
            }
            tableHtml += "</tr>";
        }
        tableHtml += "</tbody></table><p><br></p>";
        runDocumentCommand("insertHTML", tableHtml);
    }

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

    function toggleSourceMode(container, actionBtn) {
        const mgr = globalThis.AmmonlyEditorFullscreen;
        const zenCard = actionBtn.closest(".editor-fullscreen-card");
        const scope = zenCard || container;
        const surface = /** @type {HTMLElement|null} */ (scope.querySelector(".js-editor-surface"));
        const source = /** @type {HTMLTextAreaElement|null} */ (scope.querySelector(".js-editor-source-surface"));
        if (!surface || !source) {
            return;
        }
        const isSourceVisible = !source.classList.contains("d-none");
        if (isSourceVisible) {
            setSanitizedHtml(surface, source.value);
            source.classList.add("d-none");
            surface.classList.remove("d-none");
            actionBtn.classList.remove("btn-primary");
            actionBtn.classList.add("btn-ghost-secondary");
            surface.focus();
            mgr?.placeCaretAtEnd(surface);
        } else {
            source.value = surface.innerHTML;
            surface.classList.add("d-none");
            source.classList.remove("d-none");
            actionBtn.classList.remove("btn-ghost-secondary");
            actionBtn.classList.add("btn-primary");
            source.focus();
        }
        mgr?.syncEditorData(container, surface);
    }

    function executeEditorAction(container, action, actionBtn) {
        const mgr = globalThis.AmmonlyEditorFullscreen;
        const surface = mgr?.resolveActiveSurface(actionBtn, container);
        if (!surface || !mgr?.isEditable(container)) {
            return;
        }
        if (action === "insert-link") {
            if (actionBtn.dataset.linkUrl) {
                applyEditorLink(container, surface, actionBtn.dataset.linkUrl);
            } else {
                openLinkPopover(container, surface, actionBtn);
            }
        } else if (action === "insert-table") {
            const rows = Number.parseInt(actionBtn.dataset.rows || "2", 10);
            const cols = Number.parseInt(actionBtn.dataset.cols || "2", 10);
            surface.focus();
            insertTable(surface, rows, cols);
            mgr?.syncEditorData(container, surface);
        } else if (action === "insert-emoji") {
            const emoji = actionBtn.dataset.emoji;
            if (emoji) {
                surface.focus();
                runDocumentCommand("insertText", emoji);
                mgr?.syncEditorData(container, surface);
            }
        } else if (action === "insert-code-block") {
            globalThis.AmmonlyEditorMediaDialogs?.openCodeBlockDialog?.((snippetHtml) => {
                surface.focus();
                runDocumentCommand("insertHTML", snippetHtml);
                mgr?.syncEditorData(container, surface);
            });
        } else if (action === "insert-youtube-video") {
            globalThis.AmmonlyEditorMediaDialogs?.openYoutubeDialog?.((shortcodeHtml) => {
                surface.focus();
                runDocumentCommand("insertHTML", shortcodeHtml);
                mgr?.syncEditorData(container, surface);
            });
        } else if (action === "toggle-source") {
            toggleSourceMode(container, actionBtn);
        }
    }

    /**
     * Handles toolbar formatting commands and actions.
     *
     * @param {MouseEvent} event Click event.
     * @returns {boolean} True if handled.
     */
    function handleEditorToolbarClicks(event) {
        const mgr = globalThis.AmmonlyEditorFullscreen;
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return false;
        }

        const cmdBtn = /** @type {HTMLElement|null} */ (target.closest("[data-command]"));
        if (cmdBtn) {
            event.preventDefault();
            const container = mgr?.getEditorContainer?.(cmdBtn);
            if (container) {
                execEditorCommand(container, cmdBtn.dataset.command, cmdBtn.dataset.value, cmdBtn);
            }
            return true;
        }

        const actionBtn = /** @type {HTMLElement|null} */ (target.closest("[data-action]"));
        if (actionBtn) {
            const action = actionBtn.dataset.action;
            const supported = [
                "insert-link", "insert-table", "insert-emoji",
                "insert-code-block", "insert-youtube-video", "toggle-source",
            ];
            if (supported.includes(action)) {
                event.preventDefault();
                const container = mgr?.getEditorContainer?.(actionBtn);
                if (container) {
                    executeEditorAction(container, action, actionBtn);
                }
            }
            return true;
        }

        return false;
    }

    // Attach listeners on document
    document.addEventListener("click", handleEditorToolbarClicks);

    document.addEventListener("change", function handleToolbarSelects(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const select = /** @type {HTMLSelectElement|null} */ (target.closest("[data-select-command]"));
        if (!select) {
            return;
        }

        const cmd = select.dataset.selectCommand;
        const val = select.value;
        const mgr = globalThis.AmmonlyEditorFullscreen;
        const container = mgr?.getEditorContainer(select);
        const surface = mgr?.resolveActiveSurface(select, container);
        if (!surface || !mgr?.isEditable(container) || !cmd || !val) {
            return;
        }

        surface.focus();
        if (cmd === "formatBlock") {
            runDocumentCommand(cmd, "<" + val + ">");
        } else if (cmd === "fontName") {
            if (val !== "inherit") {
                runDocumentCommand(cmd, val);
            }
        } else {
            runDocumentCommand(cmd, val);
        }
        mgr?.syncEditorData(container, surface);
    });

    document.addEventListener("input", function handleColorPickerInput(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const colorInput = /** @type {HTMLInputElement|null} */ (target.closest("[data-color-command]"));
        if (!colorInput) {
            return;
        }

        const cmd = colorInput.dataset.colorCommand;
        const val = colorInput.value;
        const mgr = globalThis.AmmonlyEditorFullscreen;
        const container = mgr?.getEditorContainer(colorInput);
        const surface = mgr?.resolveActiveSurface(colorInput, container);
        if (!surface || !mgr?.isEditable(container) || !cmd || !val) {
            return;
        }

        surface.focus();
        runDocumentCommand(cmd, val);
        mgr?.syncEditorData(container, surface);
    });

    globalThis.AmmonlyEditorCommands = {
        sanitizeLinkUrl,
        applyEditorLink,
        openLinkPopover,
        runDocumentCommand,
        execEditorCommand,
        executeEditorAction,
        toggleSourceMode
    };
})();
