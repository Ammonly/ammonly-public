/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Checkout v2 shared helpers & interactive widgets:
 * - Unified CSRF & currency formatting
 * - Saved `<AddressCard>` 1-click autofill (street + `#building-number-input` + `#apartment-number-input`)
 * - Parcel locker quick-pick chips & B2B NIP company lookup (`/cms/checkout/lookup-nip`)
 * - Inline account password validation, live counter, eye toggle, double-submit lock & `aria-invalid` sync
 */
(function initShopCheckoutHelpers(globalScope) {
    const doc = globalScope.document;
    if (!doc) {
        return;
    }

    function readCsrf() {
        const csrfInput = doc.querySelector('input[name="_csrf"]');
        return csrfInput?.value || (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "");
    }

    function translateShop(key, fallback) {
        if (typeof globalScope.AmmonlyUtils?.t === "function") {
            const res = globalScope.AmmonlyUtils.t("cms." + key, fallback);
            if (res && res !== "cms." + key) {
                return res;
            }
            const plain = globalScope.AmmonlyUtils.t(key, fallback);
            if (plain && plain !== key) {
                return plain;
            }
        }
        if (typeof globalScope.t === "function") {
            const val = globalScope.t("cms." + key);
            if (val && val !== "cms." + key) {
                return val;
            }
        }
        return fallback;
    }

    function resolveCheckoutCurrency() {
        const raw = (
            doc.getElementById("checkout-summary-card")?.dataset?.currency
            || doc.body?.dataset?.activeCurrency
            || doc.body?.dataset?.baseCurrency
            || ""
        ).trim().toUpperCase();
        return /^[A-Z]{3}$/.test(raw) ? raw : "";
    }

    function formatStoreCurrency(amount) {
        const safe = Number.isFinite(amount) ? amount : 0;
        const [intPart, decPart] = safe.toFixed(2).split(".");
        const curr = resolveCheckoutCurrency();
        return intPart.replace(/\B(?=(\d{3})+(?!\d))/g, " ") + "," + decPart + (curr ? " " + curr : "");
    }

    function combineStreetAndBuilding(street, building) {
        const cleanStreet = (street || "").trim();
        const cleanBuilding = (building || "").trim();
        if (!cleanStreet || !cleanBuilding) {
            return cleanStreet || cleanBuilding;
        }
        const lowStreet = cleanStreet.toLowerCase();
        const lowBld = cleanBuilding.toLowerCase();
        return lowStreet === lowBld || lowStreet.endsWith(" " + lowBld)
            ? cleanStreet
            : `${cleanStreet} ${cleanBuilding}`;
    }

    function assignFieldValues(map) {
        Object.entries(map).forEach(([id, val]) => {
            const el = doc.getElementById(id);
            if (el && val) {
                el.value = val;
            }
        });
    }

    function bindAddressCards() {
        doc.querySelectorAll("[data-address-card]").forEach((card) => {
            card.addEventListener("click", () => {
                const street = (card.getAttribute("data-addr-street") || "").trim();
                const building = (card.getAttribute("data-addr-building") || "").trim();
                const apartment = (card.getAttribute("data-addr-apartment") || "").trim();
                const company = (card.getAttribute("data-addr-company") || "").trim();
                const hasDedicatedBld = Boolean(doc.getElementById("building-number-input"));
                const map = {
                    "first-name-input": card.getAttribute("data-addr-first-name"),
                    "last-name-input": card.getAttribute("data-addr-last-name"),
                    "street-input": hasDedicatedBld ? street : combineStreetAndBuilding(street, building),
                    "building-number-input": building,
                    "apartment-number-input": apartment,
                    "postal-code-input": card.getAttribute("data-addr-postal"),
                    "city-input": card.getAttribute("data-addr-city"),
                    "phone-input": card.getAttribute("data-addr-phone"),
                    "country-select": card.getAttribute("data-addr-country"),
                    "company-name-input": company,
                    "vat-id-input": card.getAttribute("data-addr-vat"),
                    "locker-code-input": card.getAttribute("data-addr-locker"),
                };
                if (company) {
                    map["company-street-input"] = street;
                    map["company-building-input"] = building;
                    map["company-apartment-input"] = apartment;
                }
                assignFieldValues(map);
                const countryEl = doc.getElementById("country-select");
                if (countryEl?.dispatchEvent && typeof globalScope.Event === "function") {
                    countryEl.dispatchEvent(new globalScope.Event("change", { bubbles: true }));
                }
            });
        });
    }

    function bindLockerQuickPicks() {
        doc.querySelectorAll("[data-locker-pick]").forEach((btn) => {
            btn.addEventListener("click", () => {
                const code = btn.getAttribute("data-locker-pick") || "";
                const input = doc.getElementById("locker-code-input");
                if (input && code) {
                    input.value = code;
                }
            });
        });
    }

    async function lookupCompanyByNip(nipValue) {
        const clean = (nipValue || "").trim();
        if (clean.length < 8 || !globalScope.AmmonlyApiClient?.raw) {
            return false;
        }
        const base = globalScope.AmmonlyUtils?.resolveBasePath?.() ?? doc?.body?.dataset?.basePath ?? "/cms";
        const res = await globalScope.AmmonlyApiClient.raw(`${base}/checkout/lookup-nip`, {
            method: "POST",
            headers: { "X-CSRF-Token": readCsrf() },
            body: { nip: clean },
        });
        const json = await res.json();
        const cmp = json?.data?.company;
        if (!res.ok || !json?.data?.found || !cmp) {
            return false;
        }
        assignFieldValues({
            "company-name-input": cmp.company_name,
            "company-street-input": cmp.street,
            "company-building-input": cmp.building_number,
            "company-postal-input": cmp.postal_code,
            "company-city-input": cmp.city,
        });
        return true;
    }

    function applyPasswordFeedback(input, feedback, feedbackText, isInvalid, isValid, message) {
        input.classList.toggle("is-invalid", isInvalid);
        input.classList.toggle("is-valid", isValid);
        if (isInvalid) {
            input.setAttribute?.("aria-invalid", "true");
        } else {
            input.removeAttribute?.("aria-invalid");
        }
        if (feedbackText && isInvalid) {
            feedbackText.textContent = message;
        }
        feedback?.classList.toggle("d-none", !isInvalid);
    }

    function evaluateAccountPassword(showEmptyError) {
        const toggle = doc.getElementById("create-account-toggle");
        const input = doc.getElementById("account-password-input");
        if (!toggle || !input) {
            return { valid: true, message: "" };
        }
        const counter = doc.getElementById("account-password-counter");
        const feedback = doc.getElementById("account-password-feedback");
        const feedbackText = doc.getElementById("account-password-feedback-text");
        const minLen = Number.parseInt(
            input.getAttribute("data-min-length") || input.getAttribute("minlength") || "12",
            10
        ) || 12;
        const len = (input.value || "").length;
        const isChecked = Boolean(toggle.checked);
        if (counter) {
            counter.textContent = `${len} / ${minLen}`;
            counter.classList.toggle("is-short", isChecked && len > 0 && len < minLen);
            counter.classList.toggle("is-ok", isChecked && len >= minLen);
        }
        if (!isChecked) {
            applyPasswordFeedback(input, feedback, feedbackText, false, false, "");
            return { valid: true, message: "" };
        }
        if (len === 0) {
            const msg = input.getAttribute("data-msg-empty")
                || `Enter a password (min. ${minLen} characters) or uncheck account creation.`;
            applyPasswordFeedback(input, feedback, feedbackText, Boolean(showEmptyError), false, msg);
            return { valid: false, message: msg };
        }
        if (len < minLen) {
            const tpl = input.getAttribute("data-msg-short")
                || `Password is too short - enter at least ${minLen} characters (currently __LEN__).`;
            const msg = tpl.replace("__LEN__", String(len));
            applyPasswordFeedback(input, feedback, feedbackText, true, false, msg);
            return { valid: false, message: msg };
        }
        applyPasswordFeedback(input, feedback, feedbackText, false, true, "");
        return { valid: true, message: "" };
    }

    function showClientErrorBanner(message) {
        const banner = doc.getElementById("checkout-client-error-banner");
        const text = doc.getElementById("checkout-client-error-text");
        if (!banner || !text) {
            return;
        }
        text.textContent = message || "";
        banner.classList.toggle("d-none", !message);
        banner.classList.toggle("d-flex", Boolean(message));
    }

    function focusAndScrollToElement(el) {
        el?.scrollIntoView?.({ behavior: "smooth", block: "center" });
        el?.focus?.({ preventScroll: true });
    }

    function setSubmitButtonLoading(loading) {
        const submitBtn = doc.getElementById("submit-order-btn");
        if (!submitBtn) {
            return;
        }
        submitBtn.disabled = Boolean(loading);
        submitBtn.classList?.toggle("is-loading", Boolean(loading));
        if (loading) {
            submitBtn.setAttribute?.("aria-busy", "true");
        } else {
            submitBtn.removeAttribute?.("aria-busy");
        }
    }

    function bindPasswordToggleAndInputs(passInput, toggleBtn) {
        if (toggleBtn && passInput) {
            toggleBtn.addEventListener("click", () => {
                const reveal = passInput.type === "password";
                passInput.type = reveal ? "text" : "password";
                const icon = toggleBtn.querySelector("i");
                icon?.classList.toggle("bi-eye", !reveal);
                icon?.classList.toggle("bi-eye-slash", reveal);
            });
        }
        if (passInput) {
            passInput.addEventListener("input", () => {
                if (evaluateAccountPassword(false).valid) {
                    showClientErrorBanner("");
                }
            });
            passInput.addEventListener("blur", () => evaluateAccountPassword(false));
        }
    }

    function handleInvalidFormField(form, ev) {
        const target = ev.target;
        if (!target || target === form) {
            return;
        }
        target.classList?.add("is-invalid");
        target.setAttribute?.("aria-invalid", "true");
        if (target.id === "account-password-input") {
            ev.preventDefault();
            showClientErrorBanner(evaluateAccountPassword(true).message);
            focusAndScrollToElement(target);
            return;
        }
        if (form.querySelector(":invalid") === target) {
            const labelText = target.id
                ? doc.querySelector(`label[for="${target.id}"]`)?.textContent?.trim() || ""
                : "";
            const detail = target.validationMessage
                || translateShop("checkout_field_required_msg", "Please complete this required field.");
            showClientErrorBanner(labelText ? `${labelText} ${detail}` : detail);
            focusAndScrollToElement(target);
        }
    }

    function bindCheckoutAccountPasswordAndValidation() {
        const form = doc.getElementById("checkout-form");
        const passInput = doc.getElementById("account-password-input");
        let isSubmitting = false;
        bindPasswordToggleAndInputs(passInput, doc.getElementById("account-password-toggle-btn"));
        if (!form) {
            return;
        }

        form.addEventListener("invalid", (ev) => {
            isSubmitting = false;
            setSubmitButtonLoading(false);
            handleInvalidFormField(form, ev);
        }, true);

        form.addEventListener("input", (ev) => {
            const t = ev.target;
            if (t && t.id !== "account-password-input" && t.checkValidity?.()) {
                t.classList?.remove("is-invalid");
                t.removeAttribute?.("aria-invalid");
            }
        });

        form.addEventListener("submit", (ev) => {
            const submitBtn = doc.getElementById("submit-order-btn");
            if (isSubmitting || submitBtn?.disabled || submitBtn?.getAttribute?.("aria-busy") === "true") {
                ev.preventDefault();
                return;
            }
            if (ev.submitter?.hasAttribute("formnovalidate")) {
                isSubmitting = true;
                setSubmitButtonLoading(true);
                return;
            }
            const pwdState = evaluateAccountPassword(true);
            if (!pwdState.valid) {
                ev.preventDefault();
                setSubmitButtonLoading(false);
                showClientErrorBanner(pwdState.message);
                focusAndScrollToElement(passInput);
                return;
            }
            if (typeof form.checkValidity === "function" && !form.checkValidity()) {
                ev.preventDefault();
                setSubmitButtonLoading(false);
                return;
            }
            showClientErrorBanner("");
            isSubmitting = true;
            setSubmitButtonLoading(true);
        });

        globalScope.addEventListener?.("pageshow", (ev) => {
            if (ev?.persisted) {
                isSubmitting = false;
                setSubmitButtonLoading(false);
            }
        });

        evaluateAccountPassword(false);
    }

    const api = {
        readCsrf,
        translateShop,
        resolveCheckoutCurrency,
        formatStoreCurrency,
        combineStreetAndBuilding,
        bindAddressCards,
        bindLockerQuickPicks,
        lookupCompanyByNip,
        evaluateAccountPassword,
        showClientErrorBanner,
        focusAndScrollToElement,
        setSubmitButtonLoading,
        bindCheckoutAccountPasswordAndValidation,
    };

    globalScope.AmmonlyShopCheckoutHelpers = api;
    globalScope.AmmonlyShopCheckoutV2 = api;
})(globalThis);
