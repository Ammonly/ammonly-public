/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/session-idle-monitor.js
 * @description Centralized session inactivity monitor, DOM-activity keepalive extender, and WCAG 2.2.1
 *              accessible countdown warning dialog (`GET /api/v1/auth/session-status` +
 *              `POST /api/v1/auth/session-keepalive`, OWASP ASVS 5.0 V7.3.1).
 */
(() => {
    "use strict";

    const MODAL_ID = "ammonly-session-idle-warning-modal";
    const COUNTDOWN_TEXT_ID = "ammonly-session-idle-countdown";
    const EXTEND_BTN_ID = "btn-session-extend-keepalive";
    const LOGOUT_BTN_ID = "btn-session-logout-now";
    const INITIAL_PROBE_DELAY_MS = 30_000;
    const ACTIVITY_THROTTLE_MS = 5_000;
    const MIN_POLL_MS = 15_000;
    const MAX_POLL_MS = 60_000;

    let probeTimer = null;
    let countdownTimer = null;
    let halted = false;
    let isBound = false;
    let keepaliveInFlight = false;
    let lastDomActivityAt = 0;
    let warningSecondsLeft = 0;
    let previousFocusEl = null;

    function tr(key, fallback, params = null) {
        const utilT = globalThis.AmmonlyUtils?.t;
        if (typeof utilT === "function") {
            return utilT(key, fallback, params);
        }
        let msg = fallback;
        if (params && typeof params === "object") {
            for (const [k, v] of Object.entries(params)) {
                msg = msg.replaceAll(`{${k}}`, String(v ?? ""));
            }
        }
        return msg;
    }

    function isAuthenticatedShell() {
        const rawUid = String(document.body?.dataset?.userId || "").trim();
        return /^[1-9]\d*$/.test(rawUid);
    }

    function resolveSafeLoginUrl() {
        const prefixed = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
        if (typeof globalThis.AmmonlySafeRedirector?.sanitizeUrl === "function") {
            return globalThis.AmmonlySafeRedirector.sanitizeUrl(prefixed, "/login");
        }
        return prefixed;
    }

    function clearTimers() {
        if (probeTimer !== null) {
            clearTimeout(probeTimer);
            probeTimer = null;
        }
        if (countdownTimer !== null) {
            clearInterval(countdownTimer);
            countdownTimer = null;
        }
    }

    function dismissWarningModal() {
        if (countdownTimer !== null) {
            clearInterval(countdownTimer);
            countdownTimer = null;
        }
        globalThis.AmmonlyKeyboardManager?.unregisterScoped?.("ammonly_session_idle_warning");
        const existing = document.getElementById?.(MODAL_ID);
        if (existing) {
            existing.remove?.();
        }
        if (previousFocusEl && typeof previousFocusEl.focus === "function") {
            previousFocusEl.focus();
        }
        previousFocusEl = null;
    }

    function handleExpiredSession() {
        if (halted) return;
        halted = true;
        clearTimers();
        dismissWarningModal();
        globalThis.AmmonlyUtils?.markSessionExpired?.();
        const msg = tr("auth.session_expired", "Your session has expired. Please log in again.");
        globalThis.AmmonlyUtils?.showToast?.("warning", msg);
        const loginUrl = resolveSafeLoginUrl();
        const fallbackLogin = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
        setTimeout(() => {
            globalThis.AmmonlySafeRedirector?.safeRedirect?.(loginUrl, fallbackLogin);
        }, 400);
    }

    function recordUserActivity() {
        if (halted) return;
        const now = Date.now();
        if (now - lastDomActivityAt < ACTIVITY_THROTTLE_MS) {
            return;
        }
        lastDomActivityAt = now;
    }

    function scheduleNextProbe(delayMs) {
        if (halted) return;
        if (probeTimer !== null) {
            clearTimeout(probeTimer);
        }
        const safeDelay = Math.max(5_000, Math.min(MAX_POLL_MS, Number(delayMs) || INITIAL_PROBE_DELAY_MS));
        probeTimer = setTimeout(() => {
            checkStatus();
        }, safeDelay);
    }

    function updateCountdownCopy(seconds) {
        const node = document.getElementById?.(COUNTDOWN_TEXT_ID);
        if (!node) return;
        node.textContent = tr(
            "auth.session_expiring_body",
            "Your session will expire in {seconds}s due to inactivity.",
            { seconds: Math.max(0, Math.ceil(seconds)) }
        );
    }

    function triggerImmediateLogout() {
        dismissWarningModal();
        const logoutForm = document.querySelector?.('form[action$="/logout"]');
        if (logoutForm && typeof logoutForm.submit === "function") {
            logoutForm.submit();
            return;
        }
        const loginUrl = resolveSafeLoginUrl();
        const fallbackLogin = globalThis.AmmonlyUtils?.prefixPath?.("/login") || "/login";
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(loginUrl, fallbackLogin);
    }

    function buildWarningDialogDom(seconds) {
        const makeEl = globalThis.AmmonlyDom.el;
        const extendBtn = makeEl("button", {
            type: "button",
            id: EXTEND_BTN_ID,
            className: "btn btn-primary btn-sm px-3",
            textContent: tr("auth.session_stay_signed_in", "Stay signed in"),
        });
        const logoutBtn = makeEl("button", {
            type: "button",
            id: LOGOUT_BTN_ID,
            className: "btn btn-outline-secondary btn-sm",
            textContent: tr("auth.sign_out", "Sign out"),
        });
        const bodyText = makeEl("p", {
            id: COUNTDOWN_TEXT_ID,
            className: "mb-3 text-body small",
            "aria-live": "assertive",
            textContent: tr(
                "auth.session_expiring_body",
                "Your session will expire in {seconds}s due to inactivity.",
                { seconds: Math.max(1, Math.ceil(seconds)) }
            ),
        });
        const titleText = tr("auth.session_expiring_title", "Session expiring soon");
        const card = makeEl("div", {
            className: "card shadow-lg border-warning-subtle",
            style: "max-width:440px;width:100%;",
        }, [
            makeEl("div", {
                className: "card-header bg-warning-subtle text-warning-emphasis fw-semibold py-2 px-3",
            }, [
                makeEl("i", { className: "bi bi-clock-history me-2", "aria-hidden": "true" }),
                makeEl("span", { id: "ammonly-session-idle-title", textContent: titleText }),
            ]),
            makeEl("div", { className: "card-body p-3" }, [
                bodyText,
                makeEl("div", { className: "d-flex justify-content-end gap-2" }, [logoutBtn, extendBtn]),
            ]),
        ]);
        const overlay = makeEl("div", {
            id: MODAL_ID,
            role: "alertdialog",
            tabindex: "-1",
            "aria-modal": "true",
            "aria-labelledby": "ammonly-session-idle-title",
            className: "position-fixed top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center p-3",
            style: "z-index:2090;background:rgba(15,23,42,0.55);",
        }, [card]);
        extendBtn.addEventListener("click", () => { extendSession(); });
        logoutBtn.addEventListener("click", () => { triggerImmediateLogout(); });
        return { overlay, extendBtn };
    }

    function showWarningModal(remainingSeconds) {
        warningSecondsLeft = Math.max(1, Math.ceil(remainingSeconds));
        const existing = document.getElementById?.(MODAL_ID);
        if (existing) {
            updateCountdownCopy(warningSecondsLeft);
            return;
        }
        if (!document.body || !globalThis.AmmonlyDom?.el) return;
        previousFocusEl = document.activeElement || null;
        const { overlay, extendBtn } = buildWarningDialogDom(warningSecondsLeft);
        document.body.appendChild(overlay);
        extendBtn.focus?.();

        if (countdownTimer !== null) clearInterval(countdownTimer);
        countdownTimer = setInterval(() => {
            warningSecondsLeft -= 1;
            if (warningSecondsLeft <= 0) {
                clearInterval(countdownTimer);
                countdownTimer = null;
                checkStatus();
                return;
            }
            updateCountdownCopy(warningSecondsLeft);
        }, 1_000);
    }

    async function extendSession() {
        if (halted || keepaliveInFlight) return false;
        keepaliveInFlight = true;
        const btn = document.getElementById?.(EXTEND_BTN_ID);
        if (btn && globalThis.AmmonlyDom?.setButtonBusy) {
            globalThis.AmmonlyDom.setButtonBusy(btn, tr("auth.session_extending", "Extending session..."));
        }
        try {
            const res = await globalThis.AmmonlyApiClient.post("/api/v1/auth/session-keepalive", {});
            lastDomActivityAt = 0;
            dismissWarningModal();
            const nextIdle = Number(res?.data?.idle_timeout_seconds) || 1800;
            const nextLead = Number(res?.data?.warning_lead_seconds) || 60;
            scheduleNextProbe(Math.max(MIN_POLL_MS, (nextIdle - nextLead) * 500));
            return true;
        } catch (err) {
            if (err?.status === 401) {
                handleExpiredSession();
            }
            return false;
        } finally {
            keepaliveInFlight = false;
        }
    }

    function hasRecentUnpushedDomActivity(idleSeconds) {
        if (lastDomActivityAt <= 0) {
            return false;
        }
        const activeWindowMs = Math.max(120_000, Math.min(900_000, idleSeconds * 500));
        return Date.now() - lastDomActivityAt <= activeWindowMs;
    }

    async function handleActiveStatusPayload(data) {
        const idleSec = Math.max(60, Number(data?.idle_timeout_seconds) || 1800);
        const leadSec = Math.max(15, Number(data?.warning_lead_seconds) || 60);
        const remainingSec = Number(data?.remaining_seconds ?? idleSec);
        if (remainingSec <= 0) {
            handleExpiredSession();
            return;
        }
        const preWarnThreshold = Math.max(leadSec * 2, Math.floor(idleSec / 2));
        if (remainingSec <= preWarnThreshold && hasRecentUnpushedDomActivity(idleSec)) {
            await extendSession();
            return;
        }
        if (remainingSec <= leadSec) {
            showWarningModal(remainingSec);
            scheduleNextProbe(Math.min(MIN_POLL_MS, remainingSec * 1000));
            return;
        }
        dismissWarningModal();
        const msUntilWarning = Math.max(MIN_POLL_MS, (remainingSec - leadSec) * 1000);
        scheduleNextProbe(Math.min(MAX_POLL_MS, msUntilWarning));
    }

    async function checkStatus() {
        if (halted || globalThis.AmmonlyUtils?.isSessionExpired?.()) {
            stop();
            return;
        }
        if (!isAuthenticatedShell() || document.visibilityState === "hidden") {
            scheduleNextProbe(MAX_POLL_MS);
            return;
        }
        try {
            const response = await globalThis.AmmonlyApiClient.raw("/api/v1/auth/session-status", {
                method: "GET",
                headers: {
                    Accept: "application/json",
                    "X-Ammonly-Session-Touch": "passive",
                },
                cache: "no-store",
            });
            if (response?.status === 401) {
                handleExpiredSession();
                return;
            }
            if (!response?.ok) {
                scheduleNextProbe(MAX_POLL_MS);
                return;
            }
            const payload = await response.json();
            await handleActiveStatusPayload(payload?.data || {});
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            scheduleNextProbe(MAX_POLL_MS);
        }
    }

    function stop() {
        halted = true;
        clearTimers();
        dismissWarningModal();
    }

    function init() {
        if (isBound || !isAuthenticatedShell()) {
            return;
        }
        isBound = true;
        halted = false;

        ["keydown", "pointerdown", "mousedown", "input", "touchstart"].forEach((evtName) => {
            document.addEventListener?.(evtName, recordUserActivity, { passive: true });
        });
        document.addEventListener?.("visibilitychange", () => {
            if (!halted && document.visibilityState === "visible") {
                checkStatus();
            }
        });
        globalThis.addEventListener?.("ammonly:session-expired", stop);
        scheduleNextProbe(INITIAL_PROBE_DELAY_MS);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }

    globalThis.AmmonlySessionIdleMonitor = {
        init,
        stop,
        checkStatus,
        extendSession,
        recordUserActivity,
        _setLastActivityForTest(ts) {
            lastDomActivityAt = Number(ts) || 0;
        },
    };
})();
