/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file access-rules-pagination.js
 * @description Live search, filtering, and pagination controller for the Access Rules dialog table.
 * @module Access/RulesPagination
 */

(() => {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    /**
     * Renders pagination numeric buttons and next/prev controls.
     *
     * @param {HTMLElement|null} paginationNav Nav element.
     * @param {number} totalPages Total number of pages.
     * @param {number} activePage Current page number.
     * @param {Function} onPageChange Callback when page is switched.
     */
    function renderPaginationControls(paginationNav, totalPages, activePage, onPageChange) {
        if (!paginationNav) {
            return;
        }
        if (totalPages <= 1) {
            clearDomNode(paginationNav);
            return;
        }

        let html = "";
        const prevDisabled = activePage === 1 ? "disabled" : "";
        html += `<li class="page-item ${prevDisabled}">
            <button class="page-link" type="button" data-page="${activePage - 1}"
                    aria-label="Previous" title="Previous">
                &laquo;
            </button>
        </li>`;

        for (let i = 1; i <= totalPages; i++) {
            if (i === 1 || i === totalPages || (i >= activePage - 2 && i <= activePage + 2)) {
                const activeClass = i === activePage ? "active" : "";
                html += `<li class="page-item ${activeClass}">
                    <button class="page-link" type="button" data-page="${i}">${i}</button>
                </li>`;
            } else if (i === activePage - 3 || i === activePage + 3) {
                html += `<li class="page-item disabled"><span class="page-link">...</span></li>`;
            }
        }

        const nextDisabled = activePage === totalPages ? "disabled" : "";
        html += `<li class="page-item ${nextDisabled}">
            <button class="page-link" type="button" data-page="${activePage + 1}"
                    aria-label="Next" title="Next">
                &raquo;
            </button>
        </li>`;

        globalThis.AmmonlyDom.setSanitizedHtml(paginationNav, html);

        paginationNav.onclick = (e) => {
            const btn = e.target.closest("button.page-link");
            if (!btn) {
                return;
            }
            const page = Number.parseInt(btn.dataset.page || "1", 10);
            if (page >= 1 && page <= totalPages) {
                onPageChange(page);
            }
        };
    }

    /**
     * Initializes live search, filtering, and pagination for the rules modal dialog.
     */
    function initRulesModalPaginationAndFilters() {
        const searchInput = document.getElementById("ruleSearchInput");
        const typeFilter = document.getElementById("ruleTypeFilter");
        const subjectFilter = document.getElementById("ruleSubjectFilter");
        const perPageSelect = document.getElementById("rulePerPageSelect");
        const showingStart = document.getElementById("rulesShowingStart");
        const showingEnd = document.getElementById("rulesShowingEnd");
        const totalCountEl = document.getElementById("rulesTotalCount");
        const paginationNav = document.getElementById("rulesPaginationNav");
        const emptyFilterRow = document.getElementById("rowNoFilterResults");
        const initialEmptyRow = document.getElementById("rowEmptyInitial");

        if (initialEmptyRow) {
            return;
        }

        let currentPage = 1;

        function applyFiltersAndPagination() {
            const query = (searchInput?.value || "").toLowerCase().trim();
            const typeVal = typeFilter?.value || "all";
            const subjectVal = subjectFilter?.value || "all";
            const pageSize = Number.parseInt(perPageSelect?.value || "10", 10);

            const allRows = Array.from(document.querySelectorAll(".rule-table-row"));
            const matchingRows = [];

            allRows.forEach((row) => {
                const isDeny = row.dataset.isDeny || "0";
                const subjectType = row.dataset.subjectType || "";
                const searchKeywords = (row.dataset.search || "").toLowerCase();

                const matchesQuery = !query || searchKeywords.includes(query);
                const matchesType = typeVal === "all" || isDeny === typeVal;
                const matchesSubject = subjectVal === "all" || subjectType === subjectVal;

                if (matchesQuery && matchesType && matchesSubject) {
                    matchingRows.push(row);
                } else {
                    row.style.display = "none";
                }
            });

            const totalMatches = matchingRows.length;
            const totalPages = Math.ceil(totalMatches / pageSize) || 1;

            if (currentPage > totalPages) {
                currentPage = 1;
            }

            const startIndex = (currentPage - 1) * pageSize;
            const endIndex = startIndex + pageSize;

            matchingRows.forEach((row, index) => {
                if (index >= startIndex && index < endIndex) {
                    row.style.display = "";
                } else {
                    row.style.display = "none";
                }
            });

            if (emptyFilterRow) {
                emptyFilterRow.classList.toggle("d-none", totalMatches > 0);
            }

            if (showingStart) {
                showingStart.textContent = totalMatches === 0 ? "0" : (startIndex + 1).toString();
            }
            if (showingEnd) {
                showingEnd.textContent = Math.min(endIndex, totalMatches).toString();
            }
            if (totalCountEl) {
                totalCountEl.textContent = totalMatches.toString();
            }

            renderPaginationControls(paginationNav, totalPages, currentPage, (newPage) => {
                currentPage = newPage;
                applyFiltersAndPagination();
            });
        }

        searchInput?.addEventListener("input", () => {
            currentPage = 1;
            applyFiltersAndPagination();
        });

        typeFilter?.addEventListener("change", () => {
            currentPage = 1;
            applyFiltersAndPagination();
        });

        subjectFilter?.addEventListener("change", () => {
            currentPage = 1;
            applyFiltersAndPagination();
        });

        perPageSelect?.addEventListener("change", () => {
            currentPage = 1;
            applyFiltersAndPagination();
        });

        applyFiltersAndPagination();
    }

    globalThis.AmmonlyAccessRulesPagination = {
        init: initRulesModalPaginationAndFilters
    };
})();
