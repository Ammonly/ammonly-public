/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file public/assets/js/webmail/webmail-cache.js
 * @description L1 DOM fragment cache, coalesced hover prefetch, stale-while-revalidate, and 80ms loading transition.
 */

(function (root) {
    const MAX_CACHE_ENTRIES = 30;
    const STALE_AFTER_MS = 30000;
    const HOVER_PREFETCH_DELAY_MS = 160;
    const LOADING_TRANSITION_DELAY_MS = 80;
    const FAILURE_EVENTS = [
        "htmx:afterRequest", "htmx:responseError", "htmx:sendError", "htmx:sendAbort",
        "htmx:timeout", "htmx:onLoadError", "htmx:swapError", "htmx:abort",
    ];
    const STAGING_ATTRS = ["data-staging-busy", "data-staging-key", "data-staging-mode"];

    const folderDomCache = new Map();
    const inFlightStagingKeys = new Set();
    let hoverPrefetchTimer = null;
    let loadingTransitionTimer = null;
    let pendingHoverKey = "";
    let pendingLiveSwapKey = "";
    let activeMessagesKey = "";

    const getStaging = () => document.getElementById("webmail-prefetch-staging");
    const getLive = () => document.getElementById("webmail-messages-container");
    const readAttr = (el, attr) => el?.getAttribute?.(attr) || "";
    const appendBgSyncParam = (keyUrl) => keyUrl + (keyUrl.includes("?") ? "&bg_sync=1" : "?bg_sync=1");
    const clearCache = () => folderDomCache.clear();

    function clearHoverPrefetchTimer(matchingKey = "") {
        if (hoverPrefetchTimer !== null && (!matchingKey || pendingHoverKey === matchingKey)) {
            clearTimeout(hoverPrefetchTimer);
            hoverPrefetchTimer = null;
            pendingHoverKey = "";
        }
    }
    function releaseStagingLock(staging, keyUrl = "") {
        const key = keyUrl || readAttr(staging, "data-staging-key");
        if (key) inFlightStagingKeys.delete(key);
        if (staging) STAGING_ATTRS.forEach((attr) => staging.removeAttribute(attr));
    }
    function abortInFlightPrefetch(exceptKey = "") {
        const staging = getStaging();
        const busyKey = readAttr(staging, "data-staging-key");
        if (readAttr(staging, "data-staging-busy") === "1" &&
            readAttr(staging, "data-staging-mode") === "prefetch" && busyKey !== exceptKey) {
            root.htmx?.trigger?.(staging, "htmx:abort");
            releaseStagingLock(staging, busyKey);
        }
    }
    function isStagingInFlightFor(keyUrl) {
        const staging = getStaging();
        return Boolean(keyUrl && readAttr(staging, "data-staging-busy") === "1" &&
            readAttr(staging, "data-staging-key") === keyUrl);
    }
    function clearLoadingTransition(container = null) {
        if (loadingTransitionTimer !== null) {
            clearTimeout(loadingTransitionTimer);
            loadingTransitionTimer = null;
        }
        (container || getLive())?.classList?.remove?.("is-loading-folder");
    }
    function scheduleLoadingTransition(container) {
        clearLoadingTransition(container);
        if (!container?.classList) return;
        loadingTransitionTimer = setTimeout(function () {
            loadingTransitionTimer = null;
            container.classList.add("is-loading-folder");
        }, LOADING_TRANSITION_DELAY_MS);
    }
    function setRevalidatingIndicator(isActive) {
        document.getElementById("btn-webmail-refresh-messages")?.classList?.toggle?.("is-revalidating", isActive);
        document.querySelector(".webmail-folder-row.active .webmail-folder-icon")
            ?.classList?.toggle?.("is-revalidating", isActive);
    }

    function parseMessagesUrl(rawUrl) {
        if (!rawUrl || typeof rawUrl !== "string") return null;
        try {
            const parsed = new URL(rawUrl, root.location?.origin || "http://localhost");
            if (!parsed.pathname.endsWith("/htmx/mail/messages")) return null;
            const isBypass = parsed.searchParams.get("refresh") === "1" || parsed.searchParams.get("bg_sync") === "1";
            const mailboxId = String(parsed.searchParams.get("mailbox_id") || "0");
            ["refresh", "bg_sync", "prev_total"].forEach((p) => parsed.searchParams.delete(p));
            parsed.searchParams.sort();
            return { key: parsed.pathname + "?" + parsed.searchParams.toString(), mailboxId, isBypass, rawUrl };
        } catch {
            return null;
        }
    }

    function computeContainerSignature(container) {
        if (!container || typeof container.querySelectorAll !== "function") return "";
        const rows = Array.from(container.querySelectorAll(".webmail-message-row"));
        if (rows.length === 0) return "empty:" + (container.textContent || "").trim().slice(0, 80);
        return rows.map((row) => (row.getAttribute("data-uid") || "") + ":" +
            (row.classList.contains("webmail-message-unread") ? "U" : "R") +
            (row.querySelector(".webmail-quick-flag-btn.is-flagged") ? "F" : "-")).join("|");
    }

    function cloneContainerToFragment(container) {
        const frag = document.createDocumentFragment();
        Array.from(container.childNodes || []).forEach((child) => {
            if (typeof child.cloneNode === "function") frag.appendChild(child.cloneNode(true));
        });
        return frag;
    }

    function storeContainerInCache(rawUrl, container) {
        const info = parseMessagesUrl(rawUrl);
        if (!info || !container?.firstChild || container.querySelector?.(".placeholder-glow")) return;
        if (folderDomCache.has(info.key)) folderDomCache.delete(info.key);
        else if (folderDomCache.size >= MAX_CACHE_ENTRIES) {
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

    function triggerStagingFetch(keyUrl, mode) {
        const staging = getStaging();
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
        const searchInp = container.querySelector("#webmail-search-messages-input");
        return !container.querySelector(".webmail-message-row.selected")
            && !(searchInp && document.activeElement === searchInp);
    }

    function swapCachedFragmentIntoLive(liveContainer, entry) {
        if (!liveContainer || !entry) return;
        clearLoadingTransition(liveContainer);
        liveContainer.replaceChildren(entry.fragment.cloneNode(true));
        root.htmx?.process?.(liveContainer);
        root.AmmonlyWebmailUI?.removeAllTooltips?.();
        root.AmmonlyWebmailMessages?.onInstantCacheSwap?.();
    }

    function handleStagingAfterSwap(staging) {
        const keyUrl = staging.getAttribute("data-staging-key") || "";
        const mode = staging.getAttribute("data-staging-mode") || "prefetch";
        const promoteToLive = Boolean(keyUrl && pendingLiveSwapKey === keyUrl && activeMessagesKey === keyUrl);
        if (pendingLiveSwapKey === keyUrl) pendingLiveSwapKey = "";
        releaseStagingLock(staging, keyUrl);
        setRevalidatingIndicator(false);
        if (!keyUrl || !staging.firstChild) {
            if (promoteToLive) clearLoadingTransition();
            return staging.replaceChildren();
        }
        syncAuthoritativeFolderUnreadFromWrapper(staging);
        const prevEntry = folderDomCache.get(keyUrl);
        const nextSig = computeContainerSignature(staging);
        storeContainerInCache(keyUrl, staging);
        const updatedEntry = folderDomCache.get(keyUrl);
        staging.replaceChildren();

        const live = getLive();
        if (promoteToLive && updatedEntry) return swapCachedFragmentIntoLive(live, updatedEntry);
        const shouldSwapReval = mode === "revalidate" && updatedEntry && activeMessagesKey === keyUrl
            && (!prevEntry || prevEntry.signature !== nextSig) && canSafelySwapActiveList(live);
        if (shouldSwapReval) swapCachedFragmentIntoLive(live, updatedEntry);
    }

    function handleCacheMissRequest(evt, target, key) {
        activeMessagesKey = key;
        if (isStagingInFlightFor(key)) {
            evt.preventDefault();
            pendingLiveSwapKey = key;
            return scheduleLoadingTransition(target);
        }
        abortInFlightPrefetch(key);
        pendingLiveSwapKey = "";
        scheduleLoadingTransition(target);
    }

    function handleCacheHitRequest(evt, detail, target, key, hit) {
        abortInFlightPrefetch(key);
        pendingLiveSwapKey = "";
        clearLoadingTransition(target);
        const elt = detail.elt;
        const isFolderBtn = Boolean(
            elt?.classList?.contains?.("webmail-folder-link") || elt?.closest?.(".webmail-folder-row")
        );
        const forceRevalidate = activeMessagesKey === key && isFolderBtn;
        const isStale = (Date.now() - hit.storedAt) >= STALE_AFTER_MS;
        const needDomSwap = activeMessagesKey !== key || !target.firstChild;

        evt.preventDefault();
        activeMessagesKey = key;
        folderDomCache.delete(key);
        folderDomCache.set(key, hit);
        if (needDomSwap) swapCachedFragmentIntoLive(target, hit);
        if (forceRevalidate) setRevalidatingIndicator(true);
        if (forceRevalidate || isStale) triggerStagingFetch(key, "revalidate");
    }

    function handleBeforeRequest(evt) {
        const detail = evt.detail || {};
        if (detail.target?.id !== "webmail-messages-container") return;
        const verb = String(detail.requestConfig?.verb || "get").toLowerCase();
        const path = detail.requestConfig?.path || detail.elt?.getAttribute?.("hx-get") || "";
        const info = verb === "get" && path ? parseMessagesUrl(path) : null;
        if (!info) return;
        clearHoverPrefetchTimer();
        if (info.isBypass) {
            abortInFlightPrefetch("");
            pendingLiveSwapKey = "";
            folderDomCache.delete(info.key);
            activeMessagesKey = info.key;
            return scheduleLoadingTransition(detail.target);
        }
        const hit = folderDomCache.get(info.key);
        if (!hit) return handleCacheMissRequest(evt, detail.target, info.key);
        handleCacheHitRequest(evt, detail, detail.target, info.key, hit);
    }

    function handleAfterSwap(evt) {
        const target = evt.detail?.target;
        if (!target) return;
        if (target.id === "webmail-prefetch-staging") return handleStagingAfterSwap(target);
        if (target.id && String(target.id).startsWith("account-folders-")) {
            return recomputeAccountUnreadFromFolders(String(target.id).slice("account-folders-".length));
        }
        if (target.id !== "webmail-messages-container") return;
        clearLoadingTransition(target);
        setRevalidatingIndicator(false);
        syncAuthoritativeFolderUnreadFromWrapper(target);
        const path = evt.detail?.pathInfo?.requestPath || evt.detail?.requestConfig?.path
            || target.getAttribute?.("hx-get") || activeMessagesKey;
        const info = parseMessagesUrl(path);
        if (info) {
            activeMessagesKey = info.key;
            storeContainerInCache(info.key, target);
        }
    }

    function initHoverPrefetch() {
        document.addEventListener("mouseover", function (e) {
            const link = e.target?.closest?.(".webmail-folder-row")?.querySelector(".webmail-folder-link");
            const info = parseMessagesUrl(link?.getAttribute("hx-get") || "");
            if (!info || folderDomCache.has(info.key) || isStagingInFlightFor(info.key)) return;
            clearHoverPrefetchTimer();
            pendingHoverKey = info.key;
            hoverPrefetchTimer = setTimeout(function () {
                hoverPrefetchTimer = null;
                pendingHoverKey = "";
                if (!folderDomCache.has(info.key)) triggerStagingFetch(info.key, "prefetch");
            }, HOVER_PREFETCH_DELAY_MS);
        });
        document.addEventListener("mouseout", function (e) {
            const folderRow = e.target?.closest?.(".webmail-folder-row");
            if (folderRow && (!e.relatedTarget || !folderRow.contains?.(e.relatedTarget))) clearHoverPrefetchTimer();
        });
    }

    function invalidateMailbox(mailboxId) {
        if (!mailboxId) return folderDomCache.clear();
        const targetId = String(mailboxId);
        for (const [key, entry] of folderDomCache.entries()) {
            if (entry.mailboxId === targetId) folderDomCache.delete(key);
        }
    }

    function writeBadgeValue(badge, attrName, nextVal) {
        if (!badge) return;
        const safe = Math.max(0, Number.parseInt(String(nextVal), 10) || 0);
        badge.setAttribute(attrName, String(safe));
        badge.textContent = safe > 99 ? "99+" : String(safe);
        badge.classList.toggle("d-none", safe <= 0);
    }

    function adjustBadgeElement(badge, delta) {
        if (!badge) return;
        const attr = (badge.hasAttribute?.("data-unread-count") || badge.getAttribute?.("data-unread-count") !== null)
            ? "data-unread-count" : "data-account-unread";
        writeBadgeValue(badge, attr, (Number.parseInt(badge.getAttribute(attr) || "0", 10) || 0) + delta);
    }

    function recomputeAccountUnreadFromFolders(mailboxId) {
        if (!mailboxId) return;
        const mboxStr = String(mailboxId);
        let total = 0;
        document.querySelectorAll(".webmail-folder-row").forEach((row) => {
            if (readAttr(row, "data-mailbox-id") === mboxStr) {
                const raw = readAttr(row.querySelector(".webmail-folder-unread-badge"), "data-unread-count");
                total += Number.parseInt(raw || "0", 10) || 0;
            }
        });
        const header = document.querySelector('.webmail-account-header[data-mailbox-id="' + mboxStr + '"]');
        writeBadgeValue(header?.querySelector(".webmail-account-unread-badge"), "data-account-unread", total);
    }
    function setFolderUnreadCount(mailboxId, folderPath, exactCount) {
        if (!mailboxId || !folderPath) return;
        const mboxStr = String(mailboxId);
        const targetLower = String(folderPath).toLowerCase();
        document.querySelectorAll(".webmail-folder-row").forEach((row) => {
            if (readAttr(row, "data-mailbox-id") === mboxStr &&
                readAttr(row, "data-folder-path").toLowerCase() === targetLower) {
                writeBadgeValue(row.querySelector(".webmail-folder-unread-badge"), "data-unread-count", exactCount);
            }
        });
        recomputeAccountUnreadFromFolders(mboxStr);
    }
    function syncAuthoritativeFolderUnreadFromWrapper(container) {
        const wrapper = container?.querySelector?.("#webmail-messages-list-wrapper");
        const rawUnseen = wrapper?.getAttribute?.("data-folder-unseen");
        if (!wrapper || rawUnseen === null || rawUnseen === "") return;
        const parsed = Number.parseInt(rawUnseen, 10);
        const mboxId = readAttr(wrapper, "data-mailbox-id");
        const folder = readAttr(wrapper, "data-folder");
        if (mboxId && folder && !Number.isNaN(parsed)) setFolderUnreadCount(mboxId, folder, parsed);
    }
    function adjustFolderUnreadCount(mailboxId, folderPath, delta) {
        if (!mailboxId || !folderPath || !delta) return;
        const mboxStr = String(mailboxId);
        document.querySelectorAll(".webmail-folder-row").forEach((row) => {
            if (readAttr(row, "data-mailbox-id") === mboxStr &&
                readAttr(row, "data-folder-path") === String(folderPath)) {
                adjustBadgeElement(row.querySelector(".webmail-folder-unread-badge"), delta);
            }
        });
        const header = document.querySelector('.webmail-account-header[data-mailbox-id="' + mboxStr + '"]');
        if (header) adjustBadgeElement(header.querySelector(".webmail-account-unread-badge"), delta);
    }

    function handleRequestFailure(evt) {
        const target = evt?.detail?.target || evt?.detail?.elt || null;
        if (target?.id === "webmail-messages-container") {
            clearLoadingTransition(target);
            return setRevalidatingIndicator(false);
        }
        if (target?.id !== "webmail-prefetch-staging") return;
        const failedKey = readAttr(target, "data-staging-key");
        const fallbackLive = Boolean(failedKey && pendingLiveSwapKey === failedKey && activeMessagesKey === failedKey);
        if (pendingLiveSwapKey === failedKey) pendingLiveSwapKey = "";
        releaseStagingLock(target, failedKey);
        setRevalidatingIndicator(false);
        if (fallbackLive) {
            clearLoadingTransition();
            const opts = { target: "#webmail-messages-container", swap: "innerHTML" };
            root.htmx?.ajax?.("GET", appendBgSyncParam(failedKey), opts);
        }
    }

    function init() {
        document.body?.addEventListener("htmx:beforeRequest", handleBeforeRequest);
        document.body?.addEventListener("htmx:afterSwap", handleAfterSwap);
        FAILURE_EVENTS.forEach((evName) => {
            document.body?.addEventListener(evName, (evt) => {
                if (evName !== "htmx:afterRequest" || evt?.detail?.successful !== true ||
                    evt?.detail?.xhr?.status === 204) handleRequestFailure(evt);
            });
        });
        document.body?.addEventListener("mailFoldersChanged", clearCache);
        document.body?.addEventListener("webmailMessageActionCompleted", (evt) => {
            const d = evt?.detail || {};
            if (d.sourceMailboxId || d.targetMailboxId) {
                invalidateMailbox(d.sourceMailboxId);
                invalidateMailbox(d.targetMailboxId);
            } else clearCache();
        });
        initHoverPrefetch();
    }

    root.AmmonlyWebmailCache = {
        parseMessagesUrl, storeContainerInCache, invalidateMailbox, clear: clearCache,
        size: () => folderDomCache.size,
        has: (rawUrl) => Boolean(parseMessagesUrl(rawUrl) && folderDomCache.has(parseMessagesUrl(rawUrl).key)),
        adjustFolderUnreadCount, setFolderUnreadCount, recomputeAccountUnreadFromFolders,
        refreshSnapshotForActiveContainer: () => {
            if (activeMessagesKey && getLive()) storeContainerInCache(activeMessagesKey, getLive());
        },
        handleBeforeRequest, handleAfterSwap, init,
    };
})(globalThis);
