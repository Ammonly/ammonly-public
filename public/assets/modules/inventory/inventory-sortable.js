/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/inventory/inventory-sortable.js
 * @description Accessible drag-and-drop and keyboard reordering (WCAG 2.2 SC 2.5.7) for inventory items.
 */

(() => {
    /**
     * Initializes SortableJS drag-and-drop on all inventory item tables.
     */
    function initInventorySortables() {
        if (globalThis.Sortable === undefined) {
            return;
        }

        const tables = document.querySelectorAll(".sortable-inventory-items");
        tables.forEach((tbody) => {
            if (tbody.dataset.sortableInitialized === "true") {
                return;
            }

            globalThis.Sortable.create(tbody, {
                handle: ".cursor-grab",
                animation: 150,
                ghostClass: "bg-primary-subtle",
                onEnd: () => {
                    updateSortOrders(tbody);
                },
            });

            tbody.dataset.sortableInitialized = "true";
        });
    }

    /**
     * Updates hidden sort_order inputs after reorder.
     *
     * @param {HTMLElement} tbody
     */
    function updateSortOrders(tbody) {
        const rows = tbody.querySelectorAll(".inventory-item-row");
        rows.forEach((row, index) => {
            const sortInput = row.querySelector("input[name*='[sort_order]']");
            if (sortInput) {
                sortInput.value = (index + 1) * 10;
            }
        });
    }

    /**
     * Moves a row up or down providing an accessible single-pointer/keyboard alternative.
     *
     * @param {HTMLElement} button Move button clicked.
     * @param {boolean} moveUp True to move up, false to move down.
     */
    function moveItemRow(button, moveUp) {
        const row = button.closest(".inventory-item-row");
        if (!row) {
            return;
        }

        const tbody = row.closest(".inventory-items-tbody");
        if (!tbody) {
            return;
        }

        if (moveUp) {
            let prev = row.previousElementSibling;
            while (prev && !prev.classList.contains("inventory-item-row")) {
                prev = prev.previousElementSibling;
            }
            if (prev) {
                prev.before(row);
                updateSortOrders(tbody);
                button.focus();
            }
        } else {
            let next = row.nextElementSibling;
            while (next && !next.classList.contains("inventory-item-row")) {
                next = next.nextElementSibling;
            }
            if (next) {
                row.before(next);
                updateSortOrders(tbody);
                button.focus();
            }
        }
    }

    /**
     * Handles keyboard shortcuts (Alt+ArrowUp / Alt+ArrowDown) on rows.
     *
     * @param {KeyboardEvent} event
     */
    function handleRowKeydown(event) {
        if (!event.altKey) {
            return;
        }

        if (event.key === "ArrowUp") {
            const row = event.target.closest(".inventory-item-row");
            const btnUp = row?.querySelector(".btn-move-item-up");
            if (btnUp) {
                event.preventDefault();
                moveItemRow(btnUp, true);
            }
        } else if (event.key === "ArrowDown") {
            const row = event.target.closest(".inventory-item-row");
            const btnDown = row?.querySelector(".btn-move-item-down");
            if (btnDown) {
                event.preventDefault();
                moveItemRow(btnDown, false);
            }
        }
    }

    // Export to global namespace
    globalThis.AmmonlyInventorySortable = {
        init: initInventorySortables,
        updateSortOrders,
        moveItemRow,
        handleRowKeydown,
    };
})();
