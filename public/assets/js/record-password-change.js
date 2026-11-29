/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/record-password-change.js
 * @description Handles administrative password changes compliant with OWASP ASVS 5 and NIST SP 800-63B.
 */
(() => {
    "use strict";

    const I18N = {
        allFieldsRequired: "All password fields are required.",
        passwordMinLength: "Password must be at least 12 characters (OWASP ASVS 5 / NIST standard).",
        passwordsMismatch: "Passwords do not match.",
        saving: "Saving...",
        loading: "Loading",
        setPassword: "Set Password",
        changePassword: "Change Password",
        applyPassword: "Apply Password",
        newUser: "New Record",
        passwordSetInMemory: "Password set and will be saved with the form.",
        passwordSuccess: "Password was successfully updated.",
        passwordError: "Failed to update password.",
        connectionError: "Server connection error. Please try again.",
        strengthNone: "Strength: None",
        strengthWeak: "Strength: Weak",
        strengthFair: "Strength: Fair",
        strengthGood: "Strength: Good",
        strengthStrong: "Strength: Very Strong",
        hibpDefault: "Verification via Have I Been Pwned database (k-Anonymity)",
    };

    function t(key) {
        const msg = I18N[key] || key;
        return (globalThis.AmmonlyUtils?.t || globalThis.t)?.(msg) ?? msg;
    }

    function resolveEngineApiUrl(subPath) {
        const base = globalThis.AmmonlyUtils?.resolveBasePath?.() || "";
        const pathname = globalThis.location?.pathname || "";
        const seg = pathname.replace(/^\/+/, "").split("/")[0]?.toLowerCase() || "";
        const isKnownSeg = Boolean(
            globalThis.AmmonlyUtils?.isValidTierSlug?.(seg)
            || ["panel", "helpdesk", "crm", "shop"].includes(seg)
        );
        const fallbackSlug = isKnownSeg ? seg : "";
        const slug = base.startsWith("/") && base.length > 1 ? base.slice(1) : fallbackSlug;
        const prefix = slug ? `/api/v1/${slug}/engine` : "/api/v1/engine";
        const qTier = new URLSearchParams(globalThis.location?.search || "").get("tier") || "";
        const query = qTier ? `?tier=${encodeURIComponent(qTier)}` : "";
        return `${prefix}/${subPath}${query}`;
    }

    function showAlert(alertEl, message, type) {
        if (!alertEl) return;
        alertEl.className = "alert alert-" + type + " mb-3";
        alertEl.textContent = message;
        alertEl.classList.remove("d-none");
    }

    function hideAlert(alertEl) {
        if (!alertEl) return;
        alertEl.classList.add("d-none");
        alertEl.textContent = "";
    }

    function setSubmitButtonLoading(submitBtn, isLoading) {
        if (!submitBtn) return;
        submitBtn.disabled = isLoading;
        submitBtn.textContent = "";
        if (isLoading) {
            const spinner = document.createElement("output");
            spinner.className = "spinner-border spinner-border-sm me-1";
            spinner.setAttribute("aria-label", t("loading"));
            submitBtn.appendChild(spinner);
            submitBtn.appendChild(document.createTextNode(" " + t("saving")));
            return;
        }
        const icon = document.createElement("i");
        icon.className = "bi bi-key-fill";
        icon.setAttribute("aria-hidden", "true");
        const span = document.createElement("span");
        span.id = "btn-submit-record-password-text";
        span.textContent = t("changePassword");
        submitBtn.appendChild(icon);
        submitBtn.appendChild(span);
    }

    function computeLengthEntropyScore(len) {
        if (len >= 20) return 50;
        if (len >= 16) return 40;
        if (len >= 12) return 25;
        return Math.max(5, len * 2);
    }

    /** Calculates entropy and password strength score compliant with NIST SP 800-63B. */
    function evaluatePasswordStrength(password) {
        if (!password || password.length === 0) {
            return { score: 0, level: "none", cls: "bg-secondary", label: t("strengthNone") };
        }
        const len = password.length;
        let score = computeLengthEntropyScore(len);
        if (/[a-z]/.test(password)) score += 10;
        if (/[A-Z]/.test(password)) score += 10;
        if (/\d/.test(password)) score += 15;
        if (/[^a-zA-Z0-9]/.test(password)) score += 15;
        if (/(.)\1{2,}/.test(password)) score -= 15;
        if (/12345|qwerty|password|admin/i.test(password)) score -= 25;

        score = Math.max(5, Math.min(100, score));
        if (score < 40 || len < 12) {
            return { score: Math.min(35, score), level: "weak", cls: "bg-danger", label: t("strengthWeak") };
        }
        if (score < 65) return { score, level: "fair", cls: "bg-warning", label: t("strengthFair") };
        if (score < 85) return { score, level: "good", cls: "bg-info", label: t("strengthGood") };
        return { score, level: "strong", cls: "bg-success", label: t("strengthStrong") };
    }

    function updateStrengthMeter(password) {
        const bar = document.getElementById("record-password-strength-bar");
        const label = document.getElementById("record-password-strength-label");
        if (!bar || !label) return;
        const metrics = evaluatePasswordStrength(password);
        bar.style.width = metrics.score + "%";
        bar.className = "progress-bar transition-width " + metrics.cls;
        bar.setAttribute("aria-valuenow", String(metrics.score));
        label.textContent = metrics.label;
    }

    function updateConfirmationMatch() {
        const newPass = document.getElementById("input-record-new-password")?.value || "";
        const confirmPass = document.getElementById("input-record-confirm-password")?.value || "";
        const container = document.getElementById("record-password-match-status");
        const okEl = document.getElementById("match-status-ok");
        const mismatchEl = document.getElementById("match-status-mismatch");
        if (!container || !okEl || !mismatchEl) return;

        if (confirmPass.length === 0) {
            container.classList.add("d-none");
            okEl.classList.add("d-none");
            mismatchEl.classList.add("d-none");
            return;
        }
        container.classList.remove("d-none");
        const isMatch = newPass === confirmPass;
        okEl.classList.toggle("d-none", !isMatch);
        mismatchEl.classList.toggle("d-none", isMatch);
    }

    function applyPasswordInMemory(form, fieldKey, newPass) {
        const hiddenInput = document.getElementById("field-" + fieldKey)
            || document.querySelector(`input[name="${fieldKey}"]`);
        if (hiddenInput) {
            hiddenInput.value = newPass;
            hiddenInput.dispatchEvent(new Event("input", { bubbles: true }));
            hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
            hiddenInput.classList.remove("is-invalid");
            const errBox = document.getElementById("error-" + fieldKey);
            if (errBox) { errBox.textContent = ""; errBox.classList.add("d-none"); }
        }
        document.getElementById("password-badge-" + fieldKey)?.classList.remove("d-none");
        const dots = document.getElementById("password-dots-" + fieldKey);
        if (dots) dots.textContent = "••••••••••••";
        if (globalThis.AmmToast && typeof globalThis.AmmToast.success === "function") {
            globalThis.AmmToast.success(t("passwordSetInMemory"));
        }
        form?.reset?.();
        updateStrengthMeter("");
        updateConfirmationMatch();
        const modalEl = document.getElementById("modal-record-password");
        if (modalEl && globalThis.bootstrap?.Modal) globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
    }

    /** Dispatches administrative password change to REST API. */
    async function submitPasswordApi(opts) {
        const { moduleName, recordId, currentPass, newPass, confirmPass, alertBox, submitBtn, form } = opts;
        setSubmitButtonLoading(submitBtn, true);
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const endpoint = resolveEngineApiUrl(
            `${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}/change-password`
        );
        try {
            const response = await fetch(endpoint, {
                method: "POST",
                headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
                body: JSON.stringify({
                    current_password: currentPass, new_password: newPass, confirm_password: confirmPass,
                }),
            });
            const data = await response.json();
            if (!response.ok) {
                showAlert(alertBox, data.error || data.message || t("passwordError"), "danger");
                if (data.compromised) {
                    const passInput = document.getElementById("input-record-new-password");
                    if (passInput) { passInput.classList.add("is-invalid"); passInput.focus?.(); }
                }
                return;
            }
            showAlert(alertBox, data.message || t("passwordSuccess"), "success");
            form?.reset?.();
            updateStrengthMeter("");
            updateConfirmationMatch();
            if (globalThis.AmmToast && typeof globalThis.AmmToast.success === "function") {
                globalThis.AmmToast.success(data.message || t("passwordSuccess"));
            }
            document.getElementById("btn-timeline-refresh")?.click?.();
            setTimeout(() => {
                const modalEl = document.getElementById("modal-record-password");
                if (modalEl && globalThis.bootstrap?.Modal) globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
            }, 1200);
        } catch (err) {
            console.error("Record password change API error:", err);
            showAlert(alertBox, t("connectionError"), "danger");
        } finally {
            setSubmitButtonLoading(submitBtn, false);
        }
    }

    async function handleRecordPasswordSubmit(form, alertBox, submitBtn) {
        const moduleName = document.getElementById("record-password-module")?.value || "";
        const recordId = document.getElementById("record-password-id")?.value || "";
        const mode = document.getElementById("record-password-mode")?.value || (recordId ? "api" : "memory");
        const fieldKey = document.getElementById("record-password-field-key")?.value || "password_hash";
        const currentPass = document.getElementById("input-record-current-password")?.value || "";
        const newPass = document.getElementById("input-record-new-password")?.value || "";
        const confirmPass = document.getElementById("input-record-confirm-password")?.value || "";

        if (!newPass || !confirmPass) { showAlert(alertBox, t("allFieldsRequired"), "danger"); return; }
        if (newPass.length < 12) { showAlert(alertBox, t("passwordMinLength"), "danger"); return; }
        if (newPass !== confirmPass) { showAlert(alertBox, t("passwordsMismatch"), "danger"); return; }
        if (mode === "memory") { applyPasswordInMemory(form, fieldKey, newPass); return; }
        await submitPasswordApi({
            moduleName, recordId, currentPass, newPass, confirmPass, alertBox, submitBtn, form,
        });
    }

    function resolveTargetUsername(trigger) {
        if (trigger.dataset.username) return trigger.dataset.username;
        const liveUser = document.getElementById("field-username")?.value?.trim()
            || document.getElementById("field-email")?.value?.trim();
        return liveUser || t("newUser");
    }

    function setElText(id, val) {
        const el = document.getElementById(id);
        if (el) el.textContent = val;
    }

    function bindStackedModalLifecycle(modalEl) {
        const openParentModals = Array.from(document.querySelectorAll(".modal.show")).filter((el) => el !== modalEl);
        if (openParentModals.length === 0) {
            modalEl.classList.remove("ammonly-modal-stacked");
            return;
        }
        modalEl.classList.add("ammonly-modal-stacked");
        if (modalEl.parentElement !== document.body && typeof document.body?.appendChild === "function") {
            document.body.appendChild(modalEl);
        }
        openParentModals.forEach((parentModal) => {
            globalThis.bootstrap?.Modal?.getInstance?.(parentModal)?._focustrap?.deactivate?.();
        });
        modalEl.addEventListener("shown.bs.modal", () => {
            const backdrops = Array.from(document.querySelectorAll(".modal-backdrop"));
            const latestBackdrop = backdrops.at(-1);
            if (latestBackdrop && backdrops.length > 1) latestBackdrop.classList.add("ammonly-backdrop-stacked");
        }, { once: true });
        modalEl.addEventListener("hidden.bs.modal", () => {
            modalEl.classList.remove("ammonly-modal-stacked");
            const topParent = openParentModals.at(-1);
            if (topParent?.classList.contains("show")) {
                document.body?.classList.add("modal-open");
                globalThis.bootstrap?.Modal?.getInstance?.(topParent)?._focustrap?.activate?.();
            }
        }, { once: true });
    }

    function setupModalValues(trigger) {
        const modalEl = document.getElementById("modal-record-password");
        if (!modalEl) return;
        const recordId = trigger.dataset.recordId || "";
        const moduleName = trigger.dataset.module || "";
        const fieldKey = trigger.dataset.fieldKey || "password_hash";
        const mode = trigger.dataset.mode || (recordId ? "api" : "memory");

        const setVal = (id, val) => { const el = document.getElementById(id); if (el) el.value = val; };
        setVal("record-password-module", moduleName);
        setVal("record-password-id", recordId);
        setVal("record-password-mode", mode);
        setVal("record-password-field-key", fieldKey);

        document.getElementById("record-current-password-group")?.classList.toggle("d-none", mode === "memory");
        setElText("record-password-target-name", resolveTargetUsername(trigger));
        setElText("modal-record-password-title", mode === "memory" ? t("setPassword") : t("changePassword"));
        setElText("btn-submit-record-password-text", mode === "memory" ? t("applyPassword") : t("changePassword"));
        setElText("record-password-hibp-text", t("hibpDefault"));

        hideAlert(document.getElementById("record-password-alert"));
        document.getElementById("form-record-password")?.reset?.();
        updateStrengthMeter("");
        updateConfirmationMatch();

        bindStackedModalLifecycle(modalEl);
        globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl).show();
    }

    function initRecordPasswordModal() {
        document.addEventListener("click", (event) => {
            const trigger = event.target?.closest?.(".js-trigger-record-password") ||
                event.target?.closest?.('[id^="password-row-"]')?.querySelector(".js-trigger-record-password");
            if (trigger) {
                event.preventDefault();
                setupModalValues(trigger);
            }
        });

        document.addEventListener("click", (event) => {
            const btn = event.target?.closest?.(".btn-toggle-record-password");
            if (!btn) return;
            event.preventDefault();
            const input = btn.dataset.target ? document.querySelector(btn.dataset.target) : null;
            if (!input) return;
            const isPassword = input.getAttribute("type") === "password";
            input.setAttribute("type", isPassword ? "text" : "password");
            const icon = btn.querySelector("i");
            if (icon) {
                icon.classList.toggle("bi-eye", !isPassword);
                icon.classList.toggle("bi-eye-slash", isPassword);
            }
        });

        const newPassInput = document.getElementById("input-record-new-password");
        if (newPassInput) {
            newPassInput.addEventListener("input", () => {
                updateStrengthMeter(newPassInput.value);
                updateConfirmationMatch();
            });
        }
        document.getElementById("input-record-confirm-password")?.addEventListener("input", updateConfirmationMatch);

        const form = document.getElementById("form-record-password");
        if (form) {
            const alertBox = document.getElementById("record-password-alert");
            const submitBtn = document.getElementById("btn-submit-record-password");
            form.addEventListener("submit", (event) => {
                event.preventDefault();
                handleRecordPasswordSubmit(form, alertBox, submitBtn);
            });
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initRecordPasswordModal);
    } else {
        initRecordPasswordModal();
    }

    globalThis.AmmonlyRecordPasswordChange = {
        init: initRecordPasswordModal,
        evaluatePasswordStrength,
        handleRecordPasswordSubmit,
        setupModalValues,
    };
})();
