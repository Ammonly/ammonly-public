/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file auth-ux.js
 * @description Interactive authentication UX across all 4 tiers (Panel, Helpdesk, CRM, Shop):
 *              password visibility toggle, CapsLock detector, strength meter, MFA OTP, lockout ring,
 *              accessible inline required/email/password-match validation, and double-submit guard.
 */
(() => {
  const WRAPPER_SELECTOR = ".form-check, .col-sm-6, .col-sm-5, .col-sm-7, .col-md-6, .mb-2, .mb-3, .mb-4";
  const AUTH_FORM_SELECTOR = "#login-form, #mfa-verify-form, #forgot-password-form, #reset-password-form, "
    + "#shop-login-form, #shop-mfa-form, #shop-register-form, #shop-forgot-password-form, #shop-reset-password-form";

  /** @type {Record<string, string> | null} */
  let parsedIslandCatalog = null;

  const getIslandCatalog = () => {
    if (parsedIslandCatalog !== null) return parsedIslandCatalog;
    parsedIslandCatalog = {};
    const rawText = document.getElementById("ammonly-i18n-catalog")?.textContent;
    if (!rawText) return parsedIslandCatalog;
    try {
      const parsed = JSON.parse(rawText);
      if (parsed && typeof parsed === "object") parsedIslandCatalog = parsed;
    } catch (err) { globalThis.AmmonlyDebug?.(err); }
    return parsedIslandCatalog;
  };

  const t = (key, fallback) => {
    const dictVal = globalThis.__AMMONLY_I18N__?.[key];
    if (typeof dictVal === "string" && dictVal !== "") return dictVal;
    const islandVal = getIslandCatalog()[key];
    if (typeof islandVal === "string" && islandVal !== "") return islandVal;
    const utilFn = globalThis.AmmonlyUtils?.t || globalThis.t;
    const candidate = typeof utilFn === "function" ? utilFn(key) : "";
    return (typeof candidate === "string" && candidate !== "" && candidate !== key) ? candidate : fallback;
  };

  const initPasswordToggles = () => {
    document.querySelectorAll(".auth-password-toggle").forEach((el) => {
      const btn = /** @type {HTMLButtonElement} */ (el);
      if (btn.dataset.boundToggle === "1") return;
      btn.dataset.boundToggle = "1";
      btn.addEventListener("click", () => {
        const input = /** @type {HTMLInputElement | null} */ (document.getElementById(btn.dataset.target || ""));
        if (!input) return;
        const reveal = input.type === "password";
        input.type = reveal ? "text" : "password";
        btn.setAttribute("aria-pressed", reveal ? "true" : "false");
        const label = reveal ? t("auth.hide_password", "Hide password") : t("auth.show_password", "Show password");
        btn.setAttribute("aria-label", label);
        btn.setAttribute("title", label);
        const icon = btn.querySelector("i");
        if (icon) icon.className = reveal ? "bi bi-eye-slash" : "bi bi-eye";
      });
    });
  };

  const initCapsLockSensors = () => {
    document.querySelectorAll('input[type="password"]').forEach((el) => {
      const input = /** @type {HTMLInputElement} */ (el);
      const badgeId = input.dataset.capslockBadge || "";
      const badge = badgeId
        ? document.getElementById(badgeId)
        : input.closest(".mb-3, .mb-4, .col-md-6, .col-sm-6")?.querySelector(".auth-capslock-badge");
      if (!(badge instanceof HTMLElement)) return;
      const syncCaps = (event) => {
        const kbEvt = /** @type {KeyboardEvent} */ (event);
        if (typeof kbEvt.getModifierState === "function") badge.hidden = !kbEvt.getModifierState("CapsLock");
      };
      input.addEventListener("keydown", syncCaps);
      input.addEventListener("keyup", syncCaps);
      input.addEventListener("blur", () => { badge.hidden = true; });
    });
  };

  const evaluateStrength = (pwd, minLen) => (
    (pwd.length >= minLen ? 1 : 0)
    + (pwd.length >= minLen + 4 ? 1 : 0)
    + (/[A-Z]/.test(pwd) && /[a-z]/.test(pwd) ? 1 : 0)
    + (/\d/.test(pwd) && /[^A-Za-z0-9]/.test(pwd) ? 1 : 0)
  );

  const updateStrengthBarVisuals = (bar, label, pwd, minLen) => {
    if (!bar) return;
    bar.className = "auth-strength-meter__bar";
    if (pwd.length === 0) {
      bar.style.width = "0%";
      if (label) label.textContent = "";
      return;
    }
    bar.style.removeProperty("width");
    const score = evaluateStrength(pwd, minLen);
    const tiers = [
      { max: 1, cls: "auth-strength-meter__bar--weak", key: "auth.strength_weak", fb: "Weak" },
      { max: 2, cls: "auth-strength-meter__bar--fair", key: "auth.strength_fair", fb: "Fair" },
      { max: 3, cls: "auth-strength-meter__bar--good", key: "auth.strength_good", fb: "Good" },
    ];
    const hit = tiers.find((item) => score <= item.max);
    bar.classList.add(hit ? hit.cls : "auth-strength-meter__bar--strong");
    if (label) label.textContent = hit ? t(hit.key, hit.fb) : t("auth.strength_strong", "Very strong");
  };

  const initStrengthMeter = () => {
    const pwdInput = /** @type {HTMLInputElement | null} */ (
      document.getElementById("input-new-password") || document.getElementById("reg-password")
    );
    if (!pwdInput) return;
    const minLen = Number.parseInt(pwdInput.getAttribute("minlength") || "12", 10) || 12;
    const confirmInput = /** @type {HTMLInputElement | null} */ (
      document.getElementById("input-confirm-password") || document.getElementById("reg-password-confirm")
    );
    const bar = document.getElementById("auth-strength-bar");
    const label = document.getElementById("auth-strength-label");
    const submitBtn = /** @type {HTMLButtonElement | null} */ (document.getElementById("btn-reset-submit"));
    const reqLength = document.getElementById("req-length");
    const reqMatch = document.getElementById("req-match");
    const toggleReq = (itemEl, valid) => {
      if (!itemEl) return;
      itemEl.classList.toggle("auth-req-list__item--valid", valid);
      const icon = itemEl.querySelector(".auth-req-list__icon");
      if (icon) {
        icon.className = valid
          ? "bi bi-check-circle-fill text-success auth-req-list__icon"
          : "bi bi-circle text-muted auth-req-list__icon";
      }
    };
    const renderMeter = () => {
      const pwd = pwdInput.value || "";
      const confirm = confirmInput ? confirmInput.value || "" : "";
      const isLenOk = pwd.length >= minLen;
      const isMatchOk = confirm.length > 0 && pwd === confirm;
      toggleReq(reqLength, isLenOk);
      if (confirmInput) toggleReq(reqMatch, isMatchOk);
      updateStrengthBarVisuals(bar, label, pwd, minLen);
      if (submitBtn && confirmInput) submitBtn.disabled = !(isLenOk && isMatchOk);
    };
    pwdInput.addEventListener("input", renderMeter);
    confirmInput?.addEventListener("input", renderMeter);
  };

  const initSegmentedMfaOtp = () => {
    const codeInput = /** @type {HTMLInputElement | null} */ (document.getElementById("input-mfa-code"));
    if (!codeInput) return;
    const container = document.querySelector("[data-mfa-container]");
    if (!(container instanceof HTMLElement)) {
      codeInput.addEventListener("input", () => {
        const digits = codeInput.value.replace(/[\s-]+/g, "");
        if (/^\d{6}$/.test(digits)) codeInput.value = digits;
      });
      return;
    }
    const slots = /** @type {HTMLInputElement[]} */ (Array.from(container.querySelectorAll(".auth-otp-slot")));
    const modeBtn = /** @type {HTMLButtonElement | null} */ (container.querySelector("[data-mfa-mode-toggle]"));
    if (slots.length !== 6) return;

    const syncModeAttributes = () => {
      const isBackup = container.dataset.mfaMode === "backup";
      codeInput.required = isBackup;
      slots[0].required = !isBackup;
    };
    const syncSlotsToHidden = () => {
      if (container.dataset.mfaMode === "backup") return;
      codeInput.value = slots.map((s) => s.value.replace(/\D/g, "").slice(0, 1)).join("");
    };
    syncModeAttributes();

    slots.forEach((slot, idx) => {
      slot.addEventListener("input", () => {
        const digits = slot.value.replace(/\D/g, "");
        if (digits.length > 1) {
          digits.slice(0, 6).split("").forEach((ch, offset) => {
            if (slots[idx + offset]) slots[idx + offset].value = ch;
          });
          syncSlotsToHidden();
          slots[Math.min(idx + digits.length, 5)]?.focus();
          return;
        }
        slot.value = digits;
        syncSlotsToHidden();
        if (digits !== "" && idx < 5) slots[idx + 1]?.focus();
      });
      slot.addEventListener("keydown", (event) => {
        if (event.key === "Backspace" && slot.value === "" && idx > 0) {
          slots[idx - 1].value = "";
          syncSlotsToHidden();
          slots[idx - 1].focus();
        } else if (event.key === "ArrowLeft" && idx > 0) slots[idx - 1].focus();
        else if (event.key === "ArrowRight" && idx < 5) slots[idx + 1].focus();
      });
      slot.addEventListener("paste", (event) => {
        const pasted = (event.clipboardData?.getData("text") || "").replace(/\s|-/g, "");
        if (!/^\d{2,6}$/.test(pasted)) return;
        event.preventDefault();
        pasted.split("").forEach((ch, i) => { if (slots[i]) slots[i].value = ch; });
        syncSlotsToHidden();
        slots[Math.min(pasted.length, 6) - 1]?.focus();
      });
    });

    modeBtn?.addEventListener("click", () => {
      const toBackup = container.dataset.mfaMode !== "backup";
      container.dataset.mfaMode = toBackup ? "backup" : "totp";
      syncModeAttributes();
      modeBtn.textContent = toBackup
        ? t("auth.mfa_use_totp", "Use 6-digit authenticator code")
        : t("auth.mfa_use_backup", "Use a backup recovery code instead");
      if (!toBackup) slots.forEach((s) => { s.value = ""; });
      codeInput.value = "";
      (toBackup ? codeInput : slots[0])?.focus();
    });
  };

  const initLockoutCountdown = () => {
    const box = document.querySelector("[data-lockout-seconds]");
    if (!(box instanceof HTMLElement)) return;
    const total = Math.max(0, Number.parseInt(box.dataset.lockoutSeconds || "0", 10) || 0);
    if (total <= 0) return;
    const clockEl = box.querySelector("[data-lockout-clock]");
    const ringEl = /** @type {SVGCircleElement | null} */ (box.querySelector("[data-lockout-ring]"));
    const circumference = 138.2;
    let remaining = total;
    const renderTick = () => {
      const mins = String(Math.floor(remaining / 60)).padStart(2, "0");
      const secs = String(remaining % 60).padStart(2, "0");
      if (clockEl) {
        clockEl.textContent = remaining > 0
          ? mins + ":" + secs
          : t("auth.locked_ready_now", "Lockout expired — you can sign in now");
      }
      if (ringEl) {
        ringEl.style.strokeDasharray = String(circumference);
        ringEl.style.strokeDashoffset = String(circumference * (1 - remaining / total));
      }
    };
    renderTick();
    const timerId = globalThis.setInterval(() => {
      remaining = Math.max(0, remaining - 1);
      renderTick();
      if (remaining <= 0) globalThis.clearInterval(timerId);
    }, 1000);
  };

  const resolveFieldWrapper = (inp) => inp.closest(WRAPPER_SELECTOR) || inp.parentElement;

  const clearFieldError = (inp) => {
    inp.classList.remove("is-invalid");
    inp.removeAttribute("aria-invalid");
    resolveFieldWrapper(inp)?.querySelector('[data-auth-field-error="1"]')?.remove();
  };

  const renderFieldError = (inp, message) => {
    inp.classList.add("is-invalid");
    inp.setAttribute("aria-invalid", "true");
    const wrap = resolveFieldWrapper(inp);
    if (!wrap) return;
    let errEl = wrap.querySelector('[data-auth-field-error="1"]');
    if (!errEl) {
      errEl = document.createElement("div");
      errEl.className = "invalid-feedback d-block";
      errEl.dataset.authFieldError = "1";
      wrap.appendChild(errEl);
    }
    errEl.textContent = message;
  };

  const checkPasswordMatch = (form, inp, rawVal) => {
    const targetId = inp.dataset.matchTarget || (inp.id === "input-confirm-password" ? "input-new-password" : "");
    const targetEl = targetId ? /** @type {HTMLInputElement | null} */ (document.getElementById(targetId)) : null;
    if (targetEl && rawVal !== (targetEl.value || "")) {
      return form.dataset.msgMismatch || t("auth.validation_passwords_mismatch", "Passwords do not match.");
    }
    return "";
  };

  const validateAuthFormat = (form, inp, trimmed) => {
    if (inp.type === "email" && trimmed !== "" && !/^[^\s@]+@(?:[^\s@.]+\.)+[^\s@.]+$/.test(trimmed)) {
      return form.dataset.msgEmail || t("auth.validation_email_invalid", "Please enter a valid email address.");
    }
    const rawVal = inp.value || "";
    const minLen = Number.parseInt(inp.getAttribute("minlength") || "0", 10) || 0;
    if (minLen > 0 && rawVal !== "" && rawVal.length < minLen) {
      const tpl = form.dataset.msgMinlength
        || t("auth.validation_password_min", "Password must be at least {min} characters.");
      return tpl.replace("{min}", String(minLen));
    }
    return checkPasswordMatch(form, inp, rawVal);
  };

  const validateAuthField = (form, inp) => {
    if (inp.disabled || inp.offsetParent === null || inp.type === "hidden") return "";
    const isReq = inp.required || inp.getAttribute("required") !== null;
    if (isReq && inp.type === "checkbox" && !inp.checked) {
      return inp.name === "terms_accepted"
        ? (form.dataset.msgTerms || t("auth.validation_terms_required", "Please accept the Terms of Service."))
        : (form.dataset.msgRequired || t("auth.validation_required", "This field is required."));
    }
    const trimmed = (inp.value || "").trim();
    if (isReq && inp.type !== "checkbox" && trimmed === "") {
      return form.dataset.msgRequired || t("auth.validation_required", "This field is required.");
    }
    return validateAuthFormat(form, inp, trimmed);
  };

  const collectFormControls = (form) => /** @type {HTMLInputElement[]} */ (
    Array.from(form.querySelectorAll("input, select, textarea")).length > 0
      ? Array.from(form.querySelectorAll("input, select, textarea"))
      : Array.from(form.querySelectorAll("[required]"))
  );

  const initSubmitGuard = () => {
    document.querySelectorAll(AUTH_FORM_SELECTOR).forEach((el) => {
      const form = /** @type {HTMLFormElement} */ (el);
      collectFormControls(form).forEach((inp) => {
        if (inp.dataset.boundAuthVal === "1") return;
        inp.dataset.boundAuthVal = "1";
        inp.addEventListener("input", () => clearFieldError(inp));
        inp.addEventListener("change", () => clearFieldError(inp));
      });
      form.addEventListener("submit", (event) => {
        if (form.dataset.submitting === "1") {
          event.preventDefault();
          return;
        }
        let firstInvalid = null;
        collectFormControls(form).forEach((inp) => {
          const msg = validateAuthField(form, inp);
          if (msg !== "") {
            renderFieldError(inp, msg);
            if (!firstInvalid) firstInvalid = inp;
          } else {
            clearFieldError(inp);
          }
        });
        if (firstInvalid) {
          event.preventDefault();
          event.stopPropagation?.();
          firstInvalid.focus?.();
          return;
        }
        form.dataset.submitting = "1";
        const btn = /** @type {HTMLButtonElement | null} */ (form.querySelector('button[type="submit"]'));
        if (btn) {
          btn.setAttribute("aria-busy", "true");
          const labelSpan = btn.querySelector("[data-submit-label]");
          if (btn.dataset.loadingText && labelSpan) labelSpan.textContent = btn.dataset.loadingText;
        }
        globalThis.setTimeout(() => { delete form.dataset.submitting; btn?.removeAttribute("aria-busy"); }, 8000);
      });
    });
  };

  const initPasskeySignIn = () => {
    const box = document.getElementById("auth-passkey-box");
    const btn = /** @type {HTMLButtonElement | null} */ (document.getElementById("btn-passkey-login"));
    const webauthn = globalThis.AmmonlyWebAuthnPasskey;
    if (!box || !btn || typeof webauthn?.isSupported !== "function" || !webauthn.isSupported()) return;
    box.hidden = false;
    btn.addEventListener("click", async () => {
      if (btn.getAttribute("aria-busy") === "true") return;
      const emailInput = /** @type {HTMLInputElement | null} */ (document.getElementById("input-email"));
      btn.setAttribute("aria-busy", "true");
      try {
        await webauthn.authenticatePasskey({
          email: emailInput ? emailInput.value.trim() : "",
          optionsUrl: btn.dataset.optionsUrl || "/api/v1/auth/webauthn/options",
          verifyUrl: btn.dataset.verifyUrl || "/api/v1/auth/webauthn/verify",
        });
      } catch (err) {
        globalThis.AmmonlyDebug?.(err);
      } finally {
        btn.removeAttribute("aria-busy");
      }
    });
  };

  const boot = () => {
    initPasswordToggles();
    initCapsLockSensors();
    initStrengthMeter();
    initSegmentedMfaOtp();
    initLockoutCountdown();
    initSubmitGuard();
    initPasskeySignIn();
  };

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
