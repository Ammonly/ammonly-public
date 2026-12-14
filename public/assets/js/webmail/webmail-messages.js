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

    function resolveActionUrl() {
        const raw = "/htmx/mail/messages/action";
        return globalThis.AmmonlyUtils?.prefixPath?.(raw) || raw;
    }

    function findAdjacentVisibleRow(activeRow) {
        const visibleRows = Array.from(
            document.querySelectorAll(".webmail-message-row:not(.d-none)")
        ).filter((r) => !r.closest(".d-none"));
        const curIdx = visibleRows.indexOf(activeRow);
        if (curIdx < 0) {
            return null;
        }
        return visibleRows[curIdx + 1] || visibleRows[curIdx - 1] || null;
    }

    function getCsrf() {
        return root.AmmonlyWebmailTree ? root.AmmonlyWebmailTree.getCsrfToken() : "";
    }

    function clearAutoMarkAsReadTimer() {
        if (autoMarkAsReadTimer !== null) {
            clearTimeout(autoMarkAsReadTimer);
            autoMarkAsReadTimer = null;
        }
    }

    function markRowAsReadInDOM(row) {
        if (!row) {
            return;
        }

        row.classList.remove("webmail-message-unread", "fw-semibold", "bg-body-secondary");
        row.classList.add("bg-body");

        const dot = row.querySelector(".webmail-unread-dot");
        if (dot) {
            dot.remove();
        }

        const seenBtn = row.querySelector(".webmail-quick-seen-btn");
        if (seenBtn) {
            seenBtn.setAttribute("data-action", "unread");
            seenBtn.setAttribute("title", __t("Mark as unread"));
            seenBtn.classList.remove("is-unread");
            seenBtn.classList.add("is-seen");
            seenBtn.innerHTML = '<i class="bi bi-envelope text-muted" aria-hidden="true"></i>';
        }
    }

    function executeAutoMarkAsRead(uid, folder, mailboxId) {
        const currentRow = document.querySelector(
            '.webmail-message-row.active[data-uid="' + uid + '"]'
        );
        if (!currentRow) {
            return;
        }

        const currentSeenBtn = currentRow.querySelector(".webmail-quick-seen-btn");
        const stillUnread = currentRow.classList.contains("webmail-message-unread") ||
            Boolean(currentSeenBtn?.classList.contains("is-unread"));

        if (!stillUnread) {
            return;
        }

        markRowAsReadInDOM(currentRow);
        root.AmmonlyWebmailCache?.adjustFolderUnreadCount?.(mailboxId, folder, -1);
        root.AmmonlyWebmailCache?.refreshSnapshotForActiveContainer?.();

        const formData = new FormData();
        formData.append("mailbox_id", mailboxId);
        formData.append("folder", folder);
        formData.append("action", "read");
        formData.append("uids[]", uid);

        globalThis.AmmonlyApiClient.raw(resolveActionUrl(), {
            method: "POST",
            headers: { "X-CSRF-Token": getCsrf() },
            body: formData
        }).catch(function (err) {
            globalThis.AmmonlyDebug?.(err);
        });
    }

    function scheduleAutoMarkAsRead(row) {
        clearAutoMarkAsReadTimer();

        if (!row) {
            return;
        }

        const seenBtn = row.querySelector(".webmail-quick-seen-btn");
        const isUnread = row.classList.contains("webmail-message-unread") ||
            row.classList.contains("fw-semibold") ||
            Boolean(seenBtn?.classList.contains("is-unread"));

        if (!isUnread) {
            return;
        }

        const uid = row.getAttribute("data-uid");
        const folder = row.getAttribute("data-folder");
        const mailboxId = row.getAttribute("data-mailbox-id");

        if (!uid || !folder || !mailboxId) {
            return;
        }

        autoMarkAsReadTimer = setTimeout(function () {
            autoMarkAsReadTimer = null;
            executeAutoMarkAsRead(uid, folder, mailboxId);
        }, AUTO_MARK_AS_READ_DELAY_MS);
    }

    function updateFlagButtonState(flagBtn, isNowFlagged) {
        flagBtn.setAttribute("data-action", isNowFlagged ? "unflag" : "flag");
        flagBtn.setAttribute("title", isNowFlagged ? "Delete highlight" : "Highlight star");
        flagBtn.classList.toggle("is-flagged", isNowFlagged);
        flagBtn.innerHTML = isNowFlagged
            ? '<i class="bi bi-star-fill text-warning" aria-hidden="true"></i>'
            : '<i class="bi bi-star text-muted" aria-hidden="true"></i>';
    }

    function updateSeenButtonState(seenBtn, isNowRead) {
        seenBtn.setAttribute("data-action", isNowRead ? "unread" : "read");
        seenBtn.setAttribute("title", isNowRead ? __t("Mark as unread") : __t("Mark as read"));
        seenBtn.classList.toggle("is-unread", !isNowRead);
        seenBtn.classList.toggle("is-seen", isNowRead);
        seenBtn.innerHTML = isNowRead
            ? '<i class="bi bi-envelope text-muted" aria-hidden="true"></i>'
            : '<i class="bi bi-envelope-fill text-primary" aria-hidden="true"></i>';

        const row = seenBtn.closest(".webmail-message-row");
        if (row) {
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

    function initQuickRowActions() {
        document.addEventListener("click", function (e) {
            const threadBtn = e.target.closest("[data-action='toggle-thread']");
            if (threadBtn) {
                handleThreadToggleButton(threadBtn, e);
                return;
            }

            const seenBtn = e.target.closest(".webmail-quick-seen-btn");
            const flagBtn = e.target.closest(".webmail-quick-flag-btn");
            const targetBtn = seenBtn || flagBtn;
            if (!targetBtn) {
                return;
            }

            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            clearAutoMarkAsReadTimer();

            const action = targetBtn.getAttribute("data-action");
            const uid = targetBtn.getAttribute("data-uid");
            const folder = targetBtn.getAttribute("data-folder");
            const mailboxId = targetBtn.getAttribute("data-mailbox-id");
            if (!action || !uid || !folder || !mailboxId) {
                return;
            }

            applyQuickRowMutationInDom(flagBtn, seenBtn, action, mailboxId, folder);

            const formData = new FormData();
            formData.append("mailbox_id", mailboxId);
            formData.append("folder", folder);
            formData.append("action", action);
            formData.append("uids[]", uid);

            globalThis.AmmonlyApiClient.raw(resolveActionUrl(), {
                method: "POST",
                headers: { "X-CSRF-Token": getCsrf() },
                body: formData
            }).catch(function (err) {
                globalThis.AmmonlyDebug?.(err);
            });
        }, true);
    }

    function initAutoAdvance() {
        document.addEventListener("click", function (e) {
            const actionBtn = e.target.closest(
                ".webmail-btn-action[hx-post], .dropdown-item[hx-post], [hx-post*='/htmx/mail/messages/action']"
            );
            if (!actionBtn) {
                return;
            }

            const hxValsRaw = actionBtn.getAttribute("hx-vals");
            if (!hxValsRaw) {
                return;
            }

            try {
                const vals = JSON.parse(hxValsRaw);
                const destructiveActions = ["trash", "spam", "archive", "move"];
                if (destructiveActions.includes(vals.action)) {
                    const activeRow = (vals.uid ? document.querySelector(
                        '.webmail-message-row[data-uid="' + vals.uid + '"]'
                    ) : null) || document.querySelector(".webmail-message-row.active");
                    const nextRow = activeRow ? findAdjacentVisibleRow(activeRow) : null;
                    pendingAutoAdvanceUid = nextRow ? nextRow.getAttribute("data-uid") : null;
                }
            } catch {
                pendingAutoAdvanceUid = null;
            }
        }, true);
    }

    function resetMessagesListInteractiveState() {
        clearAutoMarkAsReadTimer();
        root.AmmonlyWebmailSelection?.setAllScopeSelected(false);
        root.AmmonlyWebmailSelection?.updateBulkToolbarUI();
        if (pendingAutoAdvanceUid) {
            const targetUid = pendingAutoAdvanceUid;
            pendingAutoAdvanceUid = null;
            const nextRow = document.querySelector(
                '.webmail-message-row[data-uid="' + targetUid + '"]'
            ) || document.querySelector(".webmail-message-row");
            if (nextRow) {
                nextRow.scrollIntoView({ block: "nearest", behavior: "smooth" });
                nextRow.click();
            }
        }
    }

    function handleAfterSwap(evt) {
        root.AmmonlyWebmailUI?.removeAllTooltips();
        const targetId = evt.detail && evt.detail.target ? evt.detail.target.id : "";

        if (targetId === "webmail-folders-container" ||
            targetId === "webmail-folders-tree" ||
            targetId.startsWith("account-folders-")) {
            root.AmmonlyWebmailTree?.restoreFolderTreeState();
            root.AmmonlyWebmailTree?.restoreActiveFolderSelection();
        }

        if (targetId === "webmail-compose-container") {
            const toInput = document.querySelector("#webmail-compose-drawer input[name='to']");
            if (toInput?.value === "") {
                toInput.focus();
            }
        }

        if (targetId === "webmail-messages-container") {
            resetMessagesListInteractiveState();
        }
    }

    function initHtmxEvents() {
        document.body.addEventListener("htmx:beforeSwap", function () {
            root.AmmonlyWebmailUI?.removeAllTooltips();
        });

        document.body.addEventListener("htmx:afterSwap", handleAfterSwap);

        document.body.addEventListener("mailFoldersChanged", function () {
            root.webmailCloseFolderModal?.();
            root.webmailCloseFolderDeleteModal?.();
            root.webmailCloseMailboxUnassignModal?.();
            root.webmailRefreshFolderTree?.();
        });

        document.body.addEventListener("webmailMessageActionCompleted", function (evt) {
            const detail = evt && evt.detail ? evt.detail : {};
            if (detail.targetMailboxId && "sessionStorage" in root) {
                root.sessionStorage.setItem("webmail_expanded_" + detail.targetMailboxId, "1");
            }
            root.AmmonlyWebmailTree?.saveAllExpandedMailboxStates();

            const activeFolderLink = document.querySelector(
                ".webmail-folder-link.active, .webmail-folder-row.active .webmail-folder-link"
            );
            if (activeFolderLink && root.htmx) {
                const url = activeFolderLink.getAttribute("hx-get");
                if (url) {
                    const bustUrl = url + (url.includes("?") ? "&bg_sync=1" : "?bg_sync=1");
                    root.htmx.ajax("GET", bustUrl, {
                        target: "#webmail-messages-container",
                        swap: "innerHTML"
                    });
                } else {
                    root.htmx.trigger(activeFolderLink, "click");
                }
            }
            root.webmailRefreshFolderTree?.();
        });

        document.body.addEventListener("webmailRefreshResult", function (evt) {
            const data = evt.detail || {};
            const message = data.message || __t("Mailbox was updated.");
            const type = data.type || "info";
            root.showToast?.(type, message, __t("Mail"));
        });

        document.body.addEventListener("webmailFolderReordered", function (evt) {
            const data = evt.detail || {};
            const message = data.message || "Layout folders was successfully updated.";
            const type = data.type || "success";
            root.showToast?.(type, message, __t("Folders"));
        });
    }

    root.AmmonlyWebmailMessages = {
        clearAutoMarkAsReadTimer: clearAutoMarkAsReadTimer,
        markRowAsReadInDOM: markRowAsReadInDOM,
        scheduleAutoMarkAsRead: scheduleAutoMarkAsRead,
        onInstantCacheSwap: resetMessagesListInteractiveState,
        initQuickRowActions: initQuickRowActions,
        initAutoAdvance: initAutoAdvance,
        initHtmxEvents: initHtmxEvents,
        init: function () {
            initQuickRowActions();
            initAutoAdvance();
            initHtmxEvents();
        }
    };
})(globalThis);
