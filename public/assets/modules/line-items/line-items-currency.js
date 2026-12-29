/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/line-items/line-items-currency.js
 * @description Handles currency conversion confirmation dialog and price recalculations.
 */

(() => {
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));

    function hasFilledLineItems(form) {
        const rows = form.querySelectorAll(".line-items-item-row");
        for (const row of rows) {
            const nameInput = row.querySelector("input[name*='[item_name]']");
            const priceInput = row.querySelector("input[name*='[unit_price]']");
            const name = nameInput ? nameInput.value.trim() : "";
            const price = priceInput ? Number.parseFloat(priceInput.value) || 0 : 0;
            if (name !== "" || price > 0) {
                return true;
            }
        }
        return false;
    }

    function ensureRecalculateInput(form, value) {
        let recalcInput = form.querySelector("input[name='recalculate_currency_prices']");
        if (!recalcInput) {
            recalcInput = document.createElement("input");
            recalcInput.type = "hidden";
            recalcInput.name = "recalculate_currency_prices";
            form.appendChild(recalcInput);
        }
        recalcInput.value = value;
    }

    async function handleFallbackConfirmation(form, evt) {
        const doRecalc = await askConfirm(
            "Document contains line items. Do you want to recalculate prices using the new exchange rate?"
        );
        ensureRecalculateInput(form, doRecalc ? "1" : "0");
        evt.detail.issueRequest(true);
    }

    function openBootstrapCurrencyModal(modalEl, form, target, previousCurrency, evt) {
        const bsModal = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
        const recalcBtn = modalEl.querySelector(".btn-currency-modal-recalc");
        const keepBtn = modalEl.querySelector(".btn-currency-modal-keep");
        const cancelBtns = modalEl.querySelectorAll(".btn-currency-modal-cancel");

        let actionTaken = false;
        const controller = new AbortController();
        const { signal } = controller;

        const onRecalc = () => {
            actionTaken = true;
            controller.abort();
            bsModal.hide();
            ensureRecalculateInput(form, "1");
            evt.detail.issueRequest(true);
        };

        const onKeep = () => {
            actionTaken = true;
            controller.abort();
            bsModal.hide();
            ensureRecalculateInput(form, "0");
            evt.detail.issueRequest(true);
        };

        const onCancel = () => {
            if (actionTaken) {
                return;
            }
            actionTaken = true;
            controller.abort();
            bsModal.hide();
            target.value = previousCurrency;
        };

        recalcBtn?.addEventListener("click", onRecalc, { signal });
        keepBtn?.addEventListener("click", onKeep, { signal });
        for (const btn of cancelBtns) {
            btn.addEventListener("click", onCancel, { signal });
        }
        modalEl.addEventListener("hidden.bs.modal", () => {
            controller.abort();
            if (!actionTaken) {
                target.value = previousCurrency;
            }
        }, { once: true });

        bsModal.show();
    }

    /**
     * Intercepts HTMX requests when changing currency in group mode on filled documents.
     */
    function initCurrencyConfirmationHandler() {
        document.body.addEventListener("htmx:confirm", (evt) => {
            const target = evt.target;
            if (!target?.matches("select[name='currency'].select-line-items-currency")) {
                return;
            }

            const recordId = target.dataset.recordId || "";
            const form = target.closest("form")
                || document.querySelector(target.getAttribute("hx-include") || "");
            if (!form) {
                return;
            }

            const currencyModeSelect = form.querySelector("select[name='currency_mode']");
            const isGroupMode = !currencyModeSelect || currencyModeSelect.value === "global";
            if (!isGroupMode) {
                return;
            }

            const previousCurrency = target.dataset.previousCurrency || "";
            const newCurrency = target.value;
            if (previousCurrency === newCurrency || previousCurrency === "") {
                return;
            }

            if (!hasFilledLineItems(form)) {
                return;
            }

            evt.preventDefault();

            const modalEl = document.getElementById(`modal-currency-recalc-${recordId}`)
                || form.querySelector(".modal-currency-confirm");
            if (!modalEl || globalThis.bootstrap === undefined) {
                handleFallbackConfirmation(form, evt);
                return;
            }

            openBootstrapCurrencyModal(modalEl, form, target, previousCurrency, evt);
        });
    }

    globalThis.AmmonlyLineItemsCurrency = {
        init: initCurrencyConfirmationHandler,
    };
})();
