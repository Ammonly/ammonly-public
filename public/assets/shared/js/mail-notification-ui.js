/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file mail-notification-ui.js
 * @description Native desktop Windows notifications, in-app Tabler toast banners, and permission prompt dialogs.
 * @module Shared/MailNotificationUi
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils.escapeHtml(s);
    const STORAGE_LAST_NOTIFIED = "last_notified_hash";
    const STORAGE_PROMPT_SESSION = "perm_prompted_session";
    const STORAGE_PROMPT_DISMISSED = "perm_dismissed";

    function scopedNotifKey(baseKey) {
        const tier = document.body?.dataset?.appTier || document.documentElement?.dataset?.tier || "app";
        const uid = document.body?.dataset?.userId || "0";
        return `ammonly_mail_${tier}:${uid}:${baseKey}`;
    }

    /**
     * Formats digest body for notifications.
     *
     * @param {Array<{subject: string, from_name: string}>} messages
     * @param {number} totalCount
     * @returns {string}
     */
    function formatDigestBody(messages, totalCount) {
        if (messages.length === 1) {
            const first = messages[0];
            return __t("From") + ": " + first.from_name + "\n" + __t("Subject") + ": " + first.subject;
        }

        const maxDisplay = 5;
        const displayed = messages.slice(0, maxDisplay);
        const lines = displayed.map((m) => "• " + m.subject);

        const remaining = totalCount - displayed.length;
        if (remaining > 0) {
            lines.push("(+" + remaining + (" " + __t("more messages)")));
        }

        return lines.join("\n");
    }

    /**
     * Displays native OS Windows desktop notification via Web Notifications API.
     *
     * @param {Array<{subject: string, from_name: string}>} messages
     * @param {number} totalCount
     */
    function showWindowsDesktopNotification(messages, totalCount) {
        if (!("Notification" in globalThis) || Notification.permission !== "granted") {
            return;
        }

        const title = totalCount === 1
            ? __t("New email message")
            : __t("New mail (") + totalCount + (" " + __t("messages)"));
        const body = formatDigestBody(messages, totalCount);

        try {
            const notification = new Notification(title, {
                body: body,
                icon: "/favicon.ico",
                badge: "/favicon.ico",
                tag: "ammonly-mail-digest",
                renotify: true,
            });

            notification.onclick = function () {
                globalThis.focus();
                const mailHref = globalThis.AmmonlyUtils?.prefixPath?.("/mail") || "/mail";
                globalThis.AmmonlySafeRedirector?.safeRedirect(mailHref, mailHref);
                this.close();
            };
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function resolveTopLevelToastContainer() {
        const container = document.getElementById("global-toast-container");
        if (!container) {
            return null;
        }
        container.style.zIndex = "1090";
        if (document.body && container.parentElement && container.parentElement !== document.body) {
            document.body.appendChild(container);
        }
        return container;
    }

    /**
     * Displays in-app styled Tabler toast for new mail arrival.
     *
     * @param {Array<{subject: string, from_name: string}>} messages
     * @param {number} totalCount
     */
    function showInAppMailToast(messages, totalCount) {
        const container = resolveTopLevelToastContainer();
        if (!container) {
            return;
        }

        const safeTitle = escapeHtml(
            totalCount === 1 ? __t("New email message") : __t("New mail (") + totalCount + ")"
        );

        const previewListHtml = messages.slice(0, 4).map((m) => {
            return '<li class="text-truncate mb-1">• ' + escapeHtml(m.subject || "") + "</li>";
        }).join("");

        const toastEl = document.createElement("div");
        toastEl.className = "toast border-0 shadow-lg mb-2";
        toastEl.setAttribute("role", "alert");
        toastEl.setAttribute("aria-live", "assertive");
        toastEl.setAttribute("aria-atomic", "true");

        globalThis.AmmonlyDom.setSanitizedHtml(toastEl, `
            <div class="toast-header bg-primary text-white py-2">
                <i class="bi bi-envelope-fill me-2 fs-5" aria-hidden="true"></i>
                <strong class="me-auto">${safeTitle}</strong>
                <small class="text-white-50">${escapeHtml(__t("Just now"))}</small>
                <button type="button" class="btn-close btn-close-white"
                        data-bs-dismiss="toast" aria-label="${escapeHtml(__t("Close"))}"></button>
            </div>
            <div class="toast-body p-3">
                <ul class="list-unstyled mb-2 small text-body">${previewListHtml}</ul>
                <div class="d-flex justify-content-end pt-1">
                    <a href="${escapeHtml(globalThis.AmmonlyUtils?.prefixPath?.("/mail") || "/mail")}"
                       class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1">
                        <i class="bi bi-inbox" aria-hidden="true"></i>
                        <span>${escapeHtml(__t("Open webmail"))}</span>
                    </a>
                </div>
            </div>
        `);

        container.appendChild(toastEl);
        if (globalThis.bootstrap?.Toast) {
            const toast = new globalThis.bootstrap.Toast(toastEl, { delay: 8000, autohide: true });
            toast.show();
            toastEl.addEventListener("hidden.bs.toast", () => toastEl.remove());
        } else {
            toastEl.classList.add("show");
            setTimeout(() => toastEl.remove(), 8000);
        }
    }

    /**
     * Handles new mail arrival notification triggers.
     *
     * @param {Object} data
     * @param {boolean} isSilent
     * @param {Function} [refreshWebmailCallback]
     */
    function notifyNewMailMessages(data, isSilent, refreshWebmailCallback) {
        if (isSilent || !data.has_new || !Array.isArray(data.messages) || data.messages.length === 0) {
            return;
        }
        const uids = data.messages.map((m) => String(Number.parseInt(String(m.uid || 0), 10) || 0)).sort().join("-");
        const key = scopedNotifKey(STORAGE_LAST_NOTIFIED);
        const lastNotified = sessionStorage.getItem(key);
        if (lastNotified === uids) {
            return;
        }
        sessionStorage.setItem(key, uids);
        showWindowsDesktopNotification(data.messages, data.new_count);
        showInAppMailToast(data.messages, data.new_count);
        if (typeof refreshWebmailCallback === "function") {
            refreshWebmailCallback();
        }
    }

    function canPromptDesktopNotifications() {
        return "Notification" in globalThis
            && Notification.permission === "default"
            && sessionStorage.getItem(scopedNotifKey(STORAGE_PROMPT_SESSION)) !== "1"
            && localStorage.getItem(scopedNotifKey(STORAGE_PROMPT_DISMISSED)) !== "1";
    }

    function bindPermissionPromptButtons(promptToast) {
        promptToast.querySelector("#btn-mail-perm-allow")?.addEventListener("click", async () => {
            promptToast.remove();
            try {
                const result = await Notification.requestPermission();
                if (result === "granted" && globalThis.showToast) {
                    globalThis.showToast("success", __t("Windows desktop notifications have been enabled."));
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        });
        promptToast.querySelector("#btn-mail-perm-later")?.addEventListener("click", () => {
            promptToast.remove();
        });
    }

    /**
     * Prompts the user once to enable native Windows desktop notifications.
     */
    function promptWindowsNotificationPermission() {
        if (!canPromptDesktopNotifications()) {
            return;
        }
        sessionStorage.setItem(scopedNotifKey(STORAGE_PROMPT_SESSION), "1");

        const container = resolveTopLevelToastContainer();
        if (!container) {
            return;
        }

        const promptToast = document.createElement("div");
        promptToast.className = "toast border-0 shadow-lg mb-2";
        promptToast.id = "toast-mail-permission-prompt";
        promptToast.setAttribute("role", "dialog");
        promptToast.setAttribute("aria-label", __t("Notification permission"));

        globalThis.AmmonlyDom.setSanitizedHtml(promptToast, `
            <div class="toast-body p-3">
                <div class="d-flex align-items-start gap-2 mb-2">
                    <i class="bi bi-bell-fill text-primary fs-3 flex-shrink-0" aria-hidden="true"></i>
                    <div>
                        <div class="fw-bold">${escapeHtml(__t("New mail notifications"))}</div>
                        <div class="text-muted small">
                            ${escapeHtml(__t("Do you want to allow Windows desktop notifications"))}
                            ${escapeHtml(__t("to be notified immediately when new mail arrives?"))}
                        </div>
                    </div>
                </div>
                <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                    <button type="button" class="btn btn-sm btn-ghost-secondary" id="btn-mail-perm-later">
                        ${escapeHtml(__t("Later"))}
                    </button>
                    <button type="button" class="btn btn-sm btn-primary" id="btn-mail-perm-allow">
                        <i class="bi bi-check-lg me-1" aria-hidden="true"></i>
                        ${escapeHtml(__t("Enable notifications"))}
                    </button>
                </div>
            </div>
        `);

        container.appendChild(promptToast);
        bindPermissionPromptButtons(promptToast);

        if (globalThis.bootstrap?.Toast) {
            new globalThis.bootstrap.Toast(promptToast, { autohide: false }).show();
        } else {
            promptToast.classList.add("show");
        }
    }

    globalThis.AmmonlyMailNotificationUI = {
        notifyNewMailMessages,
        promptWindowsNotificationPermission,
    };
})();
