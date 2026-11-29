/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/record-password-hibp.js
 * @description Have I Been Pwned (HIBP) password breach verification (NIST SP 800-63B / OWASP ASVS 5.0).
 */
(() => {
    "use strict";

    const I18N = {
        ready: "Verification via Have I Been Pwned database (k-Anonymity)",
        checking: "Checking Have I Been Pwned database...",
        safe: "Password is safe — not detected in HIBP data breaches.",
        compromised: "Password compromised! Found in HIBP data breaches. Choose a different password.",
        tooShort: "Enter at least 12 characters to verify breach status.",
        error: "Error verifying password breach status.",
        checkBreaches: "Check Breaches",
    };

    let lastCheckedPassword = "";
    let isChecking = false;

    function t(key) {
        const msg = I18N[key] || key;
        return (globalThis.AmmonlyUtils?.t || globalThis.t)?.(msg) ?? msg;
    }

    function getElements() {
        return {
            input: document.getElementById("input-record-new-password"),
            btn: document.getElementById("btn-check-password-hibp"),
            result: document.getElementById("record-password-hibp-result"),
            text: document.getElementById("record-password-hibp-text"),
            submitBtn: document.getElementById("btn-submit-record-password"),
            moduleInput: document.getElementById("record-password-module"),
            idInput: document.getElementById("record-password-id"),
        };
    }

    function renderSafeStatusNode(container, iconTag, iconClass, ariaLabel, messageText, textId) {
        if (!container) return;
        container.textContent = "";

        const indicator = document.createElement(iconTag);
        indicator.className = iconClass;
        if (ariaLabel) {
            indicator.setAttribute("aria-label", ariaLabel);
        } else {
            indicator.setAttribute("aria-hidden", "true");
        }

        const label = document.createElement("span");
        if (textId) {
            label.id = textId;
        }
        label.textContent = messageText;

        container.appendChild(indicator);
        container.appendChild(label);
    }

    function resetHibpState() {
        lastCheckedPassword = "";
        isChecking = false;
        const els = getElements();
        if (els.input) {
            els.input.classList.remove("is-valid", "is-invalid");
        }
        if (els.result) {
            els.result.className = "small text-muted d-flex align-items-center gap-1 mt-1";
            renderSafeStatusNode(els.result, "i", "bi bi-shield", null, t("ready"), "record-password-hibp-text");
        }
        if (els.btn) {
            els.btn.disabled = false;
            renderSafeStatusNode(els.btn, "i", "bi bi-search", null, t("checkBreaches"), null);
        }
        if (els.submitBtn) {
            els.submitBtn.disabled = false;
        }
    }

    function setCheckingState(els) {
        if (els.btn) {
            els.btn.disabled = true;
            renderSafeStatusNode(
                els.btn,
                "output",
                "spinner-border spinner-border-sm me-1",
                "Loading",
                t("checkBreaches"),
                null
            );
        }
        if (els.result) {
            els.result.className = "small text-primary d-flex align-items-center gap-1 mt-1";
            renderSafeStatusNode(
                els.result,
                "output",
                "spinner-border spinner-border-sm me-1",
                "Checking",
                t("checking"),
                "record-password-hibp-text"
            );
        }
    }

    function setCompromisedState(els, message) {
        if (els.input) {
            els.input.classList.add("is-invalid");
            els.input.classList.remove("is-valid");
        }
        if (els.result) {
            els.result.className = "small text-danger fw-medium d-flex align-items-center gap-1 mt-1";
            renderSafeStatusNode(
                els.result,
                "i",
                "bi bi-exclamation-triangle-fill text-danger fs-6",
                null,
                message || t("compromised"),
                "record-password-hibp-text"
            );
        }
        if (els.submitBtn) {
            els.submitBtn.disabled = true;
        }
    }

    function setSafeState(els, message) {
        if (els.input) {
            els.input.classList.add("is-valid");
            els.input.classList.remove("is-invalid");
        }
        if (els.result) {
            els.result.className = "small text-success fw-medium d-flex align-items-center gap-1 mt-1";
            renderSafeStatusNode(
                els.result,
                "i",
                "bi bi-shield-check text-success fs-6",
                null,
                message || t("safe"),
                "record-password-hibp-text"
            );
        }
        if (els.submitBtn) {
            els.submitBtn.disabled = false;
        }
    }

    function handleShortPassword(els, manualTrigger) {
        if (manualTrigger && els.result) {
            els.result.className = "small text-warning fw-medium d-flex align-items-center gap-1 mt-1";
            renderSafeStatusNode(
                els.result,
                "i",
                "bi bi-exclamation-circle text-warning fs-6",
                null,
                t("tooShort"),
                "record-password-hibp-text"
            );
        }
    }

    function handleHibpResponse(els, data) {
        if (data.compromised) {
            setCompromisedState(els, data.message ? t(data.message) : t("compromised"));
        } else if (data.valid) {
            setSafeState(els, data.message ? t(data.message) : t("safe"));
        } else if (data.error) {
            setCompromisedState(els, data.error ? t(data.error) : t("error"));
        }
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

    async function checkPasswordHibp(manualTrigger = false) {
        const els = getElements();
        if (!els.input || isChecking) {
            return;
        }

        const password = els.input.value || "";
        if (password.length < 12) {
            handleShortPassword(els, manualTrigger);
            return;
        }

        const moduleName = els.moduleInput?.value || "users";
        const recordId = els.idInput?.value || "";

        isChecking = true;
        lastCheckedPassword = password;
        setCheckingState(els);

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const subPath = recordId
            ? `${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}/check-password`
            : `${encodeURIComponent(moduleName)}/check-password`;
        const url = resolveEngineApiUrl(subPath);

        try {
            const response = await fetch(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrfToken,
                },
                body: JSON.stringify({ password }),
            });

            const data = await response.json();
            handleHibpResponse(els, data);
        } catch (err) {
            console.error("HIBP breach check error:", err);
            if (els.result) {
                els.result.className = "small text-danger d-flex align-items-center gap-1 mt-1";
                renderSafeStatusNode(
                    els.result,
                    "i",
                    "bi bi-x-circle text-danger",
                    null,
                    t("error"),
                    "record-password-hibp-text"
                );
            }
        } finally {
            isChecking = false;
            if (els.btn) {
                els.btn.disabled = false;
                renderSafeStatusNode(els.btn, "i", "bi bi-search", null, t("checkBreaches"), null);
            }
        }
    }

    function initHibpVerification() {
        document.addEventListener("click", (event) => {
            const btn = event.target?.closest?.("#btn-check-password-hibp");
            if (btn) {
                event.preventDefault();
                checkPasswordHibp(true);
            }
        });

        const newPassInput = document.getElementById("input-record-new-password");
        if (newPassInput) {
            newPassInput.addEventListener("blur", () => {
                const val = newPassInput.value || "";
                if (val.length >= 12 && val !== lastCheckedPassword) {
                    checkPasswordHibp(false);
                }
            });

            newPassInput.addEventListener("input", () => {
                const val = newPassInput.value || "";
                if (val !== lastCheckedPassword && lastCheckedPassword !== "") {
                    resetHibpState();
                }
            });
        }

        const modalEl = document.getElementById("modal-record-password");
        if (modalEl) {
            modalEl.addEventListener("show.bs.modal", resetHibpState);
            modalEl.addEventListener("hidden.bs.modal", resetHibpState);
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initHibpVerification);
    } else {
        initHibpVerification();
    }

    globalThis.AmmonlyRecordPasswordHibp = {
        check: checkPasswordHibp,
        reset: resetHibpState,
    };
})();
