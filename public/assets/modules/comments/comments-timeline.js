/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/comments/comments-timeline.js
 * @description Modern conversational comments timeline interactive behavior.
 */

(function () {
    const Editor = () => globalThis.AmmonlyCommentsEditor;
    const Autocomplete = () => globalThis.AmmonlyCommentsAutocomplete;

    /**
     * Initializes comment timeline interactions for a given root container.
     *
     * @param {HTMLElement} root
     */
    function initCommentsTimeline(root) {
        if (!root || root.dataset.commentsInit === "1") {
            return;
        }
        root.dataset.commentsInit = "1";

        const stream = root.querySelector(".comments-stream-container");
        const textarea = root.querySelector(".composer-textarea");
        const form = root.querySelector(".comments-composer-form");
        const dropzone = root.querySelector(".slack-composer");
        const fileInput = root.querySelector(".composer-file-input");
        const stagedContainer = root.querySelector(".composer-staged-files");
        const attachBtn = root.querySelector(".btn-trigger-attach");
        const replyBanner = root.querySelector(".composer-reply-banner");
        const replyParentIdInput = root.querySelector("input[name='parent_id']");
        const replyAuthorSpan = root.querySelector(".reply-target-author");
        const replyTextSpan = root.querySelector(".reply-target-text");
        const cancelReplyBtn = root.querySelector(".btn-cancel-reply");
        const formatToolbar = root.querySelector(".composer-formatting-toolbar");
        const toggleFormatBtn = root.querySelector(".btn-toggle-formatting");
        const mentionBtn = root.querySelector(".btn-insert-mention");
        const recordRefBtn = root.querySelector(".btn-insert-record-ref");
        const autocompleteDropdown = root.querySelector(".comments-autocomplete-dropdown");

        const initAc = Autocomplete()?.initAutocomplete || function () {
            return {
                checkCursorToken: function () {},
                handleKeydown: function () { return false; },
                openTrigger: function () {},
                close: function () {}
            };
        };
        const autocomplete = initAc(textarea, autocompleteDropdown);

        if (stream) {
            stream.scrollTop = 0;
        }

        setupTimelineTooltips(root);
        setupTimelineTextarea(textarea, root.querySelector(".btn-submit-comment"), autocomplete);
        setupTimelineToolbar(root, textarea, toggleFormatBtn, formatToolbar, mentionBtn, recordRefBtn, autocomplete);

        if (Editor()?.setupTimelineFileAttachment) {
            Editor().setupTimelineFileAttachment(dropzone, fileInput, stagedContainer, attachBtn);
        }

        setupTimelineDelegation(root, textarea, {
            replyParentIdInput,
            replyAuthorSpan,
            replyTextSpan,
            replyBanner,
            cancelReplyBtn
        });
        setupTimelineShortcuts(textarea, form, autocomplete);
    }

    function setupTimelineTooltips(root) {
        if (!root || !globalThis.bootstrap || typeof globalThis.bootstrap.Tooltip !== "function") {
            return;
        }
        root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
            globalThis.bootstrap.Tooltip.getOrCreateInstance(el);
        });
    }

    function setupTimelineTextarea(textarea, submitBtn, autocomplete) {
        if (!textarea) return;
        textarea.addEventListener("input", function () {
            Editor()?.autoResizeTextarea?.(textarea);
            if (submitBtn) {
                submitBtn.classList.toggle("is-active", textarea.value.trim().length > 0);
            }
            autocomplete.checkCursorToken();
        });
        textarea.addEventListener("click", function () {
            autocomplete.checkCursorToken();
        });
        textarea.addEventListener("keyup", function (e) {
            if (["ArrowLeft", "ArrowRight", "Home", "End", "Backspace"].includes(e.key)) {
                autocomplete.checkCursorToken();
            }
        });
    }

    function setupTimelineToolbar(
        root,
        textarea,
        toggleFormatBtn,
        formatToolbar,
        mentionBtn,
        recordRefBtn,
        autocomplete
    ) {
        root.querySelectorAll(
            ".btn-toggle-formatting, .btn-format-cmd, .btn-insert-mention, "
            + ".btn-insert-record-ref, .btn-insert-emoji, .btn-trigger-attach"
        ).forEach(function (btn) {
            btn.addEventListener("mousedown", function (e) {
                e.preventDefault();
            });
        });

        if (toggleFormatBtn && formatToolbar) {
            toggleFormatBtn.addEventListener("click", function (e) {
                e.preventDefault();
                const isHidden = formatToolbar.classList.toggle("d-none");
                toggleFormatBtn.classList.toggle("active", !isHidden);
                if (textarea) textarea.focus();
            });
        }

        if (formatToolbar && textarea) {
            formatToolbar.querySelectorAll(".btn-format-cmd").forEach(function (btn) {
                btn.addEventListener("click", function (e) {
                    e.preventDefault();
                    Editor()?.applyFormattingCommand?.(textarea, btn.dataset.format);
                });
            });
        }

        if (mentionBtn && textarea) {
            mentionBtn.addEventListener("click", function (e) {
                e.preventDefault();
                autocomplete.openTrigger("@");
            });
        }

        if (recordRefBtn && textarea) {
            recordRefBtn.addEventListener("click", function (e) {
                e.preventDefault();
                autocomplete.openTrigger("#");
            });
        }

        root.querySelectorAll(".btn-insert-emoji").forEach(function (btn) {
            btn.addEventListener("click", function () {
                const emoji = btn.dataset.emoji || "";
                if (textarea && emoji) {
                    Editor()?.insertAtCursor?.(textarea, emoji);
                    textarea.focus();
                }
            });
        });
    }

    function setupTimelineDelegation(root, textarea, ctx) {
        root.addEventListener("click", function (e) {
            const target = e.target;
            const replyBtn = target.closest(".btn-comment-reply");
            if (replyBtn) {
                handleReplyClick(replyBtn, ctx, textarea);
                return;
            }

            const copyBtn = target.closest(".btn-copy-comment");
            if (copyBtn) {
                handleCopyCommentClick(copyBtn);
                return;
            }

            const reactBtn = target.closest(".btn-quick-react");
            if (reactBtn && textarea && reactBtn.dataset.emoji) {
                Editor()?.insertAtCursor?.(textarea, " " + reactBtn.dataset.emoji + " ");
                textarea.focus();
            }
        });

        if (ctx.cancelReplyBtn) {
            ctx.cancelReplyBtn.addEventListener("click", function () {
                if (ctx.replyParentIdInput) ctx.replyParentIdInput.value = "";
                if (ctx.replyBanner) {
                    ctx.replyBanner.classList.remove("d-flex");
                    ctx.replyBanner.classList.add("d-none");
                }
            });
        }
    }

    function handleReplyClick(replyBtn, ctx, textarea) {
        const commentId = replyBtn.dataset.commentId || "";
        const author = replyBtn.dataset.author || "";
        const snippet = replyBtn.dataset.snippet || "";

        if (ctx.replyParentIdInput) ctx.replyParentIdInput.value = commentId;
        if (ctx.replyAuthorSpan) ctx.replyAuthorSpan.textContent = author;
        if (ctx.replyTextSpan) ctx.replyTextSpan.textContent = snippet;
        if (ctx.replyBanner) {
            ctx.replyBanner.classList.remove("d-none");
            ctx.replyBanner.classList.add("d-flex");
        }
        if (textarea) textarea.focus();
    }

    function handleCopyCommentClick(copyBtn) {
        const row = copyBtn.closest(".comment-row");
        const contentEl = row?.querySelector(".comment-content");
        if (!contentEl) return;

        const text = contentEl.innerText || contentEl.textContent || "";
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text.trim()).then(function () {
                const icon = copyBtn.querySelector("i");
                if (icon) {
                    const prevClass = icon.className;
                    icon.className = "bi bi-check2 text-success";
                    setTimeout(function () {
                        icon.className = prevClass;
                    }, 1500);
                }
            });
        }
    }

    const FORMAT_SHORTCUT_MAP = {
        b: "bold",
        i: "italic",
        k: "link",
    };

    function handleTimelineKeydown(e, textarea, form, autocomplete) {
        if (autocomplete.handleKeydown(e)) {
            return;
        }
        if (!e.ctrlKey && !e.metaKey) {
            return;
        }
        if (e.key === "Enter") {
            e.preventDefault();
            if (textarea.value.trim().length > 0) {
                form.requestSubmit();
            }
            return;
        }
        const cmd = FORMAT_SHORTCUT_MAP[e.key.toLowerCase()];
        if (cmd) {
            e.preventDefault();
            Editor()?.applyFormattingCommand?.(textarea, cmd);
        }
    }

    function setupTimelineShortcuts(textarea, form, autocomplete) {
        if (!textarea || !form) return;
        textarea.addEventListener("keydown", function (e) {
            handleTimelineKeydown(e, textarea, form, autocomplete);
        });
    }

    function initAllCommentsTimelines() {
        document.querySelectorAll(".comments-timeline-panel").forEach(initCommentsTimeline);
    }

    globalThis.initCommentsTimeline = initCommentsTimeline;
    globalThis.initAllCommentsTimelines = initAllCommentsTimelines;

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAllCommentsTimelines);
    } else {
        initAllCommentsTimelines();
    }

    document.addEventListener("htmx:afterSwap", function (evt) {
        const target = evt.detail?.target;
        if (!target) return;
        if (target.classList?.contains("comments-timeline-panel")) {
            initCommentsTimeline(target);
        } else if (target.querySelectorAll) {
            target.querySelectorAll(".comments-timeline-panel").forEach(initCommentsTimeline);
        }

        const stream = target.querySelector?.(".comments-stream-container");
        if (stream) stream.scrollTop = 0;
    });

    document.addEventListener("htmx:load", function (evt) {
        const elt = evt.detail?.elt || evt.target;
        if (elt) {
            if (elt.classList?.contains("comments-timeline-panel")) {
                initCommentsTimeline(elt);
            } else if (elt.querySelectorAll) {
                elt.querySelectorAll(".comments-timeline-panel").forEach(initCommentsTimeline);
            }
        }
    });

    document.addEventListener("extension-tab:shown", initAllCommentsTimelines);
    document.addEventListener("shown.bs.tab", initAllCommentsTimelines);
})();
