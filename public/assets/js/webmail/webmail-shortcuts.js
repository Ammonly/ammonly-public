/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-shortcuts.js
 * @description WCAG 2.1 SC 2.1.4 & Polish AltGr-safe keyboard shortcuts + Cheatsheet Modal for Webmail.
 */

(function (root) {
    const __t = (s) => (root.AmmonlyUtils?.t || root.t)?.(s) ?? s;
    const PREF_SINGLE_KEY = "ammonly_webmail_single_key_shortcuts";

    function isSingleKeyEnabled() {
        try {
            return localStorage.getItem(PREF_SINGLE_KEY) !== "0";
        } catch {
            return true;
        }
    }

    function setSingleKeyEnabled(enabled) {
        try {
            localStorage.setItem(PREF_SINGLE_KEY, enabled ? "1" : "0");
        } catch (err) {
            root.AmmonlyDebug?.(err);
        }
    }

    function isTypingContext(el) {
        if (!el || !(el instanceof Element)) {
            return false;
        }
        const tag = el.tagName ? el.tagName.toLowerCase() : "";
        return (
            tag === "input" ||
            tag === "textarea" ||
            tag === "select" ||
            Boolean(el.isContentEditable) ||
            el.getAttribute("role") === "textbox"
        );
    }

    function navigateMessageRow(direction) {
        root.AmmonlyWebmailUI?.removeAllTooltips();
        const rows = Array.from(document.querySelectorAll(".webmail-message-row:not(.d-none)"))
            .filter((r) => !r.closest(".d-none"));
        if (rows.length === 0) {
            return;
        }

        const activeIndex = rows.findIndex((r) => r.classList.contains("active"));
        let nextIndex = activeIndex + direction;
        if (activeIndex === -1) {
            nextIndex = direction > 0 ? 0 : rows.length - 1;
        } else if (nextIndex < 0 || nextIndex >= rows.length) {
            return;
        }

        const targetRow = rows[nextIndex];
        if (targetRow) {
            targetRow.scrollIntoView({ block: "nearest", behavior: "smooth" });
            targetRow.click();
        }
    }

    function triggerPreviewToolbarButton(selector) {
        const btn = document.querySelector("#webmail-preview-toolbar " + selector);
        if (btn instanceof HTMLElement) {
            btn.click();
        }
    }

    function postQuickRowAction(actionName) {
        const activeRow = document.querySelector(".webmail-message-row.active");
        if (!activeRow) {
            return;
        }
        const mailboxId = activeRow.getAttribute("data-mailbox-id");
        const folder = activeRow.getAttribute("data-folder");
        const uid = activeRow.getAttribute("data-uid");
        if (!mailboxId || !folder || !uid) {
            return;
        }
        if (actionName === "archive" || actionName === "trash") {
            const nextUid = root.AmmonlyWebmailMessages?.prepareAutoAdvance?.(activeRow);
            if (!nextUid) {
                root.AmmonlyWebmailMessages?.renderEmptyPreviewPlaceholder?.();
            }
        }

        const csrf = root.AmmonlyWebmailTree ? root.AmmonlyWebmailTree.getCsrfToken() : "";
        const fd = new FormData();
        fd.append("mailbox_id", mailboxId);
        fd.append("folder", folder);
        fd.append("uid", uid);
        fd.append("action", actionName);

        const rawUrl = "/htmx/mail/messages/action";
        const url = root.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
        globalThis.AmmonlyApiClient.raw(url, {
            method: "POST",
            headers: { "X-CSRF-Token": csrf },
            body: fd
        }).then(function () {
            document.body.dispatchEvent(new CustomEvent("webmailMessageActionCompleted", {
                detail: { action: actionName }
            }));
        }).catch(function (err) {
            root.AmmonlyDebug?.(err);
        });
    }

    function toggleActiveRowFlag() {
        const activeRow = document.querySelector(".webmail-message-row.active");
        if (!activeRow) {
            return;
        }
        const starBtn = activeRow.querySelector(".webmail-quick-flag-btn, [hx-vals*='flag'], [hx-vals*='unflag']");
        if (starBtn instanceof HTMLElement) {
            starBtn.click();
            return;
        }
        const isFlagged = activeRow.classList.contains("is-flagged")
            || Boolean(activeRow.querySelector(".is-flagged"));
        postQuickRowAction(isFlagged ? "unflag" : "flag");
    }

    function toggleActiveRowUnread() {
        const activeRow = document.querySelector(".webmail-message-row.active");
        if (!activeRow) {
            return;
        }
        const isUnread = activeRow.classList.contains("webmail-message-unread");
        postQuickRowAction(isUnread ? "mark_read" : "mark_unread");
    }

    function closeCheatsheetModal() {
        document.getElementById("webmail-shortcuts-modal-wrapper")?.remove();
    }

    function buildShortcutRow(kbdText, labelText) {
        const tr = document.createElement("tr");
        const tdKey = document.createElement("td");
        tdKey.className = "py-1.5 pe-3 text-nowrap";
        const kbd = document.createElement("kbd");
        kbd.className = "px-2 py-0.5 border rounded bg-body-tertiary text-body fw-semibold small";
        kbd.textContent = kbdText;
        tdKey.appendChild(kbd);

        const tdDesc = document.createElement("td");
        tdDesc.className = "py-1.5 small text-secondary";
        tdDesc.textContent = labelText;

        tr.append(tdKey, tdDesc);
        return tr;
    }

    function openCheatsheetModal() {
        closeCheatsheetModal();
        const wrapper = document.createElement("div");
        wrapper.id = "webmail-shortcuts-modal-wrapper";

        const modal = document.createElement("div");
        modal.className = "modal modal-blur fade show d-block";
        modal.setAttribute("role", "dialog");
        modal.setAttribute("aria-modal", "true");
        modal.setAttribute("aria-label", __t("Keyboard shortcuts"));

        const dialog = document.createElement("div");
        dialog.className = "modal-dialog modal-dialog-centered";
        const content = document.createElement("div");
        content.className = "modal-content shadow-lg border";

        const header = document.createElement("div");
        header.className = "modal-header py-2.5 px-3 bg-body-tertiary";
        const title = document.createElement("h5");
        title.className = "modal-title fw-bold";
        title.textContent = __t("Webmail keyboard shortcuts");
        const closeBtn = document.createElement("button");
        closeBtn.type = "button";
        closeBtn.className = "btn-close";
        closeBtn.setAttribute("aria-label", __t("Close"));
        closeBtn.addEventListener("click", closeCheatsheetModal);
        header.append(title, closeBtn);

        const body = document.createElement("div");
        body.className = "modal-body p-3";
        const table = document.createElement("table");
        table.className = "table table-sm table-borderless mb-3";
        const tbody = document.createElement("tbody");
        const pairs = [
            ["c", __t("Compose new message")],
            ["j / ↓", __t("Next message")],
            ["k / ↑", __t("Previous message")],
            ["r / a / f", __t("Reply / Reply all / Forward")],
            ["e", __t("Archive selected message")],
            ["Delete / #", __t("Move message to trash")],
            ["s", __t("Toggle star / flag")],
            ["u", __t("Toggle read / unread")],
            ["/", __t("Focus message search")],
            ["Ctrl + Enter", __t("Send message from composer")],
            ["Esc", __t("Return to list or close modal")],
            ["?", __t("Show keyboard shortcuts")]
        ];
        pairs.forEach(([k, desc]) => tbody.appendChild(buildShortcutRow(k, desc)));
        table.appendChild(tbody);

        const toggleWrap = document.createElement("label");
        toggleWrap.className = "form-check form-switch mb-0 pt-2 border-top d-flex align-items-center gap-2";
        const toggleInput = document.createElement("input");
        toggleInput.type = "checkbox";
        toggleInput.className = "form-check-input";
        toggleInput.checked = isSingleKeyEnabled();
        toggleInput.addEventListener("change", function () {
            setSingleKeyEnabled(toggleInput.checked);
        });
        const toggleLabel = document.createElement("span");
        toggleLabel.className = "form-check-label small";
        toggleLabel.textContent = __t("Enable single-key shortcuts (WCAG 2.1.4)");
        toggleWrap.append(toggleInput, toggleLabel);

        body.append(table, toggleWrap);
        content.append(header, body);
        dialog.appendChild(content);
        modal.appendChild(dialog);

        const backdrop = document.createElement("div");
        backdrop.className = "modal-backdrop fade show";
        backdrop.addEventListener("click", closeCheatsheetModal);
        wrapper.append(modal, backdrop);
        document.body.appendChild(wrapper);
    }

    function closeAnyOpenWebmailModal() {
        if (document.getElementById("webmail-shortcuts-modal-wrapper")) {
            closeCheatsheetModal();
            return true;
        }
        if (document.getElementById("webmail-message-source-modal")
            || document.getElementById("webmail-attachment-preview-modal")) {
            root.webmailCloseSourceModal?.();
            return true;
        }
        if (document.getElementById("webmail-folder-modal")) {
            root.webmailCloseFolderModal?.();
            return true;
        }
        if (document.getElementById("webmail-folder-delete-modal")) {
            root.webmailCloseFolderDeleteModal?.();
            return true;
        }
        if (document.getElementById("webmail-mailbox-info-modal")) {
            root.webmailCloseMailboxInfoModal?.();
            return true;
        }
        if (document.getElementById("webmail-mailbox-unassign-modal")) {
            root.webmailCloseMailboxUnassignModal?.();
            return true;
        }
        const settingsContainer = document.getElementById("webmail-settings-modal-container");
        if (settingsContainer && settingsContainer.children.length > 0) {
            settingsContainer.replaceChildren();
            return true;
        }
        return false;
    }

    function handleEscapeKey(e) {
        if (closeAnyOpenWebmailModal()) {
            e.preventDefault();
            return;
        }
        if (isTypingContext(e.target) && e.target instanceof HTMLElement) {
            e.target.blur();
            return;
        }
        document.getElementById("webmail-workspace")?.classList.remove("is-viewing-message");
    }

    function handleComposerCtrlEnter(e) {
        const composeForm = e.target instanceof Element ? e.target.closest("#webmail-compose-form") : null;
        if (composeForm) {
            e.preventDefault();
            document.getElementById("webmail-compose-submit-btn")?.click();
        }
    }

    const SINGLE_KEY_ACTIONS = {
        c: () => document.getElementById("btn-webmail-compose")?.click(),
        j: () => navigateMessageRow(1),
        ArrowDown: () => navigateMessageRow(1),
        k: () => navigateMessageRow(-1),
        ArrowUp: () => navigateMessageRow(-1),
        "/": () => document.getElementById("webmail-search-messages-input")?.focus(),
        r: () => triggerPreviewToolbarButton('[hx-get*="reply_uid="]'),
        a: () => triggerPreviewToolbarButton('[hx-get*="reply_all_uid="]'),
        f: () => triggerPreviewToolbarButton('[hx-get*="forward_uid="]'),
        e: () => postQuickRowAction("archive"),
        Delete: () => postQuickRowAction("trash"),
        "#": () => postQuickRowAction("trash"),
        s: () => toggleActiveRowFlag(),
        u: () => toggleActiveRowUnread()
    };

    function handleGlobalKeydown(e) {
        if (e.altKey) {
            return;
        }
        if ((e.ctrlKey || e.metaKey) && e.key === "Enter") {
            handleComposerCtrlEnter(e);
            return;
        }
        if (e.key === "Escape") {
            handleEscapeKey(e);
            return;
        }
        if (
            e.ctrlKey
            || e.metaKey
            || isTypingContext(e.target)
            || Boolean(document.querySelector(".modal.show, .modal.d-block"))
        ) {
            return;
        }
        if (e.key === "?") {
            e.preventDefault();
            openCheatsheetModal();
            return;
        }
        const handler = isSingleKeyEnabled() ? SINGLE_KEY_ACTIONS[e.key] : null;
        if (handler) {
            e.preventDefault();
            handler();
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        const manager = root.AmmonlyKeyboardManager || globalThis.AmmonlyKeyboardManager;
        if (manager?.registerScoped) {
            manager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = root.document || globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function initKeyboardShortcuts() {
        registerScopedKeydown("webmail_shortcuts", (e) => {
            handleGlobalKeydown(e);
            return Boolean(e?.defaultPrevented);
        });
    }

    root.webmailSelectNextMessage = function () {
        navigateMessageRow(1);
    };

    root.webmailSelectPrevMessage = function () {
        navigateMessageRow(-1);
    };

    root.AmmonlyWebmailShortcuts = {
        init: initKeyboardShortcuts,
        navigateMessageRow: navigateMessageRow,
        openCheatsheetModal: openCheatsheetModal,
        closeCheatsheetModal: closeCheatsheetModal,
        handleGlobalKeydown: handleGlobalKeydown
    };
})(globalThis);
