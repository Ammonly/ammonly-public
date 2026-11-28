/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-selection.js
 * @description Message row multi-select (Shift/Ctrl), bulk toolbar UI, and selection helpers.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let lastSelectedRow = null;
    let isAllScopeSelected = false;

    function syncBulkToolbarScrollbarOffset() {
        const scrollEl = document.querySelector(".webmail-messages-scroll");
        const toolbar = document.getElementById("webmail-bulk-toolbar");
        if (!scrollEl || !toolbar) {
            return;
        }

        const scrollbarWidth = Math.max(0, scrollEl.offsetWidth - scrollEl.clientWidth);
        toolbar.style.setProperty("--webmail-scroll-offset", scrollbarWidth + "px");
    }

    function updateBulkScopeButton(btnScope, totalFilterCount, totalVisible) {
        if (!btnScope) {
            return;
        }

        if (totalFilterCount > totalVisible) {
            btnScope.classList.remove("d-none");
            if (isAllScopeSelected) {
                btnScope.classList.add("btn-primary", "text-white");
                btnScope.classList.remove("btn-ghost-primary");
                const fullText = __t("Selected all in folder (") + totalFilterCount +
                    __t("). Click to limit to this page");
                btnScope.setAttribute("title", fullText);
                btnScope.setAttribute("aria-label", fullText);
            } else {
                btnScope.classList.remove("btn-primary", "text-white");
                btnScope.classList.add("btn-ghost-primary");
                const allText = __t("Select all in folder (") + totalFilterCount + __t(" across all pages)");
                btnScope.setAttribute("title", allText);
                btnScope.setAttribute("aria-label", allText);
            }
        } else {
            btnScope.classList.add("d-none");
        }
    }

    function updateBulkToolbarUI() {
        syncBulkToolbarScrollbarOffset();
        const toolbar = document.getElementById("webmail-bulk-toolbar");
        if (!toolbar) {
            return;
        }

        const allRows = Array.from(document.querySelectorAll(".webmail-message-row"))
            .filter((r) => !r.closest(".d-none"));
        const selectedRows = allRows.filter((r) => r.classList.contains("selected"));
        const countSpan = document.getElementById("webmail-bulk-selected-count");
        const btnScope = document.getElementById("btn-webmail-select-all-scope");
        const masterCb = document.getElementById("webmail-select-all-page");

        const totalVisible = allRows.length;
        const visibleChecked = selectedRows.length;

        if (masterCb) {
            masterCb.checked = totalVisible > 0 && (visibleChecked === totalVisible || isAllScopeSelected);
            masterCb.indeterminate = !isAllScopeSelected && visibleChecked > 0 && visibleChecked < totalVisible;
        }

        allRows.forEach(function (r) {
            const cb = r.querySelector(".webmail-row-checkbox");
            if (cb) {
                cb.checked = r.classList.contains("selected");
            }
        });

        const totalFilterCount = btnScope ? Number.parseInt(btnScope.getAttribute("data-total") || "0", 10) : 0;
        const count = isAllScopeSelected ? totalFilterCount : visibleChecked;

        if (countSpan) {
            countSpan.textContent = String(count);
        }

        const actionsGroup = document.getElementById("webmail-bulk-actions-group");
        if (visibleChecked > 0 || isAllScopeSelected) {
            actionsGroup?.classList.remove("d-none");
            actionsGroup?.classList.add("d-flex");
            updateBulkScopeButton(btnScope, totalFilterCount, totalVisible);
        } else {
            actionsGroup?.classList.add("d-none");
            actionsGroup?.classList.remove("d-flex");
            isAllScopeSelected = false;
        }
    }

    function selectRowRange(allRows, startRow, endRow) {
        const startIdx = allRows.indexOf(startRow);
        const endIdx = allRows.indexOf(endRow);
        if (startIdx === -1 || endIdx === -1) {
            return;
        }
        const [low, high] = startIdx < endIdx ? [startIdx, endIdx] : [endIdx, startIdx];
        for (let idx = low; idx <= high; idx += 1) {
            allRows[idx].classList.add("selected");
        }
    }

    function isIgnoredRowActionClick(target) {
        return Boolean(
            target.closest(".webmail-row-actions")
            || target.closest(".webmail-quick-seen-btn")
            || target.closest(".webmail-row-checkbox")
        );
    }

    function handleRowClick(e) {
        if (isIgnoredRowActionClick(e.target)) {
            return;
        }

        const row = e.target.closest(".webmail-message-row");
        if (!row) {
            return;
        }

        const allRows = Array.from(document.querySelectorAll(".webmail-message-row"))
            .filter((r) => !r.closest(".d-none"));
        const msgMod = root.AmmonlyWebmailMessages;

        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            msgMod?.clearAutoMarkAsReadTimer();
            row.classList.toggle("selected");
            lastSelectedRow = row;
            updateBulkToolbarUI();
            return;
        }

        if (e.shiftKey && lastSelectedRow) {
            e.preventDefault();
            msgMod?.clearAutoMarkAsReadTimer();
            selectRowRange(allRows, lastSelectedRow, row);
            updateBulkToolbarUI();
            return;
        }

        allRows.forEach((r) => r.classList.remove("selected", "active"));
        row.classList.add("active");
        lastSelectedRow = row;
        isAllScopeSelected = false;
        updateBulkToolbarUI();
        msgMod?.scheduleAutoMarkAsRead(row);
    }

    function initMessageSelection() {
        document.addEventListener("click", handleRowClick);
    }

    root.AmmonlyWebmailSelection = {
        syncBulkToolbarScrollbarOffset: syncBulkToolbarScrollbarOffset,
        updateBulkToolbarUI: updateBulkToolbarUI,
        init: initMessageSelection,
        isAllScopeSelected: function () {
            return isAllScopeSelected;
        },
        setAllScopeSelected: function (val) {
            isAllScopeSelected = val;
        },
        getLastSelectedRow: function () {
            return lastSelectedRow;
        },
        setLastSelectedRow: function (row) {
            lastSelectedRow = row;
        }
    };
})(globalThis);
