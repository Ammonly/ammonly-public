/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file mail-notifier.js
 * @description Intelligent background email polling, multi-tab Web Locks coordinator, and unread counter badges.
 * @module Shared/MailNotifier
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const LOCK_NAME = "ammonly_mail_sync_leader";
    const CHANNEL_NAME = "ammonly_mail_sync";
    const STORAGE_LAST_POLL = "ammonly_mail_last_poll_ts";

    let isLeaderTab = false;
    let isSyncing = false;
    let pollIntervalTimer = null;
    let broadcastChannel = null;

    function resolveMailStorageScope() {
        const tier = document.body?.dataset?.appTier || document.documentElement?.dataset?.tier || "app";
        const uid = document.body?.dataset?.userId || "0";
        return `${tier}:${uid}:`;
    }

    function scopedMailKey(baseKey) {
        return "ammonly_mail_" + resolveMailStorageScope() + baseKey;
    }

    /** Verifies if any mail-related UI component is present in the current DOM tree. */
    function hasMailContext() {
        return Boolean(
            document.getElementById("btn-topbar-mail")
            || document.getElementById("topbar-mail-badge")
            || document.getElementById("webmail-messages-container")
        );
    }

    /** Resolves polling interval in milliseconds from body dataset (default 180s). */
    function getPollIntervalMs() {
        const seconds = Number.parseInt(document.body?.dataset?.mailSyncInterval || "180", 10);
        return Math.max(60, Number.isNaN(seconds) ? 180 : seconds) * 1000;
    }

    /** Extracts CSRF token via centralized AmmonlyApiClient. */
    function resolveCsrfToken() {
        return globalThis.AmmonlyApiClient?.getCsrfToken?.() || "";
    }

    /** Resolves the badge display label and total count. */
    function resolveBadgeDisplay(totalUnseen, badgeText) {
        if (typeof badgeText === "string" && badgeText !== "") {
            return { label: badgeText, total: Number.parseInt(String(totalUnseen), 10) || 0 };
        }
        if (typeof totalUnseen === "string" && totalUnseen.includes("/")) {
            const total = totalUnseen.split("/").reduce((sum, p) => sum + (Number.parseInt(p, 10) || 0), 0);
            return { label: totalUnseen, total };
        }
        const safeTotal = Number.parseInt(String(totalUnseen), 10) || 0;
        return { label: safeTotal > 99 ? "99+" : String(safeTotal), total: safeTotal };
    }

    /** Updates accessible label and tooltip on topbar mail trigger button. */
    function updateMailButtonAccessibility(mailBtn) {
        if (!mailBtn) return;
        const label = "Mail";
        mailBtn.setAttribute("aria-label", label);
        mailBtn.removeAttribute("title");
        mailBtn.dataset.bsTitle = label;
        mailBtn.dataset.bsOriginalTitle = label;
        if (typeof globalThis.bootstrap?.Tooltip?.getInstance === "function") {
            globalThis.bootstrap.Tooltip.getInstance(mailBtn)?.setContent?.({ ".tooltip-inner": label });
        }
    }

    /** Updates topbar unread email badge counter across the interface. */
    function updateTopbarMailBadge(totalUnseen, badgeText, mailboxCounts) {
        const badge = document.getElementById("topbar-mail-badge");
        const displayInfo = resolveBadgeDisplay(totalUnseen, badgeText);
        try {
            sessionStorage.setItem(scopedMailKey("last_unseen"), displayInfo.label);
            if (Array.isArray(mailboxCounts)) {
                const safeCounts = mailboxCounts
                    .filter((entry) => entry && Number.isInteger(Number(entry.mailbox_id)))
                    .map((entry) => ({
                        mailbox_id: Number(entry.mailbox_id),
                        unseen: typeof entry.unseen === "number" ? entry.unseen : 0,
                    }));
                sessionStorage.setItem(scopedMailKey("mailbox_counts"), JSON.stringify(safeCounts));
                safeCounts.forEach(function (entry) {
                    if (entry.mailbox_id > 0) {
                        globalThis.AmmonlyWebmailCache?.setFolderUnreadCount?.(entry.mailbox_id, "INBOX", entry.unseen);
                    }
                });
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        if (!badge) return;
        updateMailButtonAccessibility(document.getElementById("btn-topbar-mail"));
        badge.textContent = displayInfo.total > 0 ? displayInfo.label : badge.textContent;
        badge.classList.toggle("d-none", displayInfo.total <= 0);
    }

    /** Refreshes active webmail view if currently rendered in document. */
    function refreshWebmailIfPresent() {
        if (!document.getElementById("webmail-messages-container")) return;
        const activeLink = document.querySelector(
            ".webmail-folder-link.active, .webmail-folder-row.active .webmail-folder-link"
        );
        if (activeLink && globalThis.htmx) {
            globalThis.htmx.trigger(activeLink, "click");
        }
    }

    function shouldThrottleSync(isManual, forceCheck, now) {
        if (isManual || forceCheck) {
            return false;
        }
        const intervalMs = getPollIntervalMs();
        const lastPollTs = Number.parseInt(localStorage.getItem(scopedMailKey(STORAGE_LAST_POLL)) || "0", 10);
        return (now - lastPollTs < intervalMs * 0.9);
    }

    function notifyNewMailMessages(data, isSilent) {
        if (globalThis.AmmonlyMailNotificationUI) {
            globalThis.AmmonlyMailNotificationUI.notifyNewMailMessages(data, isSilent, refreshWebmailIfPresent);
        }
    }

    /**
     * Executes single HTTP sync check request with race-condition throttling.
     *
     * @param {boolean} isManual Whether triggered manually by user.
     * @param {boolean} forceCheck Whether to bypass interval throttle.
     * @param {boolean} isSilent Whether this is a silent UI state sync suppressing notifications.
     * @returns {Promise<void>} Async execution.
     */
    function buildCheckNewUrl(isManual, isSilent) {
        const params = [];
        if (isManual) params.push("force=1");
        if (isSilent) params.push("silent=1");
        const rawUrl = "/api/v1/mail/webmail/check-new" + (params.length > 0 ? "?" + params.join("&") : "");
        return globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
    }

    function stopPollerLoop() {
        isLeaderTab = false;
        if (pollIntervalTimer) {
            clearInterval(pollIntervalTimer);
            pollIntervalTimer = null;
        }
    }

    function handleSyncAuthFailure(status) {
        if (status !== 401 && status !== 403) {
            return false;
        }
        stopPollerLoop();
        if (status === 401) {
            globalThis.AmmonlyUtils?.markSessionExpired?.();
        }
        return true;
    }

    function canRunMailSync(isManual, forceCheck, now) {
        if (globalThis.AmmonlyUtils?.isSessionExpired?.()) {
            stopPollerLoop();
            return false;
        }
        if ((!hasMailContext() && !isManual) || isSyncing) {
            return false;
        }
        return !shouldThrottleSync(isManual, forceCheck, now);
    }

    async function executeMailSync(isManual = false, forceCheck = false, isSilent = false) {
        const now = Date.now();
        if (!canRunMailSync(isManual, forceCheck, now)) {
            return;
        }

        isSyncing = true;
        localStorage.setItem(scopedMailKey(STORAGE_LAST_POLL), String(now));

        try {
            const url = buildCheckNewUrl(isManual, isSilent);
            const headers = {
                "Accept": "application/json",
                "X-CSRF-Token": resolveCsrfToken(),
            };

            const response = await globalThis.AmmonlyApiClient.raw(
                url, { credentials: "same-origin", headers: headers });
            if (handleSyncAuthFailure(response.status) || !response.ok) {
                return;
            }

            const payload = await response.json();
            if (!payload?.status && !payload?.success) {
                return;
            }

            const data = (payload.data && typeof payload.data === "object") ? payload.data : payload;

            updateTopbarMailBadge(data.total_unseen, data.badge_text, data.mailbox_counts);

            broadcastChannel?.postMessage({
                type: "MAIL_SYNCED",
                totalUnseen: data.total_unseen,
                badgeText: data.badge_text,
                mailboxCounts: data.mailbox_counts,
                hasNew: isSilent ? false : data.has_new,
                newCount: isSilent ? 0 : data.new_count,
            });

            notifyNewMailMessages(data, isSilent);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        } finally {
            isSyncing = false;
        }
    }

    /**
     * Starts continuous polling loop in the designated leader tab.
     */
    function startPollerLoop() {
        if (!hasMailContext()) {
            return;
        }
        if (pollIntervalTimer) {
            clearInterval(pollIntervalTimer);
        }

        const intervalMs = getPollIntervalMs();
        pollIntervalTimer = setInterval(() => {
            if (isLeaderTab) {
                executeMailSync(false);
            }
        }, intervalMs);

        setTimeout(() => {
            if (isLeaderTab) {
                const now = Date.now();
                const lastPollTs = Number.parseInt(localStorage.getItem(scopedMailKey(STORAGE_LAST_POLL)) || "0", 10);
                if (now - lastPollTs >= intervalMs) {
                    executeMailSync(false);
                }
            }
        }, 15000);
    }

    /**
     * Resolves a promise when the tab is unloaded, releasing the exclusive lock.
     *
     * @returns {Promise<boolean>} Completion promise.
     */
    function waitForTabUnload() {
        return new Promise((resolve) => {
            globalThis.addEventListener("beforeunload", () => {
                isLeaderTab = false;
                if (pollIntervalTimer) {
                    clearInterval(pollIntervalTimer);
                }
                resolve(true);
            }, { once: true });
        });
    }

    /**
     * Handles acquired exclusive lock in the leader tab.
     *
     * @returns {Promise<void>}
     */
    async function onLeaderLockAcquired() {
        isLeaderTab = true;
        startPollerLoop();
        await waitForTabUnload();
    }

    function handleBroadcastChannelMessage(event) {
        const msg = event.data;
        if (!msg || typeof msg !== "object" || msg.type !== "MAIL_SYNCED") {
            return;
        }
        updateTopbarMailBadge(msg.totalUnseen, msg.badgeText, msg.mailboxCounts);
        if (msg.hasNew) {
            refreshWebmailIfPresent();
        }
    }

    /**
     * Initializes multi-tab coordination using Web Locks API or BroadcastChannel fallback.
     */
    function initMultiTabCoordinator() {
        if (!hasMailContext()) {
            return;
        }

        if ("BroadcastChannel" in globalThis) {
            broadcastChannel = new BroadcastChannel(CHANNEL_NAME);
            broadcastChannel.onmessage = handleBroadcastChannelMessage;
        }

        if ("locks" in navigator) {
            navigator.locks.request(LOCK_NAME, { mode: "exclusive" }, onLeaderLockAcquired)
                .catch(() => {
                    isLeaderTab = true;
                    startPollerLoop();
                });
        } else {
            isLeaderTab = true;
            startPollerLoop();
        }
    }

    /**
     * Registers global manual sync trigger function.
     */
    globalThis.webmailFetchNewMail = function () {
        executeMailSync(true);
        if (globalThis.showToast) {
            globalThis.showToast("info", __t("Checking for new mail..."));
        }
    };

    /**
     * Initializes mail background coordinator on DOM ready.
     */
    function init() {
        if (!hasMailContext()) {
            return;
        }
        try {
            const cached = sessionStorage.getItem(scopedMailKey("last_unseen"));
            let cachedCounts = null;
            const rawCounts = sessionStorage.getItem(scopedMailKey("mailbox_counts"));
            if (rawCounts) {
                cachedCounts = JSON.parse(rawCounts);
            }
            if (cached !== null) {
                updateTopbarMailBadge(cached, cached, cachedCounts);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        initMultiTabCoordinator();
        setTimeout(() => {
            if (globalThis.AmmonlyMailNotificationUI) {
                globalThis.AmmonlyMailNotificationUI.promptWindowsNotificationPermission();
            }
        }, 2000);

        globalThis.addEventListener?.("ammonly:session-expired", stopPollerLoop);
        document.body.addEventListener("webmailMessageActionCompleted", () => {
            executeMailSync(true, true, true);
        });
        document.body.addEventListener("mailFoldersChanged", () => {
            executeMailSync(true, true, true);
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
