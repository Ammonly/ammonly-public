/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-tree.js
 * @description Webmail Folder Tree, Compact Account Headers, Subfolder Toggles, and SSE listener.
 */

(function (root) {
    const getCsrfToken = () => globalThis.AmmonlyUtils.getCsrfToken();

    function updateTopbarMailBadge(unreadRaw) {
        const badge = document.getElementById("topbar-mail-badge");
        if (!badge) return;
        const count = Number.parseInt(unreadRaw, 10) || 0;
        badge.textContent = count > 99 ? "99+" : String(count);
        badge.classList.toggle("d-none", count <= 0);
    }

    let activeSseSource = null;

    function closeSseListener() {
        if (activeSseSource) {
            activeSseSource.close();
            activeSseSource = null;
        }
    }

    function initSseListener() {
        if (!("EventSource" in root) || globalThis.AmmonlyUtils?.isSessionExpired?.()) {
            return;
        }
        try {
            closeSseListener();
            const sseUrl = globalThis.AmmonlyUtils?.prefixPath?.("/api/v1/mail/events") || "/api/v1/mail/events";
            const source = new EventSource(sseUrl);
            activeSseSource = source;
            root.addEventListener?.("ammonly:session-expired", closeSseListener, { once: true });
            root.addEventListener?.("beforeunload", closeSseListener, { once: true });
            source.addEventListener("mail_sync", function (e) {
                try {
                    const data = JSON.parse(e.data);
                    updateTopbarMailBadge(data.unread);
                    root.AmmonlyWebmailCache?.clear?.();
                    root.webmailRefreshFolderTree?.();
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            });
            source.addEventListener("error", function () {
                if (globalThis.AmmonlyUtils?.isSessionExpired?.() || source.readyState === 2) {
                    closeSseListener();
                }
            });
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function triggerLazyFolderFetch(targetEl) {
        if (!targetEl.querySelector(".spinner-border") || !root.htmx) {
            return;
        }
        const fetchUrl = targetEl.getAttribute("hx-get");
        if (fetchUrl) {
            root.htmx.ajax("GET", fetchUrl, { target: targetEl, swap: "innerHTML" });
        } else {
            root.htmx.trigger(targetEl, "load");
        }
    }

    function applyAccountExpandedDom(targetEl, header, isExpanded) {
        targetEl.classList.toggle("show", isExpanded);
        if (header) {
            header.classList.toggle("collapsed", !isExpanded);
            header.setAttribute("aria-expanded", isExpanded ? "true" : "false");
        }
    }

    function toggleAccountCollapse(targetEl) {
        if (!targetEl) return;
        const willBeShown = !targetEl.classList.contains("show");
        const header = document.querySelector('.webmail-account-header[data-bs-target="#' + targetEl.id + '"]');
        applyAccountExpandedDom(targetEl, header, willBeShown);
        if (willBeShown) triggerLazyFolderFetch(targetEl);
        const mboxId = header?.getAttribute("data-mailbox-id");
        if (mboxId && "sessionStorage" in root) {
            root.sessionStorage.setItem("webmail_expanded_" + mboxId, willBeShown ? "1" : "0");
        }
    }

    function initFolderTreeToggle() {
        document.addEventListener("click", function (e) {
            const checkBtn = e.target.closest?.("[data-action='check-account-mail']");
            if (checkBtn) {
                const mboxId = checkBtn.getAttribute("data-mailbox-id");
                root.AmmonlyWebmailCache?.invalidateMailbox?.(mboxId);
                const activeLink = document.querySelector(
                    '.webmail-folder-link.active[data-mailbox-id="' + mboxId + '"]'
                );
                const hxGet = activeLink?.getAttribute("hx-get");
                if (hxGet && root.htmx?.ajax) {
                    const refreshUrl = hxGet + (hxGet.includes("?") ? "&refresh=1" : "?refresh=1");
                    root.htmx.ajax("GET", refreshUrl, { target: "#webmail-messages-container", swap: "innerHTML" });
                }
                return;
            }
            if (e.target.closest(".webmail-account-actions") || e.target.closest(".dropdown-menu")) {
                return;
            }
            const header = e.target.closest(".webmail-account-header");
            const targetSelector = header?.getAttribute("data-bs-target");
            const targetEl = targetSelector ? document.querySelector(targetSelector) : null;
            if (targetEl) {
                e.preventDefault();
                toggleAccountCollapse(targetEl);
            }
        });
    }

    function isAccountHeaderExpanded(header, mboxId) {
        const targetSelector = header.getAttribute("data-bs-target");
        const targetEl = targetSelector ? document.querySelector(targetSelector) : null;
        const isShown = Boolean(targetEl?.classList.contains("show")) || !header.classList.contains("collapsed");
        if (!("sessionStorage" in root)) {
            return isShown;
        }
        const sessionVal = root.sessionStorage.getItem("webmail_expanded_" + mboxId);
        return (isShown && sessionVal !== "0") || sessionVal === "1";
    }

    function getCurrentlyExpandedMailboxIds() {
        const expandedIds = new Set();
        document.querySelectorAll(".webmail-account-header[data-mailbox-id]").forEach(function (header) {
            const mboxId = header.getAttribute("data-mailbox-id");
            if (mboxId && isAccountHeaderExpanded(header, mboxId)) {
                expandedIds.add(String(mboxId));
            }
        });
        return Array.from(expandedIds);
    }

    function saveAllExpandedMailboxStates() {
        if (!("sessionStorage" in root)) {
            return;
        }
        document.querySelectorAll(".webmail-account-header[data-mailbox-id]").forEach(function (header) {
            const mboxId = header.getAttribute("data-mailbox-id");
            if (!mboxId) {
                return;
            }
            const targetSelector = header.getAttribute("data-bs-target");
            const targetEl = targetSelector ? document.querySelector(targetSelector) : null;
            const isShown = Boolean(targetEl?.classList.contains("show")) || !header.classList.contains("collapsed");
            root.sessionStorage.setItem("webmail_expanded_" + mboxId, isShown ? "1" : "0");
        });
    }

    root.webmailRefreshFolderTree = function () {
        saveAllExpandedMailboxStates();
        const expandedIds = getCurrentlyExpandedMailboxIds();
        const foldersContainer = document.getElementById("webmail-folders-container");
        if (!foldersContainer || !root.htmx) {
            return;
        }
        const activeHeader = document.querySelector(".webmail-account-header.is-active");
        const activeMboxId = activeHeader ? activeHeader.getAttribute("data-mailbox-id") : "";
        const storedFolder = "sessionStorage" in root ? root.sessionStorage.getItem("webmail_active_folder") : "";
        const qParams = [];
        if (activeMboxId) qParams.push("active_mailbox_id=" + encodeURIComponent(activeMboxId));
        if (storedFolder) qParams.push("folder=" + encodeURIComponent(storedFolder));
        if (expandedIds.length > 0) qParams.push("expanded_ids=" + encodeURIComponent(expandedIds.join(",")));
        const rawUrl = "/htmx/mail/folders" + (qParams.length > 0 ? "?" + qParams.join("&") : "");
        const url = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
        root.htmx.ajax("GET", url, { target: "#webmail-folders-container", swap: "innerHTML" });
    };

    function restoreSingleAccountHeader(header) {
        const mboxId = header.getAttribute("data-mailbox-id");
        const targetSelector = header.getAttribute("data-bs-target");
        const targetEl = mboxId && targetSelector ? document.querySelector(targetSelector) : null;
        if (!targetEl) {
            return;
        }
        try {
            root.localStorage?.removeItem("webmail_collapsed_" + mboxId);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        const sessionVal = "sessionStorage" in root ? root.sessionStorage.getItem("webmail_expanded_" + mboxId) : null;
        const isDomShown = targetEl.classList.contains("show") || !header.classList.contains("collapsed");
        if (header.classList.contains("is-active") || sessionVal === "1" || (isDomShown && sessionVal !== "0")) {
            applyAccountExpandedDom(targetEl, header, true);
            if ("sessionStorage" in root) {
                root.sessionStorage.setItem("webmail_expanded_" + mboxId, "1");
            }
            triggerLazyFolderFetch(targetEl);
        } else if (sessionVal === "0") {
            applyAccountExpandedDom(targetEl, header, false);
        }
    }

    function buildSubfolderStorageKey(folderItem) {
        const mboxId = folderItem?.getAttribute("data-mailbox-id") || "";
        const path = folderItem?.getAttribute("data-folder-path") || "";
        return mboxId && path ? "webmail_sub_closed_" + mboxId + "_" + path : "";
    }

    function applySubfolderExpandedState(folderItem, isExpanded) {
        const subList = folderItem?.querySelector(":scope > .webmail-subfolders-list");
        const toggleBtn = folderItem?.querySelector(":scope > .webmail-folder-row .webmail-subfolder-toggle");
        if (subList && toggleBtn) {
            subList.classList.toggle("d-none", !isExpanded);
            toggleBtn.setAttribute("aria-expanded", isExpanded ? "true" : "false");
        }
    }

    function toggleSubfolderBranch(toggleBtn) {
        const folderItem = toggleBtn.closest(".webmail-folder-item");
        if (!folderItem) {
            return;
        }
        const nextExpanded = toggleBtn.getAttribute("aria-expanded") === "false";
        applySubfolderExpandedState(folderItem, nextExpanded);
        const key = buildSubfolderStorageKey(folderItem);
        if (key && "sessionStorage" in root) {
            if (nextExpanded) {
                root.sessionStorage.removeItem(key);
            } else {
                root.sessionStorage.setItem(key, "1");
            }
        }
    }

    function restoreFolderTreeState() {
        document.querySelectorAll(".webmail-account-header[data-mailbox-id]").forEach(restoreSingleAccountHeader);
        if ("sessionStorage" in root) {
            document.querySelectorAll(".webmail-folder-item").forEach(function (item) {
                const key = buildSubfolderStorageKey(item);
                if (key && root.sessionStorage.getItem(key) === "1") {
                    applySubfolderExpandedState(item, false);
                }
            });
        }
    }

    function updateActiveAccountHeader(activeMboxId) {
        if (!activeMboxId) {
            return;
        }
        const activeStr = String(activeMboxId);
        document.querySelectorAll(".webmail-account-header[data-mailbox-id]").forEach(function (header) {
            const isMatch = header.getAttribute("data-mailbox-id") === activeStr;
            header.classList.toggle("is-active", isMatch);
            header.closest(".webmail-account-group")?.classList.toggle("is-active-account", isMatch);
            header.querySelector(".webmail-account-label")?.classList.remove("text-primary");
        });
        const composeBtn = document.getElementById("btn-webmail-compose");
        if (composeBtn) {
            const rawCompose = "/htmx/mail/compose?mailbox_id=" + encodeURIComponent(activeStr);
            composeBtn.setAttribute("hx-get", globalThis.AmmonlyUtils?.prefixPath?.(rawCompose) || rawCompose);
            root.htmx?.process?.(composeBtn);
        }
    }

    function renderEmptyPreviewPlaceholder(previewContainer) {
        if (!previewContainer || typeof document.createElement !== "function") {
            return;
        }
        const outer = document.createElement("div");
        outer.className = "d-flex align-items-center justify-content-center flex-grow-1 text-body-secondary";
        const inner = document.createElement("div");
        inner.className = "text-center p-4";
        const icon = document.createElement("i");
        icon.className = "bi bi-envelope-paper fs-1 text-secondary opacity-50 d-block mb-2";
        icon.setAttribute("aria-hidden", "true");
        const span = document.createElement("span");
        span.className = "small";
        const translateFn = globalThis.AmmonlyUtils?.t || globalThis.t;
        const msg = "Select a message from the list on the left to read its content.";
        span.textContent = translateFn ? translateFn(msg) : msg;
        inner.append(icon, span);
        outer.appendChild(inner);
        previewContainer.replaceChildren(outer);
    }

    function initFolderSelection() {
        document.addEventListener("click", function (e) {
            const subToggle = e.target.closest(".webmail-subfolder-toggle");
            if (subToggle) {
                e.preventDefault();
                e.stopPropagation();
                toggleSubfolderBranch(subToggle);
                return;
            }
            if (e.target.closest(".webmail-folder-actions, .dropdown-menu, .webmail-account-header")) {
                return;
            }
            const folderRow = e.target.closest(".webmail-folder-row");
            const folderLink = folderRow?.querySelector(".webmail-folder-link");
            if (!folderRow || !folderLink) {
                return;
            }
            document.querySelectorAll(".webmail-folder-row.active").forEach((el) => el.classList.remove("active"));
            document.querySelectorAll(".webmail-folder-link.active").forEach((el) => el.classList.remove("active"));
            folderRow.classList.add("active");
            folderLink.classList.add("active");

            const mboxId = folderLink.getAttribute("data-mailbox-id") || folderRow.getAttribute("data-drop-mailbox");
            const folderPath = folderLink.getAttribute("data-folder-path")
                || folderRow.getAttribute("data-drop-folder");
            if (mboxId && folderPath && "sessionStorage" in root) {
                root.sessionStorage.setItem("webmail_active_mailbox", mboxId);
                root.sessionStorage.setItem("webmail_active_folder", folderPath);
                updateActiveAccountHeader(mboxId);
            }
            renderEmptyPreviewPlaceholder(document.getElementById("webmail-preview-container"));
            if (!e.target.closest(".webmail-folder-link") && root.htmx) {
                root.htmx.trigger(folderLink, "click");
            }
        });
    }

    function syncInitialActiveSelectionFromDom() {
        if (!("sessionStorage" in root)) return;
        const domActiveLink = document.querySelector(".webmail-folder-link.active");
        const domActiveHeader = document.querySelector(".webmail-account-header.is-active");
        const domMbox = domActiveLink?.getAttribute("data-mailbox-id")
            || domActiveHeader?.getAttribute("data-mailbox-id") || "";
        if (!domMbox) return;
        const domFolder = domActiveLink?.getAttribute("data-folder-path") || "INBOX";
        root.sessionStorage.setItem("webmail_active_mailbox", domMbox);
        root.sessionStorage.setItem("webmail_active_folder", domFolder);
    }

    function findMatchingFolderLink(activeMbox, activeFolder) {
        const exact = document.querySelector(
            '.webmail-folder-link[data-mailbox-id="' + activeMbox + '"][data-folder-path="' + activeFolder + '"]'
        );
        if (exact) return exact;
        const targetLower = String(activeFolder).toLowerCase();
        const links = document.querySelectorAll('.webmail-folder-link[data-mailbox-id="' + activeMbox + '"]');
        for (const link of links) {
            if (String(link.getAttribute("data-folder-path") || "").toLowerCase() === targetLower) return link;
        }
        return null;
    }

    function restoreActiveFolderSelection() {
        const activeHeaderMbox = document.querySelector(".webmail-account-header.is-active")
            ?.getAttribute("data-mailbox-id") || "";
        const storedMbox = "sessionStorage" in root ? root.sessionStorage.getItem("webmail_active_mailbox") : null;
        const storedFolder = "sessionStorage" in root ? root.sessionStorage.getItem("webmail_active_folder") : null;
        const activeMbox = activeHeaderMbox || storedMbox;
        if (!activeMbox) return;
        if (!activeHeaderMbox) updateActiveAccountHeader(activeMbox);
        const activeFolder = (!storedMbox || storedMbox === String(activeMbox)) && storedFolder
            ? storedFolder : "INBOX";
        document.querySelectorAll(".webmail-folder-row.active").forEach((el) => el.classList.remove("active"));
        document.querySelectorAll(".webmail-folder-link.active").forEach((el) => el.classList.remove("active"));
        const matchingLink = findMatchingFolderLink(activeMbox, activeFolder);
        if (matchingLink) {
            matchingLink.closest(".webmail-folder-row")?.classList.add("active");
            matchingLink.classList.add("active");
        }
    }

    root.AmmonlyWebmailTree = {
        getCsrfToken: getCsrfToken,
        initSseListener: initSseListener,
        initFolderTreeToggle: initFolderTreeToggle,
        restoreFolderTreeState: restoreFolderTreeState,
        initFolderSelection: initFolderSelection,
        restoreActiveFolderSelection: restoreActiveFolderSelection,
        saveAllExpandedMailboxStates: saveAllExpandedMailboxStates,
        updateActiveAccountHeader: updateActiveAccountHeader,
        init: function () {
            if (document.body?.dataset?.mailSseEnabled === "1") {
                initSseListener();
            }
            initFolderTreeToggle();
            initFolderSelection();
            syncInitialActiveSelectionFromDom();
            restoreFolderTreeState();
            restoreActiveFolderSelection();
        }
    };
})(globalThis);
