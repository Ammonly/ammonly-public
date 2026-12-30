/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
  * @file public/assets/js/password-creator.js
  * @description Enterprise Password Generator and Validator compliant with OWASP ASVS 5 and NIST SP 800-63B.
  */
(() => {
    "use strict";

    const I18N = {
        copied: "Password copied to clipboard.",
        generated: "Secure passphrase generated (16 chars, NIST SP 800-63B).",
        passwordsMatch: "Passwords match.",
        passwordsMismatch: "Passwords do not match.",
        strengthNone: "Strength: None",
        strengthWeak: "Strength: Weak (min. 12 chars)",
        strengthFair: "Strength: Fair",
        strengthGood: "Strength: Good",
        strengthStrong: "Strength: Very Strong",
        checkingHibp: "Checking Have I Been Pwned database...",
        hibpSafe: "Password is safe — not detected in HIBP data breaches.",
        hibpCompromised: "Password compromised in data breaches! Choose a different password.",
        hibpTooShort: "Enter at least 12 characters for HIBP check.",
    };

    function t(key) {
        const msg = I18N[key] || key;
        return (globalThis.AmmonlyUtils?.t || globalThis.t)?.(msg) ?? msg;
    }

    /**
     * Generates a cryptographically random, NIST-compliant password.
     * Excludes ambiguous visual characters (O, 0, I, l, 1).
     *
     * @param {number} length Password length (default 16).
     * @returns {string} Secure password.
     */
    function generateSecurePassword(length = 16) {
        const lower = "abcdefghijkmnopqrstuvwxyz";
        const upper = "ABCDEFGHJKLMNPQRSTUVWXYZ";
        const digits = "23456789";
        const symbols = "!@#$%^&*()-_=+[]{}|;:,.<>?";
        const allChars = lower + upper + digits + symbols;

        const getRandomChar = (charset) => {
            const arr = new Uint32Array(1);
            crypto.getRandomValues(arr);
            return charset[arr[0] % charset.length];
        };

        const result = [
            getRandomChar(lower),
            getRandomChar(upper),
            getRandomChar(digits),
            getRandomChar(symbols),
        ];

        const remainingLength = Math.max(12, length) - result.length;
        const randomBuffer = new Uint32Array(remainingLength);
        crypto.getRandomValues(randomBuffer);

        for (let i = 0; i < remainingLength; i++) {
            result.push(allChars[randomBuffer[i] % allChars.length]);
        }

        // Fisher-Yates cryptographic shuffle
        for (let i = result.length - 1; i > 0; i--) {
            const randIndexBuffer = new Uint32Array(1);
            crypto.getRandomValues(randIndexBuffer);
            const j = randIndexBuffer[0] % (i + 1);
            const temp = result[i];
            result[i] = result[j];
            result[j] = temp;
        }

        return result.join("");
    }

    function computeBaseLengthScore(len) {
        if (len >= 20) return 50;
        if (len >= 16) return 40;
        if (len >= 12) return 25;
        return Math.max(5, len * 2);
    }

    /**
     * Evaluates password strength based on length and character variety (NIST SP 800-63B).
     */
    function evaluatePasswordStrength(password) {
        if (!password || password.length === 0) {
            return { score: 0, cls: "bg-secondary", label: t("strengthNone") };
        }

        const len = password.length;
        let score = computeBaseLengthScore(len);
        if (/[a-z]/.test(password)) score += 10;
        if (/[A-Z]/.test(password)) score += 10;
        if (/\d/.test(password)) score += 15;
        if (/[^a-zA-Z0-9]/.test(password)) score += 15;
        if (/(.)\1{2,}/.test(password)) score -= 15;
        if (/12345|qwerty|password|admin/i.test(password)) score -= 25;

        score = Math.max(5, Math.min(100, score));
        if (score < 40 || len < 12) {
            return { score: Math.min(35, score), cls: "bg-danger", label: t("strengthWeak") };
        }
        if (score < 65) return { score, cls: "bg-warning", label: t("strengthFair") };
        if (score < 85) return { score, cls: "bg-info", label: t("strengthGood") };
        return { score, cls: "bg-success", label: t("strengthStrong") };
    }

    function renderStatusMessage(statusText, tagName, className, message, ariaLabel = "") {
        const text = String(message ?? "");
        if (typeof document.createElement === "function" && typeof statusText.replaceChildren === "function") {
            const el = document.createElement(tagName);
            el.className = className;
            if (ariaLabel) el.setAttribute("aria-label", ariaLabel);
            else el.setAttribute("aria-hidden", "true");
            statusText.replaceChildren(el, document.createTextNode(text));
            return;
        }
        statusText.textContent = text;
    }

    function buildHibpCheckUrl(moduleName = "users") {
        const targetMod = moduleName || "users";
        const base = globalThis.AmmonlyUtils?.resolveBasePath?.() || "";
        const fromPath = globalThis.AmmonlyUtils?.extractTierFromPath?.(globalThis.location?.pathname || "") || "";
        const slug = base.startsWith("/") && base.length > 1 ? base.slice(1) : fromPath;
        const prefix = slug ? `/api/v1/${slug}/engine` : "/api/v1/engine";
        return `${prefix}/${encodeURIComponent(targetMod)}/check-password`;
    }

    function renderHibpCheckResult(statusBox, statusText, data) {
        if (data.compromised) {
            statusBox.className = "small text-danger fw-semibold d-flex align-items-center gap-1 mt-1";
            renderStatusMessage(
                statusText, "i", "bi bi-exclamation-triangle-fill text-danger fs-6",
                data.message || t("hibpCompromised")
            );
            return;
        }
        if (data.valid) {
            statusBox.className = "small text-success fw-semibold d-flex align-items-center gap-1 mt-1";
            renderStatusMessage(
                statusText, "i", "bi bi-shield-check text-success fs-6",
                data.message || t("hibpSafe")
            );
            return;
        }
        statusBox.className = "small text-muted d-flex align-items-center gap-1 mt-1";
        statusText.textContent = String(data.message || "HIBP check unavailable.");
    }

    /**
     * Checks password breach status against Have I Been Pwned via backend endpoint.
     */
    async function checkHibp(password, moduleName, statusBox, statusText) {
        if (!statusBox || !statusText) {
            return;
        }
        if (password.length < 12) {
            statusBox.className = "small text-warning d-flex align-items-center gap-1 mt-1";
            statusText.textContent = t("hibpTooShort");
            return;
        }

        statusBox.className = "small text-primary d-flex align-items-center gap-1 mt-1";
        renderStatusMessage(
            statusText, "output", "spinner-border spinner-border-sm me-1", t("checkingHibp"), "Loading"
        );

        const url = buildHibpCheckUrl(moduleName);

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: "POST",
                body: { password },
            });
            if (resp?.ok === false) {
                throw new Error(`HTTP ${resp.status}`);
            }
            renderHibpCheckResult(statusBox, statusText, await resp.json());
        } catch (err) {
            console.warn("HIBP check failed:", err);
            statusBox.className = "small text-muted d-flex align-items-center gap-1 mt-1";
            statusText.textContent = "HIBP check offline.";
        }
    }

    function resolveToggleInput(btn) {
        const raw = String(btn.dataset?.target || btn.getAttribute?.("data-target") || "").trim();
        if (!raw) return null;
        const id = raw.startsWith("#") ? raw.slice(1) : raw;
        return document.getElementById?.(id) || document.querySelector?.(raw) || null;
    }

    function handleTogglePasswordClick(e) {
        if (e.__ammonlyPasswordToggled) return;
        const btn = e.target?.closest?.(".js-btn-toggle-password, .btn-toggle-password");
        const input = btn ? resolveToggleInput(btn) : null;
        if (!btn || !input) return;
        e.__ammonlyPasswordToggled = true;
        e.preventDefault?.();
        const isPass = (input.getAttribute?.("type") || input.type) === "password";
        const nextType = isPass ? "text" : "password";
        input.type = nextType;
        input.setAttribute?.("type", nextType);
        btn.setAttribute?.("aria-pressed", isPass ? "true" : "false");
        const icon = btn.querySelector?.("i");
        icon?.classList?.toggle("bi-eye", !isPass);
        icon?.classList?.toggle("bi-eye-slash", isPass);
    }

    function bindTogglePassword() {
        if (document.__ammonlyCreatorToggleBound) return;
        document.__ammonlyCreatorToggleBound = true;
        document.addEventListener("click", handleTogglePasswordClick);
    }

    function applyPasswordToInputs(btn, newPassword) {
        const input = btn.dataset.targetInput ? document.querySelector(btn.dataset.targetInput) : null;
        const confirmInput = btn.dataset.targetConfirm ? document.querySelector(btn.dataset.targetConfirm) : null;
        [input, confirmInput].forEach((inp) => {
            if (inp) {
                inp.value = newPassword;
                inp.type = "text";
                inp.dispatchEvent(new Event("input", { bubbles: true }));
                inp.dispatchEvent(new Event("change", { bubbles: true }));
            }
        });
    }

    function copyPasswordToClipboard(val, isGenerated = false) {
        if (!val || !navigator.clipboard?.writeText) {
            return;
        }
        navigator.clipboard.writeText(val).then(() => {
            if (globalThis.AmmToast?.success) {
                const msg = isGenerated ? `${t("generated")} ${t("copied")}` : t("copied");
                globalThis.AmmToast.success(msg);
            }
        }).catch((err) => {
            console.warn("Clipboard access failed:", err);
        });
    }

    function bindGeneratePassword() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(
                ".js-btn-generate-password, .btn-generate-record-password, .btn-generate-user-password"
            );
            if (!btn) {
                return;
            }
            e.preventDefault();
            const newPassword = generateSecurePassword(16);
            applyPasswordToInputs(btn, newPassword);
            copyPasswordToClipboard(newPassword, true);
        });
    }

    function bindCopyPassword() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(
                ".js-btn-copy-password, .btn-copy-record-password, .btn-copy-user-password"
            );
            if (!btn) {
                return;
            }
            e.preventDefault();
            const input = btn.dataset.targetInput ? document.querySelector(btn.dataset.targetInput) : null;
            copyPasswordToClipboard(input?.value || "", false);
        });
    }

    function bindHibpCheckButton() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(".js-btn-check-hibp");
            if (!btn) {
                return;
            }
            e.preventDefault();
            const input = btn.dataset.input ? document.querySelector(btn.dataset.input) : null;
            const wrapper = btn.closest(".password-creator-wrapper");
            const statusBox = wrapper?.querySelector(".js-hibp-status-box");
            const statusText = wrapper?.querySelector(".js-hibp-status-text");
            if (input && statusBox && statusText) {
                checkHibp(input.value || "", btn.dataset.module || "", statusBox, statusText);
            }
        });
    }

    function updateStrengthIndicator(input) {
        if (!input.classList?.contains("js-password-input") && input.id !== "input-new-password") {
            return;
        }
        const wrapper = input.closest(".password-creator-wrapper") || input.closest(".mb-3")?.parentElement;
        const bar = wrapper?.querySelector(".js-password-strength-bar, #user-password-strength-bar");
        const label = wrapper?.querySelector(".js-password-strength-label, #user-password-strength-label");
        if (bar && label) {
            const metrics = evaluatePasswordStrength(input.value);
            bar.style.width = metrics.score + "%";
            bar.className = "progress-bar transition-width " + metrics.cls;
            bar.setAttribute("aria-valuenow", String(metrics.score));
            label.textContent = metrics.label;
        }
    }

    function updateConfirmationIndicator(input) {
        const isTarget = input.classList?.contains("js-password-input") ||
            input.classList?.contains("js-password-confirm") ||
            input.id === "input-new-password" ||
            input.id === "input-confirm-password";
        if (!isTarget) {
            return;
        }
        const group = input.closest(".password-creator-wrapper") || input.closest("form");
        const pass = group?.querySelector(".js-password-input, #input-new-password");
        const conf = group?.querySelector(".js-password-confirm, #input-confirm-password");
        const matchBox = group?.querySelector(".js-password-match-container, #user-password-match-status");
        const matchOk = group?.querySelector(".js-match-ok, #user-match-status-ok");
        const matchMismatch = group?.querySelector(".js-match-mismatch, #user-match-status-mismatch");

        if (pass && conf && matchBox && matchOk && matchMismatch) {
            const p1 = pass.value || "";
            const p2 = conf.value || "";
            if (p2.length === 0) {
                matchBox.classList.add("d-none");
                conf.setCustomValidity("");
            } else {
                const isMatch = p1 === p2;
                matchBox.classList.remove("d-none");
                matchOk.classList.toggle("d-none", !isMatch);
                matchMismatch.classList.toggle("d-none", isMatch);
                conf.setCustomValidity(isMatch ? "" : t("passwordsMismatch"));
            }
        }
    }

    function bindRealtimeValidation() {
        document.addEventListener("input", (e) => {
            const input = e.target;
            if (!input?.classList) {
                return;
            }
            updateStrengthIndicator(input);
            updateConfirmationIndicator(input);
        });
    }

    function bindFocusoutHibp() {
        document.addEventListener("focusout", (e) => {
            const input = e.target;
            if (input.classList?.contains("js-password-input") && input.value.length >= 12) {
                const wrapper = input.closest(".password-creator-wrapper");
                const statusBox = wrapper?.querySelector(".js-hibp-status-box");
                const statusText = wrapper?.querySelector(".js-hibp-status-text");
                if (statusBox && statusText) {
                    checkHibp(input.value, input.dataset.module || "", statusBox, statusText);
                }
            }
        });
    }

    /**
     * Initializes all event listeners for password creation and suggestion controls.
     */
    function initPasswordCreator() {
        bindTogglePassword();
        if (document.__ammonlyPasswordCreatorBound) {
            return;
        }
        document.__ammonlyPasswordCreatorBound = true;
        bindGeneratePassword();
        bindCopyPassword();
        bindHibpCheckButton();
        bindRealtimeValidation();
        bindFocusoutHibp();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initPasswordCreator);
    } else {
        initPasswordCreator();
    }

    globalThis.AmmonlyPasswordCreator = {
        init: initPasswordCreator,
        generate: generateSecurePassword,
        evaluate: evaluatePasswordStrength,
    };
})();
