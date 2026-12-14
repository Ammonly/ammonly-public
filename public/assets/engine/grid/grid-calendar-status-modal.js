/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Calendar Event Status Modal & Quick Actions.
 *
 * Handles clicking an event to preview its extended attributes (attendees, meeting URLs,
 * linked parent entities) and triggering quick actions (complete, cancel, postpone, invite).
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#39;");
    /**
     * Updates an event's status via the REST API and refreshes the calendar view.
     *
     * @param {string} moduleName Module name.
     * @param {number|string} recordId Event ID.
     * @param {string} newStatus Target status.
     * @param {object} bsModal Bootstrap modal instance.
     */
    async function updateCalendarEventStatus(moduleName, recordId, newStatus, bsModal) {
        const utils = root.AmmonlyCalendarUtils;
        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/engine/${moduleName}/${recordId}`, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": utils?.getCsrfToken() || "",
                },
                body: JSON.stringify({ status: newStatus }),
            });

            if (res.ok) {
                if (bsModal) {
                    bsModal.hide();
                }
                root.AmmonlyCalendar?.refetchEvents(moduleName);
                const statusMeta = utils?.STATUS_MAP[newStatus] || { label: newStatus };
                utils?.showNotification("success", `${__t("Event status changed to:")} ${statusMeta.label}`);
            } else {
                const err = await res.json().catch(() => ({}));
                utils?.showNotification("error", err.message || __t("Error while updating status."));
            }
        } catch (e) {
            console.error("[AmmonlyCalendarStatusModal] Status update error:", e);
            utils?.showNotification("error", __t("Server connection error."));
        }
    }

    /**
     * Opens the event details and status management modal.
     *
     * @param {string} moduleName Module name.
     * @param {object} event Calendar event object.
     */
    function openEventStatusModal(moduleName, event) {
        const modalEl = document.getElementById(`calendar-status-modal-${moduleName}`);
        if (!modalEl) {
            return;
        }

        const utils = root.AmmonlyCalendarUtils;
        const recordId = event.id;
        const props = event.extendedProps || {};
        const statusCode = (props.status || "planned").toLowerCase();
        const statusMeta = utils?.STATUS_MAP[statusCode] || {
            label: props.status || __t("Planned"),
            color: "secondary",
            icon: "bi-calendar-event",
        };

        populateModalFields(modalEl, moduleName, event, props, statusMeta, utils);
        const bsModal = root.bootstrap?.Modal?.getOrCreateInstance(modalEl);
        attachModalButtonActions(modalEl, moduleName, event, recordId, bsModal);
        bsModal.show();
    }

    function setElementTextById(id, text) {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = text;
        }
    }

    function populateModalFields(modalEl, moduleName, event, props, statusMeta, utils) {
        setElementTextById(`cal-status-modal-title-${moduleName}`, event.title || __t("Event details"));
        setElementTextById(`cal-status-field-start-${moduleName}`, utils?.formatEventDateTimePolish(event.start));
        setElementTextById(
            `cal-status-field-end-${moduleName}`,
            utils?.formatEventDateTimePolish(event.end || event.start)
        );
        setElementTextById(`cal-status-field-location-${moduleName}`, props.location || "—");
        setElementTextById(`cal-status-field-company-${moduleName}`, props.parentCompany || "—");
        setElementTextById(`cal-status-field-contact-${moduleName}`, props.contactName || "—");
        setElementTextById(`cal-status-field-process-${moduleName}`, props.processName || "—");
        setElementTextById(`cal-status-field-description-${moduleName}`, props.description || "—");

        populateMeetingUrl(document.getElementById(`cal-status-field-meeting-url-${moduleName}`), props.meetingUrl);
        populateAttendees(document.getElementById(`cal-status-field-attendees-${moduleName}`), props.attendees);

        const statusEl = document.getElementById(`cal-status-field-status-${moduleName}`);
        if (statusEl) {
            const safeColor = escapeHtml(statusMeta.color);
            const safeIcon = escapeHtml(statusMeta.icon);
            const safeLabel = escapeHtml(statusMeta.label);
            statusEl.innerHTML = `<span class="badge bg-${safeColor}-lt text-${safeColor}">`
                + `<i class="bi ${safeIcon} me-1"></i>${safeLabel}</span>`;
        }
    }

    function populateMeetingUrl(el, rawUrl) {
        if (!el) {
            return;
        }
        const cleanUrl = String(rawUrl || "").trim();
        if (!cleanUrl) {
            el.textContent = "—";
            return;
        }
        let candidate = `https://${cleanUrl}`;
        if (/^https?:\/\//i.test(cleanUrl) || cleanUrl.includes(":")) {
            candidate = cleanUrl;
        }
        try {
            const parsed = new URL(candidate);
            if (parsed.protocol !== "http:" && parsed.protocol !== "https:") {
                el.textContent = "—";
                return;
            }
            const link = document.createElement("a");
            link.href = parsed.href;
            link.target = "_blank";
            link.rel = "noopener noreferrer";
            link.className = "text-truncate d-inline-block mw-100";
            link.textContent = cleanUrl;
            el.replaceChildren(link);
        } catch {
            el.textContent = "—";
        }
    }

    function populateAttendees(el, attendeesProp) {
        if (!el) {
            return;
        }
        if (!attendeesProp) {
            el.textContent = "—";
            return;
        }
        try {
            const parsed = typeof attendeesProp === "string" ? JSON.parse(attendeesProp) : attendeesProp;
            const attList = Array.isArray(parsed) ? parsed : [];
            if (attList.length === 0) {
                el.textContent = "—";
                return;
            }
            const badges = attList.map((att) => {
                const rawName = att.name || att.email || __t("Guest");
                const initial = rawName.slice(0, 1).toUpperCase();
                const emailHtml = att.email ? ` (${escapeHtml(att.email)})` : "";
                return `<span class="badge bg-secondary-subtle text-secondary me-1 mb-1">`
                    + `<span class="avatar avatar-xs rounded-circle bg-primary-lt text-primary me-1">`
                    + `${escapeHtml(initial)}</span>${escapeHtml(rawName)}${emailHtml}</span>`;
            });
            el.innerHTML = badges.join("");
        } catch {
            el.textContent = String(attendeesProp);
        }
    }

    function attachModalButtonActions(modalEl, moduleName, event, recordId, bsModal) {
        const utils = root.AmmonlyCalendarUtils;
        const sidePanel = root.AmmonlyCalendarSidePanel;

        const detailBtn = document.getElementById(`btn-cal-status-view-detail-${moduleName}`);
        if (detailBtn) {
            detailBtn.href = `${utils?.getModuleRouteUrl(moduleName)}/${recordId}`;
        }

        const editBtn = document.getElementById(`btn-cal-status-edit-drawer-${moduleName}`);
        if (editBtn) {
            editBtn.onclick = () => {
                bsModal?.hide();
                sidePanel?.openCalendarSidePanel(moduleName, null, null, null, false, recordId);
            };
        }

        modalEl.querySelectorAll(`[id^="btn-cal-status-send-invite-"]`).forEach((inviteBtn) => {
            inviteBtn.onclick = () => {
                bsModal?.hide();
                const composeUrl = `/htmx/mail/compose?module=calendar&record_id=${recordId}&action=invite`;
                handleMailInviteOpen(composeUrl);
            };
        });

        attachStatusActionButtons(modalEl, moduleName, event, recordId, bsModal);
    }

    function handleMailInviteOpen(composeUrl) {
        const drawer = document.getElementById("global-mail-compose-container");
        if (drawer && globalThis.htmx) {
            drawer.classList.remove("d-none");
            globalThis.htmx.ajax("GET", composeUrl, {
                target: "#global-mail-compose-container",
                swap: "innerHTML",
            });
        } else {
            globalThis.AmmonlySafeRedirector?.safeRedirect(composeUrl, "/calendar");
        }
    }

    function attachStatusActionButtons(modalEl, moduleName, event, recordId, bsModal) {
        const completeBtn = document.getElementById(`btn-cal-action-complete-${moduleName}`);
        if (completeBtn) {
            completeBtn.onclick = () => updateCalendarEventStatus(moduleName, recordId, "completed", bsModal);
        }

        const cancelBtn = document.getElementById(`btn-cal-action-cancel-${moduleName}`);
        if (cancelBtn) {
            cancelBtn.onclick = () => updateCalendarEventStatus(moduleName, recordId, "cancelled", bsModal);
        }

        modalEl.querySelectorAll(`.btn-cal-postpone-opt[data-module="${moduleName}"]`).forEach((optBtn) => {
            optBtn.onclick = () => {
                const minutes = Number.parseInt(optBtn.dataset.offsetMinutes || "1440", 10);
                executePostponeEvent(moduleName, event, recordId, minutes, bsModal);
            };
        });

        const customBtn = modalEl.querySelector(`#btn-cal-postpone-custom-${moduleName}`);
        if (customBtn) {
            customBtn.onclick = () => {
                bsModal?.hide();
                root.AmmonlyCalendarSidePanel?.openCalendarSidePanel(
                    moduleName, null, null, null, false, recordId, null, "postponed"
                );
            };
        }
    }

    async function executePostponeEvent(moduleName, event, recordId, minutes, bsModal) {
        const utils = root.AmmonlyCalendarUtils;
        const offsetMs = minutes * 60 * 1000;
        const origStart = event.start instanceof Date ? event.start : new Date(event.start);
        let origEnd = null;
        if (event.end) {
            origEnd = event.end instanceof Date ? event.end : new Date(event.end);
        }
        const durationMs = origEnd ? (origEnd.getTime() - origStart.getTime()) : (60 * 60 * 1000);

        const newStart = new Date(origStart.getTime() + offsetMs);
        const newEnd = new Date(newStart.getTime() + durationMs);

        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/engine/${moduleName}/${recordId}`, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": utils?.getCsrfToken() || "",
                },
                body: JSON.stringify({
                    status: "postponed",
                    start_date: utils?.formatToSql(newStart),
                    end_date: utils?.formatToSql(newEnd),
                }),
            });

            if (res.ok) {
                bsModal?.hide();
                root.AmmonlyCalendar?.refetchEvents(moduleName);
                utils?.showNotification("success", __t("Event has been successfully postponed."));
            } else {
                utils?.showNotification("error", __t("Error while postponing event."));
            }
        } catch (e) {
            console.error("[AmmonlyCalendarStatusModal] Postpone error:", e);
            utils?.showNotification("error", __t("Server connection error."));
        }
    }

    root.AmmonlyCalendarStatusModal = Object.freeze({
        openEventStatusModal,
        updateCalendarEventStatus,
        populateMeetingUrl,
    });
})(globalThis);
