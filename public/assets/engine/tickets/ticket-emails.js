/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ticket-emails.js
 * @description Manages linked email messages in ticket detail view (live search, sorting, unlink and rescan).
 * @module EngineTickets/TicketEmails
 */

(function () {
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    /**
     * Retrieves CSRF token from DOM meta tag or global header.
     *
     * @returns {string} CSRF token.
     */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Handles live search filtering on linked emails table rows.
     *
     * @param {Event} event Input event.
     * @returns {void}
     */
    function handleLiveSearch(event) {
        const input = event.target.closest('.input-ticket-emails-search');
        if (!input) {
            return;
        }

        const panel = input.closest('#ticket-linked-emails-panel');
        if (!panel) {
            return;
        }

        const query = input.value.trim().toLowerCase();
        const rows = panel.querySelectorAll('.ticket-email-row');
        let visibleCount = 0;

        for (const row of rows) {
            const from = (row.dataset.from || '').toLowerCase();
            const subject = (row.dataset.subject || '').toLowerCase();
            const to = (row.dataset.to || '').toLowerCase();
            const date = (row.dataset.date || '').toLowerCase();

            const matches = !query
                || from.includes(query)
                || subject.includes(query)
                || to.includes(query)
                || date.includes(query);

            if (matches) {
                row.classList.remove('d-none');
                visibleCount++;
            } else {
                row.classList.add('d-none');
            }
        }

        const countEl = panel.querySelector('#ticket-emails-visible-count');
        if (countEl) {
            countEl.textContent = String(visibleCount);
        }
    }

    /**
     * Updates header sort icons on table columns.
     *
     * @param {HTMLElement} table Table container.
     * @param {HTMLElement} activeTh Active sort header.
     * @param {string} currentOrder 'asc' or 'desc'.
     */
    function updateHeaderSortIcons(table, activeTh, currentOrder) {
        for (const otherTh of table.querySelectorAll('.th-ticket-email-sort')) {
            const icon = otherTh.querySelector('i');
            if (!icon) {
                continue;
            }
            if (otherTh === activeTh) {
                icon.className = currentOrder === 'asc'
                    ? 'bi bi-chevron-up ms-1 text-primary small'
                    : 'bi bi-chevron-down ms-1 text-primary small';
            } else {
                delete otherTh.dataset.sortOrder;
                icon.className = 'bi bi-chevron-expand ms-1 text-secondary small';
            }
        }
    }

    /**
     * Sorts table rows based on selected key and order.
     *
     * @param {HTMLElement} tbody Table body element.
     * @param {string} sortKey Dataset property name.
     * @param {string} currentOrder 'asc' or 'desc'.
     */
    function sortEmailTableRows(tbody, sortKey, currentOrder) {
        const rows = Array.from(tbody.querySelectorAll('.ticket-email-row'));
        rows.sort((a, b) => {
            const valA = (a.dataset[sortKey] || '').trim().toLowerCase();
            const valB = (b.dataset[sortKey] || '').trim().toLowerCase();
            const comparison = valA.localeCompare(valB, undefined, { numeric: true, sensitivity: 'base' });
            return currentOrder === 'asc' ? comparison : -comparison;
        });

        for (const row of rows) {
            tbody.appendChild(row);
        }
    }

    /**
     * Handles column header sort on linked emails table.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleColumnSort(event) {
        const th = event.target.closest('.th-ticket-email-sort');
        const sortKey = th?.dataset.sortKey || '';
        const table = th?.closest('table');
        const tbody = table?.querySelector('tbody');
        if (!th || !sortKey || !tbody) {
            return;
        }

        const currentOrder = th.dataset.sortOrder === 'asc' ? 'desc' : 'asc';
        th.dataset.sortOrder = currentOrder;

        updateHeaderSortIcons(table, th, currentOrder);
        sortEmailTableRows(tbody, sortKey, currentOrder);
    }

    function replaceLinkedEmailsPanelHtml(panel, html) {
        panel.outerHTML = html;
        const freshPanel = document.getElementById('ticket-linked-emails-panel');
        if (freshPanel) {
            globalThis.htmx?.process?.(freshPanel);
        }
    }

    function notifyUnlinkError(message, btn) {
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.('danger', message);
        btn.disabled = false;
    }

    /**
     * Handles unlinking an email from the ticket.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */
    async function handleUnlinkClick(event) {
        const btn = event.target.closest('.btn-unlink-ticket-email');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const ticketId = btn.dataset.ticketId || '';
        const emailId = btn.dataset.emailId || '';
        const subject = btn.dataset.emailSubject || '#' + emailId;
        if (!ticketId || !emailId) {
            return;
        }

        const confirmMsg = `Are you sure you want to unlink email message "${subject}" from this ticket?`;
        if (!(await askConfirm(confirmMsg))) {
            return;
        }

        btn.disabled = true;
        const panel = document.getElementById('ticket-linked-emails-panel');

        try {
            const rawUrl = `/htmx/engine/tickets/${encodeURIComponent(ticketId)}`
                + `/emails/unlink/${encodeURIComponent(emailId)}`;
            const url = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (res.ok && panel) {
                replaceLinkedEmailsPanelHtml(panel, await res.text());
            } else {
                notifyUnlinkError('An error occurred while unlinking the message.', btn);
            }
        } catch (err) {
            console.error('Failed to unlink email from ticket:', err);
            notifyUnlinkError('Server connection error.', btn);
        }
    }

    /**
     * Displays notification toast after rescan operation.
     *
     * @param {number} matched Count of matched emails.
     */
    function showRescanResultToast(matched) {
        const msg = matched > 0
            ? `Relations refreshed: linked ${matched} new email messages.`
            : 'Email database scanned: no new matching messages found.';
        const type = matched > 0 ? 'success' : 'info';

        if (typeof globalThis.AmmonlyUtils?.showToast === 'function') {
            globalThis.AmmonlyUtils.showToast(type, msg);
        } else if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(type, msg);
        }
    }

    /**
     * Updates linked emails DOM panel from HTML response.
     *
     * @param {string} html Response HTML markup.
     */
    function updateRescannedPanel(html) {
        const activePanel = document.getElementById('ticket-linked-emails-panel');
        if (activePanel) {
            activePanel.outerHTML = html;
        }
    }

    /**
     * Handles click on rescan emails button to re-run matching algorithms.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */
    async function handleRescanEmailsClick(event) {
        const btn = event.target.closest('.btn-rescan-emails');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const panel = document.getElementById('ticket-linked-emails-panel');
        const recordId = btn.dataset.recordId || panel?.dataset.ticketId || '';
        const moduleName = btn.dataset.module || 'tickets';

        if (!recordId) {
            return;
        }

        btn.disabled = true;
        const icon = btn.querySelector('i');
        const origClass = icon ? icon.className : '';
        if (icon) {
            icon.className = 'spinner-border spinner-border-sm text-primary';
        }

        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/${moduleName}/${recordId}/emails/rescan`, {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (res.ok) {
                const html = await res.text();
                updateRescannedPanel(html);
                const matched = Number.parseInt(res.headers.get('X-Rescan-Matched') || '0', 10);
                showRescanResultToast(matched);
            } else {
                console.error('Failed to rescan emails:', res.status);
            }
        } catch (err) {
            console.error('Error during email rescan:', err);
        } finally {
            btn.disabled = false;
            if (icon) {
                icon.className = origClass;
            }
        }
    }

    /**
     * Initializes global event listeners for ticket emails management.
     *
     * @returns {void}
     */
    function init() {
        document.addEventListener('input', (event) => {
            handleLiveSearch(event);
        });

        document.addEventListener('click', (event) => {
            handleColumnSort(event);
            handleUnlinkClick(event);
            handleRescanEmailsClick(event);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
