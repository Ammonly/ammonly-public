/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file profile-matrix-filter.js
 * @description Keyword search, scope filtering, and accordion collapse management for profile matrix.
 * @module ProfileMatrix/Filter
 */

(function () {
    function filterSectionHeaders(container, scope) {
        const sectionHeaders = container.querySelectorAll(".profiles-matrix__section-header");
        for (const sh of sectionHeaders) {
            const sScope = sh.dataset.sectionScope;
            sh.style.display = (scope === "all" || scope === sScope) ? "" : "none";
        }
    }

    function isModuleRowVisible(row, q, scope) {
        const rowScope = row.dataset.scope || "admin";
        const matchesScope = scope === "all" || scope === rowScope;
        const matchesText = q === "" || row.textContent.toLowerCase().includes(q);
        return matchesScope && matchesText;
    }

    function applyCombinedFilter(container, searchVal, activeScope) {
        const q = (searchVal || "").trim().toLowerCase();
        const scope = activeScope || "all";
        filterSectionHeaders(container, scope);

        const moduleRows = container.querySelectorAll(".profiles-matrix__module-row");
        for (const row of moduleRows) {
            const display = isModuleRowVisible(row, q, scope) ? "" : "none";
            row.style.display = display;
            const fieldsRow = row.nextElementSibling;
            if (fieldsRow?.classList?.contains("profiles-matrix__fields-row")) {
                fieldsRow.style.display = display;
            }
        }
    }

    function toggleAllAccordions(container, btnExpandAll) {
        const collapses = Array.from(container.querySelectorAll(".profiles-matrix__fields-cell .collapse"));
        const anyClosed = collapses.some((c) => !c.classList.contains("show"));

        for (const c of collapses) {
            const trFields = c.closest(".profiles-matrix__fields-row");
            const modRow = trFields?.previousElementSibling;
            const btn = modRow?.querySelector(".profiles-matrix__accordion-btn");
            trFields?.classList.toggle("is-open", anyClosed);
            modRow?.classList.toggle("is-expanded", anyClosed);
            btn?.setAttribute("aria-expanded", String(anyClosed));
            c.classList.toggle("show", anyClosed);
        }

        globalThis.AmmonlyProfileMatrixSync?.updateExpandAllIcon(btnExpandAll, container);
        globalThis.AmmonlyProfileMatrixSync?.realignAllGliders(container);
    }

    function handleScopeFilterClick(container, btn, onFilterChange) {
        const scope = btn.dataset.scope || "all";
        const scopeButtons = container.querySelectorAll(".profiles-matrix__scope-btn");
        for (const b of scopeButtons) {
            const isActive = b === btn;
            b.classList.toggle("active", isActive);
            b.setAttribute("aria-pressed", isActive ? "true" : "false");
        }
        if (typeof onFilterChange === "function") {
            onFilterChange(scope);
        }
    }

    globalThis.AmmonlyProfileMatrixFilter = {
        applyCombinedFilter,
        toggleAllAccordions,
        handleScopeFilterClick
    };
})();
