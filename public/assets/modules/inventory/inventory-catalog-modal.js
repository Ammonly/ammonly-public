/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/inventory/inventory-catalog-modal.js
 * @description Catalog items selection modal dialog handling for quotes and orders.
 */

(() => {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    /**
     * Opens catalog item selection modal for a specific line item row.
     *
     * @param {HTMLElement} button
     */
    function openCatalogModal(button) {
        const row = button.closest(".inventory-item-row");
        const recordId = button.dataset.recordId || "";
        const modal = document.getElementById(`inventory-catalog-modal-${recordId}`) ||
                      document.querySelector(".inventory-catalog-modal");

        if (!modal) {
            return;
        }

        if (row) {
            const rowIndex = row.dataset.index || "";
            modal.dataset.targetRowIndex = rowIndex;
        } else {
            delete modal.dataset.targetRowIndex;
        }

        if (globalThis.bootstrap !== undefined) {
            const bsModal = globalThis.bootstrap.Modal.getOrCreateInstance(modal);
            bsModal.show();
        }
    }

    function applyItemIdentifiers(targetRow, row) {
        const itemIdInput = targetRow.querySelector("input[name*='[item_id]']");
        const nameInput = targetRow.querySelector("input[name*='[item_name]']");
        const typeInput = targetRow.querySelector("input[name*='[item_type]']");
        const iconWrapper = targetRow.querySelector(".item-type-icon-wrapper");

        if (itemIdInput && row.dataset.id) {
            itemIdInput.value = row.dataset.id;
        }
        if (nameInput && row.dataset.name) {
            nameInput.value = row.dataset.name;
        }
        if (typeInput && row.dataset.type) {
            typeInput.value = row.dataset.type;
        }
        if (iconWrapper && row.dataset.type) {
            if (row.dataset.type === "service") {
                iconWrapper.innerHTML = '<i class="bi bi-person-gear text-primary item-type-icon"></i>';
            } else if (row.dataset.type === "digital") {
                iconWrapper.innerHTML = '<i class="bi bi-cloud-check text-purple item-type-icon"></i>';
            } else {
                iconWrapper.innerHTML = '<i class="bi bi-box-seam text-secondary item-type-icon"></i>';
            }
        }
    }

    function applyItemPricing(targetRow, row) {
        const priceInput = targetRow.querySelector("input[name*='[unit_price]']");
        const purchaseInput = targetRow.querySelector("input[name*='[purchase_cost]']");

        if (priceInput && row.dataset.price) {
            priceInput.value = row.dataset.price;
        }
        if (purchaseInput && row.dataset.purchasePrice) {
            purchaseInput.value = row.dataset.purchasePrice;
        }
    }

    function applyItemUnitAndQuantity(targetRow, row) {
        const unitInput = targetRow.querySelector("input[name*='[unit]'], select[name*='[unit]']");
        const unitDisplay = targetRow.querySelector(".item-unit-display");
        const formatInput = targetRow.querySelector("input[name*='[quantity_format]']");
        const quantityInput = targetRow.querySelector("input[name*='[quantity]']");

        if (unitInput && row.dataset.unit) {
            unitInput.value = row.dataset.unit;
        }
        if (unitDisplay && row.dataset.unit) {
            unitDisplay.textContent = row.dataset.unit;
        }
        if (formatInput && row.dataset.quantityFormat) {
            formatInput.value = row.dataset.quantityFormat;
        }
        if (quantityInput && row.dataset.quantityFormat) {
            const formatting = globalThis.AmmonlyInventoryFormatting;
            quantityInput.dataset.format = row.dataset.quantityFormat;
            if (formatting) {
                quantityInput.step = formatting.getStepForFormat(row.dataset.quantityFormat);
                formatting.formatQuantityValue(quantityInput, row.dataset.quantityFormat);
            }
        }
    }

    function populateTaxOptions(taxSelect, row) {
        try {
            const allowedRates = JSON.parse(row.dataset.taxRates);
            if (Array.isArray(allowedRates) && allowedRates.length > 0) {
                clearDomNode(taxSelect);
                allowedRates.forEach((tr) => {
                    const opt = document.createElement("option");
                    opt.value = tr.rate_percent;
                    opt.textContent = `${tr.rate_percent}% (${tr.tax_name || tr.tax_code})`;
                    if (Number(tr.rate_percent) === Number(row.dataset.tax)) {
                        opt.selected = true;
                    }
                    taxSelect.appendChild(opt);
                });
                return;
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        if (row.dataset.tax) {
            taxSelect.value = row.dataset.tax;
        }
    }

    function applyItemTaxes(targetRow, row) {
        const taxRateIdInput = targetRow.querySelector("input[name*='[tax_rate_id]']");
        const taxCodeInput = targetRow.querySelector("input[name*='[tax_code]']");
        const taxSelect = targetRow.querySelector("select[name*='[tax_percent]']");

        if (taxRateIdInput && row.dataset.taxId) {
            taxRateIdInput.value = row.dataset.taxId;
        }
        if (taxCodeInput && row.dataset.taxCode) {
            taxCodeInput.value = row.dataset.taxCode;
        }
        if (!taxSelect) {
            return;
        }
        if (row.dataset.taxRates) {
            populateTaxOptions(taxSelect, row);
        } else if (row.dataset.tax) {
            taxSelect.value = row.dataset.tax;
        }
    }

    /**
     * Populates target row inputs with selected catalog item data.
     *
     * @param {HTMLElement} element Selected row or button in modal.
     */
    function selectCatalogItem(element) {
        const row = element.closest(".catalog-item-row") || element;
        const modal = element.closest(".modal");
        const targetRowIndex = modal ? modal.dataset.targetRowIndex : null;

        if (targetRowIndex === null || targetRowIndex === undefined) {
            return;
        }

        const targetRow = document.querySelector(`.inventory-item-row[data-index="${targetRowIndex}"]`);
        if (!targetRow) {
            return;
        }

        applyItemIdentifiers(targetRow, row);
        applyItemPricing(targetRow, row);
        applyItemUnitAndQuantity(targetRow, row);
        applyItemTaxes(targetRow, row);

        if (modal && globalThis.bootstrap !== undefined) {
            const bsModal = globalThis.bootstrap.Modal.getInstance(modal);
            if (bsModal) {
                bsModal.hide();
            }
        }

        const nameInput = targetRow.querySelector("input[name*='[item_name]']");
        nameInput?.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /**
     * Filters catalog items in modal on search input.
     *
     * @param {Event} event
     */
    function handleCatalogFilter(event) {
        const input = event.target;
        if (!input?.classList?.contains("catalog-search-input")) {
            return;
        }

        const query = input.value.trim().toLowerCase();
        const modal = input.closest(".modal");
        if (!modal) {
            return;
        }

        const rows = modal.querySelectorAll(".catalog-item-row");
        const emptyMsg = modal.querySelector(".catalog-empty-message");
        let visibleCount = 0;

        rows.forEach((row) => {
            const text = (row.dataset.search || row.textContent || "").toLowerCase();
            const matches = query === "" || text.includes(query);
            row.classList.toggle("d-none", !matches);
            if (matches) {
                visibleCount++;
            }
        });

        if (emptyMsg) {
            emptyMsg.classList.toggle("d-none", visibleCount > 0);
        }
    }

    globalThis.AmmonlyInventoryModal = {
        openCatalogModal,
        selectCatalogItem,
        handleCatalogFilter,
    };
})();
