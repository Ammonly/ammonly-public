/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/inventory/inventory-fullscreen.js
 * @description Fullscreen editor controller for line items tables in quotes and orders.
 */

(() => {
    const activeFullscreenRecords = new Set();

    /**
     * Updates fullscreen button visual state (icons, labels, classes).
     *
     * @param {HTMLElement|null} button
     * @param {boolean} isFullscreen
     * @param {string} [fallbackRecordId=""]
     */
    function updateFullscreenButtonState(button, isFullscreen, fallbackRecordId = "") {
        const recordId = String(button?.dataset?.recordId || fallbackRecordId || "");
        const selector = recordId
            ? `.btn-inventory-toggle-fullscreen[data-record-id="${recordId}"], .btn-inventory-toggle-fullscreen`
            : ".btn-inventory-toggle-fullscreen";
        const buttons = document.querySelectorAll(selector);

        buttons.forEach((btn) => {
            const icon = btn.querySelector(".btn-fs-icon") || btn.querySelector("i");
            const label = btn.querySelector(".btn-fs-label");

            btn.classList.remove("btn-outline-primary", "btn-primary");
            if (isFullscreen) {
                btn.classList.add("active", "text-primary");
                if (icon) {
                    icon.classList.remove("bi-arrows-fullscreen");
                    icon.classList.add("bi-fullscreen-exit");
                }
                if (label) {
                    label.textContent = "Exit full screen";
                }
                btn.title = "Exit full screen";
                btn.setAttribute("aria-label", "Exit full screen");
            } else {
                btn.classList.remove("active", "text-primary");
                if (icon) {
                    icon.classList.remove("bi-fullscreen-exit");
                    icon.classList.add("bi-arrows-fullscreen");
                }
                if (label) {
                    label.textContent = "Full screen";
                }
                btn.title = "Full screen";
                btn.setAttribute("aria-label", "Full screen");
            }
        });
    }

    /**
     * Cleans up orphaned modal backdrops after HTMX swaps.
     */
    function cleanupOrphanedBackdrops() {
        if (!document.body.classList.contains("inventory-fullscreen-active")) {
            document.querySelectorAll(".modal-backdrop").forEach((b) => b.remove());
            document.body.classList.remove("modal-open");
            document.body.style.removeProperty("overflow");
            document.body.style.removeProperty("padding-right");
        }
    }

    /**
     * Toggles fullscreen editor mode for an inventory items container.
     *
     * @param {HTMLElement} button Toggle button clicked.
     */
    function toggleFullscreen(button) {
        const wrapper = button.closest("[id^='inventory-editor-wrapper-']");
        const recordId = String(button.dataset.recordId || "");

        if (!wrapper) {
            return;
        }

        const isCurrentlyFullscreen = wrapper.classList.contains("inventory-fullscreen-modal");
        const willBeFullscreen = !isCurrentlyFullscreen;

        wrapper.classList.toggle("inventory-fullscreen-modal", willBeFullscreen);
        document.body.classList.toggle("inventory-fullscreen-active", willBeFullscreen);

        if (willBeFullscreen) {
            if (recordId) {
                activeFullscreenRecords.add(recordId);
            }
        } else {
            if (recordId) {
                activeFullscreenRecords.delete(recordId);
            }
            cleanupOrphanedBackdrops();
        }

        const hiddenInputs = wrapper.querySelectorAll(".input-is-fullscreen");
        hiddenInputs.forEach((input) => {
            input.value = willBeFullscreen ? "1" : "0";
        });

        updateFullscreenButtonState(button, willBeFullscreen, recordId);
    }

    /**
     * Restores fullscreen state after HTMX content replacement.
     */
    function restoreFullscreenState() {
        activeFullscreenRecords.forEach((recordId) => {
            const wrapper = document.getElementById(`inventory-editor-wrapper-${recordId}`);
            if (wrapper) {
                wrapper.classList.add("inventory-fullscreen-modal");
                document.body.classList.add("inventory-fullscreen-active");

                const btn = wrapper.querySelector(".btn-inventory-toggle-fullscreen");
                updateFullscreenButtonState(btn, true, recordId);

                const hiddenInput = wrapper.querySelector(".input-is-fullscreen");
                if (hiddenInput) {
                    hiddenInput.value = "1";
                }
            }
        });
    }

    // Export to global namespace
    globalThis.AmmonlyInventoryFullscreen = {
        toggleFullscreen,
        updateFullscreenButtonState,
        cleanupOrphanedBackdrops,
        restoreFullscreenState,
        activeFullscreenRecords,
    };
})();
