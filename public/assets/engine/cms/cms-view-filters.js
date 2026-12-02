"use strict";

/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * Lightweight client-side live filter for predefined CMS Menu Views (`category_list`,
 * `category_faq`, and `directory_cards`) across all 4 tiers. Uses pure `textContent`
 * matching with zero HTML injection sinks.
 */
(function initCmsViewFilters() {
    function applyFilter(inputEl) {
        const targetKey = inputEl.getAttribute("data-cms-filter-input") || "";
        if (!targetKey) {
            return;
        }
        const container = document.querySelector('[data-cms-filter-container="' + CSS.escape(targetKey) + '"]');
        if (!container) {
            return;
        }
        const query = String(inputEl.value || "").trim().toLowerCase();
        const items = container.querySelectorAll("[data-cms-filter-item]");
        let visibleCount = 0;

        items.forEach((item) => {
            const haystack = String(item.textContent || "").toLowerCase();
            const matched = query === "" || haystack.includes(query);
            item.classList.toggle("d-none", !matched);
            if (matched) {
                visibleCount += 1;
            }
        });

        const emptyNotice = document.querySelector('[data-cms-filter-empty="' + CSS.escape(targetKey) + '"]');
        if (emptyNotice) {
            emptyNotice.classList.toggle("d-none", visibleCount > 0 || items.length === 0);
        }
    }

    function bindAllFilters(root) {
        const scope = root && typeof root.querySelectorAll === "function" ? root : document;
        scope.querySelectorAll("[data-cms-filter-input]").forEach((inputEl) => {
            if (inputEl.dataset.cmsFilterBound === "1") {
                return;
            }
            inputEl.dataset.cmsFilterBound = "1";
            inputEl.addEventListener("input", () => applyFilter(inputEl));
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => bindAllFilters(document));
    } else {
        bindAllFilters(document);
    }

    document.addEventListener("htmx:afterSwap", (ev) => {
        bindAllFilters(ev && ev.detail && ev.detail.target ? ev.detail.target : document);
    });

    if (typeof module !== "undefined" && module.exports) {
        module.exports = { applyFilter, bindAllFilters };
    }
})();
