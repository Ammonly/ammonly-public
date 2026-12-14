/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file comments-editor.js
 * @description Formatting toolbar, textarea resizing, cursor manipulation, and file staging.
 * @module Comments/Editor
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function formatFileSize(bytes) {
        if (bytes < 1024) return bytes + " B";
        if (bytes < 1048576) return (bytes / 1024).toFixed(1) + " KB";
        return (bytes / 1048576).toFixed(1) + " MB";
    }

    const supportsCssFieldSizing = typeof globalThis.CSS !== "undefined"
        && typeof globalThis.CSS.supports === "function"
        && globalThis.CSS.supports("field-sizing", "content");

    function autoResizeTextarea(el) {
        if (!el || supportsCssFieldSizing) return;
        el.style.height = "auto";
        const newHeight = Math.min(Math.max(el.scrollHeight, 52), 240);
        el.style.height = newHeight + "px";
    }

    function insertAtCursor(el, text) {
        const start = el.selectionStart;
        const end = el.selectionEnd;
        const val = el.value;
        el.value = val.substring(0, start) + text + val.substring(end);
        el.selectionStart = el.selectionEnd = start + text.length;
        autoResizeTextarea(el);
    }

    function wrapSelection(textarea, before, after) {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const val = textarea.value;
        const selected = val.substring(start, end);
        const replacement = before + (selected || "text") + after;
        textarea.value = val.substring(0, start) + replacement + val.substring(end);
        textarea.selectionStart = start + before.length;
        textarea.selectionEnd = start + replacement.length - after.length;
        textarea.focus();
        autoResizeTextarea(textarea);
    }

    function prefixLines(textarea, prefix) {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const val = textarea.value;
        const selected = val.substring(start, end) || "entry";
        const lines = selected.split("\n").map(function (line) {
            return prefix + line;
        }).join("\n");
        textarea.value = val.substring(0, start) + lines + val.substring(end);
        textarea.selectionStart = start;
        textarea.selectionEnd = start + lines.length;
        textarea.focus();
        autoResizeTextarea(textarea);
    }

    function applyFormattingCommand(textarea, format) {
        switch (format) {
            case "bold":
                wrapSelection(textarea, "**", "**");
                break;
            case "italic":
                wrapSelection(textarea, "*", "*");
                break;
            case "underline":
                wrapSelection(textarea, "__", "__");
                break;
            case "strike":
                wrapSelection(textarea, "~", "~");
                break;
            case "link":
                wrapSelection(textarea, "[", "](https://)");
                break;
            case "ol":
                prefixLines(textarea, "1. ");
                break;
            case "ul":
                prefixLines(textarea, "- ");
                break;
            case "quote":
                prefixLines(textarea, "> ");
                break;
            case "code":
                wrapSelection(textarea, "`", "`");
                break;
            case "codeblock":
                wrapSelection(textarea, "```\n", "\n```");
                break;
        }
    }

    function renderStagedFiles(fileInput, container) {
        clearDomNode(container);
        const files = fileInput.files;
        if (!files || files.length === 0) {
            container.classList.add("d-none");
            return;
        }

        container.classList.remove("d-none");
        for (const f of files) {
            const chip = document.createElement("span");
            chip.className = "badge bg-secondary-subtle text-secondary border composer-staged-chip d-inline-flex "
                + "align-items-center gap-1 py-1 px-2";
            chip.textContent = f.name + " (" + formatFileSize(f.size) + ")";
            container.appendChild(chip);
        }
    }

    function setupTimelineFileAttachment(dropzone, fileInput, stagedContainer, attachBtn) {
        if (attachBtn && fileInput) {
            attachBtn.addEventListener("click", function (e) {
                e.preventDefault();
                fileInput.click();
            });
        }

        if (fileInput && stagedContainer) {
            fileInput.addEventListener("change", function () {
                renderStagedFiles(fileInput, stagedContainer);
            });
        }

        if (dropzone && fileInput && stagedContainer) {
            ["dragenter", "dragover"].forEach(function (eventName) {
                dropzone.addEventListener(eventName, function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.add("composer-dropzone--active");
                });
            });

            ["dragleave", "drop"].forEach(function (eventName) {
                dropzone.addEventListener(eventName, function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.remove("composer-dropzone--active");
                });
            });

            dropzone.addEventListener("drop", function (e) {
                const dt = e.dataTransfer;
                if (!dt?.files?.length) return;
                fileInput.files = dt.files;
                renderStagedFiles(fileInput, stagedContainer);
            });
        }
    }

    globalThis.AmmonlyCommentsEditor = {
        escapeHtml,
        formatFileSize,
        autoResizeTextarea,
        insertAtCursor,
        applyFormattingCommand,
        renderStagedFiles,
        setupTimelineFileAttachment
    };
})();
