/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/** Ammonly 360° Timeline 2.0 Interactive Actions Controller (Mark-Read, Note, Calendar & Document Actions). */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundNodes = new WeakSet();
    const markOnce = (el) => {
        if (!el || typeof el !== "object" || boundNodes.has(el)) return false;
        boundNodes.add(el);
        return true;
    };
    function showBsModal(modalEl) {
        if (!modalEl) return null;
        if (typeof document !== "undefined" && document.body && modalEl.parentElement !== document.body) {
            document.body.appendChild(modalEl);
        }
        const inst = globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl);
        inst?.show?.();
        return inst;
    }
    const hideBsModal = (modalEl) => globalThis.bootstrap?.Modal?.getInstance?.(modalEl)?.hide?.();
    const pad2 = (n) => String(n).padStart(2, "0");
    const fmtLocal = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`
        + `T${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
    function toDateTimeLocalValue(raw) {
        const clean = String(raw || "").trim().replace(" ", "T");
        if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(clean)) return clean.slice(0, 16);
        if (/^\d{4}-\d{2}-\d{2}$/.test(clean)) return `${clean}T09:00`;
        const d = new Date();
        d.setMinutes(0, 0, 0); d.setHours(d.getHours() + 1);
        return fmtLocal(d);
    }
    function shiftDateTimeLocal(val, addMs) {
        const parsed = new Date(val);
        const base = Number.isNaN(parsed.getTime()) ? new Date() : parsed;
        return fmtLocal(new Date(base.getTime() + addMs));
    }
    function toSqlDateTime(localVal) {
        const s = String(localVal || "").trim().replace("T", " ");
        if (!s) return "";
        return s.length === 16 ? `${s}:00` : s;
    }

    function applyMarkAllReadDom(timelineCard) {
        if (!timelineCard) return;
        (timelineCard.querySelectorAll?.('[data-r360-unread="1"]') || []).forEach((item) => {
            item.dataset.r360Unread = "0";
            const card = item.querySelector?.(".engine-r360-tl-card");
            card?.classList?.remove("engine-r360-tl-card--unread");
            card?.classList?.add("engine-r360-tl-card--read");
            const title = item.querySelector?.(".engine-r360-tl-title");
            if (title?.classList?.contains?.("fw-bold")) {
                title.classList.remove("fw-bold");
                title.classList.add("fw-semibold");
            }
            item.querySelector?.('[data-r360-role="unread-dot"]')?.remove?.();
        });
        timelineCard.querySelector?.('[data-r360-role="timeline-unread-badge"]')?.classList?.add("d-none");
        const cnt = timelineCard.querySelector?.('[data-r360-role="timeline-unread-count"]');
        if (cnt) cnt.textContent = "0";
        const btn = timelineCard.querySelector?.('[data-r360-action="mark-timeline-read"]');
        if (btn) {
            btn.classList.remove("btn-outline-primary");
            btn.classList.add("btn-ghost-secondary", "opacity-75");
            const readLbl = btn.dataset?.labelRead || __t("r360_all_timeline_read");
            btn.setAttribute("title", readLbl);
            btn.setAttribute("aria-label", readLbl);
        }
    }

    function resolveModal(timelineCard, role, idPrefix) {
        return timelineCard?.querySelector?.(`[data-r360-role="${role}"]`)
            || (typeof document !== "undefined"
                ? document.getElementById?.(`${idPrefix}-${timelineCard?.dataset?.recordId || "0"}`) : null);
    }

    function renderMentionItems(items, textarea, val, pos, dropdown, hideMentions) {
        items.slice(0, 6).forEach((u) => {
            const handle = String(u.username || "").trim();
            if (!handle) return;
            const b = document.createElement("button");
            b.type = "button";
            b.className = "list-group-item list-group-item-action py-1 px-2 small d-flex justify-content-between";
            const left = document.createElement("span");
            left.className = "fw-semibold";
            left.textContent = `@${handle}`;
            const right = document.createElement("span");
            right.className = "text-body-secondary ms-2 text-truncate";
            right.textContent = String(u.display_name || u.full_name || "");
            b.appendChild(left);
            b.appendChild(right);
            b.addEventListener("click", () => {
                textarea.value = val.slice(0, pos).replace(/@([a-zA-Z0-9._-]{2,32})$/, `@${handle} `)
                    + val.slice(pos);
                hideMentions();
                textarea.focus?.();
            });
            dropdown.appendChild(b);
        });
        dropdown.classList.remove("d-none");
    }

    function bindNoteModalController(workspaceEl, timelineCard, helpers) {
        const modalEl = resolveModal(timelineCard, "timeline-note-modal", "r360-tl-note-modal");
        if (!modalEl || !markOnce(modalEl)) return;
        const textarea = modalEl.querySelector?.('[data-r360-note-role="textarea"]');
        const pinCheck = modalEl.querySelector?.('[data-r360-note-role="pin-checkbox"]');
        const chipWrap = modalEl.querySelector?.('[data-r360-note-role="context-chip-wrap"]');
        const chipText = modalEl.querySelector?.('[data-r360-note-role="context-chip-text"]');
        const dropdown = modalEl.querySelector?.('[data-r360-note-role="mention-dropdown"]');

        const clearContextChip = () => {
            modalEl.dataset.docPrefix = "";
            if (chipText) chipText.textContent = "";
            chipWrap?.classList?.add("d-none");
            chipWrap?.classList?.remove("d-flex");
        };
        modalEl.querySelector?.('[data-r360-note-role="context-chip-clear"]')
            ?.addEventListener?.("click", clearContextChip);

        const hideMentions = () => {
            dropdown?.classList?.add("d-none");
            if (dropdown?.replaceChildren) dropdown.replaceChildren();
            else if (dropdown) dropdown.textContent = "";
        };

        textarea?.addEventListener?.("input", async () => {
            const val = String(textarea.value || "");
            const pos = typeof textarea.selectionStart === "number" ? textarea.selectionStart : val.length;
            const m = /(?:^|\s)@([a-zA-Z0-9._-]{2,32})$/.exec(val.slice(0, pos));
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || "");
            if (!m || !dropdown || !mod || !id) { hideMentions(); return; }
            const url = helpers.prefixPath(
                `/api/v1/engine/${mod}/${id}/activity-stream?autocomplete_mention=${encodeURIComponent(m[1])}`,
                workspaceEl
            );
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { Accept: "application/json" } });
            const json = res.ok ? await res.json().catch(() => null) : null;
            const items = Array.isArray(json?.data?.items) ? json.data.items : [];
            hideMentions();
            if (items.length > 0) renderMentionItems(items, textarea, val, pos, dropdown, hideMentions);
        });

        const submitModalNote = async () => {
            const rawText = String(textarea?.value || "").trim();
            const prefix = String(modalEl.dataset.docPrefix || "").trim();
            const content = prefix ? `${prefix} ${rawText}`.trim() : rawText;
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || "");
            if (!rawText || !mod || !id) return;
            const isPinned = Boolean(pinCheck?.checked);
            const res = await globalThis.AmmonlyApiClient.raw(
                helpers.prefixPath(`/api/v1/engine/${mod}/${id}/quick-note`, workspaceEl),
                {
                    method: "POST", headers: helpers.jsonHeaders(),
                    body: JSON.stringify({
                        content, is_pinned: isPinned, target_url: globalThis.location?.pathname || null,
                    }),
                }
            );
            if (!res.ok) { helpers.notifyToast(__t("r360_toast_note_save_failed"), "danger"); return; }
            if (textarea) textarea.value = "";
            if (pinCheck) pinCheck.checked = false;
            clearContextChip(); hideMentions(); hideBsModal(modalEl);
            applyMarkAllReadDom(timelineCard);
            helpers.prependNoteToFeed(
                workspaceEl, timelineCard,
                timelineCard.querySelector?.('[data-r360-role="timeline-feed"]'),
                timelineCard.querySelector?.('[data-r360-role="timeline-count"]'),
                content, { isPinned, docRefLabel: prefix ? prefix.replace(/^\[Document:\s*|\]$/g, "") : "" }
            );
            helpers.notifyToast(__t("Note added."), "success");
        };
        modalEl.querySelector?.('[data-r360-note-role="submit"]')?.addEventListener?.("click", submitModalNote);
        textarea?.addEventListener?.("keydown", (e) => {
            if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault?.(); submitModalNote(); }
        });
    }

    function openNoteModal(workspaceEl, timelineCard, options = {}) {
        const modalEl = resolveModal(timelineCard, "timeline-note-modal", "r360-tl-note-modal");
        if (!modalEl) {
            workspaceEl.querySelector?.('[data-r360-role="quick-note-box"]')?.classList?.remove("d-none");
            workspaceEl.querySelector?.('[data-r360-role="quick-note-input"]')?.focus?.();
            return;
        }
        const textarea = modalEl.querySelector?.('[data-r360-note-role="textarea"]');
        const chipWrap = modalEl.querySelector?.('[data-r360-note-role="context-chip-wrap"]');
        const chipText = modalEl.querySelector?.('[data-r360-note-role="context-chip-text"]');
        const docTitle = String(options.docTitle || "").trim();
        modalEl.dataset.docPrefix = docTitle ? `[Document: ${docTitle}]` : "";
        if (chipText) chipText.textContent = modalEl.dataset.docPrefix;
        chipWrap?.classList?.toggle("d-none", !docTitle);
        chipWrap?.classList?.toggle("d-flex", Boolean(docTitle));
        if (textarea) {
            const mention = String(options.replyMention || "").trim().replace(/\s+/g, "_");
            textarea.value = mention ? `@${mention} ` : "";
        }
        showBsModal(modalEl);
        textarea?.focus?.();
    }

    function bindRescheduleModal(workspaceEl, timelineCard, helpers) {
        const reschedModal = resolveModal(timelineCard, "timeline-reschedule-modal", "r360-tl-reschedule-modal");
        if (!reschedModal || !markOnce(reschedModal)) return;
        const startIn = reschedModal.querySelector?.('[data-r360-resched-role="start-input"]');
        const endIn = reschedModal.querySelector?.('[data-r360-resched-role="end-input"]');
        const reasonIn = reschedModal.querySelector?.('[data-r360-resched-role="reason-input"]');
        const PRESET_MS = { "1h": 3600000, "1d": 86400000, "3d": 259200000, "7d": 604800000 };
        (reschedModal.querySelectorAll?.("[data-r360-resched-preset]") || []).forEach((btn) => {
            btn.addEventListener("click", () => {
                const addMs = PRESET_MS[btn.dataset.r360ReschedPreset] || 86400000;
                if (startIn) startIn.value = shiftDateTimeLocal(startIn.value, addMs);
                if (endIn) endIn.value = shiftDateTimeLocal(endIn.value || startIn?.value, addMs);
            });
        });
        reschedModal.querySelector?.('[data-r360-resched-role="submit"]')?.addEventListener?.("click", async () => {
            const eventId = encodeURIComponent(reschedModal.dataset.eventId || "");
            const startSql = toSqlDateTime(startIn?.value);
            if (!eventId || !startSql) return;
            const res = await globalThis.AmmonlyApiClient.raw(
                helpers.prefixPath(`/api/v1/engine/calendar/${eventId}/reschedule`, workspaceEl),
                {
                    method: "POST", headers: helpers.jsonHeaders(),
                    body: JSON.stringify({
                        start_date: startSql, end_date: toSqlDateTime(endIn?.value) || null,
                        reason_note: String(reasonIn?.value || "").trim() || null,
                    }),
                }
            );
            if (!res.ok) { helpers.notifyToast(__t("r360_toast_reschedule_failed"), "danger"); return; }
            hideBsModal(reschedModal); applyMarkAllReadDom(timelineCard);
            helpers.notifyToast(__t("r360_toast_rescheduled"), "success");
            helpers.refreshWorkspaceView();
        });
    }

    function bindCompleteCalendarModal(workspaceEl, timelineCard, helpers) {
        const doneModal = resolveModal(timelineCard, "timeline-complete-cal-modal", "r360-tl-caldone-modal");
        if (!doneModal || !markOnce(doneModal)) return;
        const outIn = doneModal.querySelector?.('[data-r360-caldone-role="outcome-input"]');
        const folSel = doneModal.querySelector?.('[data-r360-caldone-role="followup-select"]');
        doneModal.querySelector?.('[data-r360-caldone-role="submit"]')?.addEventListener?.("click", async () => {
            const eventId = encodeURIComponent(doneModal.dataset.eventId || "");
            if (!eventId) return;
            const fDays = Number.parseInt(folSel?.value || "0", 10) || 0;
            const res = await globalThis.AmmonlyApiClient.raw(
                helpers.prefixPath(`/api/v1/engine/calendar/${eventId}/complete-and-followup`, workspaceEl),
                {
                    method: "POST", headers: helpers.jsonHeaders(),
                    body: JSON.stringify({
                        status: "completed", outcome_note: String(outIn?.value || "").trim() || null,
                        followup_days: fDays > 0 ? fDays : null,
                    }),
                }
            );
            if (!res.ok) { helpers.notifyToast(__t("r360_toast_complete_failed"), "danger"); return; }
            hideBsModal(doneModal); applyMarkAllReadDom(timelineCard);
            helpers.notifyToast(__t("r360_toast_completed"), "success");
            helpers.refreshWorkspaceView();
        });
    }

    function openCompleteCalendarModal(timelineCard, ds) {
        const modalEl = resolveModal(timelineCard, "timeline-complete-cal-modal", "r360-tl-caldone-modal");
        if (!modalEl) return;
        modalEl.dataset.eventId = ds.eventId || "";
        const titleEl = modalEl.querySelector?.('[data-r360-caldone-role="event-title"]');
        if (titleEl) titleEl.textContent = ds.eventTitle || "";
        const outIn = modalEl.querySelector?.('[data-r360-caldone-role="outcome-input"]');
        if (outIn) outIn.value = "";
        const folSel = modalEl.querySelector?.('[data-r360-caldone-role="followup-select"]');
        if (folSel) folSel.value = "0";
        showBsModal(modalEl);
    }

    function openRescheduleCalendarModal(timelineCard, ds) {
        const modalEl = resolveModal(timelineCard, "timeline-reschedule-modal", "r360-tl-reschedule-modal");
        if (!modalEl) return;
        modalEl.dataset.eventId = ds.eventId || "";
        const titleEl = modalEl.querySelector?.('[data-r360-resched-role="event-title"]');
        if (titleEl) titleEl.textContent = ds.eventTitle || "";
        const startVal = toDateTimeLocalValue(ds.startDate);
        const endVal = ds.endDate ? toDateTimeLocalValue(ds.endDate) : shiftDateTimeLocal(startVal, 3600000);
        const startIn = modalEl.querySelector?.('[data-r360-resched-role="start-input"]');
        if (startIn) startIn.value = startVal;
        const endIn = modalEl.querySelector?.('[data-r360-resched-role="end-input"]');
        if (endIn) endIn.value = endVal;
        const reasonIn = modalEl.querySelector?.('[data-r360-resched-role="reason-input"]');
        if (reasonIn) reasonIn.value = "";
        showBsModal(modalEl);
    }

    function composeReplyOrForward(ds, isReply, mod, recId) {
        const pref = isReply ? "Re:" : "Fwd:";
        const rawSub = String(ds.emailSubject || "").trim();
        let subject = pref;
        if (rawSub) {
            subject = rawSub.toLowerCase().startsWith(pref.toLowerCase()) ? rawSub : `${pref} ${rawSub}`;
        }
        const body = `\n\n--- ${ds.emailWhen || ""} ${ds.emailFrom || ""} ---\n${String(ds.emailBody || "").trim()}`;
        globalThis.openMailComposer?.({
            to: isReply ? (ds.emailTo || "") : "", subject, body,
            inReplyTo: isReply ? (ds.inReplyTo || "") : "",
            module: mod, recordId: recId, presentation: "modal",
        });
    }

    const ENTRY_ACTION_HANDLERS = {
        "complete-calendar": ({ timelineCard, ds }) => openCompleteCalendarModal(timelineCard, ds),
        "reschedule-calendar": ({ timelineCard, ds }) => openRescheduleCalendarModal(timelineCard, ds),
        "reply-email": ({ ds, mod, recId }) => composeReplyOrForward(ds, true, mod, recId),
        "forward-email": ({ ds, mod, recId }) => composeReplyOrForward(ds, false, mod, recId),
        "email-document": ({ timelineCard, ds, mod, recId }) => globalThis.openMailComposer?.({
            to: timelineCard.dataset?.recipientEmail || "", subject: ds.documentTitle || "",
            module: mod, recordId: recId,
            attachDocumentId: Number.parseInt(ds.documentId || "0", 10) || 0, presentation: "modal",
        }),
        "note-on-document": ({ workspaceEl, timelineCard, ds }) =>
            openNoteModal(workspaceEl, timelineCard, { docTitle: ds.documentTitle || "" }),
        "reply-note": ({ workspaceEl, timelineCard, ds }) =>
            openNoteModal(workspaceEl, timelineCard, { replyMention: ds.authorUsername || ds.authorName || "" }),
        "pin-note": ({ workspaceEl, ds, helpers }) => {
            if (!ds.commentId) return;
            const cid = encodeURIComponent(ds.commentId);
            globalThis.AmmonlyApiClient.raw(
                helpers.prefixPath(`/api/v1/engine/comments/${cid}/pin`, workspaceEl),
                { method: "POST", headers: helpers.jsonHeaders(), body: JSON.stringify({}) }
            ).then((res) => { if (res.ok) helpers.refreshWorkspaceView(); });
        },
    };

    function dispatchEntryHoverAction(btn, workspaceEl, timelineCard, helpers) {
        const ds = btn.dataset || {};
        const handler = ENTRY_ACTION_HANDLERS[ds.r360EntryAction || ""];
        if (!handler) return;
        const mod = workspaceEl.dataset?.module || timelineCard.dataset?.module || "";
        const recId = Number.parseInt(workspaceEl.dataset?.recordId || timelineCard.dataset?.recordId || "0", 10) || 0;
        handler({ workspaceEl, timelineCard, ds, mod, recId, helpers });
    }

    function bindMarkReadHeaderButton(workspaceEl, timelineCard, helpers) {
        const markBtn = timelineCard.querySelector?.('[data-r360-action="mark-timeline-read"]');
        if (!markBtn || !markOnce(markBtn)) return;
        markBtn.addEventListener("click", async (e) => {
            e.preventDefault?.();
            const mod = encodeURIComponent(workspaceEl.dataset?.module || timelineCard.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || timelineCard.dataset?.recordId || "");
            if (!mod || !id) return;
            const res = await globalThis.AmmonlyApiClient.raw(
                helpers.prefixPath(`/api/v1/engine/${mod}/${id}/mark-timeline-read`, workspaceEl),
                { method: "POST", headers: helpers.jsonHeaders(), body: JSON.stringify({}) }
            );
            if (res.ok) {
                applyMarkAllReadDom(timelineCard);
                helpers.notifyToast(__t("r360_all_timeline_read"), "success");
            }
        });
    }

    function mountTimelineActions(workspaceEl, timelineCard, helpers) {
        if (!workspaceEl || !timelineCard) return;
        bindNoteModalController(workspaceEl, timelineCard, helpers);
        bindRescheduleModal(workspaceEl, timelineCard, helpers);
        bindCompleteCalendarModal(workspaceEl, timelineCard, helpers);
        bindMarkReadHeaderButton(workspaceEl, timelineCard, helpers);

        const openNoteBtn = timelineCard.querySelector?.('[data-r360-action="open-note-modal"]');
        if (openNoteBtn && markOnce(openNoteBtn)) {
            openNoteBtn.addEventListener("click", (e) => {
                e.preventDefault?.(); openNoteModal(workspaceEl, timelineCard);
            });
        }
        const feedEl = timelineCard.querySelector?.('[data-r360-role="timeline-feed"]');
        if (feedEl && markOnce(feedEl)) {
            feedEl.addEventListener("click", (e) => {
                const actBtn = e.target?.closest?.("[data-r360-entry-action]");
                if (!actBtn) return;
                e.preventDefault?.(); e.stopPropagation?.();
                dispatchEntryHoverAction(actBtn, workspaceEl, timelineCard, helpers);
            });
        }
    }

    const handleOutboundMailSent = () =>
        (document.querySelectorAll?.('[data-r360-timeline="1"]') || []).forEach(applyMarkAllReadDom);

    root.AmmonlyRecord360TimelineActions = Object.freeze({
        mountTimelineActions, openNoteModal, applyMarkAllReadDom, handleOutboundMailSent,
    });
})(globalThis);
