/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file dashboard-events-modal.js
 * @description Modal dialog controller for calendar event details, actions, and quick completion.
 * @module Dashboard/EventsModal
 */

(function () {
    let currentEventId = 0;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function renderMeetingField(meetEl, meetingUrl) {
        if (!meetEl) return;
        const meetVal = String(meetingUrl || '').trim();
        if (meetVal === '') {
            meetEl.innerHTML = '<span class="text-secondary fst-italic">No meeting link</span>';
            return;
        }
        try {
            const parsed = new URL(meetVal);
            if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
                meetEl.innerHTML = '<span class="text-secondary fst-italic">No meeting link</span>';
                return;
            }
            const link = document.createElement('a');
            link.href = parsed.href;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.className = 'engine-relation-link text-truncate d-inline-flex align-items-center gap-1';
            link.title = meetVal;
            const icon = document.createElement('i');
            icon.className = 'bi bi-box-arrow-up-right me-1';
            icon.setAttribute('aria-hidden', 'true');
            const span = document.createElement('span');
            span.className = 'text-truncate';
            span.textContent = meetVal;
            link.append(icon, span);
            meetEl.replaceChildren(link);
        } catch {
            meetEl.innerHTML = '<span class="text-secondary fst-italic">No meeting link</span>';
        }
    }

    function renderEntityLink(el, name, id, route, emptyText) {
        if (!el) return;
        const trimmedName = (name || '').trim();
        if (trimmedName !== '') {
            const rawHref = `/${encodeURIComponent(route)}/${Number(id)}`;
            const base = (typeof document !== 'undefined' && document.body?.dataset?.basePath) || '';
            const href = globalThis.AmmonlyUtils?.prefixPath?.(rawHref)
                ?? (base && !rawHref.startsWith(`${base}/`) ? `${base}${rawHref}` : rawHref);
            el.innerHTML = id > 0
                ? `<a href="${href}" `
                    + `class="engine-relation-link text-truncate">${escapeHtml(trimmedName)}</a>`
                : `<span class="text-truncate">${escapeHtml(trimmedName)}</span>`;
        } else {
            el.innerHTML = `<span class="text-secondary fst-italic">${escapeHtml(emptyText)}</span>`;
        }
    }

    function parseAttendeesList(data) {
        if (Array.isArray(data.attendees_parsed)) return data.attendees_parsed;
        if (data.attendees_parsed && Array.isArray(data.attendees_parsed.attendees)) {
            return data.attendees_parsed.attendees;
        }
        if (typeof data.attendees === 'string' && data.attendees.trim() !== '') {
            try {
                const parsed = JSON.parse(data.attendees);
                if (Array.isArray(parsed)) return parsed;
                if (Array.isArray(parsed?.attendees)) return parsed.attendees;
                return [];
            } catch {
                return [{ name: data.attendees }];
            }
        }
        return Array.isArray(data.attendees) ? data.attendees : [];
    }

    function renderAttendeesField(attEl, data) {
        if (!attEl) return;
        const list = parseAttendeesList(data);
        if (list.length > 0) {
            const itemsHtml = list.map(item => {
                const rawName = typeof item === 'string' ? item : (item.name || item.email || 'Guest');
                const rawEmail = typeof item === 'object' && item.email && item.name ? ` (${item.email})` : '';
                const initial = (rawName.charAt(0) || '?').toUpperCase();
                return `<span class="badge bg-body-secondary text-body border d-inline-flex `
                    + `align-items-center gap-1.5 p-1 px-2"><span class="avatar avatar-xs rounded-circle `
                    + `bg-primary-subtle text-primary fw-bold">${escapeHtml(initial)}</span>`
                    + `<span class="fw-medium">${escapeHtml(rawName)}</span>`
                    + (rawEmail ? `<span class="text-secondary small">${escapeHtml(rawEmail)}</span>` : '')
                    + `</span>`;
            }).join('');
            attEl.innerHTML = `<div class="d-flex flex-wrap gap-2">${itemsHtml}</div>`;
        } else {
            attEl.innerHTML = '<span class="text-secondary small fst-italic">No attendees invited</span>';
        }
    }

    function setElementText(id, value, fallback = '—') {
        const el = document.getElementById(id);
        if (el) el.textContent = value || fallback;
    }

    function setSpanOrElementText(id, value) {
        const el = document.getElementById(id);
        if (!el) return;
        (el.querySelector('span') || el).textContent = value || '—';
    }

    function renderOptionalTextSpan(id, rawValue, emptyText) {
        const el = document.getElementById(id);
        if (!el) return;
        const trimmed = (rawValue || '').trim();
        el.innerHTML = trimmed !== ''
            ? `<span class="text-truncate">${escapeHtml(trimmed)}</span>`
            : `<span class="text-secondary fst-italic">${escapeHtml(emptyText)}</span>`;
    }

    function populateModalFields(data) {
        setElementText('modal-field-subject', data.subject);
        setElementText('modal-field-type', data.event_type, 'Task');
        setElementText('modal-field-priority', data.priority, 'Normal');
        setElementText('modal-field-status', data.status, 'Planned');

        setSpanOrElementText('modal-field-start', data.start_date);
        setSpanOrElementText('modal-field-end', data.end_date);
        renderOptionalTextSpan('modal-field-location', data.location, 'No location specified');

        renderMeetingField(document.getElementById('modal-field-meeting-url'), data.meeting_url);
        renderEntityLink(
            document.getElementById('modal-field-company'),
            data.company_name,
            Number.parseInt(data.company_id || '0', 10),
            'companies',
            'No related company'
        );
        renderEntityLink(
            document.getElementById('modal-field-contact'),
            data.contact_name,
            Number.parseInt(data.contact_id || '0', 10),
            'contacts',
            'No assigned contact'
        );

        renderOptionalTextSpan('modal-field-process', data.process_name, 'No related process');
        renderOptionalTextSpan('modal-field-subprocess', data.subprocess_name, 'No related subprocess');

        renderAttendeesField(document.getElementById('modal-field-attendees'), data);
        const descVal = (data.description || '').trim();
        setElementText('modal-field-description', descVal, 'No additional description provided.');
    }

    async function openEventModal(eventId) {
        currentEventId = eventId;
        const modalEl = document.getElementById('dashboard-event-modal');
        if (!modalEl || !globalThis.bootstrap) return;

        const spinner = document.getElementById('dashboard-event-modal-spinner');
        const contentEl = document.getElementById('dashboard-event-modal-content');
        if (spinner) spinner.classList.remove('d-none');
        if (contentEl) contentEl.classList.add('d-none');

        const customLink = document.getElementById('btn-modal-open-custom-postpone');
        if (customLink) {
            customLink.setAttribute('href', `/calendar?view_mode=calendar&reschedule_event=${eventId}`);
        }
        const editLink = document.getElementById('btn-dashboard-event-full-edit');
        if (editLink) {
            editLink.setAttribute('href', `/calendar/${eventId}/edit?return_url=/dashboard`);
        }

        const bsModal = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
        bsModal.show();

        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/dashboard/events/${eventId}`, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const json = await res.json();
            populateModalFields(json.data || {});
            if (spinner) spinner.classList.add('d-none');
            if (contentEl) contentEl.classList.remove('d-none');
        } catch (err) {
            console.error('Failed loading event details:', err);
            showToast('Failed to load event details.', 'danger');
            bsModal.hide();
        }
    }

    async function executeEventAction(action, payload = {}) {
        if (currentEventId <= 0) return;
        try {
            const bodyData = { action, ...payload };
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/dashboard/events/${currentEventId}/action`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(bodyData)
            });
            const json = await res.json();
            if (!res.ok) {
                showToast(json.message || 'Error occurred while executing action.', 'danger');
                return;
            }
            showToast(json.message || 'Action executed successfully.', 'success');
            const modalEl = document.getElementById('dashboard-event-modal');
            if (modalEl && globalThis.bootstrap) {
                const bsModal = globalThis.bootstrap.Modal.getInstance(modalEl);
                if (bsModal) bsModal.hide();
            }
            await globalThis.AmmonlyDashboard?.refreshDashboardWidgets();
        } catch (err) {
            console.error('Action execution failed:', err);
            showToast('Server connection error.', 'danger');
        }
    }

    function setTriggerButtonLoading(triggerBtn, isLoading) {
        if (!triggerBtn) return;
        triggerBtn.disabled = isLoading;
        const icon = triggerBtn.querySelector('i');
        if (icon) {
            icon.className = isLoading
                ? 'spinner-border spinner-border-sm text-success'
                : 'bi bi-check2-circle fs-5';
        }
    }

    async function quickCompleteEvent(eventId, triggerBtn = null) {
        if (!eventId || eventId <= 0) return;
        setTriggerButtonLoading(triggerBtn, true);
        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/dashboard/events/${eventId}/action`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ action: 'complete' })
            });
            const json = await res.json();
            if (!res.ok) {
                showToast(json.message || 'Failed to complete event.', 'danger');
                setTriggerButtonLoading(triggerBtn, false);
                return;
            }
            showToast(json.message || 'Event completed successfully.', 'success');
            const itemEl = document.getElementById(`event-item-${eventId}`);
            if (itemEl) itemEl.classList.add('dashboard-calendar-item--completing');
            await globalThis.AmmonlyDashboard?.refreshDashboardWidgets();
        } catch (err) {
            console.error('Quick complete failed:', err);
            showToast('Server connection error.', 'danger');
            setTriggerButtonLoading(triggerBtn, false);
        }
    }

    function handleEventOpenClicks(e) {
        const itemBtn = e.target.closest('.btn-open-event-modal');
        if (itemBtn) {
            e.preventDefault();
            const id = Number.parseInt(itemBtn.dataset.eventId || '0', 10);
            if (id > 0) openEventModal(id);
            return true;
        }

        const quickCompleteBtn = e.target.closest('.btn-quick-complete-event');
        if (quickCompleteBtn) {
            e.preventDefault();
            const id = Number.parseInt(quickCompleteBtn.dataset.eventId || '0', 10);
            if (id > 0) quickCompleteEvent(id, quickCompleteBtn);
            return true;
        }

        const calItem = e.target.closest('.dashboard-calendar-item');
        if (calItem && !e.target.closest('button, a, input, [data-bs-toggle]')) {
            e.preventDefault();
            const id = Number.parseInt(calItem.dataset.eventId || '0', 10);
            if (id > 0) openEventModal(id);
            return true;
        }
        return false;
    }

    function openCustomPostponeWindow(openCustomBtn) {
        const rawUrl = openCustomBtn.getAttribute('href') || '/calendar';
        const safeUrl = globalThis.AmmonlySafeRedirector?.sanitizeUrl
            ? globalThis.AmmonlySafeRedirector.sanitizeUrl(rawUrl, '/calendar')
            : '/calendar';
        const modalEl = document.getElementById('dashboard-event-modal');
        if (modalEl && globalThis.bootstrap) {
            globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
        }

        globalThis.open(safeUrl, '_blank', 'noopener,noreferrer');
    }

    function handleModalActionClicks(e) {
        const completeBtn = e.target.closest('#btn-modal-action-complete');
        if (completeBtn) {
            e.preventDefault();
            executeEventAction('complete');
            return true;
        }

        const presetBtn = e.target.closest('.btn-modal-postpone-preset');
        if (presetBtn) {
            e.preventDefault();
            const minutes = Number.parseInt(presetBtn.dataset.offsetMinutes || '1440', 10);
            executeEventAction('postpone', { offset_minutes: minutes });
            return true;
        }

        const openCustomBtn = e.target.closest('#btn-modal-open-custom-postpone');
        if (openCustomBtn) {
            e.preventDefault();
            openCustomPostponeWindow(openCustomBtn);
            return true;
        }
        return false;
    }

    document.addEventListener('click', (e) => {
        if (handleEventOpenClicks(e)) return;
        handleModalActionClicks(e);
    });

    globalThis.AmmonlyDashboardEvents = {
        openEventModal,
        executeEventAction,
        quickCompleteEvent,
        renderMeetingField,
        populateModalFields
    };
})();
