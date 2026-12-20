/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-cache.js
 * @description L1 in-memory DOM fragment cache, hover prefetch, stale-while-revalidate,
 *              and instant local unread badge updates for zero-latency folder switching.
 */

(function (root) {
    const MAX_CACHE_ENTRIES = 30;
    const STALE_AFTER_MS = 30000;
    const HOVER_PREFETCH_DELAY_MS = 160;

    /** @type {Map<string, {fragment: DocumentFragment, signature: string, storedAt: number, mailboxId: string}>} */
    const folderDomCache = new Map();
    const inFlightStagingKeys = new Set();
    let hoverPrefetchTimer = null;
    let pendingHoverKey = "";
    let activeMessagesKey = "";

    function cancelPendingHoverPrefetch(matchingKey = "") {
        if (hoverPrefetchTimer !== null && (!matchingKey || pendingHoverKey === matchingKey)) {
            clearTimeout(hoverPrefetchTimer);
            hoverPrefetchTimer = null;
            pendingHoverKey = "";
        }
        const staging = matchingKey ? document.getElementById("webmail-prefetch-staging") : null;
        if (
            staging?.getAttribute?.("data-staging-busy") === "1" &&
            staging.getAttribute("data-staging-mode") === "prefetch" &&
            staging.getAttribute("data-staging-key") === matchingKey
        ) {
            root.htmx?.trigger?.(staging, "htmx:abort");
            releaseStagingLock(staging, matchingKey);
        }
    }

    function releaseStagingLock(staging, keyUrl = "") {
        const key = keyUrl || staging?.getAttribute?.("data-staging-key") || "";
        if (key) inFlightStagingKeys.delete(key);
        if (!staging) return;
        staging.removeAttribute("data-staging-busy");
        staging.removeAttribute("data-staging-key");
        staging.removeAttribute("data-staging-mode");
    }

    function parseMessagesUrl(rawUrl) {
        if (!rawUrl || typeof rawUrl !== "string") return null;
        try {
            const parsed = new URL(rawUrl, root.location?.origin || "http://localhost");
            if (!parsed.pathname.endsWith("/htmx/mail/messages")) return null;
            const isBypass = parsed.searchParams.get("refresh") === "1"
                || parsed.searchParams.get("bg_sync") === "1";
            const mailboxId = parsed.searchParams.get("mailbox_id") || "0";
            parsed.searchParams.delete("refresh");
            parsed.searchParams.delete("bg_sync");
            parsed.searchParams.delete("prev_total");
            parsed.searchParams.sort();
            return {
                key: parsed.pathname + "?" + parsed.searchParams.toString(),
                mailboxId: String(mailboxId),
                isBypass,
                rawUrl,
            };
        } catch {
            return null;
        }
    }

    function computeContainerSignature(container) {
        if (!container || typeof container.querySelectorAll !== "function") return "";
        const rows = Array.from(container.querySelectorAll(".webmail-message-row"));
        if (rows.length === 0) return "empty:" + (container.textContent || "").trim().slice(0, 80);
        return rows.map(function (row) {
            const uid = row.getAttribute("data-uid") || "";
            const unread = row.classList.contains("webmail-message-unread") ? "U" : "R";
            const flagged = row.querySelector(".webmail-quick-flag-btn.is-flagged") ? "F" : "-";
            return uid + ":" + unread + flagged;
        }).join("|");
    }

    function cloneContainerToFragment(container) {
        const frag = document.createDocumentFragment();
        for (const child of Array.from(container.childNodes || [])) {
            if (typeof child.cloneNode === "function") frag.appendChild(child.cloneNode(true));
        }
        return frag;
    }

    function storeContainerInCache(rawUrl, container) {
        const info = parseMessagesUrl(rawUrl);
        if (!info || !container || !container.firstChild || container.querySelector?.(".placeholder-glow")) return;
        if (folderDomCache.has(info.key)) {
            folderDomCache.delete(info.key);
        } else if (folderDomCache.size >= MAX_CACHE_ENTRIES) {
            const oldestKey = folderDomCache.keys().next().value;
            if (oldestKey) folderDomCache.delete(oldestKey);
        }
        folderDomCache.set(info.key, {
            fragment: cloneContainerToFragment(container),
            signature: computeContainerSignature(container),
            storedAt: Date.now(),
            mailboxId: info.mailboxId,
        });
    }

    function appendBgSyncParam(keyUrl) {
        return keyUrl + (keyUrl.includes("?") ? "&bg_sync=1" : "?bg_sync=1");
    }

    function triggerStagingFetch(keyUrl, mode) {
        const staging = document.getElementById("webmail-prefetch-staging");
        if (!staging || !root.htmx?.ajax || inFlightStagingKeys.has(keyUrl)) return;
        if (staging.getAttribute("data-staging-busy") === "1") return;
        inFlightStagingKeys.add(keyUrl);
        staging.setAttribute("data-staging-busy", "1");
        staging.setAttribute("data-staging-key", keyUrl);
        staging.setAttribute("data-staging-mode", mode);
        const fetchUrl = mode === "revalidate" ? appendBgSyncParam(keyUrl) : keyUrl;
        Promise.resolve(
            root.htmx.ajax("GET", fetchUrl, { source: staging, target: "#webmail-prefetch-staging", swap: "innerHTML" })
        ).catch(() => releaseStagingLock(staging, keyUrl));
    }

    function canSafelySwapActiveList(container) {
        if (!container) return false;
        const hasChecked = Boolean(container.querySelector(".webmail-message-row.selected"));
        const searchInp = container.querySelector("#webmail-search-messages-input");
        const isTypingSearch = searchInp && document.activeElement === searchInp;
        return !hasChecked && !isTypingSearch;
    }

    function handleStagingAfterSwap(staging) {
        const keyUrl = staging.getAttribute("data-staging-key") || "";
        const mode = staging.getAttribute("data-staging-mode") || "prefetch";
        releaseStagingLock(staging, keyUrl);

        if (!keyUrl || !staging.firstChild) {
            staging.replaceChildren();
            return;
        }

        const prevEntry = folderDomCache.get(keyUrl);
        const nextSig = computeContainerSignature(staging);
        storeContainerInCache(keyUrl, staging);
        const updatedEntry = folderDomCache.get(keyUrl);
        staging.replaceChildren();

        if (
            mode === "revalidate" &&
            updatedEntry &&
            activeMessagesKey === keyUrl &&
            (!prevEntry || prevEntry.signature !== nextSig)
        ) {
            const liveContainer = document.getElementById("webmail-messages-container");
            if (canSafelySwapActiveList(liveContainer)) {
                liveContainer.replaceChildren(updatedEntry.fragment.cloneNode(true));
                root.htmx?.process?.(liveContainer);
                root.AmmonlyWebmailMessages?.onInstantCacheSwap?.();
            }
        }
    }

    function handleBeforeRequest(evt) {
        const detail = evt.detail || {};
        const target = detail.target;
        if (!target || target.id !== "webmail-messages-container") return;
        const verb = String(detail.requestConfig?.verb || "get").toLowerCase();
        const path = detail.requestConfig?.path || detail.elt?.getAttribute?.("hx-get") || "";
        if (verb !== "get" || !path) return;
        const info = parseMessagesUrl(path);
        if (!info) return;
        if (info.isBypass) {
            cancelPendingHoverPrefetch(info.key);
            folderDomCache.delete(info.key);
            activeMessagesKey = info.key;
            return;
        }

        const hit = folderDomCache.get(info.key);
        if (!hit) {
            cancelPendingHoverPrefetch(info.key);
            activeMessagesKey = info.key;
            return;
        }

        evt.preventDefault();
        activeMessagesKey = info.key;
        folderDomCache.delete(info.key);
        folderDomCache.set(info.key, hit);

        target.replaceChildren(hit.fragment.cloneNode(true));
        root.htmx?.process?.(target);
        root.AmmonlyWebmailUI?.removeAllTooltips?.();
        root.AmmonlyWebmailMessages?.onInstantCacheSwap?.();

        if ((Date.now() - hit.storedAt) >= STALE_AFTER_MS) {
            triggerStagingFetch(info.key, "revalidate");
        }
    }

    function handleAfterSwap(evt) {
        const target = evt.detail?.target;
        if (!target) return;
        if (target.id === "webmail-prefetch-staging") {
            handleStagingAfterSwap(target);
            return;
        }
        if (target.id && String(target.id).startsWith("account-folders-")) {
            recomputeAccountUnreadFromFolders(String(target.id).slice("account-folders-".length));
            return;
        }
        if (target.id === "webmail-messages-container") {
            syncAuthoritativeFolderUnreadFromWrapper(target);
            const path = evt.detail?.pathInfo?.requestPath
                || evt.detail?.requestConfig?.path
                || target.getAttribute?.("hx-get")
                || activeMessagesKey;
            const info = parseMessagesUrl(path);
            if (info) {
                activeMessagesKey = info.key;
                storeContainerInCache(info.key, target);
            }
        }
    }

    function initHoverPrefetch() {
        document.addEventListener("mouseover", function (e) {
            const folderRow = e.target?.closest?.(".webmail-folder-row");
            const link = folderRow?.querySelector(".webmail-folder-link");
            const info = parseMessagesUrl(link?.getAttribute("hx-get") || "");
            if (!info || folderDomCache.has(info.key)) return;
            cancelPendingHoverPrefetch();
            pendingHoverKey = info.key;
            hoverPrefetchTimer = setTimeout(function () {
                hoverPrefetchTimer = null;
                pendingHoverKey = "";
                if (!folderDomCache.has(info.key)) triggerStagingFetch(info.key, "prefetch");
            }, HOVER_PREFETCH_DELAY_MS);
        });
        document.addEventListener("mouseout", function (e) {
            const folderRow = e.target?.closest?.(".webmail-folder-row");
            const leftRow = !e.relatedTarget || !folderRow?.contains?.(e.relatedTarget);
            if (folderRow && leftRow) cancelPendingHoverPrefetch();
        });
    }

    function invalidateMailbox(mailboxId) {
        if (!mailboxId) return folderDomCache.clear();
        const targetId = String(mailboxId);
        for (const [key, entry] of folderDomCache.entries()) {
            if (entry.mailboxId === targetId) folderDomCache.delete(key);
        }
    }

    const clearCache = () => folderDomCache.clear();

    function writeBadgeValue(badge, attrName, nextVal) {
        if (!badge) return;
        const safe = Math.max(0, Number.parseInt(String(nextVal), 10) || 0);
        badge.setAttribute(attrName, String(safe));
        badge.textContent = safe > 99 ? "99+" : String(safe);
        badge.classList.toggle("d-none", safe <= 0);
    }

    function adjustBadgeElement(badge, delta) {
        if (!badge) return;
        const isFolder = badge.hasAttribute?.("data-unread-count")
            || badge.getAttribute?.("data-unread-count") !== null;
        const attr = isFolder ? "data-unread-count" : "data-account-unread";
        const current = Number.parseInt(badge.getAttribute(attr) || "0", 10) || 0;
        writeBadgeValue(badge, attr, current + delta);
    }

    function recomputeAccountUnreadFromFolders(mailboxId) {
        if (!mailboxId) return;
        const mboxStr = String(mailboxId);
        let total = 0;
        document.querySelectorAll(".webmail-folder-row").forEach(function (row) {
            if (row.getAttribute("data-mailbox-id") === mboxStr) {
                const b = row.querySelector(".webmail-folder-unread-badge");
                total += Number.parseInt(b?.getAttribute("data-unread-count") || "0", 10) || 0;
            }
        });
        const header = document.querySelector('.webmail-account-header[data-mailbox-id="' + mboxStr + '"]');
        writeBadgeValue(header?.querySelector(".webmail-account-unread-badge"), "data-account-unread", total);
    }

    function setFolderUnreadCount(mailboxId, folderPath, exactCount) {
        if (!mailboxId || !folderPath) return;
        const mboxStr = String(mailboxId);
        const targetLower = String(folderPath).toLowerCase();
        document.querySelectorAll(".webmail-folder-row").forEach(function (row) {
            if (
                row.getAttribute("data-mailbox-id") === mboxStr &&
                String(row.getAttribute("data-folder-path") || "").toLowerCase() === targetLower
            ) {
                writeBadgeValue(row.querySelector(".webmail-folder-unread-badge"), "data-unread-count", exactCount);
            }
        });
        recomputeAccountUnreadFromFolders(mboxStr);
    }

    function syncAuthoritativeFolderUnreadFromWrapper(container) {
        const wrapper = container?.querySelector?.("#webmail-messages-list-wrapper");
        const rawUnseen = wrapper?.getAttribute?.("data-folder-unseen");
        if (!wrapper || rawUnseen === null || rawUnseen === "") return;
        const mboxId = wrapper.getAttribute("data-mailbox-id");
        const folder = wrapper.getAttribute("data-folder");
        const parsed = Number.parseInt(rawUnseen, 10);
        if (mboxId && folder && !Number.isNaN(parsed)) setFolderUnreadCount(mboxId, folder, parsed);
    }

    function adjustFolderUnreadCount(mailboxId, folderPath, delta) {
        if (!mailboxId || !folderPath || !delta) return;
        document.querySelectorAll(".webmail-folder-row").forEach(function (row) {
            if (
                row.getAttribute("data-mailbox-id") === String(mailboxId) &&
                row.getAttribute("data-folder-path") === String(folderPath)
            ) {
                adjustBadgeElement(row.querySelector(".webmail-folder-unread-badge"), delta);
            }
        });
        const header = document.querySelector('.webmail-account-header[data-mailbox-id="' + String(mailboxId) + '"]');
        if (header) adjustBadgeElement(header.querySelector(".webmail-account-unread-badge"), delta);
    }

    function refreshSnapshotForActiveContainer() {
        const container = document.getElementById("webmail-messages-container");
        if (activeMessagesKey && container) storeContainerInCache(activeMessagesKey, container);
    }

    function handleStagingFailure(evt) {
        const target = evt?.detail?.target || evt?.detail?.elt || null;
        if (target?.id === "webmail-prefetch-staging") releaseStagingLock(target);
    }

    const STAGING_FAILURE_EVENTS = [
        "htmx:afterRequest", "htmx:responseError", "htmx:sendError", "htmx:sendAbort",
        "htmx:timeout", "htmx:onLoadError", "htmx:swapError", "htmx:abort",
    ];

    function init() {
        document.body?.addEventListener("htmx:beforeRequest", handleBeforeRequest);
        document.body?.addEventListener("htmx:afterSwap", handleAfterSwap);
        STAGING_FAILURE_EVENTS.forEach(function (evName) {
            document.body?.addEventListener(evName, function (evt) {
                const failed = evName !== "htmx:afterRequest"
                    || evt?.detail?.successful !== true
                    || evt?.detail?.xhr?.status === 204;
                if (failed) handleStagingFailure(evt);
            });
        });
        document.body?.addEventListener("mailFoldersChanged", clearCache);
        document.body?.addEventListener("webmailMessageActionCompleted", function (evt) {
            const d = evt?.detail || {};
            if (d.sourceMailboxId || d.targetMailboxId) {
                invalidateMailbox(d.sourceMailboxId);
                invalidateMailbox(d.targetMailboxId);
            } else {
                clearCache();
            }
        });
        initHoverPrefetch();
    }

    root.AmmonlyWebmailCache = {
        parseMessagesUrl, storeContainerInCache, invalidateMailbox, clear: clearCache,
        size: () => folderDomCache.size,
        has: (rawUrl) => {
            const info = parseMessagesUrl(rawUrl);
            return info ? folderDomCache.has(info.key) : false;
        },
        adjustFolderUnreadCount, setFolderUnreadCount, recomputeAccountUnreadFromFolders,
        refreshSnapshotForActiveContainer, handleBeforeRequest, handleAfterSwap, init,
    };
})(globalThis);
