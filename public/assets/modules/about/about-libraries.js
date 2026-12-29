/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file about-libraries.js
 * @description Interactive controller for system libraries catalog (sorting, filtering, pagination).
 * @module Modules/About/Libraries
 */
(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let currentSortCol = 'name';
    let currentSortDir = 'asc';
    let currentCategory = 'all';
    let currentPage = 1;
    let pageSize = 15;

    function initLibrariesTable() {
        const table = document.getElementById('libraries-table');
        if (!table || !table.querySelector('tbody')) {
            return;
        }

        initSortingHeaders(table);
        initFilterInputs(table);
        initCategoryButtons(table);
        initClearButton(table);
        initPaginationLimit(table);

        updateHeaderIcons(table);
        applySortAndPagination(table);
    }

    function initSortingHeaders(table) {
        const sortHeaders = table.querySelectorAll('.about-libraries-sortable');
        sortHeaders.forEach((th) => {
            th.addEventListener('click', () => {
                const col = th.getAttribute('data-sort-col');
                if (col) {
                    handleSort(col, table);
                }
            });

            th.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    th.click();
                }
            });
        });
    }

    function updateHeaderIcons(table) {
        const allHeaders = table.querySelectorAll('.about-libraries-sortable');
        allHeaders.forEach((th) => {
            const col = th.getAttribute('data-sort-col');
            const icon = th.querySelector('.about-libraries-sort-icon');
            if (col === currentSortCol) {
                th.setAttribute('aria-sort', currentSortDir === 'asc' ? 'ascending' : 'descending');
                if (icon) {
                    icon.className = currentSortDir === 'asc'
                        ? 'bi bi-sort-alpha-down ms-1 text-primary small about-libraries-sort-icon'
                        : 'bi bi-sort-alpha-up-alt ms-1 text-primary small about-libraries-sort-icon';
                }
            } else {
                th.setAttribute('aria-sort', 'none');
                if (icon) {
                    icon.className = 'bi bi-arrow-down-up ms-1 text-secondary small about-libraries-sort-icon';
                }
            }
        });
    }

    function handleSort(col, table) {
        currentSortDir = (currentSortCol === col && currentSortDir === 'asc') ? 'desc' : 'asc';
        currentSortCol = col;
        updateHeaderIcons(table);
        currentPage = 1;
        applySortAndPagination(table);
    }

    function initFilterInputs(table) {
        const filterInputs = table.querySelectorAll('.about-libraries-filter-input');
        let debounceTimer = null;

        filterInputs.forEach((input) => {
            input.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => {
                    currentPage = 1;
                    applySortAndPagination(table);
                }, 150);
            });
        });
    }

    function initCategoryButtons(table) {
        const catButtons = document.querySelectorAll('.about-libraries-cat-btn');
        catButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                catButtons.forEach((b) => {
                    b.classList.remove('btn-primary', 'active');
                    b.classList.add('btn-outline-secondary');
                });
                btn.classList.add('btn-primary', 'active');
                btn.classList.remove('btn-outline-secondary');

                currentCategory = btn.getAttribute('data-cat-filter') || 'all';
                currentPage = 1;
                applySortAndPagination(table);
            });
        });
    }

    function initClearButton(table) {
        const clearBtn = document.getElementById('btn-clear-libraries-filters');
        if (!clearBtn) {
            return;
        }

        clearBtn.addEventListener('click', () => {
            const filterInputs = table.querySelectorAll('.about-libraries-filter-input');
            filterInputs.forEach((input) => {
                input.value = '';
            });

            const catButtons = document.querySelectorAll('.about-libraries-cat-btn');
            catButtons.forEach((b) => {
                const isAll = b.getAttribute('data-cat-filter') === 'all';
                b.classList.toggle('btn-primary', isAll);
                b.classList.toggle('active', isAll);
                b.classList.toggle('btn-outline-secondary', !isAll);
            });
            currentCategory = 'all';
            currentPage = 1;

            applySortAndPagination(table);
            if (filterInputs[0]) {
                filterInputs[0].focus();
            }
        });
    }

    function initPaginationLimit(table) {
        const limitSelect = document.getElementById('libraries-page-limit');
        if (!limitSelect) {
            return;
        }

        limitSelect.addEventListener('change', () => {
            const val = Number.parseInt(limitSelect.value, 10);
            if (!Number.isNaN(val) && val > 0) {
                pageSize = val;
                currentPage = 1;
                applySortAndPagination(table);
            }
        });
    }

    function getFilterCriteria(table) {
        const inputs = Array.from(table.querySelectorAll('.about-libraries-filter-input'));
        const criteria = [];
        inputs.forEach((input) => {
            const col = input.getAttribute('data-filter-col');
            const val = input.value.trim().toLowerCase();
            if (col && val !== '') {
                criteria.push({ col, val });
            }
        });
        return criteria;
    }

    function rowMatchesCriteria(row, criteria) {
        const rowCat = row.getAttribute('data-col-category') || 'backend';
        if (currentCategory !== 'all' && rowCat !== currentCategory) {
            return false;
        }
        for (const { col, val } of criteria) {
            const cellText = (row.getAttribute(`data-col-${col}`) || '').toLowerCase();
            if (!cellText.includes(val)) {
                return false;
            }
        }
        return true;
    }

    function applySortAndPagination(table) {
        const tbody = table.querySelector('tbody');
        if (!tbody) {
            return;
        }

        const allRows = Array.from(tbody.querySelectorAll('.about-libraries-row'));
        const criteria = getFilterCriteria(table);
        const matchingRows = [];
        const nonMatchingRows = [];

        allRows.forEach((row) => {
            if (rowMatchesCriteria(row, criteria)) {
                matchingRows.push(row);
            } else {
                nonMatchingRows.push(row);
            }
        });

        if (currentSortCol) {
            matchingRows.sort((rowA, rowB) => {
                const valA = (rowA.getAttribute(`data-col-${currentSortCol}`) || '').trim();
                const valB = (rowB.getAttribute(`data-col-${currentSortCol}`) || '').trim();
                const cmp = valA.localeCompare(valB, undefined, { numeric: true, sensitivity: 'base' });
                return currentSortDir === 'asc' ? cmp : -cmp;
            });
        }

        matchingRows.forEach((row) => tbody.appendChild(row));
        nonMatchingRows.forEach((row) => {
            row.classList.add('d-none');
            tbody.appendChild(row);
        });

        const noResultsRow = document.getElementById('libraries-no-results-row');
        if (noResultsRow) {
            tbody.appendChild(noResultsRow);
            noResultsRow.classList.toggle('d-none', matchingRows.length > 0 || allRows.length === 0);
        }

        const totalMatching = matchingRows.length;
        const totalPages = Math.max(1, Math.ceil(totalMatching / pageSize));
        currentPage = Math.min(Math.max(1, currentPage), totalPages);

        const startIndex = (currentPage - 1) * pageSize;
        const endIndex = Math.min(startIndex + pageSize, totalMatching);

        matchingRows.forEach((row, idx) => {
            row.classList.toggle('d-none', idx < startIndex || idx >= endIndex);
        });

        updatePaginationInfo(startIndex, endIndex, totalMatching);
        renderPaginationButtons(table, totalPages);
        updateVisibleCounter(totalMatching, allRows.length);
    }

    function updatePaginationInfo(startIndex, endIndex, total) {
        const infoEl = document.getElementById('libraries-pagination-info');
        if (infoEl) {
            infoEl.textContent = total === 0
                ? __t("No records")
                : `${__t("Showing")} ${startIndex + 1} - ${endIndex} ${__t("of")} ${total}`;
        }
    }

    function getPaginationPageNumbers(current, total) {
        if (total <= 7) {
            return Array.from({ length: total }, (_, i) => i + 1);
        }
        if (current <= 4) {
            return [1, 2, 3, 4, 5, '...', total];
        }
        if (current >= total - 3) {
            return [1, '...', total - 4, total - 3, total - 2, total - 1, total];
        }
        return [1, '...', current - 1, current, current + 1, '...', total];
    }

    function renderPaginationButtons(table, totalPages) {
        const container = document.getElementById('libraries-pagination-list');
        if (!container) {
            return;
        }
        clearDomNode(container);
        if (totalPages <= 1) {
            return;
        }

        appendNavButton(container, 'prev', currentPage > 1, () => {
            currentPage--;
            applySortAndPagination(table);
        });

        getPaginationPageNumbers(currentPage, totalPages).forEach((p) => {
            const li = document.createElement('li');
            if (p === '...') {
                li.className = 'page-item disabled';
                li.appendChild(globalThis.AmmonlyDom.el('span', 'page-link opacity-50 border-0', ['…']));
            } else {
                const isActive = p === currentPage;
                li.className = `page-item ${isActive ? 'active' : ''}`;
                const a = document.createElement('a');
                a.className = 'page-link';
                a.href = '#';
                a.tabIndex = 0;
                a.textContent = String(p);
                if (!isActive) {
                    a.addEventListener('click', (e) => {
                        e.preventDefault();
                        currentPage = Number(p);
                        applySortAndPagination(table);
                    });
                }
                li.appendChild(a);
            }
            container.appendChild(li);
        });

        appendNavButton(container, 'next', currentPage < totalPages, () => {
            currentPage++;
            applySortAndPagination(table);
        });
    }

    function appendNavButton(container, type, isEnabled, onClick) {
        const li = document.createElement('li');
        li.className = `page-item ${isEnabled ? '' : 'disabled'}`;
        const a = document.createElement('a');
        a.className = 'page-link';
        a.href = '#';
        a.tabIndex = isEnabled ? 0 : -1;
        a.setAttribute('aria-label', type === 'prev' ? __t("Previous page") : __t("Next page"));
        a.appendChild(globalThis.AmmonlyDom.icon(type === 'prev' ? 'bi bi-chevron-left' : 'bi bi-chevron-right'));
        if (isEnabled) {
            a.addEventListener('click', (e) => {
                e.preventDefault();
                onClick();
            });
        }
        li.appendChild(a);
        container.appendChild(li);
    }

    function updateVisibleCounter(visible, total) {
        const counterEl = document.getElementById('libraries-total-counter');
        if (counterEl) {
            counterEl.textContent = String(visible);
        }
        const badge = document.getElementById('libraries-count-badge');
        if (badge) {
            const countLabel = visible === total
                ? `${total} bibliotek`
                : `${visible} ${__t("of")} ${total} bibliotek`;
            globalThis.AmmonlyDom.setChildren(badge, [
                globalThis.AmmonlyDom.icon('bi bi-box-seam me-1'),
                countLabel,
            ]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initLibrariesTable);
    } else {
        initLibrariesTable();
    }
    document.addEventListener('htmx:afterSwap', initLibrariesTable);
})();
