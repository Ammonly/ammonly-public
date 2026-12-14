/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-drag-drop.js
 * @description Drag and drop handlers for webmail messages, folder hierarchy, and account reordering.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let activeDragPayload = null;
    let accountHoverExpandTimer = null;
    let lastHoveredAccountHeader = null;

    function getCsrf() {
        return root.AmmonlyWebmailTree ? root.AmmonlyWebmailTree.getCsrfToken() : "";
    }

    function clearAccountHoverExpandTimer() {
        if (accountHoverExpandTimer !== null) {
            clearTimeout(accountHoverExpandTimer);
            accountHoverExpandTimer = null;
        }
        lastHoveredAccountHeader = null;
    }

    function createGhostElement(iconClass, text) {
        let ghostEl = document.getElementById("webmail-drag-ghost");
        if (!ghostEl) {
            ghostEl = document.createElement("div");
            ghostEl.id = "webmail-drag-ghost";
            document.body.appendChild(ghostEl);
        }
        const icon = document.createElement("i");
        icon.className = (iconClass || "") + " me-1";
        const label = document.createTextNode(" " + (text || ""));
        ghostEl.replaceChildren(icon, label);
        return ghostEl;
    }

    function startMessageDrag(e, messageRow) {
        if (!messageRow.classList.contains("selected")) {
            document.querySelectorAll(".webmail-message-row").forEach((r) => r.classList.remove("selected"));
            messageRow.classList.add("selected");
        }
        const selectedRows = Array.from(document.querySelectorAll(".webmail-message-row.selected"));
        const uids = selectedRows.map((r) => r.dataset?.uid).filter(Boolean);
        activeDragPayload = {
            type: "messages",
            mailboxId: Number.parseInt(messageRow.getAttribute("data-mailbox-id"), 10),
            sourceFolder: messageRow.getAttribute("data-folder"),
            uids: uids
        };
        e.dataTransfer.setData("application/json", JSON.stringify(activeDragPayload));
        e.dataTransfer.effectAllowed = "move";
        const countText = uids.length === 1 ? "1 message" : uids.length + " messages";
        e.dataTransfer.setDragImage(createGhostElement("bi bi-envelope-fill", countText), 20, 20);
    }

    function startFolderDrag(e, folderItem) {
        const folderPath = folderItem.getAttribute("data-folder-path");
        if (!folderPath || folderPath.toUpperCase() === "INBOX") {
            e.preventDefault();
            return;
        }
        const nameEl = folderItem.querySelector(".webmail-folder-link span");
        const folderName = nameEl ? nameEl.textContent.trim() : folderPath;
        activeDragPayload = {
            type: "folder",
            mailboxId: Number.parseInt(folderItem.getAttribute("data-mailbox-id"), 10),
            folderPath: folderPath,
            folderName: folderName
        };
        e.dataTransfer.setData("application/json", JSON.stringify(activeDragPayload));
        e.dataTransfer.effectAllowed = "move";
        folderItem.classList.add("drag-source");
        e.dataTransfer.setDragImage(createGhostElement("bi bi-folder-fill", folderName), 20, 20);
    }

    function startAccountDrag(e, accountHeader) {
        const mailboxId = Number.parseInt(accountHeader.getAttribute("data-mailbox-id") || "0", 10);
        if (!mailboxId) {
            return;
        }
        accountHeader.closest(".webmail-account-group")?.classList.add("is-dragging");
        const label = accountHeader.querySelector("span.fw-semibold")?.textContent?.trim() || String(mailboxId);
        activeDragPayload = { type: "account", mailboxId: mailboxId };
        e.dataTransfer.setData("application/json", JSON.stringify(activeDragPayload));
        e.dataTransfer.effectAllowed = "move";
        e.dataTransfer.setDragImage(createGhostElement("bi bi-person-circle", label), 20, 20);
    }

    function handleDragStart(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) {
            return;
        }
        const messageRow = target.closest(".webmail-message-row");
        if (messageRow) {
            startMessageDrag(e, messageRow);
            return;
        }
        const folderItem = target.closest(".webmail-folder-item");
        if (folderItem && !target.closest(".webmail-folder-actions")) {
            startFolderDrag(e, folderItem);
            return;
        }
        const accountHeader = target.closest(".webmail-account-header[draggable='true']");
        if (accountHeader && !target.closest(".webmail-account-actions")) {
            startAccountDrag(e, accountHeader);
        }
    }

    function expandAccountHeader(accountHeader) {
        const targetCollapseId = accountHeader.getAttribute("data-bs-target");
        if (!targetCollapseId) {
            return;
        }
        const collapseEl = document.querySelector(targetCollapseId);
        if (collapseEl && !collapseEl.classList.contains("show")) {
            if (root.bootstrap?.Collapse) {
                root.bootstrap.Collapse.getOrCreateInstance(collapseEl).show();
            } else {
                collapseEl.classList.add("show");
            }
            accountHeader.classList.remove("collapsed");
            accountHeader.setAttribute("aria-expanded", "true");
            const mboxId = accountHeader.getAttribute("data-mailbox-id");
            if (mboxId && "sessionStorage" in root) {
                root.sessionStorage.setItem("webmail_expanded_" + mboxId, "1");
            }
        }
    }

    function scheduleAccountHoverExpand(accountHeader) {
        if (!accountHeader || activeDragPayload?.type !== "messages" || lastHoveredAccountHeader === accountHeader) {
            return;
        }
        clearAccountHoverExpandTimer();
        lastHoveredAccountHeader = accountHeader;
        accountHoverExpandTimer = setTimeout(() => expandAccountHeader(accountHeader), 400);
    }

    function updateFolderDropIndicator(folderRow, clientY) {
        const sourceMailbox = activeDragPayload.mailboxId;
        const targetMailbox = Number.parseInt(folderRow.getAttribute("data-mailbox-id"), 10);
        const targetFolderPath = folderRow.getAttribute("data-folder-path");
        if (sourceMailbox !== targetMailbox || targetFolderPath === activeDragPayload.folderPath) {
            return;
        }

        const rect = folderRow.getBoundingClientRect();
        const offsetY = clientY - rect.top;
        folderRow.classList.remove("drop-target-before", "drop-target-after", "drop-target-into");
        if (offsetY < rect.height * 0.25) {
            folderRow.classList.add("drop-target-before");
        } else if (offsetY > rect.height * 0.75) {
            folderRow.classList.add("drop-target-after");
        } else {
            folderRow.classList.add("drop-target-into");
        }
    }

    function handleDragOver(e) {
        const target = e.target instanceof Element ? e.target : null;
        if (!target || !activeDragPayload) {
            return;
        }

        if (activeDragPayload.type === "account") {
            const accountGroup = target.closest(".webmail-account-group");
            const targetId = Number.parseInt(accountGroup?.getAttribute("data-mailbox-id") || "0", 10);
            if (!accountGroup || !targetId || targetId === activeDragPayload.mailboxId) {
                return;
            }
            e.preventDefault();
            e.dataTransfer.dropEffect = "move";
            const rect = accountGroup.getBoundingClientRect();
            const before = (e.clientY - rect.top) < rect.height * 0.5;
            accountGroup.classList.toggle("account-drop-before", before);
            accountGroup.classList.toggle("account-drop-after", !before);
            return;
        }

        scheduleAccountHoverExpand(target.closest(".webmail-account-header"));

        const folderRow = target.closest(".webmail-folder-row");
        if (!folderRow) {
            return;
        }

        e.preventDefault();
        e.dataTransfer.dropEffect = "move";

        if (activeDragPayload.type === "messages") {
            folderRow.classList.add("drag-over");
        } else if (activeDragPayload.type === "folder") {
            updateFolderDropIndicator(folderRow, e.clientY);
        }
    }

    function handleAccountDrop(targetGroup, data) {
        const targetId = Number.parseInt(targetGroup.getAttribute("data-mailbox-id") || "0", 10);
        if (!targetId || targetId === data.mailboxId) {
            return;
        }
        const before = targetGroup.classList.contains("account-drop-before");
        const groups = Array.from(document.querySelectorAll("#webmail-folders-tree .webmail-account-group"));
        const ids = groups
            .map((g) => Number.parseInt(g.getAttribute("data-mailbox-id") || "0", 10))
            .filter((id) => id > 0 && id !== data.mailboxId);
        const idx = ids.indexOf(targetId);
        if (idx === -1) {
            return;
        }
        ids.splice(before ? idx : idx + 1, 0, data.mailboxId);

        if (typeof root.htmx !== "undefined") {
            root.htmx.ajax("POST", "/htmx/mail/accounts/reorder", {
                values: { mailbox_ids: ids.join(",") },
                target: "#webmail-folders-tree",
                swap: "outerHTML"
            });
        }
    }

    function handleFolderDrop(folderRow, data) {
        const targetMailbox = Number.parseInt(folderRow.getAttribute("data-mailbox-id"), 10);
        if (data.mailboxId !== targetMailbox) {
            return;
        }

        const targetFolder = folderRow.getAttribute("data-folder-path");
        let position = "into";
        if (folderRow.classList.contains("drop-target-before")) {
            position = "before";
        } else if (folderRow.classList.contains("drop-target-after")) {
            position = "after";
        }

        root.htmx?.ajax("POST", "/htmx/mail/folder/reorder", {
            values: {
                mailbox_id: data.mailboxId,
                folder_path: data.folderPath,
                target_folder: targetFolder,
                position: position
            },
            target: "#webmail-folders-tree",
            swap: "outerHTML"
        });
    }

    function handleMessagesDrop(folderRow, data) {
        const targetFolder = folderRow.getAttribute("data-folder-path");
        const targetMailboxId = folderRow.getAttribute("data-mailbox-id");

        if (!data.uids || data.uids.length === 0 ||
            (targetFolder === data.sourceFolder && String(targetMailboxId) === String(data.mailboxId))) {
            return;
        }

        const formData = new FormData();
        formData.append("mailbox_id", data.mailboxId);
        formData.append("folder", data.sourceFolder);
        formData.append("action", "move");
        formData.append("target_folder", targetFolder);
        if (targetMailboxId) {
            formData.append("target_mailbox_id", targetMailboxId);
            if ("sessionStorage" in root) {
                root.sessionStorage.setItem("webmail_expanded_" + targetMailboxId, "1");
            }
        }
        data.uids.forEach((uid) => formData.append("uids[]", uid));

        const actUrl = globalThis.AmmonlyUtils?.prefixPath?.("/htmx/mail/messages/action")
            || "/htmx/mail/messages/action";
        globalThis.AmmonlyApiClient.raw(actUrl, {
            method: "POST",
            headers: { "X-CSRF-Token": getCsrf() },
            body: formData
        }).then(function (response) {
            if (!response.ok) {
                throw new Error("HTTP " + response.status);
            }
            document.body.dispatchEvent(new CustomEvent("webmailMessageActionCompleted", {
                detail: {
                    action: "move",
                    sourceMailboxId: data.mailboxId,
                    targetMailboxId: targetMailboxId,
                    sourceFolder: data.sourceFolder,
                    targetFolder: targetFolder,
                    uids: data.uids
                }
            }));
        }).catch(function () {
            root.showToast?.("danger", __t("Failed to move messages."), "Mail");
        });
    }

    function clearDragIndicators() {
        document.getElementById("webmail-drag-ghost")?.remove();
        document.querySelectorAll(".webmail-folder-row").forEach(function (el) {
            el.classList.remove("drag-over", "drop-target-before", "drop-target-after", "drop-target-into");
        });
        document.querySelectorAll(".webmail-folder-item.drag-source").forEach(function (el) {
            el.classList.remove("drag-source");
        });
        document.querySelectorAll(".webmail-account-group").forEach(function (el) {
            el.classList.remove("is-dragging", "account-drop-before", "account-drop-after");
        });
    }

    function handleDrop(e) {
        clearAccountHoverExpandTimer();
        const target = e.target instanceof Element ? e.target : null;
        if (!target) {
            return;
        }

        const raw = e.dataTransfer.getData("application/json");
        let data = activeDragPayload;
        if (!data && raw) {
            try {
                data = JSON.parse(raw);
            } catch {
                return;
            }
        }
        if (!data) {
            return;
        }

        if (data.type === "account") {
            const targetGroup = target.closest(".webmail-account-group");
            if (targetGroup) {
                e.preventDefault();
                e.stopPropagation();
                handleAccountDrop(targetGroup, data);
                clearDragIndicators();
            }
            return;
        }

        const folderRow = target.closest(".webmail-folder-row");
        if (!folderRow) {
            return;
        }

        e.preventDefault();
        e.stopPropagation();

        if (data.type === "folder") {
            handleFolderDrop(folderRow, data);
        } else {
            handleMessagesDrop(folderRow, data);
        }
    }

    function initWebmailDragDrop() {
        document.addEventListener("dragstart", handleDragStart);
        document.addEventListener("dragover", handleDragOver);
        document.addEventListener("drop", handleDrop);

        document.addEventListener("dragend", function () {
            clearAccountHoverExpandTimer();
            clearDragIndicators();
            activeDragPayload = null;
        });

        document.addEventListener("dragleave", function (e) {
            const target = e.target instanceof Element ? e.target : null;
            if (!target) {
                return;
            }
            const relatedNode = e.relatedTarget instanceof Node ? e.relatedTarget : null;
            const accountGroup = target.closest(".webmail-account-group");
            if (accountGroup && (!relatedNode || !accountGroup.contains(relatedNode))) {
                accountGroup.classList.remove("account-drop-before", "account-drop-after");
            }
            const accountHeader = target.closest(".webmail-account-header");
            if (accountHeader && (!relatedNode || !accountHeader.contains(relatedNode))) {
                clearAccountHoverExpandTimer();
            }
            const folderRow = target.closest(".webmail-folder-row");
            if (folderRow && (!relatedNode || !folderRow.contains(relatedNode))) {
                folderRow.classList.remove("drag-over", "drop-target-before", "drop-target-after", "drop-target-into");
            }
        });
    }

    root.AmmonlyWebmailDragDrop = {
        init: initWebmailDragDrop,
        clearAccountHoverExpandTimer: clearAccountHoverExpandTimer
    };
})(globalThis);
