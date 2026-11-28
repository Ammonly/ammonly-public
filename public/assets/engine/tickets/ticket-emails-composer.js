/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ticket-emails-composer.js
 * @description Manages ticket email composer triggers (reply, forward, new email).
 * @module EngineTickets/TicketEmailsComposer
 */

(function () {
    /**
     * Extracts raw email JSON data from embedded template element.
     *
     * @param {string|number} emailId Email record ID.
     * @returns {object|null} Parsed email data or null.
     */
    function getRawEmailData(emailId) {
        const el = document.getElementById(`ticket-email-raw-data-${emailId}`);
        if (!el) {
            return null;
        }
        try {
            const rawContent = (el.content ? el.content.textContent : el.textContent)
                || el.innerHTML
                || '';
            return JSON.parse(rawContent.trim());
        } catch (err) {
            console.error('Failed to parse raw email template data:', err);
            return null;
        }
    }

    /**
     * Strips HTML tags from string to produce plain text content without DOM taint.
     *
     * @param {string} html Raw HTML content.
     * @returns {string} Plain text content.
     */
    function stripHtml(html) {
        if (!html || typeof html !== 'string') {
            return '';
        }
        if (globalThis.AmmonlyHtmlSanitizer?.stripHtmlToText) {
            return globalThis.AmmonlyHtmlSanitizer.stripHtmlToText(html);
        }
        return html.replace(/<[^>]*>/g, ' ').replace(/\s{2,}/g, ' ').trim();
    }

    /**
     * Formats subject line for ticket reply with ticket tag.
     *
     * @param {string} ticketNo Ticket sequential number.
     * @param {string} origSubject Original email subject.
     * @returns {string} Formatted reply subject.
     */
    function formatReplySubject(ticketNo, origSubject) {
        const clean = (origSubject || '').replace(/^(Re:\s*|Fwd:\s*)+/gi, '').trim();
        const tag = ticketNo ? `[#${ticketNo}]` : '';
        if (tag && clean.includes(tag)) {
            return `Re: ${clean}`;
        }
        return tag ? `Re: ${tag} ${clean}` : `Re: ${clean}`;
    }

    /**
     * Formats subject line for ticket email forwarding.
     *
     * @param {string} ticketNo Ticket sequential number.
     * @param {string} origSubject Original email subject.
     * @returns {string} Formatted forward subject.
     */
    function formatForwardSubject(ticketNo, origSubject) {
        const clean = (origSubject || '').replace(/^(Re:\s*|Fwd:\s*)+/gi, '').trim();
        const tag = ticketNo ? `[#${ticketNo}]` : '';
        if (tag && clean.includes(tag)) {
            return `Fwd: ${clean}`;
        }
        return tag ? `Fwd: ${tag} ${clean}` : `Fwd: ${clean}`;
    }

    /**
     * Handles click on compose new email button from ticket card.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleComposeNewClick(event) {
        const btn = event.target.closest('.btn-compose-ticket-email');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const ticketId = Number.parseInt(btn.dataset.ticketId || '', 10) || 0;
        const ticketNo = btn.dataset.ticketNo || '';
        const ticketSubject = btn.dataset.ticketSubject || '';
        const contactEmail = btn.dataset.contactEmail || '';
        const subject = ticketNo ? `[#${ticketNo}] ${ticketSubject}`.trim() : ticketSubject;

        if (typeof globalThis.openMailComposer === 'function') {
            globalThis.openMailComposer({
                to: contactEmail,
                subject: subject,
                ticketId: ticketId,
            });
        }
    }

    /**
     * Handles click on Reply button for a specific linked email.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleEmailReplyClick(event) {
        const btn = event.target.closest('.btn-ticket-email-reply');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const emailId = btn.dataset.emailId || '';
        const ticketId = Number.parseInt(btn.dataset.ticketId || '', 10) || 0;
        if (!emailId) {
            return;
        }

        const raw = getRawEmailData(emailId);
        if (!raw) {
            return;
        }

        const subject = formatReplySubject(btn.dataset.ticketNo || '', raw.subject);
        const to = raw.reply_to || raw.from_email || '';
        const rawBody = raw.body_text || stripHtml(raw.body_html);
        const author = raw.from_name ? `${raw.from_name} <${raw.from_email}>` : raw.from_email;
        const dateStr = raw.received_at ? raw.received_at.slice(0, 16) : '';
        const quote = `--- On ${dateStr}, ${author} wrote: ---\n${rawBody}`;

        if (typeof globalThis.openMailComposer === 'function') {
            globalThis.openMailComposer({
                to: to,
                subject: subject,
                ticketId: ticketId,
                body: quote,
                inReplyTo: raw.message_id || raw.id,
            });
        }
    }

    /**
     * Handles click on Reply All button for a specific linked email.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleEmailReplyAllClick(event) {
        const btn = event.target.closest('.btn-ticket-email-reply-all');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const emailId = btn.dataset.emailId || '';
        const ticketId = Number.parseInt(btn.dataset.ticketId || '', 10) || 0;
        if (!emailId) {
            return;
        }

        const raw = getRawEmailData(emailId);
        if (!raw) {
            return;
        }

        const subject = formatReplySubject(btn.dataset.ticketNo || '', raw.subject);
        const to = raw.reply_to || raw.from_email || '';
        const toNorm = to.trim().toLowerCase();
        const extraRecipients = [raw.to_email, raw.cc]
            .filter(Boolean)
            .flatMap((val) => String(val).split(/[,;]/))
            .map((addr) => addr.trim())
            .filter((addr) => addr !== '' && addr.toLowerCase() !== toNorm);
        const cc = Array.from(new Set(extraRecipients)).join(', ');
        const rawBody = raw.body_text || stripHtml(raw.body_html);
        const author = raw.from_name ? `${raw.from_name} <${raw.from_email}>` : raw.from_email;
        const dateStr = raw.received_at ? raw.received_at.slice(0, 16) : '';
        const quote = `--- On ${dateStr}, ${author} wrote: ---\n${rawBody}`;

        if (typeof globalThis.openMailComposer === 'function') {
            globalThis.openMailComposer({
                to: to,
                cc: cc,
                subject: subject,
                ticketId: ticketId,
                body: quote,
                inReplyTo: raw.message_id || raw.id,
            });
        }
    }

    /**
     * Handles click on Forward button for a specific linked email.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleEmailForwardClick(event) {
        const btn = event.target.closest('.btn-ticket-email-forward');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const emailId = btn.dataset.emailId || '';
        const ticketId = Number.parseInt(btn.dataset.ticketId || '', 10) || 0;
        if (!emailId) {
            return;
        }

        const raw = getRawEmailData(emailId);
        if (!raw) {
            return;
        }

        const subject = formatForwardSubject(btn.dataset.ticketNo || '', raw.subject);
        const rawBody = raw.body_text || stripHtml(raw.body_html);
        const author = raw.from_name ? `${raw.from_name} <${raw.from_email}>` : raw.from_email;
        const dateStr = raw.received_at ? raw.received_at.slice(0, 16) : '';
        const quote = `---------- Forwarded message ----------\n`
            + `From: ${author}\n`
            + `Date: ${dateStr}\n`
            + `Subject: ${raw.subject || ''}\n`
            + `To: ${raw.to_email || ''}\n\n`
            + `${rawBody}`;

        if (typeof globalThis.openMailComposer === 'function') {
            globalThis.openMailComposer({
                to: '',
                subject: subject,
                ticketId: ticketId,
                body: quote,
                inReplyTo: raw.message_id || raw.id,
            });
        }
    }

    /**
     * Initializes ticket email composer event listeners.
     */
    function init() {
        document.addEventListener('click', (event) => {
            handleComposeNewClick(event);
            handleEmailReplyClick(event);
            handleEmailReplyAllClick(event);
            handleEmailForwardClick(event);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
