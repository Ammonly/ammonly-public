/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/line-items/line-items-catalog-suggest.js
 * @description Catalog autocompletion and modal selection for quotes and order items.
 */

(() => {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    let suggestDropdownEl = null;
    let activeSuggestSelectedIndex = -1;
    let activeSuggestMatches = [];

    const readAttr = (d, key, fallback = "") => d[key] || fallback;

    function mapCatalogRowDataset(row) {
        const d = row.dataset;
        const name = readAttr(d, "name");
        const sku = readAttr(d, "sku");
        const barcode = readAttr(d, "barcode");
        const type = readAttr(d, "type", "product");

        return {
            id: readAttr(d, "id"),
            name,
            sku,
            barcode,
            price: readAttr(d, "price", "0.00"),
            purchasePrice: readAttr(d, "purchasePrice", "0.00"),
            stock: readAttr(d, "stock", "0"),
            minStock: readAttr(d, "minStock", "0"),
            unit: readAttr(d, "unit", "szt"),
            quantityFormat: readAttr(d, "quantityFormat", "decimal_2"),
            tax: readAttr(d, "tax", "23"),
            taxId: readAttr(d, "taxId"),
            taxCode: readAttr(d, "taxCode"),
            taxRates: readAttr(d, "taxRates", "[]"),
            type,
            search: readAttr(d, "search", `${name} ${sku} ${barcode} ${type}`).toLowerCase(),
        };
    }

    /**
     * Extracts preloaded catalog items from modal in the DOM.
     *
     * @param {string} recordId
     * @return {Array<Object>}
     */
    function getCatalogItems(recordId) {
        const modal = document.getElementById(`line-items-catalog-modal-${recordId}`) ||
                      document.querySelector(".line-items-catalog-modal");
        if (!modal) {
            return [];
        }

        return Array.from(modal.querySelectorAll(".catalog-item-row"), mapCatalogRowDataset);
    }

    /**
     * Gets or creates the global typeahead suggestions dropdown element.
     *
     * @return {HTMLElement}
     */
    function getOrCreateSuggestDropdown() {
        if (!suggestDropdownEl) {
            suggestDropdownEl = document.createElement("div");
            suggestDropdownEl.id = "line-items-suggest-dropdown";
            suggestDropdownEl.className = "line-items-suggest-dropdown shadow-lg";
            document.body.appendChild(suggestDropdownEl);
        }
        return suggestDropdownEl;
    }

    /**
     * Closes the active typeahead suggestions dropdown.
     */
    function closeSuggestDropdown() {
        if (suggestDropdownEl) {
            suggestDropdownEl.style.display = "none";
            clearDomNode(suggestDropdownEl);
        }
        activeSuggestSelectedIndex = -1;
        activeSuggestMatches = [];
    }

    /**
     * Positions suggestions dropdown beneath the active input field.
     *
     * @param {HTMLElement} input
     */
    function positionSuggestDropdown(input) {
        if (!suggestDropdownEl || suggestDropdownEl.style.display === "none") {
            return;
        }
        const rect = input.getBoundingClientRect();
        const viewportWidth = document.documentElement.clientWidth || globalThis.innerWidth;
        const targetWidth = Math.max(rect.width + 380, 680);
        const maxWidth = Math.max(viewportWidth - 32, 280);
        const width = Math.min(targetWidth, maxWidth);

        let left = rect.left;
        if (left + width > viewportWidth - 16) {
            left = Math.max(16, viewportWidth - width - 16);
        }

        suggestDropdownEl.style.top = `${rect.bottom + 2}px`;
        suggestDropdownEl.style.left = `${left}px`;
        suggestDropdownEl.style.width = `${width}px`;
    }

    /**
     * Escapes HTML characters.
     *
     * @param {string} str
     * @return {string}
     */
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    /**
     * Highlights matched text in suggestion item labels.
     *
     * @param {string} text
     * @param {string} query
     * @return {string}
     */
    function highlightMatch(text, query) {
        if (!query) {
            return escapeHtml(text);
        }
        const lowerText = text.toLowerCase();
        const lowerQuery = query.toLowerCase();
        const idx = lowerText.indexOf(lowerQuery);
        if (idx === -1) {
            return escapeHtml(text);
        }
        const before = escapeHtml(text.slice(0, idx));
        const match = escapeHtml(text.slice(idx, idx + query.length));
        const after = escapeHtml(text.slice(idx + query.length));
        return `${before}<span class="line-items-suggest-highlight">${match}</span>${after}`;
    }

    /**
    /**
     * Applies selected catalog item into target row inputs.
     *
     * @param {HTMLElement} input
     * @param {Object} item
     */
    function applySuggestItem(input, item) {
        if (globalThis.AmmonlyLineItemsApply) {
            globalThis.AmmonlyLineItemsApply.applySuggestItem(input, item);
        }
        closeSuggestDropdown();
    }
    /**
     * Highlights item at given index via keyboard navigation.
     *
     * @param {number} index
     */
    function highlightSuggestIndex(index) {
        if (!suggestDropdownEl) {
            return;
        }
        const items = suggestDropdownEl.querySelectorAll(".line-items-suggest-item");
        items.forEach((it, i) => {
            it.classList.toggle("active", i === index);
        });
        activeSuggestSelectedIndex = index;
        if (index >= 0 && items[index]) {
            items[index].scrollIntoView({ block: "nearest" });
        }
    }

    /**
     * Renders autocomplete suggestions dropdown for active input.
     *
     * @param {HTMLElement} input
     * @param {Array<Object>} matches
     * @param {string} query
     */
    function renderSuggestDropdown(input, matches, query) {
        const dropdown = getOrCreateSuggestDropdown();
        activeSuggestSelectedIndex = -1;
        activeSuggestMatches = matches;

        if (matches.length === 0) {
            closeSuggestDropdown();
            return;
        }

        const wrapper = input.closest("[id^='line-items-editor-wrapper-']");
        const isQuantitative = wrapper?.dataset?.quantitative === "1";
        const usePurchasePrice = wrapper?.dataset?.usePurchasePrice === "1";
        const productLabel = wrapper?.dataset?.productLabel || "Product";
        const serviceLabel = wrapper?.dataset?.serviceLabel || "Service";
        const digitalLabel = wrapper?.dataset?.digitalLabel || "Digital";

        const typeBadges = {
            service: { cls: "bg-primary-subtle text-primary", icon: "bi-person-gear", label: serviceLabel },
            digital: { cls: "bg-purple-lt text-purple", icon: "bi-cloud-check", label: digitalLabel },
            license: { cls: "bg-purple-lt text-purple", icon: "bi-key", label: digitalLabel },
        };
        const defaultBadge = { cls: "bg-secondary-subtle text-secondary", icon: "bi-box-seam", label: productLabel };

        let html = '<div class="list-group list-group-flush w-100">';
        matches.forEach((item, idx) => {
            const badge = typeBadges[item.type] || defaultBadge;
            const highlightedName = highlightMatch(item.name, query);
            const skuHtml = item.sku
                ? '<span class="font-monospace text-muted">SKU: ' + escapeHtml(item.sku) + '</span>'
                : "";
            const taxText = item.tax ? `${escapeHtml(item.tax)}%` : "0%";
            const effectivePrice = usePurchasePrice ? (item.purchasePrice || item.price) : item.price;
            const formattedPrice = Number.parseFloat(effectivePrice || 0).toFixed(2);
            const rightColHtml = isQuantitative
                ? `<span class="badge bg-secondary-subtle text-secondary-emphasis font-monospace">`
                    + `${escapeHtml(item.unit)}</span>`
                : `<span class="fw-bold font-monospace text-primary fs-6">${formattedPrice}</span>`
                    + `<span class="text-secondary small"> / ${escapeHtml(item.unit)}</span>`;
            const vatBadgeHtml = isQuantitative
                ? ""
                : `<div><span class="badge bg-secondary-subtle text-secondary font-monospace small">`
                    + `VAT ${taxText}</span></div>`;

            html += `<button type="button" class="list-group-item list-group-item-action `
                + `line-items-suggest-item py-2 px-3 text-start w-100" data-suggest-index="${idx}">`
                + `<div class="d-flex align-items-center justify-content-between gap-3 mb-1">`
                + `<div class="d-flex align-items-center gap-2 flex-grow-1 min-w-0">`
                + `<span class="badge ${badge.cls} d-inline-flex align-items-center gap-1 flex-shrink-0">`
                + `<i class="bi ${badge.icon}"></i><span>${escapeHtml(badge.label)}</span></span>`
                + `<span class="fw-semibold text-body text-truncate">${highlightedName}</span>`
                + `</div>`
                + `<div class="d-flex align-items-baseline gap-1 flex-shrink-0 text-nowrap ms-2">`
                + `${rightColHtml}</div></div>`
                + (skuHtml || vatBadgeHtml
                    ? `<div class="d-flex align-items-center justify-content-between gap-2 text-secondary small">`
                        + `<div>${skuHtml}</div>${vatBadgeHtml}</div>`
                    : "")
                + `</button>`;
        });
        html += "</div>";

        globalThis.AmmonlyDom.setSanitizedHtml(dropdown, html);
        dropdown.style.display = "block";
        positionSuggestDropdown(input);

        const buttons = dropdown.querySelectorAll(".line-items-suggest-item");
        buttons.forEach((btn, idx) => {
            btn.addEventListener("mousedown", (e) => {
                e.preventDefault();
                applySuggestItem(input, matches[idx]);
            });
            btn.addEventListener("mouseenter", () => {
                highlightSuggestIndex(idx);
            });
        });
    }

    /**
     * Handles typing in line item name field to trigger live suggestions.
     *
     * @param {HTMLElement} input
     */
    function handleItemNameInput(input) {
        const row = input.closest(".line-items-item-row");
        const itemIdInput = row ? row.querySelector("input[name*='[item_id]']") : null;
        if (itemIdInput) {
            itemIdInput.value = "";
        }

        const query = input.value.trim().toLowerCase();
        if (query.length < 1) {
            closeSuggestDropdown();
            return;
        }

        const recordId = String(input.dataset.recordId || "");
        const allItems = getCatalogItems(recordId);
        const tokens = query.split(/\s+/).filter(Boolean);
        const matches = allItems.filter((item) => {
            return tokens.every((token) => item.search.includes(token));
        }).slice(0, 8);

        if (matches.length === 0) {
            closeSuggestDropdown();
        } else {
            renderSuggestDropdown(input, matches, query);
        }
    }

    /**
     * Handles keyboard navigation (arrows, Enter, Esc) in suggestions dropdown.
     *
     * @param {KeyboardEvent} event
     * @param {HTMLElement} input
     */
    function handleItemNameKeyDown(event, input) {
        if (!suggestDropdownEl || suggestDropdownEl.style.display === "none") {
            return;
        }

        if (event.key === "ArrowDown") {
            event.preventDefault();
            const nextIdx = activeSuggestSelectedIndex < activeSuggestMatches.length - 1
                ? activeSuggestSelectedIndex + 1
                : 0;
            highlightSuggestIndex(nextIdx);
        } else if (event.key === "ArrowUp") {
            event.preventDefault();
            const prevIdx = activeSuggestSelectedIndex > 0
                ? activeSuggestSelectedIndex - 1
                : activeSuggestMatches.length - 1;
            highlightSuggestIndex(prevIdx);
        } else if (event.key === "Enter") {
            if (activeSuggestSelectedIndex >= 0 && activeSuggestMatches[activeSuggestSelectedIndex]) {
                event.preventDefault();
                event.stopPropagation();
                applySuggestItem(input, activeSuggestMatches[activeSuggestSelectedIndex]);
            }
        } else if (event.key === "Escape" || event.key === "Tab") {
            closeSuggestDropdown();
        }
    }

    // Export to global namespace
    globalThis.AmmonlyLineItemsCatalog = {
        closeSuggestDropdown,
        handleItemNameInput,
        handleItemNameKeyDown,
        getCatalogItems,
    };
})();
