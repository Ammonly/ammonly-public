/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/** Ammonly 360° Record Workspace Controller (3-Column CRM, Channel Strip & Unified Activity Stream). */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundElements = new WeakSet();

    function markBound(el) {
        if (!el || typeof el !== "object" || boundElements.has(el) || el.dataset?.r360Bound === "1") return false;
        boundElements.add(el);
        if (el.dataset) el.dataset.r360Bound = "1";
        return true;
    }
    const notifyToast = (msg, type = "success") =>
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    function refreshWorkspaceView() {
        const nav = globalThis.AmmonlySurfaceNavigator;
        const curUrl = (globalThis.location?.pathname || "/") + (globalThis.location?.search || "");
        if (document.getElementById?.("ammonly-workspace-outlet") && typeof nav?.navigateWorkspace === "function") {
            nav.navigateWorkspace(curUrl, { pushHistory: false, skipDirtyCheck: true });
        } else globalThis.location?.reload?.();
    }
    const csrfHeader = () => globalThis.AmmonlyApiClient?.getCsrfToken?.() || globalThis.AmmonlyUtils?.getCsrfToken?.();
    function prefixPath(rawPath, workspaceEl) {
        let scoped = String(workspaceEl?.dataset?.basePath || "").trim();
        while (scoped.endsWith("/")) scoped = scoped.slice(0, -1);
        const globalBase = globalThis.AmmonlyUtils.resolveBasePath();
        if (scoped && scoped !== globalBase) {
            return rawPath.startsWith(`${scoped}/`) || rawPath === scoped ? rawPath : `${scoped}${rawPath}`;
        }
        return globalThis.AmmonlyUtils.prefixPath(rawPath);
    }
    const jsonHeaders = () => ({
        "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfHeader(),
    });
    function switchMobileColumn(workspaceEl, colName) {
        (workspaceEl.querySelectorAll?.("[data-r360-mobile-col]") || []).forEach((t) => {
            const active = t.dataset.r360MobileCol === colName;
            t.classList.toggle("active", active); t.setAttribute("aria-selected", active ? "true" : "false");
        });
        (workspaceEl.querySelectorAll?.("[data-r360-col-pane]") || []).forEach((p) => {
            const active = p.dataset.r360ColPane === colName;
            p.classList.toggle("d-none", !active); p.classList.toggle("d-flex", active);
        });
    }
    function bindMobileColumnSwitcher(workspaceEl) {
        (workspaceEl.querySelectorAll?.("[data-r360-mobile-col]") || []).forEach((tab) => {
            if (markBound(tab)) tab.addEventListener("click", () =>
                switchMobileColumn(workspaceEl, tab.dataset.r360MobileCol || "details"));
        });
    }
    const ensureStreamVisibleOnMobile = (ws) => {
        if (typeof globalThis.innerWidth === "number" && globalThis.innerWidth < 992) switchMobileColumn(ws, "stream");
    };
    function bindNoteFocusShortcuts(workspaceEl) {
        (workspaceEl.querySelectorAll?.('[data-r360-action="focus-note"]') || []).forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", (e) => {
                e.stopPropagation?.(); ensureStreamVisibleOnMobile(workspaceEl);
                selectTimelineFilterByType(workspaceEl, "comment");
                if (globalThis.AmmonlyRecord360InlineComposer?.focusNoteComposer?.(workspaceEl)) return;
                const tlCard = workspaceEl.querySelector?.('[data-r360-timeline="1"]');
                globalThis.AmmonlyRecord360TimelineActions?.openNoteModal?.(workspaceEl, tlCard);
            });
        });
    }
    function bindCommunicationAndCopyShortcuts(workspaceEl) {
        (workspaceEl.querySelectorAll?.('[data-r360-action="compose-email"]') || []).forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", (e) => {
                e.preventDefault?.(); e.stopPropagation?.();
                const to = btn.dataset.emailTo || "", presentation = btn.dataset.presentation || "";
                const module = btn.dataset.module || workspaceEl.dataset?.module || "";
                const recId = Number.parseInt(btn.dataset.recordId || workspaceEl.dataset?.recordId || "0", 10) || 0;
                if (typeof globalThis.openMailComposer === "function") {
                    const opts = { to, module, recordId: recId };
                    if (presentation) opts.presentation = presentation;
                    globalThis.openMailComposer(opts);
                } else {
                    const url = prefixPath(`/webmail?compose=1&to=${encodeURIComponent(to)}`, workspaceEl);
                    globalThis.AmmonlySafeRedirector?.safeRedirect?.(url, "/webmail");
                }
            });
        });
        (workspaceEl.querySelectorAll?.("[data-r360-copy]") || []).forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", async () => {
                const val = (btn.dataset.r360Copy || "").trim();
                if (!val) return;
                try {
                    await globalThis.navigator?.clipboard?.writeText?.(val);
                    notifyToast(__t("Copied to clipboard"), "success");
                } catch (err) { globalThis.console?.warn?.("[Record360] Clipboard write unavailable:", err); }
            });
        });
    }
    function bindPortfolioTabs(workspaceEl) {
        (workspaceEl.querySelectorAll?.(".engine-r360-portfolio-card") || []).forEach((card) => {
            if (!markBound(card)) return;
            const [btns, panes] = [
                card.querySelectorAll?.("[data-r360-tab-target]") || [],
                card.querySelectorAll?.(".engine-r360-tab-pane") || [],
            ];
            btns.forEach((btn) => btn.addEventListener("click", () => {
                btns.forEach((b) => {
                    b.classList.toggle("active", b === btn); b.setAttribute("aria-selected", String(b === btn));
                });
                panes.forEach((p) => p.classList.toggle("d-none", p.id !== btn.dataset.r360TabTarget));
            }));
        });
    }
    async function linkMmRecordIfNeeded(workspaceEl, btn, saveResult) {
        if (btn.dataset.relationType !== "M:M") return;
        const newId = saveResult?.data?.id || saveResult?.id || null;
        const srcMod = btn.dataset.sourceModule || workspaceEl.dataset?.module || "";
        const srcId = btn.dataset.sourceId || workspaceEl.dataset?.recordId || "";
        const tgtMod = btn.dataset.targetModule || "";
        if (!newId || !srcMod || !srcId || !tgtMod || !globalThis.AmmonlyApiClient?.raw) return;
        const linkPath = `/htmx/engine/${encodeURIComponent(srcMod)}/${encodeURIComponent(srcId)}`
            + `/relations/${encodeURIComponent(tgtMod)}/link`;
        await globalThis.AmmonlyApiClient.raw(prefixPath(linkPath, workspaceEl), {
            method: "POST", headers: jsonHeaders(), body: JSON.stringify({ target_id: newId }),
        });
    }
    function bindQuickCreateModals(workspaceEl) {
        (workspaceEl.querySelectorAll?.(".js-r360-open-modal") || []).forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", (e) => {
                e.preventDefault?.(); e.stopPropagation?.();
                const url = btn.dataset.modalUrl || "";
                if (!url) return;
                const payload = btn.dataset.prefillField && btn.dataset.prefillValue
                    ? { [btn.dataset.prefillField]: btn.dataset.prefillValue } : null;
                if (globalThis.AmmonlyGridModals?.openCreateModal) {
                    globalThis.AmmonlyGridModals.openCreateModal(
                        url, btn.dataset.targetModule || "",
                        async (res) => { await linkMmRecordIfNeeded(workspaceEl, btn, res); refreshWorkspaceView(); },
                        "create", payload
                    );
                } else {
                    const cleanUrl = url.replace("?modal=1&", "?").replace("?modal=1", "");
                    globalThis.AmmonlySafeRedirector?.safeRedirect?.(cleanUrl, "/");
                }
            });
        });
    }
    const mkEl = (tag, cls, txt = null) => {
        const el = Object.assign(document.createElement(tag), cls ? { className: cls } : {});
        if (txt !== null) el.textContent = txt;
        return el;
    };
    const ALLOWED_TL_TYPES = new Set(["email", "calendar", "comment", "document", "checklist", "audit"]);
    function createNoteTimelineNode(content, meta = {}) {
        const row = mkEl("div", "engine-r360-timeline-item engine-r360-timeline-item--comment");
        Object.assign(row.dataset, { r360TimelineType: "comment", r360Unread: "0" });
        const card = mkEl("div", "engine-r360-tl-card engine-r360-tl-card--comment engine-r360-tl-card--read");
        const header = mkEl("div", "engine-r360-tl-header d-flex align-items-start justify-content-between gap-2");
        const titleWrap = mkEl("div", "d-flex flex-wrap align-items-center gap-1 min-w-0");
        const iconBox = mkEl("span", "engine-r360-tl-inline-icon engine-r360-tl-inline-icon--comment");
        iconBox.appendChild(mkEl("i", "bi bi-chat-left-text-fill"));
        const noteLabel = __t("Note"), stamp = new Date().toISOString().slice(0, 16).replace("T", " ");
        titleWrap.appendChild(iconBox);
        titleWrap.appendChild(mkEl("span", "fw-semibold text-body engine-r360-tl-title", noteLabel));
        if (meta.isPinned) {
            const pCls = "badge bg-warning-subtle text-warning-emphasis border border-warning-subtle fs-xs";
            titleWrap.appendChild(mkEl("span", pCls, __t("Pinned")));
        }
        if (meta.docRefLabel) {
            titleWrap.appendChild(mkEl("span", "badge bg-purple-lt text-purple fs-xs", meta.docRefLabel));
        }
        const rightWrap = mkEl("div", "engine-r360-tl-date-wrap d-flex align-items-center gap-1 flex-shrink-0");
        const dateCls = "engine-r360-tl-date text-body-secondary fs-xs engine-r360-tabular text-nowrap";
        rightWrap.appendChild(mkEl("span", dateCls, stamp));
        header.appendChild(titleWrap); header.appendChild(rightWrap);
        const footer = mkEl("div", "engine-r360-tl-footer d-flex align-items-end justify-content-between gap-2 mt-1");
        const snippet = mkEl("div", "engine-r360-tl-body-line flex-grow-1 min-w-0 text-body text-break", content);
        snippet.dataset.r360SnippetOpen = "1";
        const actions = mkEl("div", "engine-r360-tl-hover-actions hstack gap-1 flex-shrink-0 align-self-end");
        const prevBtn = Object.assign(mkEl("button", "engine-r360-tl-action-btn"), { type: "button" });
        Object.assign(prevBtn.dataset, {
            r360PreviewTrigger: "1", previewType: "comment", previewTypeLabel: noteLabel,
            previewIcon: "bi bi-chat-left-text-fill", previewTitle: noteLabel, previewWhen: stamp, previewBody: content,
        });
        prevBtn.appendChild(mkEl("i", "bi bi-eye"));
        actions.appendChild(prevBtn); footer.appendChild(snippet); footer.appendChild(actions);
        card.appendChild(header); card.appendChild(footer); row.appendChild(card);
        return row;
    }

    const resolvePreviewModal = (tc) => tc.querySelector?.('[data-r360-role="timeline-preview-modal"]')
        || document.getElementById?.(`r360-tl-preview-modal-${tc.dataset?.recordId || "0"}`);
    function applyPreviewModalHeader(modalEl, ds) {
        const type = ALLOWED_TL_TYPES.has(ds.previewType || "comment") ? (ds.previewType || "comment") : "comment";
        const [iconWrap, iconEl] = [
            modalEl.querySelector?.('[data-r360-preview-role="icon-wrap"]'),
            modalEl.querySelector?.('[data-r360-preview-role="icon"]'),
        ];
        if (iconWrap) iconWrap.className = `engine-r360-tl-icon engine-r360-tl-icon--${type} flex-shrink-0`;
        const rawIcon = ds.previewIcon || "";
        if (iconEl) iconEl.className = /^bi bi-[a-z0-9-]+$/.test(rawIcon) ? rawIcon : "bi bi-chat-left-text-fill";
        return type;
    }
    function applyPreviewModalLink(modalEl, rawUrl) {
        const linkEl = modalEl.querySelector?.('[data-r360-preview-role="record-link"]');
        const url = (rawUrl || "").trim(), safeRel = url.startsWith("/") && !url.startsWith("//");
        if (linkEl && safeRel) linkEl.setAttribute("href", url);
        linkEl?.classList?.toggle("d-none", !safeRel); linkEl?.classList?.toggle("d-inline-flex", safeRel);
    }
    function openTimelineEntryPreview(timelineCard, btn) {
        const modalEl = btn ? resolvePreviewModal(timelineCard) : null;
        if (!modalEl) return;
        const ds = btn.dataset || {}, type = applyPreviewModalHeader(modalEl, ds);
        const setTxt = (role, val) => {
            const el = modalEl.querySelector?.(`[data-r360-preview-role="${role}"]`);
            if (el) el.textContent = val; return el;
        };
        setTxt("type-badge", ds.previewTypeLabel || type); setTxt("when", ds.previewWhen || "");
        setTxt("title", ds.previewTitle || ""); setTxt("author", ds.previewAuthor || "—");
        const m1 = (ds.previewMetaPrimary || "").trim(), m2 = (ds.previewMetaSecondary || "").trim();
        setTxt("meta-primary", m1);
        modalEl.querySelector?.('[data-r360-preview-role="meta-primary-wrap"]')?.classList?.toggle("d-none", !m1);
        setTxt("meta-secondary", m2)?.classList?.toggle("d-none", !m2);
        setTxt("body", (ds.previewBody || "").trim() || "—");
        applyPreviewModalLink(modalEl, ds.previewUrl);
        if (document.body && modalEl.parentElement !== document.body) document.body.appendChild(modalEl);
        globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl)?.show?.();
    }

    function syncTimelineContextualActions(timelineCard, filterType) {
        const actTarget = filterType === "call" ? "calendar" : filterType;
        (timelineCard.querySelectorAll?.("[data-r360-activity-btn]") || []).forEach((btn) => {
            const highlight = filterType !== "all" && filterType !== "audit"
                && (btn.dataset.r360ActivityBtn || "") === actTarget;
            btn.classList.toggle("btn-primary", highlight); btn.classList.toggle("btn-ghost-primary", !highlight);
        });
    }

    function prependNoteToFeed(workspaceEl, timelineCard, feedEl, countBadge, content, meta = {}) {
        if (!feedEl) return;
        feedEl.querySelector?.('[data-r360-role="timeline-empty"]')?.remove?.();
        const node = createNoteTimelineNode(content, meta);
        if (feedEl.prepend) feedEl.prepend(node); else feedEl.appendChild(node);
        if (countBadge) countBadge.textContent = String((Number.parseInt(countBadge.textContent || "0", 10) || 0) + 1);
        globalThis.AmmonlyRecord360Pagination?.syncTimelinePagination?.(timelineCard, { page: 1 });
        ["all", "comment"].forEach((chKey) => {
            const cnt = workspaceEl?.querySelector?.(`[data-r360-channel-count="${chKey}"]`);
            if (cnt) {
                cnt.textContent = String((Number.parseInt(cnt.textContent || "0", 10) || 0) + 1);
                cnt.classList?.remove?.("d-none");
            }
        });
    }
    function selectTimelineFilterByType(workspaceEl, filterType) {
        const timelineCard = workspaceEl.querySelector?.('[data-r360-timeline="1"]');
        if (!timelineCard) return;
        const feedEl = timelineCard.querySelector?.('[data-r360-role="timeline-feed"]');
        const countBadge = timelineCard.querySelector?.('[data-r360-role="timeline-count"]');
        (timelineCard.querySelectorAll?.("[data-r360-timeline-filter]") || []).forEach((b) => {
            const isMatch = (b.dataset.r360TimelineFilter || "all") === filterType;
            b.classList.toggle("active", isMatch); b.setAttribute("aria-pressed", isMatch ? "true" : "false");
        });
        (workspaceEl.querySelectorAll?.("[data-r360-channel-filter]") || []).forEach((c) => {
            const isActive = (c.dataset.r360ChannelFilter || "all") === filterType;
            c.classList.toggle("active", isActive); c.setAttribute("aria-pressed", isActive ? "true" : "false");
        });
        syncTimelineContextualActions(timelineCard, filterType);
        globalThis.AmmonlyRecord360InlineComposer?.syncComposerChannel?.(timelineCard, filterType);
        if (globalThis.AmmonlyRecord360Pagination?.applyTimelineFilterAndPaginate) {
            globalThis.AmmonlyRecord360Pagination.applyTimelineFilterAndPaginate(timelineCard, filterType);
            return;
        }
        let visible = 0;
        const items = feedEl?.querySelectorAll?.("[data-r360-timeline-type]") || [];
        items.forEach((item) => {
            const matches = filterType === "all" || (item.dataset?.r360TimelineType === filterType);
            item.classList.toggle("d-none", !matches);
            if (matches) visible += 1;
        });
        feedEl?.querySelector?.('[data-r360-role="timeline-filter-empty"]')
            ?.classList?.toggle?.("d-none", !(items.length > 0 && visible === 0));
        if (countBadge) countBadge.textContent = String(visible);
    }

    function bindFeedPreviewClicks(timelineCard, feedEl) {
        feedEl?.addEventListener?.("click", (e) => {
            const prevBtn = e.target?.closest?.('[data-r360-preview-trigger="1"]');
            if (prevBtn) { e.preventDefault?.(); openTimelineEntryPreview(timelineCard, prevBtn); return; }
            const snip = e.target?.closest?.('[data-r360-snippet-open="1"]');
            const cardBtn = snip?.closest?.(".engine-r360-timeline-item")
                ?.querySelector?.('[data-r360-preview-trigger="1"]');
            if (cardBtn) openTimelineEntryPreview(timelineCard, cardBtn);
        });
    }
    function bindLegacyQuickNote(workspaceEl, timelineCard, feedEl, countBadge) {
        const noteInput = timelineCard.querySelector?.('[data-r360-role="quick-note-input"]');
        const noteSubmit = timelineCard.querySelector?.('[data-r360-role="quick-note-submit"]');
        if (!noteInput || !noteSubmit) return;
        const submitQuickNote = async () => {
            const content = (noteInput?.value || "").trim();
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const id = encodeURIComponent(workspaceEl.dataset?.recordId || "");
            if (!content || !mod || !id) return false;
            const res = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/engine/${mod}/${id}/quick-note`, workspaceEl),
                {
                    method: "POST", headers: jsonHeaders(),
                    body: JSON.stringify({ content, target_url: globalThis.location?.pathname || null }),
                }
            );
            if (!res.ok) return false;
            noteInput.value = "";
            globalThis.AmmonlyRecord360TimelineActions?.applyMarkAllReadDom?.(timelineCard);
            prependNoteToFeed(workspaceEl, timelineCard, feedEl, countBadge, content);
            notifyToast(__t("Note added."), "success");
            return true;
        };
        noteSubmit.addEventListener("click", submitQuickNote);
        noteInput.addEventListener("keydown", (e) => {
            if (e.key === "Enter") { e.preventDefault?.(); submitQuickNote(); }
        });
    }
    function bindChannelStripAndTimeline(workspaceEl) {
        (workspaceEl.querySelectorAll?.("[data-r360-channel-filter]:not([data-r360-timeline-filter])") || [])
            .forEach((card) => {
                if (!markBound(card)) return;
                card.addEventListener("click", (e) => {
                    if (e.target?.closest?.("button, a")) return;
                    const ch = card.dataset.r360ChannelFilter || "all";
                    ensureStreamVisibleOnMobile(workspaceEl);
                    selectTimelineFilterByType(workspaceEl, card.classList.contains("active") ? "all" : ch);
                });
            });
        const timelineCard = workspaceEl.querySelector?.('[data-r360-timeline="1"]');
        if (!timelineCard || !markBound(timelineCard)) return;
        (timelineCard.querySelectorAll?.("[data-r360-timeline-filter]") || []).forEach((btn) =>
            btn.addEventListener("click", () =>
                selectTimelineFilterByType(workspaceEl, btn.dataset.r360TimelineFilter || "all")));
        const feedEl = timelineCard.querySelector?.('[data-r360-role="timeline-feed"]');
        const countBadge = timelineCard.querySelector?.('[data-r360-role="timeline-count"]');
        const helpers = { prefixPath, jsonHeaders, notifyToast, refreshWorkspaceView, prependNoteToFeed };
        bindFeedPreviewClicks(timelineCard, feedEl);
        globalThis.AmmonlyRecord360TimelineActions?.mountTimelineActions?.(workspaceEl, timelineCard, helpers);
        globalThis.AmmonlyRecord360InlineComposer?.mountInlineComposer?.(workspaceEl, timelineCard, helpers);
        bindLegacyQuickNote(workspaceEl, timelineCard, feedEl, countBadge);
    }
    function bindTaskCompletion(workspaceEl) {
        (workspaceEl.querySelectorAll?.("[data-r360-complete-event]") || []).forEach((btn) => {
            if (!markBound(btn)) return;
            btn.addEventListener("click", async () => {
                const eventId = btn.dataset.r360CompleteEvent;
                if (!eventId) return;
                const path = `/api/v1/engine/calendar/${encodeURIComponent(eventId)}/complete-and-followup`;
                const res = await globalThis.AmmonlyApiClient.raw(prefixPath(path, workspaceEl), {
                    method: "POST", headers: jsonHeaders(), body: JSON.stringify({ status: "completed" }),
                });
                if (!res.ok) return;
                const row = workspaceEl.querySelector?.(`[data-r360-task-row="${eventId}"]`);
                const scope = row?.closest?.('[data-r360-paged-scope="1"]');
                row?.remove?.();
                if (scope) globalThis.AmmonlyRecord360Pagination?.syncMiniPagerScope?.(scope);
            });
        });
    }
    function bindCustomizerDelegates(workspaceEl) {
        globalThis.AmmonlyChecklistWidget?.mountWidget?.(workspaceEl.querySelector?.("#ammonly-checklist-widget"));
        const custApi = globalThis.AmmonlyRecordFieldsCustomizer;
        if (!custApi) return;
        const relDrawer = workspaceEl.querySelector?.('[data-r360-customizer="1"]');
        if (relDrawer) custApi.mountRelationsDrawer?.(relDrawer, workspaceEl);
        (workspaceEl.querySelectorAll?.('[data-fields-customizer="1"]') || [])
            .forEach((d) => custApi.mountFieldsDrawer?.(d));
    }
    const mountWorkspace = (el) => {
        if (!el) return;
        [bindMobileColumnSwitcher, bindNoteFocusShortcuts, bindCommunicationAndCopyShortcuts,
            bindPortfolioTabs, bindQuickCreateModals, bindChannelStripAndTimeline,
            bindTaskCompletion, bindCustomizerDelegates].forEach((fn) => fn(el));
        globalThis.AmmonlyRecord360Pagination?.mountWorkspacePagination?.(el);
        globalThis.AmmonlyRecord360RelationModal?.mountRelationControls?.(el);
    };
    const init = (scope = document) =>
        (scope?.querySelectorAll?.('[data-r360-workspace="1"]') || []).forEach(mountWorkspace);
    function handleHtmxAfterSwap(event) {
        const enclosing = (event?.detail?.elt || event?.detail?.target || event?.target)
            ?.closest?.('[data-r360-workspace="1"]');
        if (enclosing) mountWorkspace(enclosing); else init(document);
    }
    if (document.readyState === "loading") document.addEventListener?.("DOMContentLoaded", () => init(document));
    else init(document);
    document.addEventListener?.("htmx:afterSwap", handleHtmxAfterSwap);
    document.addEventListener?.("amm:surfaceSwapped", () => init(document));
    root.AmmonlyRecord360Workspace = Object.freeze({ init, mountWorkspace, handleHtmxAfterSwap });
})(globalThis);
