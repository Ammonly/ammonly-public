/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/line-items/line-items-items.js
 * @description Main coordinator for line items tables in quotes and orders.
 */

(() => {
    /**
     * Applies a quick discount preset percentage to all lines in a table.
     *
     * @param {HTMLElement} button Preset button clicked.
     */
    function applyDiscountPreset(button) {
        const percent = Number.parseFloat(button.dataset.discountPreset) || 0;
        const form = button.closest("form")
            || document.querySelector(button.getAttribute("hx-include") || "");
        if (!form) {
            return;
        }

        const discountInputs = form.querySelectorAll("input[name*='[discount_percent]']");
        discountInputs.forEach((input) => {
            input.value = percent;
            input.dispatchEvent(new Event("change", { bubbles: true }));
        });
    }

    /**
     * Clears all discount percentages from the line items table.
     *
     * @param {HTMLElement} button Clear button clicked.
     */
    function clearDiscount(button) {
        const form = button.closest("form")
            || document.querySelector(button.getAttribute("hx-include") || "");
        if (!form) {
            return;
        }

        const discountInputs = form.querySelectorAll("input[name*='[discount_percent]']");
        discountInputs.forEach((input) => {
            input.value = "0";
            input.dispatchEvent(new Event("change", { bubbles: true }));
        });
    }

    /**
     * Toggles visibility of items belonging to a collapsible group section.
     *
     * @param {HTMLElement} target Button clicked.
     */
    function handleGroupToggleClick(target) {
        const btn = target.closest(".btn-toggle-group-collapse");
        if (!btn) {
            return;
        }

        const groupTarget = btn.dataset.groupTarget;
        if (!groupTarget) {
            return;
        }

        const groupRows = document.querySelectorAll(`.group-member-${groupTarget}`);
        const chevron = btn.querySelector(".line-items-group-chevron");
        const isCollapsed = btn.classList.contains("collapsed");

        groupRows.forEach((row) => {
            row.classList.toggle("d-none", !isCollapsed);
        });

        btn.classList.toggle("collapsed", !isCollapsed);
        if (chevron) {
            chevron.classList.toggle("bi-chevron-down", isCollapsed);
            chevron.classList.toggle("bi-chevron-right", !isCollapsed);
        }
    }

    function tryHandleQuickQuantitativeClick(event, target) {
        const quickOps = globalThis.AmmonlyLineItemsQuickOps;
        if (!quickOps?.isQuantitativeWrapper(target)) {
            return false;
        }
        const quickAddBtn = target.closest("[data-quick-add-type]");
        if (quickAddBtn) {
            event.preventDefault();
            quickOps.addQuickItemRow(quickAddBtn, quickAddBtn.dataset.quickAddType || "product");
            return true;
        }
        const quickGroupBtn = target.closest("[data-quick-add-group]");
        if (quickGroupBtn) {
            event.preventDefault();
            quickOps.addQuickGroup(quickGroupBtn);
            return true;
        }
        const quickRemoveBtn = target.closest(".btn-remove-item-row");
        if (quickRemoveBtn) {
            event.preventDefault();
            quickOps.removeQuickRow(quickRemoveBtn);
            return true;
        }
        return false;
    }

    function handleModalCatalogClicks(event, target) {
        const clearFilterBtn = target.closest(".btn-clear-catalog-filter");
        if (clearFilterBtn) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsModal?.clearCatalogFilter(clearFilterBtn);
            return;
        }
        const selectBtn = target.closest(".catalog-item-row") || target.closest(".btn-pick-catalog-item");
        if (selectBtn?.closest(".line-items-catalog-modal")) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsModal?.selectCatalogItem(selectBtn);
            return;
        }
        const catalogBtn = target.closest(".btn-open-catalog-modal") || target.closest(".btn-select-catalog-item");
        if (catalogBtn && !catalogBtn.closest(".line-items-catalog-modal")) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsModal?.openCatalogModal(catalogBtn);
        }
    }

    /**
     * Handles document click events delegation for inventory actions.
     *
     * @param {MouseEvent} event
     */
    function handleDocumentClicks(event) {
        const target = event.target;
        if (!target || !(target instanceof HTMLElement)) {
            return;
        }
        const moveUpBtn = target.closest(".btn-move-item-up");
        if (moveUpBtn) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsSortable?.moveItemRow(moveUpBtn, true);
            return;
        }
        const moveDownBtn = target.closest(".btn-move-item-down");
        if (moveDownBtn) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsSortable?.moveItemRow(moveDownBtn, false);
            return;
        }
        const fsBtn = target.closest(".btn-line-items-toggle-fullscreen");
        if (fsBtn) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsFullscreen?.toggleFullscreen(fsBtn);
            return;
        }
        const discountPresetBtn = target.closest("[data-discount-preset]");
        if (discountPresetBtn) {
            event.preventDefault();
            applyDiscountPreset(discountPresetBtn);
            return;
        }
        const clearDiscountBtn = target.closest(".btn-clear-discount");
        if (clearDiscountBtn) {
            event.preventDefault();
            clearDiscount(clearDiscountBtn);
            return;
        }
        const toggleCommentsBtn = target.closest(".btn-line-items-toggle-all-comments");
        if (toggleCommentsBtn) {
            event.preventDefault();
            globalThis.AmmonlyLineItemsQuickOps?.toggleAllComments(toggleCommentsBtn);
            return;
        }
        if (tryHandleQuickQuantitativeClick(event, target)) {
            return;
        }
        if (target.closest(".btn-toggle-group-collapse")) {
            event.preventDefault();
            handleGroupToggleClick(target);
            return;
        }
        handleModalCatalogClicks(event, target);
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    // Attach DOM and HTMX lifecycle listeners
    document.addEventListener("DOMContentLoaded", () => {
        globalThis.AmmonlyLineItemsSortable?.init();
        globalThis.AmmonlyLineItemsFullscreen?.restoreFullscreenState();
        globalThis.AmmonlyLineItemsCurrency?.init();

        document.addEventListener("click", (event) => {
            const target = event.target;
            if (target instanceof HTMLElement && !target.closest("#line-items-suggest-dropdown")
                && !target.closest(".input-item-name")) {
                globalThis.AmmonlyLineItemsCatalog?.closeSuggestDropdown();
            }
            handleDocumentClicks(event);
        });

        document.addEventListener("input", (event) => {
            const target = event.target;
            if (target instanceof HTMLElement) {
                if (target.classList.contains("input-item-name")) {
                    globalThis.AmmonlyLineItemsCatalog?.handleItemNameInput(target);
                    globalThis.AmmonlyLineItemsApply?.refreshRowStockHint?.(target.closest(".line-items-item-row"));
                } else if (
                    target.classList.contains("catalog-search-input")
                    || target.classList.contains("line-items-catalog-filter-input")
                ) {
                    globalThis.AmmonlyLineItemsModal?.handleCatalogFilter(event);
                } else if (target.classList.contains("input-item-quantity")) {
                    const wrapper = target.closest("[id^='line-items-editor-wrapper-']");
                    globalThis.AmmonlyLineItemsQuickOps?.recalculateQuantitativeTotals(wrapper);
                    globalThis.AmmonlyLineItemsApply?.refreshRowStockHint?.(target.closest(".line-items-item-row"));
                }
            }
        });

        document.addEventListener("change", (event) => {
            const target = event.target;
            if (target instanceof HTMLElement && target.classList.contains("input-item-quantity")) {
                const wrapper = target.closest("[id^='line-items-editor-wrapper-']");
                globalThis.AmmonlyLineItemsQuickOps?.recalculateQuantitativeTotals(wrapper);
                globalThis.AmmonlyLineItemsApply?.refreshRowStockHint?.(target.closest(".line-items-item-row"));
            }
        });

        registerScopedKeydown("inventory_items", (event) => {
            const target = event.target;
            if (target instanceof HTMLElement && target.classList.contains("input-item-name")) {
                globalThis.AmmonlyLineItemsCatalog?.handleItemNameKeyDown(event, target);
            }
            globalThis.AmmonlyLineItemsSortable?.handleRowKeydown(event);
        });

        document.addEventListener("blur", (event) => {
            const target = event.target;
            if (target instanceof HTMLInputElement && target.classList.contains("input-item-quantity")) {
                const row = target.closest(".line-items-item-row");
                const formatInput = row ? row.querySelector("input[name*='[quantity_format]']") : null;
                const format = target.dataset.format || formatInput?.value || "decimal_2";
                globalThis.AmmonlyLineItemsFormatting?.formatQuantityValue(target, format);
            }
        }, true);
    });

    // Re-initialize after HTMX content replacement
    document.body.addEventListener("htmx:afterOnLoad", () => {
        globalThis.AmmonlyLineItemsSortable?.init();
        globalThis.AmmonlyLineItemsFullscreen?.restoreFullscreenState();
        globalThis.AmmonlyLineItemsFullscreen?.cleanupOrphanedBackdrops();
    });
})();
