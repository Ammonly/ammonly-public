/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-messages.js
 * @description Quick row actions, auto-advance, mark as read timers, and HTMX lifecycle events.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const AUTO_MARK_AS_READ_DELAY_MS = 600;
    let autoMarkAsReadTimer = null;
    let pendingAutoAdvanceUid = null;
    let pendingAutoAdvanceRequested = false;

    function resolveActionUrl() {
        const raw = "/htmx/mail/messages/action";
        return globalThis.AmmonlyUtils?.prefixPath?.(raw) || raw;
    }

    function findAdjacentVisibleRow(activeRow) {
        const rows = Array.from(document.querySelectorAll(".webmail-message-row:not(.d-none)"))
            .filter((r) => !r.closest(".d-none"));
        const curIdx = rows.indexOf(activeRow);
        return curIdx < 0 ? null : (rows[curIdx + 1] || rows[curIdx - 1] || null);
    }

    function prepareAutoAdvance(uidOrRow) {
        let activeRow = null;
        if (uidOrRow && typeof uidOrRow === "object" && typeof uidOrRow.getAttribute === "function") {
            activeRow = uidOrRow;
        } else if (uidOrRow) {
            activeRow = document.querySelector('.webmail-message-row[data-uid="' + uidOrRow + '"]');
        }
        activeRow = activeRow || document.querySelector(".webmail-message-row.active");
        const nextRow = activeRow ? findAdjacentVisibleRow(activeRow) : null;
        pendingAutoAdvanceUid = nextRow ? nextRow.getAttribute("data-uid") : null;
        pendingAutoAdvanceRequested = true;
        return pendingAutoAdvanceUid;
    }

    const getCsrf = () => root.AmmonlyWebmailTree ? root.AmmonlyWebmailTree.getCsrfToken() : "";

    function clearAutoMarkAsReadTimer() {
        if (autoMarkAsReadTimer !== null) {
            clearTimeout(autoMarkAsReadTimer);
            autoMarkAsReadTimer = null;
        }
    }

    function setButtonIcon(btn, iconClass) {
        if (typeof document.createElement === "function" && typeof btn.replaceChildren === "function") {
            const icon = Object.assign(document.createElement("i"), { className: iconClass });
            icon.setAttribute("aria-hidden", "true");
            btn.replaceChildren(icon);
            return;
        }
        btn.innerHTML = '<i class="' + iconClass + '" aria-hidden="true"></i>';
    }

    function renderEmptyPreviewPlaceholder() {
        const previewCont = document.getElementById("webmail-preview-container");
        if (!previewCont || typeof document.createElement !== "function"
            || typeof previewCont.replaceChildren !== "function") return;
        const box = Object.assign(document.createElement("div"), {
            className: "h-100 d-flex flex-column align-items-center justify-content-center text-body-secondary p-4",
        });
        const icon = Object.assign(document.createElement("i"), {
            className: "bi bi-envelope-open display-4 mb-3 text-secondary opacity-50",
        });
        icon.setAttribute("aria-hidden", "true");
        const p = Object.assign(document.createElement("p"), {
            className: "lead mb-0", textContent: __t("Select a message from the list to view its preview."),
        });
        if (typeof box.append === "function") box.append(icon, p);
        else { box.appendChild(icon); box.appendChild(p); }
        previewCont.replaceChildren(box);
    }

    function markRowAsReadInDOM(row) {
        if (!row) return;
        row.classList.remove("webmail-message-unread", "fw-semibold", "bg-body-secondary");
        row.classList.add("bg-body");
        row.querySelector(".webmail-unread-dot")?.remove();
        const seenBtn = row.querySelector(".webmail-quick-seen-btn");
        if (seenBtn) {
            const label = __t("Mark as unread");
            [["data-action", "unread"], ["title", label], ["aria-label", label]]
                .forEach(([k, v]) => seenBtn.setAttribute(k, v));
            seenBtn.classList.remove("is-unread");
            seenBtn.classList.add("is-seen");
            setButtonIcon(seenBtn, "bi bi-envelope text-body-secondary");
        }
    }

    function postRowAction(mailboxId, folder, action, uid) {
        const fd = new FormData();
        [["mailbox_id", mailboxId], ["folder", folder], ["action", action], ["uids[]", uid]]
            .forEach(([k, v]) => fd.append(k, v));
        return globalThis.AmmonlyApiClient.raw(resolveActionUrl(), {
            method: "POST", headers: { "X-CSRF-Token": getCsrf() }, body: fd,
        });
    }

    function executeAutoMarkAsRead(uid, folder, mailboxId) {
        const currentRow = document.querySelector('.webmail-message-row.active[data-uid="' + uid + '"]');
        if (!currentRow) return;
        const stillUnread = currentRow.classList.contains("webmail-message-unread")
            || Boolean(currentRow.querySelector(".webmail-quick-seen-btn")?.classList.contains("is-unread"));
        if (!stillUnread) return;

        markRowAsReadInDOM(currentRow);
        root.AmmonlyWebmailCache?.adjustFolderUnreadCount?.(mailboxId, folder, -1);
        root.AmmonlyWebmailCache?.refreshSnapshotForActiveContainer?.();
        postRowAction(mailboxId, folder, "read", uid).catch((err) => globalThis.AmmonlyDebug?.(err));
    }

    function scheduleAutoMarkAsRead(row) {
        clearAutoMarkAsReadTimer();
        if (!row) return;
        const isUnread = row.classList.contains("webmail-message-unread")
            || row.classList.contains("fw-semibold")
            || Boolean(row.querySelector(".webmail-quick-seen-btn")?.classList.contains("is-unread"));
        const uid = row.getAttribute("data-uid");
        const folder = row.getAttribute("data-folder");
        const mailboxId = row.getAttribute("data-mailbox-id");
        if (!isUnread || !uid || !folder || !mailboxId) return;

        autoMarkAsReadTimer = setTimeout(function () {
            autoMarkAsReadTimer = null;
            executeAutoMarkAsRead(uid, folder, mailboxId);
        }, AUTO_MARK_AS_READ_DELAY_MS);
    }

    function updateFlagButtonState(flagBtn, isNowFlagged) {
        const label = isNowFlagged ? __t("Remove star") : __t("Add star");
        flagBtn.setAttribute("data-action", isNowFlagged ? "unflag" : "flag");
        flagBtn.setAttribute("title", label);
        flagBtn.setAttribute("aria-label", label);
        flagBtn.classList.toggle("is-flagged", isNowFlagged);
        setButtonIcon(flagBtn, isNowFlagged ? "bi bi-star-fill text-warning" : "bi bi-star text-body-secondary");
    }

    function updateSeenButtonState(seenBtn, isNowRead) {
        const label = isNowRead ? __t("Mark as unread") : __t("Mark as read");
        seenBtn.setAttribute("data-action", isNowRead ? "unread" : "read");
        seenBtn.setAttribute("title", label);
        seenBtn.setAttribute("aria-label", label);
        seenBtn.classList.toggle("is-unread", !isNowRead);
        seenBtn.classList.toggle("is-seen", isNowRead);
        setButtonIcon(seenBtn, isNowRead ? "bi bi-envelope text-body-secondary" : "bi bi-envelope-fill text-primary");

        const row = seenBtn.closest(".webmail-message-row");
        if (!row) return;
        row.classList.toggle("webmail-message-unread", !isNowRead);
        const dot = row.querySelector(".webmail-unread-dot");
        if (isNowRead && dot) {
            dot.remove();
        } else if (!isNowRead && !dot) {
            const senderBox = row.querySelector(".webmail-message-main .d-flex");
            if (senderBox) {
                const newDot = document.createElement("span");
                newDot.className = "webmail-unread-dot bg-primary rounded-circle me-1 flex-shrink-0";
                newDot.setAttribute("title", __t("Unread"));
                senderBox.prepend(newDot);
            }
        }
    }

    function handleThreadToggleButton(threadBtn, e) {
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
        const targetId = threadBtn.getAttribute("data-thread-target");
        const container = targetId ? document.getElementById(targetId) : null;
        if (container) {
            const isHidden = container.classList.toggle("d-none");
            threadBtn.setAttribute("aria-expanded", isHidden ? "false" : "true");
        }
    }

    function applyQuickRowMutationInDom(flagBtn, seenBtn, action, mailboxId, folder) {
        if (flagBtn) {
            updateFlagButtonState(flagBtn, action === "flag");
        } else if (seenBtn) {
            const isNowRead = action === "read";
            updateSeenButtonState(seenBtn, isNowRead);
            root.AmmonlyWebmailCache?.adjustFolderUnreadCount?.(mailboxId, folder, isNowRead ? -1 : 1);
        }
        root.AmmonlyWebmailCache?.refreshSnapshotForActiveContainer?.();
    }

    function executeQuickRowArchive(archiveBtn, uid, folder, mailboxId) {
        const row = archiveBtn.closest(".webmail-message-row");
        const threadChildren = document.getElementById("thread-children-" + uid);
        const wasActive = Boolean(row?.classList.contains("active"));
        const wasUnread = Boolean(
            row?.classList.contains("webmail-message-unread")
            || row?.querySelector?.(".webmail-quick-seen-btn.is-unread")
        );
        if (wasActive && row) prepareAutoAdvance(row);
        if (row) {
            row.classList.add("d-none");
            row.classList.remove("selected", "active");
        }
        threadChildren?.classList.add("d-none");
        if (wasUnread) root.AmmonlyWebmailCache?.adjustFolderUnreadCount?.(mailboxId, folder, -1);
        root.AmmonlyWebmailSelection?.updateBulkToolbarUI?.();
        root.AmmonlyWebmailCache?.refreshSnapshotForActiveContainer?.();
        if (wasActive && !pendingAutoAdvanceUid) renderEmptyPreviewPlaceholder();

        postRowAction(mailboxId, folder, "archive", uid).then(function () {
            if (typeof CustomEvent === "function") {
                document.body?.dispatchEvent?.(new CustomEvent("webmailMessageActionCompleted", {
                    detail: { action: "archive" }
                }));
            }
        }).catch(function (err) {
            if (row) {
                row.classList.remove("d-none");
                if (wasActive) row.classList.add("active");
            }
            if (wasUnread) root.AmmonlyWebmailCache?.adjustFolderUnreadCount?.(mailboxId, folder, 1);
            root.AmmonlyWebmailSelection?.updateBulkToolbarUI?.();
            globalThis.AmmonlyDebug?.(err);
        });
    }

    function initQuickRowActions() {
        document.addEventListener("click", function (e) {
            const threadBtn = e.target.closest("[data-action='toggle-thread']");
            if (threadBtn) {
                handleThreadToggleButton(threadBtn, e);
                return;
            }

            const seenBtn = e.target.closest(".webmail-quick-seen-btn");
            const flagBtn = e.target.closest(".webmail-quick-flag-btn");
            const archiveBtn = e.target.closest(".webmail-quick-archive-btn");
            const targetBtn = seenBtn || flagBtn || archiveBtn;
            if (!targetBtn) return;

            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            clearAutoMarkAsReadTimer();

            const action = targetBtn.getAttribute("data-action");
            const uid = targetBtn.getAttribute("data-uid");
            const folder = targetBtn.getAttribute("data-folder");
            const mailboxId = targetBtn.getAttribute("data-mailbox-id");
            if (!action || !uid || !folder || !mailboxId) return;

            if (archiveBtn) {
                executeQuickRowArchive(archiveBtn, uid, folder, mailboxId);
                return;
            }

            applyQuickRowMutationInDom(flagBtn, seenBtn, action, mailboxId, folder);
            postRowAction(mailboxId, folder, action, uid).catch((err) => globalThis.AmmonlyDebug?.(err));
        }, true);
    }

    function initAutoAdvance() {
        document.addEventListener("click", function (e) {
            const actionBtn = e.target.closest(
                ".webmail-btn-action[hx-post], .dropdown-item[hx-post], [hx-post*='/htmx/mail/messages/action']"
            );
            const hxValsRaw = actionBtn?.getAttribute("hx-vals");
            if (!hxValsRaw) return;
            try {
                const vals = JSON.parse(hxValsRaw);
                if (["trash", "spam", "archive", "move"].includes(vals.action)) {
                    prepareAutoAdvance(vals.uid);
                }
            } catch {
                pendingAutoAdvanceUid = null;
                pendingAutoAdvanceRequested = false;
            }
        }, true);
    }

    function advanceToTargetRow(nextRow) {
        root.htmx?.process?.(nextRow);
        nextRow.scrollIntoView?.({ block: "nearest", behavior: "smooth" });
        nextRow.click?.();
        const previewUrl = nextRow.getAttribute?.("hx-get") || nextRow.getAttribute?.("data-hx-get") || "";
        if (!nextRow["htmx-internal-data"] && previewUrl && root.htmx?.ajax) {
            root.htmx.ajax("GET", previewUrl, { target: "#webmail-preview-container", swap: "innerHTML" });
        }
    }

    function resetMessagesListInteractiveState() {
        clearAutoMarkAsReadTimer();
        root.AmmonlyWebmailSelection?.setAllScopeSelected(false);
        root.AmmonlyWebmailSelection?.updateBulkToolbarUI();
        if (pendingAutoAdvanceRequested || pendingAutoAdvanceUid) {
            const targetUid = pendingAutoAdvanceUid;
            pendingAutoAdvanceUid = null;
            pendingAutoAdvanceRequested = false;
            const nextRow = (targetUid
                ? document.querySelector('.webmail-message-row:not(.d-none)[data-uid="' + targetUid + '"]')
                : null) || document.querySelector(".webmail-message-row:not(.d-none)");
            if (nextRow) {
                advanceToTargetRow(nextRow);
            } else {
                renderEmptyPreviewPlaceholder();
                document.getElementById("webmail-workspace")?.classList?.remove?.("is-viewing-message");
            }
        }
    }

    function handleAfterSwap(evt) {
        root.AmmonlyWebmailUI?.removeAllTooltips();
        const targetId = evt.detail?.target?.id || "";
        if (targetId === "webmail-folders-container" || targetId === "webmail-folders-tree"
            || targetId.startsWith("account-folders-")) {
            root.AmmonlyWebmailTree?.restoreFolderTreeState();
            root.AmmonlyWebmailTree?.restoreActiveFolderSelection();
        }
        if (targetId === "webmail-compose-container") {
            const toInput = document.querySelector("#webmail-compose-drawer input[name='to']");
            if (toInput?.value === "") toInput.focus();
        }
    }

    function handleAfterSettle(evt) {
        if ((evt.detail?.target?.id || "") === "webmail-messages-container") resetMessagesListInteractiveState();
    }

    function resolveActiveMessagesReloadUrl(activeFolderLink) {
        const cur = document.getElementById("webmail-messages-list-wrapper")?.getAttribute?.("data-current-list-url");
        if (cur && cur.startsWith("/") && !cur.startsWith("//") && !cur.startsWith("/\\")) return cur;
        return activeFolderLink?.getAttribute?.("hx-get") || "";
    }

    function initHtmxEvents() {
        document.body.addEventListener("htmx:beforeSwap", () => root.AmmonlyWebmailUI?.removeAllTooltips());
        document.body.addEventListener("htmx:afterSwap", handleAfterSwap);
        document.body.addEventListener("htmx:afterSettle", handleAfterSettle);
        document.body.addEventListener("mailFoldersChanged", function () {
            root.webmailCloseFolderModal?.();
            root.webmailCloseFolderDeleteModal?.();
            root.webmailCloseMailboxUnassignModal?.();
            root.webmailRefreshFolderTree?.();
        });
        document.body.addEventListener("webmailMessageActionCompleted", function (evt) {
            const detail = evt?.detail || {};
            if (detail.targetMailboxId && "sessionStorage" in root) {
                root.sessionStorage.setItem("webmail_expanded_" + detail.targetMailboxId, "1");
            }
            root.AmmonlyWebmailTree?.saveAllExpandedMailboxStates();
            const activeFolderLink = document.querySelector(
                ".webmail-folder-link.active, .webmail-folder-row.active .webmail-folder-link"
            );
            const url = resolveActiveMessagesReloadUrl(activeFolderLink);
            if (root.htmx && url) {
                const bustUrl = url + (url.includes("?") ? "&bg_sync=1" : "?bg_sync=1");
                root.htmx.ajax("GET", bustUrl, { target: "#webmail-messages-container", swap: "innerHTML" });
            } else if (activeFolderLink && root.htmx) {
                root.htmx.trigger(activeFolderLink, "click");
            }
            root.webmailRefreshFolderTree?.();
        });
        document.body.addEventListener("webmailRefreshResult", function (evt) {
            const data = evt.detail || {};
            root.showToast?.(data.type || "info", data.message || __t("Mailbox was updated."), __t("Mail"));
        });
        document.body.addEventListener("webmailFolderReordered", function (evt) {
            const data = evt.detail || {};
            const msg = data.message || "Layout folders was successfully updated.";
            root.showToast?.(data.type || "success", msg, __t("Folders"));
        });
    }

    root.AmmonlyWebmailMessages = {
        clearAutoMarkAsReadTimer,
        markRowAsReadInDOM,
        prepareAutoAdvance,
        renderEmptyPreviewPlaceholder,
        scheduleAutoMarkAsRead,
        onInstantCacheSwap: resetMessagesListInteractiveState,
        initQuickRowActions,
        initAutoAdvance,
        initHtmxEvents,
        init: function () { initQuickRowActions(); initAutoAdvance(); initHtmxEvents(); }
    };
})(globalThis);
