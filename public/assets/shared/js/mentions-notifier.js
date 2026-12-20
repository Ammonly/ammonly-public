/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file mentions-notifier.js
 * @description Background polling and dynamic topbar badge updater for user and structure mentions (@).
 * @module Shared/MentionsNotifier
 */

"use strict";

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const getStorageBadgeKey = () => {
        const tier = document.body?.dataset?.appTier
            || document.documentElement?.getAttribute?.("data-tier")
            || "panel";
        return `ammonly_${tier}_mentions_unread_count`;
    };
    const POLL_INTERVAL_MS = 60000;
    let pollTimer = null;

    /**
     * Resolves the badge display string based on count.
     *
     * @param {number} count Total unread mentions count.
     * @returns {string} Formatted label (e.g. '5', '99+').
     */
    function formatBadgeLabel(count) {
        if (count > 99) {
            return "99+";
        }
        return String(count);
    }

    /**
     * Updates topbar mention badge element.
     *
     * @param {number} count Unread mentions count.
     */
    function updateTopbarBadge(count) {
        const badge = document.getElementById("topbar-mentions-badge");
        if (!badge) {
            return;
        }

        const safeCount = Math.max(0, Number.parseInt(String(count), 10) || 0);

        try {
            localStorage.setItem(getStorageBadgeKey(), String(safeCount));
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        if (safeCount > 0) {
            badge.textContent = formatBadgeLabel(safeCount);
            badge.classList.remove("d-none");
            badge.setAttribute("aria-label", `${safeCount} ${__t("unread mentions")}`);
        } else {
            badge.textContent = "";
            badge.classList.add("d-none");
            badge.removeAttribute("aria-label");
        }
    }

    /**
     * Checks whether the current DOM tree contains the mentions badge.
     *
     * @returns {boolean} True if mentions badge exists.
     */
    function hasMentionsContext() {
        return Boolean(document.getElementById("topbar-mentions-badge"));
    }

    let authHalted = false;

    function stopPolling() {
        authHalted = true;
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    /**
     * Fetches unread mentions count from REST API endpoint.
     */
    function fetchUnreadCount() {
        if (authHalted || globalThis.AmmonlyUtils?.isSessionExpired?.()) {
            stopPolling();
            return;
        }
        if (!hasMentionsContext() || document.visibilityState === "hidden") {
            return;
        }

        const endpoint = typeof globalThis.AmmonlyUtils?.prefixPath === "function"
            ? globalThis.AmmonlyUtils.prefixPath("/api/v1/comments/mentions/unread-count")
            : "/api/v1/comments/mentions/unread-count";
        globalThis.AmmonlyApiClient.raw(endpoint, {
            method: "GET",
            credentials: "same-origin",
            headers: {
                "Accept": "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
        })
            .then(function (response) {
                if (response.status === 401 || response.status === 403) {
                    stopPolling();
                    if (response.status === 401) {
                        globalThis.AmmonlyUtils?.markSessionExpired?.();
                    }
                    return null;
                }
                if (!response.ok) {
                    return null;
                }
                return response.json();
            })
            .then(function (data) {
                if (data && typeof data.unread_count === "number") {
                    updateTopbarBadge(data.unread_count);
                }
            })
            .catch(function (err) {
                globalThis.AmmonlyDebug?.(err);
            });
    }

    /**
     * Starts periodic polling when document is active.
     */
    function startPolling() {
        if (!hasMentionsContext()) {
            return;
        }
        if (pollTimer) {
            clearInterval(pollTimer);
        }
        fetchUnreadCount();
        pollTimer = setInterval(fetchUnreadCount, POLL_INTERVAL_MS);
    }

    /**
     * Initializes initial badge state from cache and binds HTMX custom event listeners.
     */
    function init() {
        if (!hasMentionsContext()) {
            return;
        }
        try {
            const cached = localStorage.getItem(getStorageBadgeKey());
            if (cached !== null) {
                const parsed = Number.parseInt(cached, 10);
                if (!Number.isNaN(parsed)) {
                    updateTopbarBadge(parsed);
                }
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        // Listen for HTMX trigger from mentions actions
        document.body.addEventListener("mentionsCountUpdate", function (evt) {
            const detail = evt.detail;
            if (detail && typeof detail.count === "number") {
                updateTopbarBadge(detail.count);
            } else {
                fetchUnreadCount();
            }
        });

        globalThis.addEventListener?.("ammonly:session-expired", stopPolling);
        document.addEventListener("visibilitychange", function () {
            if (document.visibilityState === "visible") {
                fetchUnreadCount();
            }
        });

        startPolling();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
