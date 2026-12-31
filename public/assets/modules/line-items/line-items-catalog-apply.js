/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/line-items/line-items-catalog-apply.js
 * @description Applies catalog item values into inventory line item input controls.
 */

(() => {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    function closeDropdown() {
        globalThis.AmmonlyLineItemsCatalog?.closeSuggestDropdown?.();
    }

    function applyIdentifiers(row, item) {
        const itemIdInput = row.querySelector("input[name*='[item_id]']");
        const nameInput = row.querySelector("input[name*='[item_name]']");

        if (itemIdInput && item.id) {
            itemIdInput.value = item.id;
        }
        if (nameInput) {
            nameInput.value = item.name;
        }
    }

    function applyPricing(row, item) {
        const priceInput = row.querySelector("input[name*='[unit_price]']");
        const purchaseInput = row.querySelector("input[name*='[purchase_cost]']");
        const wrapper = row.closest("[id^='line-items-editor-wrapper-']");
        const usePurchase = wrapper?.dataset?.usePurchasePrice === "1";

        if (priceInput) {
            priceInput.value = usePurchase && item.purchasePrice !== undefined ? item.purchasePrice : item.price;
        }
        if (purchaseInput && item.purchasePrice !== undefined) {
            purchaseInput.value = item.purchasePrice;
        }
    }

    function formatStockNumber(num, fmt) {
        const n = Number.isFinite(num) ? num : 0;
        return fmt === "integer" ? String(Math.round(n)) : n.toFixed(2);
    }

    function renderStockHintContent(hintEl, wrapperData, qty, fmt) {
        const stock = Number.parseFloat(hintEl.dataset.stock || "0") || 0;
        const minStock = Number.parseFloat(hintEl.dataset.minStock || "0") || 0;
        const stockLbl = wrapperData.stockLabel || "Stock";
        const minLbl = wrapperData.minStockLabel || "Min";
        const shortLbl = wrapperData.shortageLabel || "shortage";

        hintEl.classList.remove("text-warning-emphasis", "text-danger-emphasis", "text-body-secondary");
        if (wrapperData.stockHintMode === "purchase") {
            hintEl.classList.add(minStock > 0 && stock < minStock ? "text-danger-emphasis" : "text-body-secondary");
            hintEl.textContent = `${stockLbl}: ${formatStockNumber(stock, fmt)} | ${minLbl}: ${
                formatStockNumber(minStock, fmt)
            }`;
            return;
        }
        if (qty > stock) {
            hintEl.classList.add("text-warning-emphasis");
            hintEl.textContent = `${stockLbl}: ${formatStockNumber(stock, fmt)} (${shortLbl} ${
                formatStockNumber(qty - stock, fmt)
            })`;
            return;
        }
        hintEl.classList.add("text-body-secondary");
        hintEl.textContent = `${stockLbl}: ${formatStockNumber(stock, fmt)}`;
    }

    function refreshRowStockHint(row) {
        const hintEl = row?.querySelector(".item-stock-hint");
        const wrapper = row?.closest("[id^='line-items-editor-wrapper-']");
        if (!hintEl || wrapper?.dataset?.showStockHint !== "1") {
            return;
        }
        const itemId = row.querySelector("input[name*='[item_id]']")?.value || "";
        if (!itemId) {
            hintEl.classList.add("d-none");
            return;
        }
        hintEl.classList.remove("d-none");
        const qtyInp = row.querySelector(".input-item-quantity");
        const fmt = qtyInp?.dataset?.format || "decimal_2";
        const qty = Number.parseFloat(qtyInp?.value || "0") || 0;
        renderStockHintContent(hintEl, wrapper.dataset, qty, fmt);
    }

    function applyStockSnapshot(row, item) {
        const hintEl = row.querySelector(".item-stock-hint");
        if (!hintEl) {
            return;
        }
        hintEl.dataset.stock = String(item.stock ?? "0");
        hintEl.dataset.minStock = String(item.minStock ?? "0");
        hintEl.dataset.unit = String(item.unit || "pcs");
        refreshRowStockHint(row);
    }

    function applyUnitAndQuantity(row, item) {
        const unitInput = row.querySelector("input[name*='[unit]'], select[name*='[unit]']");
        const unitDisplay = row.querySelector(".item-unit-display");
        const formatInput = row.querySelector("input[name*='[quantity_format]']");
        const quantityInput = row.querySelector("input[name*='[quantity]']");

        if (unitInput) {
            unitInput.value = item.unit;
        }
        if (unitDisplay) {
            unitDisplay.textContent = item.unit;
        }
        if (formatInput && item.quantityFormat) {
            formatInput.value = item.quantityFormat;
        }
        if (quantityInput && item.quantityFormat) {
            const formatting = globalThis.AmmonlyLineItemsFormatting;
            if (formatting) {
                quantityInput.dataset.format = item.quantityFormat;
                quantityInput.step = formatting.getStepForFormat(item.quantityFormat);
                formatting.formatQuantityValue(quantityInput, item.quantityFormat);
            }
        }
    }

    function populateTaxRates(taxSelect, item) {
        try {
            const allowedRates = JSON.parse(item.taxRates);
            if (Array.isArray(allowedRates) && allowedRates.length > 0) {
                clearDomNode(taxSelect);
                allowedRates.forEach((tr) => {
                    const opt = document.createElement("option");
                    opt.value = tr.rate_percent;
                    opt.textContent = `${tr.rate_percent}% (${tr.tax_name || tr.tax_code})`;
                    if (Number(tr.rate_percent) === Number(item.tax)) {
                        opt.selected = true;
                    }
                    taxSelect.appendChild(opt);
                });
                return;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        if (item.tax) {
            taxSelect.value = item.tax;
        }
    }

    function applyTaxes(row, item) {
        const taxRateIdInput = row.querySelector("input[name*='[tax_rate_id]']");
        const taxCodeInput = row.querySelector("input[name*='[tax_code]']");
        const taxSelect = row.querySelector("select[name*='[tax_percent]']");

        if (taxRateIdInput && item.taxId) {
            taxRateIdInput.value = item.taxId;
        }
        if (taxCodeInput && item.taxCode) {
            taxCodeInput.value = item.taxCode;
        }
        if (!taxSelect) {
            return;
        }
        if (item.taxRates) {
            populateTaxRates(taxSelect, item);
        } else if (item.tax) {
            taxSelect.value = item.tax;
        }
    }

    function applyTypeAndIcon(row, item) {
        const typeInput = row.querySelector("input[name*='[item_type]']");
        const iconWrapper = row.querySelector(".item-type-icon-wrapper");

        if (typeInput) {
            typeInput.value = item.type;
        }
        if (iconWrapper) {
            let iconCls = "bi bi-box-seam text-secondary item-type-icon";
            if (item.type === "service") iconCls = "bi bi-person-gear text-primary item-type-icon";
            else if (item.type === "digital") iconCls = "bi bi-cloud-check text-purple item-type-icon";
            globalThis.AmmonlyDom.setChildren(iconWrapper, [globalThis.AmmonlyDom.icon(iconCls)]);
        }
    }

    /**
     * Applies selected catalog item into target row inputs.
     *
     * @param {HTMLElement} input
     * @param {Object} item
     */
    function applySuggestItem(input, item) {
        const row = input.closest(".line-items-item-row");
        if (!row) {
            closeDropdown();
            return;
        }

        applyIdentifiers(row, item);
        applyPricing(row, item);
        applyUnitAndQuantity(row, item);
        applyTaxes(row, item);
        applyTypeAndIcon(row, item);
        applyStockSnapshot(row, item);

        closeDropdown();
        const nameInput = row.querySelector("input[name*='[item_name]']");
        nameInput?.dispatchEvent(new Event("change", { bubbles: true }));
    }

    globalThis.AmmonlyLineItemsApply = {
        applySuggestItem,
        refreshRowStockHint,
    };
})();
