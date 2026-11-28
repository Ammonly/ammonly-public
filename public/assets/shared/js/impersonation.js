/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/impersonation.js
 * @description Client-side interaction handlers for user impersonation switcher and live filter.
 */
(() => {
    "use strict";

    /**
     * Initializes user impersonation search filter inside modal.
     */
    function initUserSwitchFilter() {
        const searchInput = document.getElementById("userSwitchSearchInput");
        const listContainer = document.getElementById("userSwitchModalList");

        if (!searchInput || !listContainer) {
            return;
        }

        const items = listContainer.querySelectorAll(".user-switch-item");

        searchInput.addEventListener("input", () => {
            const query = searchInput.value.trim().toLowerCase();

            items.forEach((item) => {
                const text = item.dataset.searchText || "";
                if (query === "" || text.includes(query)) {
                    item.classList.remove("d-none");
                } else {
                    item.classList.add("d-none");
                }
            });
        });

        // Reset search field when modal is hidden
        const modal = document.getElementById("userSwitchModal");
        if (modal) {
            modal.addEventListener("hidden.bs.modal", () => {
                searchInput.value = "";
                items.forEach((item) => item.classList.remove("d-none"));
            });

            modal.addEventListener("shown.bs.modal", () => {
                searchInput.focus();
            });
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initUserSwitchFilter);
    } else {
        initUserSwitchFilter();
    }
})();
