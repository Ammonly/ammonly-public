/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/inventory/inventory-catalog-apply.js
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
        globalThis.AmmonlyInventoryCatalog?.closeSuggestDropdown?.();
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

        if (priceInput) {
            priceInput.value = item.price;
        }
        if (purchaseInput && item.purchasePrice !== undefined) {
            purchaseInput.value = item.purchasePrice;
        }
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
            const formatting = globalThis.AmmonlyInventoryFormatting;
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
            if (item.type === "service") {
                iconWrapper.innerHTML = '<i class="bi bi-person-gear text-primary item-type-icon"></i>';
            } else if (item.type === "digital") {
                iconWrapper.innerHTML = '<i class="bi bi-cloud-check text-purple item-type-icon"></i>';
            } else {
                iconWrapper.innerHTML = '<i class="bi bi-box-seam text-secondary item-type-icon"></i>';
            }
        }
    }

    /**
     * Applies selected catalog item into target row inputs.
     *
     * @param {HTMLElement} input
     * @param {Object} item
     */
    function applySuggestItem(input, item) {
        const row = input.closest(".inventory-item-row");
        if (!row) {
            closeDropdown();
            return;
        }

        applyIdentifiers(row, item);
        applyPricing(row, item);
        applyUnitAndQuantity(row, item);
        applyTaxes(row, item);
        applyTypeAndIcon(row, item);

        closeDropdown();
        const nameInput = row.querySelector("input[name*='[item_name]']");
        nameInput?.dispatchEvent(new Event("change", { bubbles: true }));
    }

    globalThis.AmmonlyInventoryApply = {
        applySuggestItem,
    };
})();
