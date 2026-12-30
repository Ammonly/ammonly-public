/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly 360° Contextual Inline Quick-Composer Controller (`record-360-inline-composer.js`).
 * Synchronizes active timeline channel (`all`/`comment`, `email`, `calendar`, `document`, `audit`)
 * with its compact inline creation form (`200-450px`) directly above the timeline stream.
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundComposers = new WeakSet();
    const stagedDocFiles = new WeakMap();

    const pad2 = (n) => String(n).padStart(2, "0");
    const fmtLocal = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`
        + `T${pad2(d.getHours())}:${pad2(d.getMinutes())}`;

    function stripFileExtension(fileName) {
        const s = String(fileName || "").trim(), dot = s.lastIndexOf(".");
        return dot > 0 ? s.slice(0, dot) : s;
    }
    function extractFileExtension(fileName) {
        const s = String(fileName || "").trim(), dot = s.lastIndexOf(".");
        return dot > 0 ? s.slice(dot + 1).toLowerCase() : "";
    }
    function resolveScopedTier(workspaceEl) {
        return String(workspaceEl?.dataset?.tier || globalThis.document?.body?.dataset?.managedTier || "").trim();
    }
    function toSqlDateTime(localVal, isAllDay = false) {
        const s = String(localVal || "").trim().replace("T", " ");
        if (!s) return "";
        if (isAllDay) return `${s.slice(0, 10)} 00:00:00`;
        return s.length === 16 ? `${s}:00` : s;
    }

    function ensureDefaultCalendarDates(composerEl) {
        const startIn = composerEl.querySelector?.('[data-r360-composer-cal="start"]');
        const endIn = composerEl.querySelector?.('[data-r360-composer-cal="end"]');
        if (!startIn || startIn.value) return;
        const start = new Date();
        start.setMinutes(start.getMinutes() < 30 ? 30 : 60, 0, 0);
        startIn.value = fmtLocal(start);
        if (endIn && !endIn.value) endIn.value = fmtLocal(new Date(start.getTime() + 3600000));
    }

    function syncComposerChannel(timelineCard, filterType = "all") {
        const composerEl = timelineCard?.querySelector?.('[data-r360-inline-composer="1"]');
        if (!composerEl) return;
        const targetPane = filterType === "all" ? "comment" : filterType;
        const panes = Array.from(composerEl.querySelectorAll?.("[data-r360-composer-pane]") || []);
        let hasVisible = false;
        panes.forEach((pane) => {
            const match = filterType !== "audit" && pane.dataset.r360ComposerPane === targetPane;
            pane.classList.toggle("d-none", !match);
            if (match) hasVisible = true;
        });
        composerEl.classList.toggle("d-none", !hasVisible);
        if (targetPane === "calendar" && hasVisible) ensureDefaultCalendarDates(composerEl);
    }

    function focusNoteComposer(workspaceEl) {
        const tlCard = workspaceEl?.querySelector?.('[data-r360-timeline="1"]');
        const input = tlCard?.querySelector?.('[data-r360-composer-note="content"]');
        if (!tlCard || !input) return false;
        syncComposerChannel(tlCard, "comment");
        input.focus?.();
        return true;
    }

    function renderMentionSuggestions(items, textarea, val, pos, dropdown, hideFn) {
        items.slice(0, 6).forEach((u) => {
            const handle = String(u.username || "").trim();
            if (!handle) return;
            const btn = Object.assign(document.createElement("button"), {
                type: "button",
                className: "list-group-item list-group-item-action py-1 px-2 small d-flex justify-content-between",
            });
            btn.appendChild(Object.assign(document.createElement("span"), {
                className: "fw-semibold", textContent: `@${handle}`,
            }));
            btn.appendChild(Object.assign(document.createElement("span"), {
                className: "text-body-secondary ms-2 text-truncate",
                textContent: String(u.display_name || u.full_name || ""),
            }));
            btn.addEventListener("click", () => {
                textarea.value = val.slice(0, pos).replace(/@([a-zA-Z0-9._-]{2,32})$/, `@${handle} `) + val.slice(pos);
                hideFn(); textarea.focus?.();
            });
            dropdown.appendChild(btn);
        });
        dropdown.classList.remove("d-none");
    }

    function bindNotePane(workspaceEl, timelineCard, composerEl, helpers) {
        const textarea = composerEl.querySelector?.('[data-r360-composer-note="content"]');
        const pinCheck = composerEl.querySelector?.('[data-r360-composer-note="pin"]');
        const dropdown = composerEl.querySelector?.('[data-r360-composer-note="mentions"]');
        const submitBtn = composerEl.querySelector?.('[data-r360-composer-submit="comment"]');
        if (!textarea || !submitBtn) return;

        const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
        const hideMentions = () => { dropdown?.classList?.add("d-none"); if (dropdown) dropdown.textContent = ""; };

        textarea.addEventListener("input", async () => {
            const val = String(textarea.value || "");
            const pos = typeof textarea.selectionStart === "number" ? textarea.selectionStart : val.length;
            const m = /(?:^|\s)@([a-zA-Z0-9._-]{2,32})$/.exec(val.slice(0, pos));
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || "");
            if (!m || !dropdown || !mod || !id || !globalThis.AmmonlyApiClient?.raw) { hideMentions(); return; }
            const qPath = `/api/v1/engine/${mod}/${id}/activity-stream`
                + `?autocomplete_mention=${encodeURIComponent(m[1])}`;
            const url = helpers.prefixPath(qPath, workspaceEl);
            const res = await globalThis.AmmonlyApiClient.raw(
                url, { headers: { Accept: "application/json" }, ...tierOpt }
            );
            const json = res?.ok ? await res.json().catch(() => null) : null;
            const items = Array.isArray(json?.data?.items) ? json.data.items : [];
            hideMentions();
            if (items.length > 0) renderMentionSuggestions(items, textarea, val, pos, dropdown, hideMentions);
        });

        const submitNote = async () => {
            const content = String(textarea.value || "").trim();
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || "");
            if (!content || !mod || !id || !globalThis.AmmonlyApiClient?.raw) return;
            const isPinned = Boolean(pinCheck?.checked);
            submitBtn.disabled = true;
            try {
                const url = helpers.prefixPath(`/api/v1/engine/${mod}/${id}/quick-note`, workspaceEl);
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    method: "POST", headers: helpers.jsonHeaders(), ...tierOpt,
                    body: JSON.stringify({
                        content, is_pinned: isPinned, target_url: globalThis.location?.pathname || null,
                    }),
                });
                if (!res?.ok) { helpers.notifyToast(__t("r360_toast_note_save_failed"), "danger"); return; }
                textarea.value = ""; if (pinCheck) pinCheck.checked = false; hideMentions();
                globalThis.AmmonlyRecord360TimelineActions?.applyMarkAllReadDom?.(timelineCard);
                helpers.prependNoteToFeed(
                    workspaceEl, timelineCard,
                    timelineCard.querySelector?.('[data-r360-role="timeline-feed"]'),
                    timelineCard.querySelector?.('[data-r360-role="timeline-count"]'),
                    content, { isPinned }
                );
                helpers.notifyToast(__t("Note added."), "success");
            } finally { submitBtn.disabled = false; }
        };
        submitBtn.addEventListener("click", submitNote);
        textarea.addEventListener("keydown", (e) => {
            if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault?.(); submitNote(); }
        });
    }

    function bindEmailPane(workspaceEl, composerEl, helpers) {
        const q = (k) => composerEl.querySelector?.(`[data-r360-composer-email="${k}"]`);
        const [mboxEl, toEl, ccWrap, ccEl, subjEl, bodyEl] = [
            "mailbox", "to", "cc-wrap", "cc", "subject", "body",
        ].map(q);
        const submitBtn = composerEl.querySelector?.('[data-r360-composer-submit="email"]');

        q("toggle-cc")?.addEventListener?.("click", () => ccWrap?.classList?.toggle("d-none"));
        q("open-full")?.addEventListener?.("click", () => {
            globalThis.openMailComposer?.({
                to: String(toEl?.value || "").trim(), cc: String(ccEl?.value || "").trim(),
                subject: String(subjEl?.value || "").trim(), body: String(bodyEl?.value || ""),
                module: workspaceEl.dataset?.module || "",
                recordId: Number.parseInt(workspaceEl.dataset?.recordId || "0", 10) || 0,
                presentation: "modal",
            });
        });
        if (!submitBtn || !mboxEl) return;

        submitBtn.addEventListener("click", async () => {
            const toVal = String(toEl?.value || "").trim(), ccVal = String(ccEl?.value || "").trim();
            if ((!toVal && !ccVal) || !globalThis.AmmonlyApiClient?.raw) { toEl?.focus?.(); return; }
            const fd = new FormData();
            fd.append("mailbox_id", String(mboxEl.value || ""));
            fd.append("to", toVal);
            if (ccVal) fd.append("cc", ccVal);
            fd.append("subject", String(subjEl?.value || "").trim());
            fd.append("editor_format", "plain");
            fd.append("body_text", String(bodyEl?.value || ""));
            fd.append("body_html", "");
            fd.append("context_module", workspaceEl.dataset?.module || "");
            fd.append("context_record_id", workspaceEl.dataset?.recordId || "");

            const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
            submitBtn.disabled = true;
            try {
                const url = helpers.prefixPath("/htmx/mail/send", workspaceEl);
                const res = await globalThis.AmmonlyApiClient.raw(url, { method: "POST", body: fd, ...tierOpt });
                if (!res?.ok) { helpers.notifyToast(__t("r360_toast_email_failed"), "danger"); return; }
                if (subjEl) subjEl.value = "";
                if (bodyEl) bodyEl.value = "";
                helpers.notifyToast(__t("r360_toast_email_sent"), "success");
                helpers.refreshWorkspaceView();
            } finally { submitBtn.disabled = false; }
        });
    }

    function buildCalendarPayload(composerEl, els) {
        ensureDefaultCalendarDates(composerEl);
        const isAllDay = Boolean(els.allDayEl?.checked);
        const startSql = toSqlDateTime(els.startEl?.value, isAllDay);
        const endSql = toSqlDateTime(els.endEl?.value || els.startEl?.value, isAllDay);
        const payload = {
            subject: String(els.subjEl.value || "").trim(), event_type: els.typeEl?.value || "meeting",
            status: "planned", start_date: startSql, end_date: endSql || startSql, is_all_day: isAllDay ? 1 : 0,
        };
        const desc = String(els.descEl?.value || "").trim();
        if (desc) payload.description = desc;
        applyOptionalPrefill(payload, composerEl.dataset?.prefillCalField, composerEl.dataset?.prefillRefValue);
        return payload;
    }

    function bindCalendarPane(workspaceEl, composerEl, helpers) {
        const q = (k) => composerEl.querySelector?.(`[data-r360-composer-cal="${k}"]`);
        const els = {
            subjEl: q("subject"), typeEl: q("event-type"), startEl: q("start"),
            endEl: q("end"), allDayEl: q("all-day"), descEl: q("description"),
        };
        const submitBtn = composerEl.querySelector?.('[data-r360-composer-submit="calendar"]');
        if (!submitBtn || !els.subjEl) return;

        els.startEl?.addEventListener?.("change", () => {
            if (!els.endEl || !els.startEl.value) return;
            const s = new Date(els.startEl.value), e = els.endEl.value ? new Date(els.endEl.value) : null;
            if (!Number.isNaN(s.getTime()) && (!e || Number.isNaN(e.getTime()) || e <= s)) {
                els.endEl.value = fmtLocal(new Date(s.getTime() + 3600000));
            }
        });

        submitBtn.addEventListener("click", async () => {
            if (!String(els.subjEl.value || "").trim() || !globalThis.AmmonlyApiClient?.raw) {
                els.subjEl.focus?.(); return;
            }
            const payload = buildCalendarPayload(composerEl, els);
            const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
            submitBtn.disabled = true;
            try {
                const url = helpers.prefixPath("/api/v1/engine/calendar", workspaceEl);
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    method: "POST", headers: helpers.jsonHeaders(), ...tierOpt, body: JSON.stringify(payload),
                });
                if (!res?.ok) { helpers.notifyToast(__t("r360_toast_calendar_failed"), "danger"); return; }
                els.subjEl.value = "";
                if (els.descEl) els.descEl.value = "";
                helpers.notifyToast(__t("r360_toast_calendar_added"), "success");
                helpers.refreshWorkspaceView();
            } finally { submitBtn.disabled = false; }
        });
    }

    function updateStagedDocumentFiles(composerEl, filesList, nameEl, fileLbl) {
        const arr = Array.from(filesList || []);
        stagedDocFiles.set(composerEl, arr);
        if (fileLbl) {
            fileLbl.textContent = arr.length > 0
                ? arr.map((f) => f.name).join(", ")
                : (fileLbl.dataset?.defaultLabel || __t("r360_inline_doc_drop_hint"));
        }
        if (arr.length > 0 && nameEl && !String(nameEl.value || "").trim()) {
            nameEl.value = stripFileExtension(arr[0].name);
        }
    }

    function bindDocumentDropEvents(composerEl, dropEl, fileInput, nameEl, fileLbl) {
        fileInput?.addEventListener?.("change", () =>
            updateStagedDocumentFiles(composerEl, fileInput.files, nameEl, fileLbl));
        if (!dropEl) return;
        ["dragenter", "dragover"].forEach((ev) => dropEl.addEventListener(ev, (e) => {
            e.preventDefault?.(); dropEl.classList.add("is-dragover");
        }));
        ["dragleave", "drop"].forEach((ev) => dropEl.addEventListener(ev, (e) => {
            e.preventDefault?.(); dropEl.classList.remove("is-dragover");
        }));
        dropEl.addEventListener("drop", (e) => {
            if (e.dataTransfer?.files?.length) {
                updateStagedDocumentFiles(composerEl, e.dataTransfer.files, nameEl, fileLbl);
            }
        });
    }

    function applyOptionalPrefill(payload, fieldKey, fieldVal) {
        if (fieldKey && fieldVal) payload[fieldKey] = fieldVal;
    }

    function buildDocumentDraft(composerEl, els) {
        const docType = String(els.typeEl?.value || "internal");
        const files = stagedDocFiles.get(composerEl) || Array.from(els.fileInput?.files || []);
        const firstFile = files[0]?.name || "";
        const docName = String(els.nameEl.value || "").trim() || stripFileExtension(firstFile);
        const linkUrl = String(els.linkEl?.value || "").trim();
        if (!docName) return null;
        if (docType === "link" && !linkUrl) return null;

        const payload = { document_name: docName, document_type: docType, document_status: "draft" };
        if (docType === "link") payload.link_url = linkUrl;
        const ext = docType === "link" ? "" : extractFileExtension(firstFile);
        if (ext) payload.extension = ext;
        const desc = String(els.descEl?.value || "").trim();
        if (desc) payload.description = desc;
        applyOptionalPrefill(payload, composerEl.dataset?.prefillDocField, composerEl.dataset?.prefillRefValue);
        return { docType, files, payload };
    }

    async function uploadDocumentFilesIfNeeded(workspaceEl, helpers, docId, files, tier, tierOpt) {
        if (files.length === 0) return;
        const fd = new FormData();
        files.forEach((f) => fd.append("files[]", f));
        const upUrl = helpers.prefixPath(`/api/v1/documents/${docId}/upload-files`, workspaceEl);
        await globalThis.AmmonlyApiClient.raw(upUrl, { method: "POST", body: fd, ...tierOpt });
    }

    function bindDocumentPane(workspaceEl, composerEl, helpers) {
        const q = (k) => composerEl.querySelector?.(`[data-r360-composer-doc="${k}"]`);
        const els = {
            nameEl: q("name"), typeEl: q("type"), fileWrap: q("file-wrap"), dropEl: q("dropzone"),
            fileInput: q("files"), fileLbl: q("file-label"), linkWrap: q("link-wrap"),
            linkEl: q("link-url"), descEl: q("description"),
        };
        const submitBtn = composerEl.querySelector?.('[data-r360-composer-submit="document"]');
        if (!submitBtn || !els.nameEl) return;

        const syncDocTypeMode = () => {
            const isLink = String(els.typeEl?.value || "internal") === "link";
            els.fileWrap?.classList?.toggle("d-none", isLink);
            els.linkWrap?.classList?.toggle("d-none", !isLink);
        };
        els.typeEl?.addEventListener?.("change", syncDocTypeMode);
        syncDocTypeMode();
        bindDocumentDropEvents(composerEl, els.dropEl, els.fileInput, els.nameEl, els.fileLbl);

        submitBtn.addEventListener("click", async () => {
            const draft = buildDocumentDraft(composerEl, els);
            if (!draft || !globalThis.AmmonlyApiClient?.raw) {
                (String(els.nameEl.value || "").trim() ? els.linkEl : els.nameEl)?.focus?.();
                return;
            }
            const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
            submitBtn.disabled = true;
            try {
                const createUrl = helpers.prefixPath("/api/v1/engine/documents", workspaceEl);
                const res = await globalThis.AmmonlyApiClient.raw(createUrl, {
                    method: "POST", headers: helpers.jsonHeaders(), ...tierOpt, body: JSON.stringify(draft.payload),
                });
                const json = res?.ok ? await res.json().catch(() => null) : null;
                const docId = Number(json?.data?.id || json?.id || 0);
                if (!res?.ok || docId <= 0) {
                    helpers.notifyToast(__t("r360_toast_document_failed"), "danger"); return;
                }
                if (draft.docType !== "link") {
                    await uploadDocumentFilesIfNeeded(workspaceEl, helpers, docId, draft.files, tier, tierOpt);
                }
                els.nameEl.value = "";
                if (els.linkEl) els.linkEl.value = "";
                if (els.descEl) els.descEl.value = "";
                updateStagedDocumentFiles(composerEl, [], els.nameEl, els.fileLbl);
                helpers.notifyToast(__t("r360_toast_document_added"), "success");
                helpers.refreshWorkspaceView();
            } finally { submitBtn.disabled = false; }
        });
    }

    function mountInlineComposer(workspaceEl, timelineCard, helpers) {
        const composerEl = timelineCard?.querySelector?.('[data-r360-inline-composer="1"]');
        if (!composerEl || boundComposers.has(composerEl)) return;
        boundComposers.add(composerEl);
        bindNotePane(workspaceEl, timelineCard, composerEl, helpers);
        bindEmailPane(workspaceEl, composerEl, helpers);
        bindCalendarPane(workspaceEl, composerEl, helpers);
        bindDocumentPane(workspaceEl, composerEl, helpers);
        const activeBtn = timelineCard.querySelector?.("[data-r360-timeline-filter].active");
        syncComposerChannel(timelineCard, activeBtn?.dataset?.r360TimelineFilter || "all");
    }

    root.AmmonlyRecord360InlineComposer = Object.freeze({
        mountInlineComposer, syncComposerChannel, focusNoteComposer,
    });
})(globalThis);
