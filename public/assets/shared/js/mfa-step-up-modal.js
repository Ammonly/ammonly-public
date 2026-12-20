/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/mfa-step-up-modal.js
 * @description Accessible WCAG 2.2 AA interceptor for declarative Profile MFA Step-Up (`MFA_STEP_UP_REQUIRED`),
 *   unenrolled MFA blocks (`MFA_ENROLLMENT_REQUIRED`), and `SUDO_REQUIRED` responses across `fetch` and HTMX.
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const VERIFY_PATH = "/api/v1/security/sudo/verify";
    let pendingStepUpPromise = null;

    function isSameOriginUrl(urlStr) {
        if (!urlStr || typeof urlStr !== "string") return true;
        const origin = globalThis.location?.origin;
        if (!origin || origin === "null") return urlStr.startsWith("/") && !urlStr.startsWith("//");
        try {
            return new URL(urlStr, origin).origin === origin;
        } catch {
            return false;
        }
    }

    function propagateRotatedCsrfToken(token) {
        if (!token || typeof token !== "string" || token.includes("/")) return;
        const meta = document.querySelector?.('meta[name="csrf-token"]');
        if (meta && typeof meta.setAttribute === "function") meta.setAttribute("content", token);
        if (typeof globalThis.AmmonlyCsrf?.updateToken === "function") {
            globalThis.AmmonlyCsrf.updateToken(token);
        }
    }

    function trapDialogFocus(container, ev) {
        if (ev.key !== "Tab") return;
        const focusables = Array.from(container.querySelectorAll(
            'button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])'
        ));
        if (!focusables.length) return;
        const first = focusables[0];
        const last = focusables.at(-1);
        if (ev.shiftKey && document.activeElement === first) {
            ev.preventDefault();
            last.focus();
        } else if (!ev.shiftKey && document.activeElement === last) {
            ev.preventDefault();
            first.focus();
        }
    }

    function resolveVerifyUrl() {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(VERIFY_PATH);
        }
        let base = String(document.body?.dataset?.basePath || "");
        while (base.endsWith("/")) base = base.slice(0, -1);
        return `${base}${VERIFY_PATH}`;
    }

    function readCsrfToken() {
        return globalThis.AmmonlyApiClient?.getCsrfToken?.()
            || globalThis.AmmonlyUtils?.getCsrfToken?.()
            || document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
            || "";
    }

    function normalizeMfaCode(raw) {
        if (typeof raw !== "string") return "";
        return raw.replace(/[\s\u00A0-]+/g, "").trim();
    }

    function el(tag, props = {}, children = []) {
        const node = document.createElement(tag);
        Object.entries(props).forEach(([k, v]) => {
            if (k === "className") node.className = v;
            else if (k === "textContent") node.textContent = v;
            else node.setAttribute(k, String(v));
        });
        children.forEach((c) => { if (c) node.appendChild(c); });
        return node;
    }

    function detectStepUpDecision(status, payload) {
        if (status !== 403 || !payload || typeof payload !== "object") return null;
        const rawErr = payload.error;
        const errCode = (rawErr && typeof rawErr === "object")
            ? String(rawErr.code || "") : String(rawErr || payload.code || "");
        const errMsg = (rawErr && typeof rawErr === "object" && typeof rawErr.message === "string")
            ? rawErr.message : String(payload.message || "");
        if (payload.require_mfa_enrollment === true || payload.requireMfaEnrollment === true
            || errCode === "MFA_ENROLLMENT_REQUIRED") {
            return { mode: "enrollment", message: errMsg };
        }
        if (payload.require_mfa_step_up === true || payload.requireMfaStepUp === true
            || errCode === "MFA_STEP_UP_REQUIRED") {
            return { mode: "mfa", message: errMsg };
        }
        if (payload.require_sudo === true || payload.requireSudo === true
            || errCode === "SUDO_REQUIRED" || errCode === "STEP_UP_SUDO_REQUIRED") {
            return { mode: "sudo", message: errMsg };
        }
        return null;
    }

    function detectHtmxTriggerMode(hxTriggerHeader) {
        const raw = String(hxTriggerHeader || "").trim();
        if (!raw) return null;
        if (raw.startsWith("{")) {
            try {
                const p = JSON.parse(raw);
                if (p?.requireMfaEnrollment) return "enrollment";
                if (p?.requireMfaStepUp) return "mfa";
                if (p?.requireSudo) return "sudo";
            } catch (err) { globalThis.AmmonlyDebug?.(err); }
        }
        const toks = raw.split(",").map((t) => t.trim());
        if (toks.includes("requireMfaEnrollment")) return "enrollment";
        if (toks.includes("requireMfaStepUp")) return "mfa";
        return toks.includes("requireSudo") ? "sudo" : null;
    }

    function showEnrollmentRequiredDialog(customMessage) {
        if (!globalThis.document?.body) return Promise.resolve(false);
        const existing = document.getElementById("ammonly-mfa-stepup-backdrop");
        if (existing) existing.remove();
        const prevFocus = document.activeElement;

        return new Promise((resolve) => {
            const closeBtn = el("button", {
                type: "button", className: "btn btn-primary btn-sm px-3", textContent: __t("Close"),
            });
            const fallbackMsg = "This operation requires active Multi-Factor Authentication (MFA). "
                + "Enable MFA in your account settings first.";
            const msgText = customMessage || __t(fallbackMsg);
            const backdropCls = "position-fixed top-0 start-0 w-100 h-100 "
                + "d-flex align-items-center justify-content-center p-3";
            const card = el("div", {
                className: "card shadow-lg border-danger-subtle", style: "max-width:440px;width:100%;",
            }, [
                el("div", { className: "card-header bg-danger-lt text-danger fw-bold py-2.5 px-3" }, [
                    el("i", { className: "bi bi-shield-exclamation me-2", "aria-hidden": "true" }),
                    el("span", { textContent: __t("MFA Enrollment Required") }),
                ]),
                el("div", { className: "card-body p-3" }, [
                    el("p", { className: "mb-3 text-body small", textContent: msgText }),
                    el("div", { className: "d-flex justify-content-end gap-2" }, [closeBtn]),
                ]),
            ]);
            const backdrop = el("div", {
                id: "ammonly-mfa-stepup-backdrop", role: "dialog", tabindex: "-1",
                "aria-modal": "true", "aria-label": __t("MFA Enrollment Required"),
                className: backdropCls, style: "z-index:2090;background:rgba(15,23,42,0.55);",
            }, [card]);

            const keyTarget = globalThis.AmmonlyKeyboardManager ? backdrop : document;
            const finish = () => {
                globalThis.AmmonlyKeyboardManager?.unregisterScoped?.("mfa_stepup_dialog");
                keyTarget.removeEventListener?.("keydown", onKey);
                backdrop.remove();
                if (prevFocus && typeof prevFocus.focus === "function") prevFocus.focus();
                resolve(false);
            };
            const onKey = (ev) => {
                if (ev.key === "Escape") { finish(); return true; }
                trapDialogFocus(backdrop, ev);
                return false;
            };
            closeBtn.addEventListener("click", finish);
            globalThis.AmmonlyKeyboardManager?.registerScoped?.("mfa_stepup_dialog", onKey);
            keyTarget.addEventListener?.("keydown", onKey);
            document.body.appendChild(backdrop);
            closeBtn.focus();
        });
    }

    function promptStepUpVerification(mode, customMessage, rawFetch) {
        if (!globalThis.document?.body) return Promise.resolve(false);
        if (pendingStepUpPromise) return pendingStepUpPromise;
        const prevFocus = document.activeElement;
        const mfaOnly = mode === "mfa";

        pendingStepUpPromise = new Promise((resolve) => {
            const codeInput = el("input", {
                type: "text", inputmode: "numeric", autocomplete: "one-time-code", maxlength: "12",
                className: "form-control font-monospace text-center", placeholder: "000000",
                "aria-label": __t("MFA verification code"),
            });
            const pwdInput = mfaOnly ? null : el("input", {
                type: "password", autocomplete: "current-password", className: "form-control mt-2",
                placeholder: __t("Or confirm current password"), "aria-label": __t("Current password"),
            });
            const errBox = el("div", { className: "text-danger small mt-2 d-none", role: "alert" });
            const cancelBtn = el("button", {
                type: "button", className: "btn btn-outline-secondary btn-sm", textContent: __t("Cancel"),
            });
            const submitBtn = el("button", {
                type: "submit", className: "btn btn-primary btn-sm px-3", textContent: __t("Verify MFA"),
            });
            const desc = customMessage
                || __t("Enter your 6-digit MFA code to authorize this operation (valid for 5 minutes).");
            const form = el("form", { className: "card-body p-3 m-0" }, [
                el("p", { className: "text-secondary small mb-2", textContent: desc }),
                codeInput, pwdInput, errBox,
                el("div", { className: "d-flex justify-content-end gap-2 mt-3" }, [cancelBtn, submitBtn]),
            ]);
            const card = el("div", {
                className: "card shadow-lg border-primary-subtle", style: "max-width:420px;width:100%;",
            }, [
                el("div", { className: "card-header bg-primary-lt text-primary fw-bold py-2.5 px-3" }, [
                    el("i", { className: "bi bi-shield-lock-fill me-2", "aria-hidden": "true" }),
                    el("span", { textContent: __t("MFA Confirmation Required") }),
                ]),
                form,
            ]);
            const backdropCls = "position-fixed top-0 start-0 w-100 h-100 "
                + "d-flex align-items-center justify-content-center p-3";
            const backdrop = el("div", {
                id: "ammonly-mfa-stepup-backdrop", role: "dialog", tabindex: "-1",
                "aria-modal": "true", "aria-label": __t("MFA Confirmation Required"),
                className: backdropCls, style: "z-index:2090;background:rgba(15,23,42,0.55);",
            }, [card]);

            const keyTarget = globalThis.AmmonlyKeyboardManager ? backdrop : document;
            const cleanup = (ok) => {
                globalThis.AmmonlyKeyboardManager?.unregisterScoped?.("mfa_stepup_dialog");
                keyTarget.removeEventListener?.("keydown", onKey);
                backdrop.remove();
                pendingStepUpPromise = null;
                if (prevFocus && typeof prevFocus.focus === "function") prevFocus.focus();
                resolve(ok);
            };
            const onKey = (ev) => {
                if (ev.key === "Escape") { cleanup(false); return true; }
                trapDialogFocus(backdrop, ev);
                return false;
            };
            cancelBtn.addEventListener("click", () => cleanup(false));
            globalThis.AmmonlyKeyboardManager?.registerScoped?.("mfa_stepup_dialog", onKey);
            keyTarget.addEventListener?.("keydown", onKey);
            codeInput.addEventListener("input", () => {
                const cleaned = normalizeMfaCode(codeInput.value);
                if (cleaned !== codeInput.value) {
                    codeInput.value = cleaned;
                }
            });

            form.addEventListener("submit", async (ev) => {
                ev.preventDefault();
                const code = normalizeMfaCode(codeInput.value);
                codeInput.value = code;
                const pwd = pwdInput ? pwdInput.value : "";
                if (!code && !pwd) {
                    errBox.textContent = __t("Enter a valid MFA verification code.");
                    errBox.classList.remove("d-none");
                    return;
                }
                submitBtn.disabled = true;
                errBox.classList.add("d-none");
                try {
                    const body = code ? { mfa_code: code } : { password: pwd };
                    const res = await rawFetch(resolveVerifyUrl(), {
                        method: "POST", credentials: "same-origin",
                        headers: {
                            "Content-Type": "application/json", Accept: "application/json",
                            "X-CSRF-Token": readCsrfToken(), "X-Requested-With": "XMLHttpRequest",
                        },
                        body: JSON.stringify(body),
                    });
                    const json = await res.json().catch(() => ({}));
                    const rotatedCsrf = res.headers?.get?.("X-CSRF-Token");
                    if (rotatedCsrf) {
                        propagateRotatedCsrfToken(rotatedCsrf);
                    }
                    if (res.ok && (json.elevated || json.success)) {
                        cleanup(true);
                        return;
                    }
                    errBox.textContent = json.error?.message || json.message || __t("Invalid MFA verification code.");
                    errBox.classList.remove("d-none");
                } catch {
                    errBox.textContent = __t("Verification request failed.");
                    errBox.classList.remove("d-none");
                } finally {
                    submitBtn.disabled = false;
                }
            });

            document.body.appendChild(backdrop);
            codeInput.focus();
        });
        return pendingStepUpPromise;
    }

    function buildRetryInit(init) {
        const retryInit = { ...init, _mfaStepUpRetried: true };
        const latestCsrf = readCsrfToken();
        if (latestCsrf) {
            if (typeof Headers !== "undefined" && retryInit.headers instanceof Headers) {
                const clonedHeaders = new Headers(retryInit.headers);
                clonedHeaders.set("X-CSRF-Token", latestCsrf);
                retryInit.headers = clonedHeaders;
            } else {
                retryInit.headers = { ...retryInit.headers, "X-CSRF-Token": latestCsrf };
            }
        }
        return retryInit;
    }

    function installFetchInterceptor() {
        if (typeof globalThis.fetch !== "function" || globalThis.fetch._ammonlyMfaStepUpWrapped) return;
        const rawFetch = globalThis.fetch.bind(globalThis);
        const wrapped = async function (input, init) {
            const urlStr = typeof input === "string" ? input : (input?.url || "");
            const retryInput = (typeof Request !== "undefined" && input instanceof Request)
                ? input.clone()
                : input;
            const res = await rawFetch(input, init);
            if (
                res.status !== 403
                || !isSameOriginUrl(urlStr)
                || urlStr.includes(VERIFY_PATH)
                || init?._mfaStepUpRetried
            ) {
                return res;
            }
            const ct = res.headers?.get?.("content-type") || "";
            if (!ct.includes("application/json")) return res;
            const cloneJson = await res.clone().json().catch(() => null);
            const decision = detectStepUpDecision(res.status, cloneJson);
            if (!decision) return res;
            if (decision.mode === "enrollment") {
                await showEnrollmentRequiredDialog(decision.message);
                return res;
            }
            const verified = await promptStepUpVerification(decision.mode, decision.message, rawFetch);
            if (!verified) return res;
            return rawFetch(retryInput, buildRetryInit(init));
        };
        wrapped._ammonlyMfaStepUpWrapped = true;
        globalThis.fetch = wrapped;
    }

    function handleStepUpFromHtmx(status, hxTriggerHeader, responseText) {
        if (status !== 403 || !globalThis.document?.body) return false;
        const triggerMode = detectHtmxTriggerMode(hxTriggerHeader);
        let decision = null;
        const trimmed = String(responseText || "").trim();
        if (trimmed.startsWith("{")) {
            try { decision = detectStepUpDecision(403, JSON.parse(trimmed)); } catch { decision = null; }
        }
        const mode = triggerMode || decision?.mode || null;
        if (!mode) return false;
        if (!triggerMode) {
            const msg = decision?.message || "";
            if (mode === "enrollment") showEnrollmentRequiredDialog(msg);
            else if (typeof globalThis.fetch === "function") {
                promptStepUpVerification(mode, msg, globalThis.fetch.bind(globalThis));
            }
        }
        return true;
    }

    function installHtmxListeners() {
        if (!globalThis.document?.addEventListener) return;
        document.addEventListener("requireMfaEnrollment", () => { showEnrollmentRequiredDialog(""); });
        document.addEventListener("requireMfaStepUp", async () => {
            const raw = globalThis.fetch?.bind?.(globalThis);
            if (!raw) return;
            const ok = await promptStepUpVerification("mfa", "", raw);
            if (ok && typeof CustomEvent === "function") {
                document.dispatchEvent(new CustomEvent("ammonly:mfaStepUpVerified"));
            }
        });
        document.addEventListener("requireSudo", async () => {
            const raw = globalThis.fetch?.bind?.(globalThis);
            if (!raw) return;
            const ok = await promptStepUpVerification("sudo", "", raw);
            if (ok && typeof CustomEvent === "function") {
                document.dispatchEvent(new CustomEvent("ammonly:sudoVerified"));
            }
        });
    }

    installFetchInterceptor();
    installHtmxListeners();
    globalThis.AmmonlyMfaStepUpModal = {
        detectStepUpDecision, detectHtmxTriggerMode, handleStepUpFromHtmx,
        normalizeMfaCode, showEnrollmentRequiredDialog, promptStepUpVerification, installFetchInterceptor,
    };
})();
