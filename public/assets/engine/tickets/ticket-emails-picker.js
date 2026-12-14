/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ticket-emails-picker.js
 * @description Manages email selection and linking modal for ticket detail view.
 * @module EngineTickets/TicketEmailsPicker
 */

(function () {
    let pickerSearchDebounceTimer = null;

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
     * Opens the email picker modal dialog to select candidate emails.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */
    async function handleOpenPickerClick(event) {
        const btn = event.target.closest('.btn-open-ticket-email-picker');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const ticketId = btn.dataset.ticketId || '';
        if (!ticketId) {
            return;
        }

        const modalEl = document.getElementById('modal-ticket-email-picker');
        const contentEl = document.getElementById('modal-ticket-email-picker-content');
        if (!modalEl || !contentEl) {
            return;
        }

        contentEl.innerHTML = `
            <div class="p-5 text-center text-secondary">
                <div class="spinner-border spinner-border-sm text-primary mb-2" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <div class="small">Loading available email messages...</div>
            </div>
        `;

        const modal = globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl);
        modal?.show();

        try {
            const url = `/htmx/engine/tickets/${ticketId}/emails/picker`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (res.ok) {
                contentEl.innerHTML = await res.text();
            } else {
                contentEl.innerHTML = `
                    <div class="modal-body p-4 text-center text-danger">
                        Failed to load available messages (${Number(res.status)}).
                    </div>
                `;
            }
        } catch (err) {
            console.error('Failed to load email picker:', err);
            contentEl.innerHTML = `
                <div class="modal-body p-4 text-center text-danger">
                    Server connection error.
                </div>
            `;
        }
    }

    /**
     * Handles search input inside the email picker modal dialog.
     *
     * @param {Event} event Input event.
     * @returns {void}
     */
    function handlePickerSearchInput(event) {
        const input = event.target.closest('.input-ticket-email-picker-search');
        if (!input) {
            return;
        }

        const header = document.getElementById('ticket-email-picker-header');
        const ticketId = header?.dataset.ticketId || '';
        if (!ticketId) {
            return;
        }

        clearTimeout(pickerSearchDebounceTimer);
        pickerSearchDebounceTimer = setTimeout(async () => {
            const q = input.value.trim();
            const contentEl = document.getElementById('modal-ticket-email-picker-content');
            if (!contentEl) {
                return;
            }

            try {
                const url = `/htmx/engine/tickets/${ticketId}/emails/picker?q=${encodeURIComponent(q)}`;
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (res.ok) {
                    contentEl.innerHTML = await res.text();
                    const newInput = contentEl.querySelector('.input-ticket-email-picker-search');
                    if (newInput) {
                        newInput.focus();
                        newInput.selectionStart = newInput.selectionEnd = newInput.value.length;
                    }
                }
            } catch (err) {
                console.error('Picker search error:', err);
            }
        }, 300);
    }

    /**
     * Handles clearing search filter in email picker modal.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handlePickerClearSearch(event) {
        const btn = event.target.closest('.btn-clear-email-picker-search');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const input = document.getElementById('input-ticket-email-picker-search');
        if (input) {
            input.value = '';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    /**
     * Handles clicking "Link" button in the email picker modal.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */
    async function handleLinkEmailClick(event) {
        const btn = event.target.closest('.btn-link-email-to-ticket');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const ticketId = btn.dataset.ticketId || '';
        const emailId = btn.dataset.emailId || '';
        if (!ticketId || !emailId) {
            return;
        }

        btn.disabled = true;
        const spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm me-1';
        btn.prepend(spinner);

        try {
            const url = `/htmx/engine/tickets/${ticketId}/emails/link`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ email_id: Number.parseInt(emailId, 10) }),
            });

            if (res.ok) {
                const modalEl = document.getElementById('modal-ticket-email-picker');
                const modal = globalThis.bootstrap?.Modal?.getInstance(modalEl);
                modal?.hide();

                const updatedHtml = await res.text();
                const panel = document.getElementById('ticket-linked-emails-panel');
                if (panel) {
                    panel.outerHTML = updatedHtml;
                }
            } else {
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger',
                    'Error linking email message.'
                );
                btn.disabled = false;
                spinner.remove();
            }
        } catch (err) {
            console.error('Failed to link email to ticket:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.('danger', 'Server connection error.');
            btn.disabled = false;
            spinner.remove();
        }
    }

    /**
     * Initializes picker event listeners.
     */
    function init() {
        document.addEventListener('input', handlePickerSearchInput);
        document.addEventListener('click', (event) => {
            handleOpenPickerClick(event);
            handlePickerClearSearch(event);
            handleLinkEmailClick(event);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
