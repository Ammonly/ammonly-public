/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Unified Frontend Controller for Ammonly Store One-Step Checkout v2.
 * Single DOMContentLoaded bootstrap, B2B/account toggles, country/shipping/payment/coupon
 * live recalculation, split street+building+apartment sync, NIP lookup, and submit lock.
 */
(function initUnifiedShopCheckout(globalScope) {
    const doc = globalScope.document;
    if (!doc) return;

    const H = () => globalScope.AmmonlyShopCheckoutHelpers || {};
    const __t = (s) => (globalScope.AmmonlyUtils?.t || globalScope.t)?.(s) ?? s;
    const getInput = (id) => {
        const el = doc.getElementById(id);
        return el instanceof globalScope.HTMLInputElement ? el : null;
    };
    const getSelect = (id) => {
        const el = doc.getElementById(id);
        return el instanceof globalScope.HTMLSelectElement ? el : null;
    };
    const queryInputs = (sel) => doc.querySelectorAll(sel);
    const isLockerRadio = (r) => r.dataset?.deliveryType === "locker";
    const setRequired = (el, on) => {
        if (!el) return;
        if (on) el.setAttribute("required", "required");
        else el.removeAttribute("required");
    };

    function formatStoreCurrency(amount) {
        if (typeof H().formatStoreCurrency === "function") return H().formatStoreCurrency(amount);
        const summaryCurr = (doc.getElementById("checkout-summary-card")?.dataset?.currency || "")
            .trim().toUpperCase();
        const baseRaw = (summaryCurr || doc.body?.dataset?.baseCurrency || "EUR").trim().toUpperCase();
        const baseCurr = /^[A-Z]{3}$/.test(baseRaw) ? baseRaw : "EUR";
        const activeRaw = (summaryCurr || doc.body?.dataset?.activeCurrency || baseCurr).trim().toUpperCase();
        const curr = /^[A-Z]{3}$/.test(activeRaw) ? activeRaw : baseCurr;
        const rate = Number.parseFloat(doc.body?.dataset?.activeRate || "1") || 1;
        const safeAmount = Number.isFinite(amount) ? amount : 0;
        const converted = curr === baseCurr || rate <= 0 ? safeAmount : (safeAmount / rate);
        const [intPart, decPart] = converted.toFixed(2).split(".");
        return intPart.replace(/\B(?=(\d{3})+(?!\d))/g, " ") + "," + decPart + " " + curr;
    }

    function readCheckoutCsrf() {
        if (typeof H().readCsrf === "function") return H().readCsrf();
        return doc.querySelector('input[name="_csrf"]')?.value
            || doc.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    }

    function bindToggle(id, handler) {
        const el = getInput(id);
        if (!el) return;
        el.addEventListener("change", () => handler(el.checked));
        handler(el.checked);
    }

    function initCheckout() {
        bindToggle("invoice-toggle", toggleInvoiceFields);
        const sameToggle = getInput("same-shipping-address-toggle");
        if (sameToggle) {
            sameToggle.addEventListener("change", () => syncCompanyAddressToDelivery(sameToggle.checked));
            bindCompanyAddressInputs();
        }
        bindToggle("create-account-toggle", toggleCreateAccountFields);

        ["postal-code-input", "company-postal-input"].forEach((id) => {
            const el = getInput(id);
            el?.addEventListener("input", () => formatPostalCode(el));
        });

        const countrySel = getSelect("country-select");
        if (countrySel) {
            countrySel.addEventListener("change", () => {
                const dPost = getInput("postal-code-input");
                if (dPost?.value) formatPostalCode(dPost);
                syncShippingCountryEligibility(countrySel.value);
                triggerTaxRecalculation();
            });
            syncShippingCountryEligibility(countrySel.value);
        }
        getSelect("company-country-select")?.addEventListener("change", () => {
            const cPost = getInput("company-postal-input");
            if (cPost?.value) formatPostalCode(cPost);
        });
        getInput("vat-id-input")?.addEventListener("blur", triggerTaxRecalculation);

        setupShippingRadios();
        setupPaymentRadios();
        setupCouponHandlers();
        updateSelectableCards();

        H().bindAddressCards?.();
        H().bindLockerQuickPicks?.();
        H().bindCheckoutAccountPasswordAndValidation?.();
        doc.getElementById("nip-lookup-btn")?.addEventListener("click", () => {
            const vatEl = doc.getElementById("vat-id-input");
            if (vatEl) H().lookupCompanyByNip?.(vatEl.value);
        });
    }

    function parseAllowedCountries(raw) {
        if (!raw?.startsWith("[")) return [];
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch { return []; }
    }

    function syncShippingCountryEligibility(countryCode) {
        const cc = (countryCode || "").trim().toUpperCase();
        let firstAllowed = null;
        let needReselect = false;
        queryInputs('input[name="shipping_method"]').forEach((radio) => {
            const allowed = parseAllowedCountries(radio.dataset?.allowedCountries || "");
            const eligible = allowed.length === 0 || cc === "" || allowed.includes(cc);
            radio.disabled = !eligible;
            radio.closest("label.card")?.classList.toggle("d-none", !eligible);
            if (eligible && !firstAllowed) firstAllowed = radio;
            if (!eligible && radio.checked) {
                radio.checked = false;
                needReselect = true;
            }
        });
        if (needReselect && firstAllowed) {
            firstAllowed.checked = true;
            updateLockerVisibility(isLockerRadio(firstAllowed));
        }
        updateSelectableCards();
    }

    function toggleCreateAccountFields(isChecked) {
        doc.getElementById("create-account-fields")?.classList.toggle("d-none", !isChecked);
        const passInput = getInput("account-password-input");
        if (passInput) {
            setRequired(passInput, Boolean(isChecked));
            if (!isChecked) {
                passInput.classList.remove("is-invalid", "is-valid");
                passInput.removeAttribute("aria-invalid");
                passInput.value = "";
                doc.getElementById("account-password-feedback")?.classList.add("d-none");
            }
        }
        H().evaluateAccountPassword?.(false);
        H().showClientErrorBanner?.("");
    }

    function setupShippingRadios() {
        queryInputs('input[name="shipping_method"]').forEach((radio) => {
            radio.addEventListener("change", () => {
                const cost = Number.parseFloat(radio.dataset?.shipCost || "");
                setAmountById("shipping-cost-display", Number.isFinite(cost) ? cost : 0.0);
                updateLockerVisibility(isLockerRadio(radio));
                updateSelectableCards();
                triggerTaxRecalculation();
            });
            if (radio.checked && isLockerRadio(radio)) updateLockerVisibility(true);
        });
    }

    function setupPaymentRadios() {
        queryInputs('input[name="payment_method"]').forEach((radio) => {
            radio.addEventListener("change", () => {
                const fee = Number.parseFloat(radio.dataset?.paymentSurcharge || "0");
                updatePaymentSurchargeDisplay(Number.isFinite(fee) ? fee : 0.0);
                updateSelectableCards();
                triggerTaxRecalculation();
            });
        });
    }

    function updatePaymentSurchargeDisplay(fee) {
        doc.getElementById("payment-surcharge-row")?.classList.toggle("d-none", fee <= 0);
        setAmountById("payment-surcharge-display", Math.max(0, fee));
    }

    function updateLockerVisibility(isLocker) {
        const box = doc.getElementById("locker-code-box");
        if (!box) return;
        box.classList.toggle("d-none", !isLocker);
        setRequired(getInput("locker-code-input"), Boolean(isLocker));
    }

    function updateSelectableCards() {
        queryInputs('input[name="shipping_method"], input[name="payment_method"]').forEach((input) => {
            input.closest("label.card")?.classList.toggle("is-selected", input.checked);
        });
    }

    function bindCompanyAddressInputs() {
        [
            "company-street-input", "company-building-input", "company-apartment-input",
            "company-postal-input", "company-city-input", "company-country-select",
        ].forEach((id) => {
            doc.getElementById(id)?.addEventListener("input", () => {
                if (getInput("same-shipping-address-toggle")?.checked) syncCompanyAddressToDelivery(true);
            });
        });
    }

    function copyCompanyStreetToDelivery() {
        const cStreet = getInput("company-street-input");
        const dStreet = getInput("street-input");
        if (!cStreet || !dStreet) return;
        const bld = getInput("company-building-input")?.value.trim() || "";
        const apt = getInput("company-apartment-input")?.value.trim() || "";
        const dBld = getInput("building-number-input");
        if (dBld) {
            dStreet.value = cStreet.value.trim();
            dBld.value = bld;
            const dApt = getInput("apartment-number-input");
            if (dApt) dApt.value = apt;
            return;
        }
        dStreet.value = [cStreet.value.trim(), bld].filter(Boolean).join(" ") + (apt ? "/" + apt : "");
    }

    function syncCompanyAddressToDelivery(isSame) {
        if (!isSame) return;
        copyCompanyStreetToDelivery();
        [
            ["company-postal-input", "postal-code-input"],
            ["company-city-input", "city-input"],
        ].forEach(([srcId, dstId]) => {
            const val = getInput(srcId)?.value.trim() || "";
            const dst = getInput(dstId);
            if (dst && val) dst.value = val;
        });
        const cCountry = getSelect("company-country-select")?.value;
        const dCountry = getSelect("country-select");
        if (dCountry && cCountry) {
            dCountry.value = cCountry;
            syncShippingCountryEligibility(cCountry);
            triggerTaxRecalculation();
        }
    }

    function toggleInvoiceFields(isChecked) {
        const isB2b = Boolean(isChecked);
        const digWrap = doc.getElementById("checkout-digital-consent-wrap");
        const digChk = doc.getElementById("checkout-digital-consent");
        if (digWrap && digChk) {
            digWrap.classList.toggle("d-none", isB2b);
            digChk.disabled = isB2b;
            digChk.required = !isB2b;
        }
        const b2bBox = doc.getElementById("b2b-fields");
        const orderTypeInput = getInput("order-type-input");
        if (!b2bBox || !orderTypeInput) return;
        orderTypeInput.value = isB2b ? "b2b" : "b2c";
        b2bBox.classList.toggle("d-none", !isB2b);
        [
            "vat-id-input", "company-name-input", "company-street-input",
            "company-building-input", "company-postal-input", "company-city-input",
        ].forEach((id) => setRequired(doc.getElementById(id), isB2b));
        if (isB2b) syncCompanyAddressToDelivery(true);
        triggerTaxRecalculation();
    }

    function formatPostalCode(input) {
        const selId = input.id === "company-postal-input" ? "company-country-select" : "country-select";
        if ((getSelect(selId)?.value || "").toUpperCase() !== "PL") {
            input.value = input.value.replace(/[^A-Za-z0-9 \-]/g, "").slice(0, 10);
            return;
        }
        const val = input.value.replace(/\D/g, "");
        input.value = val.length > 2 ? val.substring(0, 2) + "-" + val.substring(2, 5) : val;
    }

    function setupCouponHandlers() {
        doc.getElementById("apply-coupon-btn")?.addEventListener("click", triggerTaxRecalculation);
        const couponInput = getInput("coupon-code-input");
        if (!couponInput) return;
        couponInput.addEventListener("keydown", (e) => {
            if (e.key === "Enter") { e.preventDefault(); triggerTaxRecalculation(); }
        });
        doc.querySelectorAll("[data-coupon-chip]").forEach((chip) => {
            chip.addEventListener("click", () => {
                const code = chip.getAttribute("data-coupon-chip") || "";
                if (code) { couponInput.value = code; triggerTaxRecalculation(); }
            });
        });
    }

    function triggerTaxRecalculation() {
        if (!doc.getElementById("checkout-form")) return;
        const csrfToken = readCheckoutCsrf();
        const q = (s) => doc.querySelector(s);
        const shipEl = q('input[name="shipping_method"]:checked') || q('input[name="shipping_method"]');
        const payEl = q('input[name="payment_method"]:checked') || q('input[name="payment_method"]');
        const activeCurr = (doc.getElementById("checkout-summary-card")?.dataset?.currency
            || doc.body?.dataset?.activeCurrency || "").trim().toUpperCase();
        globalScope.fetch("/shop/checkout/recalculate", {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-CSRF-Token": csrfToken,
            },
            body: JSON.stringify({
                _csrf: csrfToken, order_type: getInput("order-type-input")?.value || "b2c",
                country: getSelect("country-select")?.value || "", vat_id: getInput("vat-id-input")?.value || "",
                shipping_method: shipEl?.value || "courier", payment_method: payEl?.value || "transfer",
                coupon_code: (getInput("coupon-code-input")?.value || "").trim(), currency: activeCurr,
            }),
        })
            .then((res) => (res.ok ? res.json() : null))
            .then((data) => { if (data) updateSummaryDisplays(data); })
            .catch((err) => globalScope.AmmonlyDebug?.(err));
    }

    function setAmountById(id, numVal) {
        const el = doc.getElementById(id);
        if (!el || typeof numVal !== "number") return;
        if (el.dataset) el.dataset.priceFixed = String(numVal);
        el.textContent = formatStoreCurrency(numVal);
    }

    function renderTaxBreakdownRows(rows) {
        const box = doc.getElementById("tax-breakdown-rows");
        if (!box || !Array.isArray(rows)) return;
        while (box.firstChild) box.firstChild.remove();
        rows.forEach((tb) => {
            const rate = Number(tb?.rate_percent ?? 0);
            const taxAmt = Number(tb?.tax_amount ?? 0);
            const row = Object.assign(doc.createElement("div"), {
                className: "d-flex justify-content-between tabular-nums",
            });
            const lbl = Object.assign(doc.createElement("span"), {
                textContent: `VAT ${rate.toFixed(rate % 1 === 0 ? 0 : 2)}%`,
            });
            const val = Object.assign(doc.createElement("span"), { textContent: formatStoreCurrency(taxAmt) });
            if (val.dataset) val.dataset.priceFixed = String(taxAmt);
            row.append(lbl, val);
            box.appendChild(row);
        });
    }

    function syncCouponDisplayElements(data) {
        const row = doc.getElementById("coupon-discount-row");
        const disp = doc.getElementById("coupon-discount-display");
        if (row && disp) {
            const hasDisc = Boolean(
                data.coupon_valid && typeof data.coupon_discount === "number" && data.coupon_discount > 0
            );
            row.classList.toggle("d-none", !hasDisc);
            if (hasDisc) {
                if (disp.dataset) disp.dataset.priceFixed = String(data.coupon_discount);
                disp.textContent = "-" + formatStoreCurrency(data.coupon_discount);
            }
        }
        const fb = doc.getElementById("coupon-feedback-message");
        if (!fb) return;
        if (data.coupon_message) {
            fb.textContent = data.coupon_message;
            fb.classList.remove("d-none", "text-success", "text-danger");
            fb.classList.add(data.coupon_valid ? "text-success" : "text-danger");
        } else if (!data.coupon_code) {
            fb.textContent = "";
            fb.classList.add("d-none");
        }
    }

    function updateSummaryDisplays(data) {
        setAmountById("total-gross-display", data.total_gross);
        setAmountById("mobile-total-gross-display", data.total_gross);
        setAmountById("vat-amount-display", data.total_tax);
        setAmountById("subtotal-net-display", data.subtotal_net);
        renderTaxBreakdownRows(data.tax_breakdown);
        const shipEl = doc.getElementById("shipping-cost-display");
        if (shipEl) {
            const rawShip = typeof data.shipping_gross === "number" ? data.shipping_gross : 0;
            if (shipEl.dataset) shipEl.dataset.priceFixed = String(rawShip);
            shipEl.textContent = data.is_free_shipping
                ? formatStoreCurrency(0) + " (" + __t("Free shipping") + ")"
                : formatStoreCurrency(rawShip);
        }
        if (typeof data.payment_surcharge_gross === "number") {
            updatePaymentSurchargeDisplay(data.payment_surcharge_gross);
        }
        syncCouponDisplayElements(data);
        const legalNoteEl = doc.getElementById("legal-tax-note");
        if (legalNoteEl) {
            legalNoteEl.textContent = data.legal_exemption_note || "";
            legalNoteEl.classList.toggle("d-none", !data.legal_exemption_note);
        }
    }

    globalScope.AmmonlyShopCheckout = {
        initCheckout, formatStoreCurrency, triggerTaxRecalculation, toggleInvoiceFields, syncCompanyAddressToDelivery,
    };

    if (doc.readyState === "loading") doc.addEventListener("DOMContentLoaded", initCheckout);
    else initCheckout();
})(globalThis);
