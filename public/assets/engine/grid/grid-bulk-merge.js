/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-bulk-merge.js
 * @description Universal DataGrid, Hierarchy, Record Lock, Ticket Split, KB, SLA & Sync UI controller.
 */
(() => {
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function ensureSharedModal() {
        let modalEl = document.getElementById("modal-universal-record-merge");
        if (!modalEl) {
            modalEl = document.createElement("div");
            modalEl.id = "modal-universal-record-merge";
            modalEl.className = "modal modal-blur fade";
            modalEl.tabIndex = -1;
            document.body.appendChild(modalEl);
        }
        return modalEl;
    }

    function prefixPath(url) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(url) : url;
    }

    function isSafeHtmxPath(url) {
        const str = String(url || "").trim();
        if (!str.startsWith("/") || str.startsWith("//")) return false;
        const rawBase = typeof globalThis.AmmonlyUtils?.resolveBasePath === "function"
            ? globalThis.AmmonlyUtils.resolveBasePath()
            : (document.body?.dataset?.basePath ?? "");
        const base = /^[a-z]+_$/i.test(String(rawBase).trim()) ? "" : String(rawBase).trim();
        if (str.startsWith("/htmx/") || (base !== "" && str.startsWith(`${base}/htmx/`))) return true;
        const seg = /^\/([a-z0-9_-]+)\/htmx\//.exec(str)?.[1] || "";
        return Boolean(seg && globalThis.AmmonlyUtils?.isValidTierSlug?.(seg));
    }

    async function loadHtmlIntoSharedModal(url) {
        const targetUrl = prefixPath(url);
        if (!isSafeHtmxPath(targetUrl)) {
            return;
        }
        const response = await globalThis.AmmonlyApiClient.raw(targetUrl, {
            headers: { "HX-Request": "true" },
            accept: "text/html",
        });
        if (!response.ok) return;
        const ct = (response.headers?.get?.("content-type") || "").toLowerCase();
        if (ct && !ct.includes("text/html") && !ct.includes("application/xhtml+xml")) {
            return;
        }
        const html = await response.text();
        const modalEl = ensureSharedModal();
        modalEl.innerHTML = html;
        if (globalThis.htmx) {
            globalThis.htmx.process(modalEl);
        }
        if (globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function closeSharedModalAndReload() {
        const modalEl = document.getElementById("modal-universal-record-merge");
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
        }
        globalThis.location?.reload();
    }

    async function openMergeModal(moduleName, selectedIds) {
        if (!moduleName || !Array.isArray(selectedIds) || selectedIds.length < 2) {
            return;
        }
        const idsParam = selectedIds
            .map((id) => Number.parseInt(String(id), 10))
            .filter((n) => n > 0)
            .join(",");
        await loadHtmlIntoSharedModal(
            `/htmx/engine/${encodeURIComponent(moduleName)}/merge?ids=${encodeURIComponent(idsParam)}`
        );
    }

    async function postUrlEncoded(url, payload) {
        const body = new URLSearchParams(payload);
        return globalThis.AmmonlyApiClient.raw(prefixPath(url), {
            method: "POST",
            headers: { "HX-Request": "true" },
            body,
        });
    }

    async function toggleRecordLock(moduleName, recordId, mode = "toggle") {
        const response = await postUrlEncoded(
            `/htmx/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(String(recordId))}/lock`,
            { mode }
        );
        if (response.ok) {
            globalThis.location?.reload();
        }
        return response.ok;
    }

    function runAsyncAction(promise) {
        promise?.catch?.((err) => globalThis.AmmonlyDebug?.(err));
    }

    async function handleBulkMergeClick(mergeBtn) {
        const moduleName = mergeBtn.dataset.module || "";
        const selector = [
            ".js-grid-row-checkbox:checked",
            ".js-hierarchy-node-checkbox:checked",
            ".engine-row-select-cb:checked",
        ].join(", ");
        let checked = Array.from(document.querySelectorAll(selector))
            .map((el) => el.value || el.dataset.id);
        if (checked.length < 2 && globalThis.AmmonlyGridSelection?.getSelectedIds) {
            checked = await globalThis.AmmonlyGridSelection.getSelectedIds(moduleName);
        }
        await openMergeModal(moduleName, checked);
    }

    function handleLockClick(lockBtn) {
        const moduleName = lockBtn.dataset.module || "tickets";
        const recordId = Number.parseInt(lockBtn.dataset.recordId || "0", 10);
        const mode = lockBtn.dataset.handlerKey === "engine-action-force-unlock"
            ? "unlock"
            : (lockBtn.dataset.lockMode || "toggle");
        if (recordId > 0) {
            runAsyncAction(toggleRecordLock(moduleName, recordId, mode));
        }
    }

    function handleSplitClick(splitBtn) {
        const mod = splitBtn.dataset.module || "tickets";
        const tid = splitBtn.dataset.ticketId || splitBtn.dataset.recordId || "0";
        const eid = splitBtn.dataset.emailId || "0";
        const cid = splitBtn.dataset.commentId || "0";
        runAsyncAction(loadHtmlIntoSharedModal(
            `/htmx/engine/${encodeURIComponent(mod)}/${encodeURIComponent(tid)}/split`
            + `?email_id=${encodeURIComponent(eid)}&comment_id=${encodeURIComponent(cid)}`
        ));
    }

    function handleKbPublishClick(kbPubBtn) {
        const tid = kbPubBtn.dataset.ticketId || kbPubBtn.dataset.recordId || "0";
        runAsyncAction(loadHtmlIntoSharedModal(`/htmx/engine/tickets/${encodeURIComponent(tid)}/publish-kb`));
    }

    function handleKbSearchClick(kbSearchBtn) {
        const target = kbSearchBtn.dataset.targetTextarea || "";
        runAsyncAction(loadHtmlIntoSharedModal(
            `/htmx/engine/knowledge_base/quick-search?target=${encodeURIComponent(target)}`
        ));
    }

    function handleInsertKbSnippetClick(insertBtn) {
        const snippet = insertBtn.dataset.snippet || "";
        const selector = insertBtn.dataset.targetTextarea || "";
        const textarea = (selector ? document.querySelector(selector) : null)
            || document.querySelector(".composer-textarea");
        if (textarea) {
            textarea.value = textarea.value ? `${textarea.value}\n\n${snippet}` : snippet;
            textarea.focus();
        }
        const modalEl = document.getElementById("modal-universal-record-merge");
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
        }
    }

    async function handleVoteKbClick(voteBtn) {
        const aid = voteBtn.dataset.articleId || "0";
        const helpful = voteBtn.dataset.helpful || "1";
        const res = await postUrlEncoded(`/htmx/engine/knowledge_base/${encodeURIComponent(aid)}/vote`, { helpful });
        if (!res.ok) return;
        const data = await res.json();
        const span = voteBtn.querySelector("span");
        if (span && data?.data?.helpful_yes_count !== undefined) {
            span.textContent = String(data.data.helpful_yes_count);
        }
    }

    function handleSmartCreateClick(smartBtn) {
        runAsyncAction((async () => {
            let eid = Number.parseInt(smartBtn.dataset.emailId || "0", 10) || 0;
            if (eid <= 0 && smartBtn.dataset.mailboxId && smartBtn.dataset.uid) {
                const res = await postUrlEncoded("/htmx/mail/message/relations/detect", {
                    mailbox_id: smartBtn.dataset.mailboxId,
                    folder: smartBtn.dataset.folder || "INBOX",
                    uid: smartBtn.dataset.uid,
                });
                if (res.ok) {
                    const html = await res.text();
                    const match = /data-email-id="(\d+)"/.exec(html);
                    eid = match ? Number.parseInt(match[1], 10) : 0;
                    if (eid > 0) smartBtn.dataset.emailId = String(eid);
                }
            }
            if (eid <= 0) return;
            await loadHtmlIntoSharedModal(`/htmx/engine/emails/${encodeURIComponent(String(eid))}/smart-create`);
        })());
    }

    async function handleSyncItemClick(syncItemBtn) {
        const mod = syncItemBtn.dataset.module || "tickets";
        const rid = syncItemBtn.dataset.recordId || "0";
        const tmod = syncItemBtn.dataset.targetModule || mod;
        const trid = syncItemBtn.dataset.targetRecordId || rid;
        const res = await postUrlEncoded(
            `/htmx/engine/${encodeURIComponent(mod)}/${encodeURIComponent(rid)}/sync-toggle`,
            { target_module: tmod, target_record_id: trid }
        );
        if (!res.ok) return;
        const html = await res.text();
        const auditContainer = document.getElementById(`record-sync-audit-container-${rid}`);
        if (auditContainer && html) {
            auditContainer.innerHTML = html;
            if (globalThis.htmx) globalThis.htmx.process(auditContainer);
        }
    }

    async function handleSlaPauseClick(slaPauseBtn) {
        const tid = slaPauseBtn.dataset.ticketId || slaPauseBtn.dataset.recordId || "0";
        const mode = slaPauseBtn.dataset.mode || "toggle";
        const res = await postUrlEncoded(`/htmx/engine/tickets/${encodeURIComponent(tid)}/sla-pause`, { mode });
        if (res.ok) globalThis.location?.reload();
    }

    async function handlePendingPresetClick(pendingPresetBtn) {
        const tid = pendingPresetBtn.dataset.ticketId || "0";
        const hours = pendingPresetBtn.dataset.hours || "24";
        const status = pendingPresetBtn.dataset.status || "pending_reminder";
        const res = await postUrlEncoded(
            `/htmx/engine/tickets/${encodeURIComponent(tid)}/pending-timer`,
            { hours, status }
        );
        if (res.ok) globalThis.location?.reload();
    }

    const CLICK_DISPATCH_RULES = [
        {
            selector: "[data-action='bulk-merge-records'], [data-action='merge_records'], "
                + "[data-handler-key='engine-bulk-merge']",
            handler: (btn) => runAsyncAction(handleBulkMergeClick(btn)),
        },
        {
            selector: "[data-action='toggle-record-lock'], [data-handler-key='engine-action-lock-record'], "
                + "[data-handler-key='engine-action-force-unlock']",
            handler: handleLockClick,
        },
        {
            selector: "[data-action='open-ticket-split-modal'], [data-handler-key='ticket-action-split']",
            handler: handleSplitClick,
        },
        {
            selector: "[data-action='open-kb-publish-modal'], [data-handler-key='ticket-action-publish-kb']",
            handler: handleKbPublishClick,
        },
        { selector: "[data-action='open-kb-search-modal']", handler: handleKbSearchClick },
        { selector: "[data-action='insert-kb-snippet']", handler: handleInsertKbSnippetClick },
        { selector: "[data-action='vote-kb-article']", handler: (btn) => runAsyncAction(handleVoteKbClick(btn)) },
        { selector: "[data-action='open-webmail-smart-create']", handler: handleSmartCreateClick },
        { selector: "[data-action='toggle-item-sync']", handler: (btn) => runAsyncAction(handleSyncItemClick(btn)) },
        {
            selector: "[data-action='sla-pause-toggle'], [data-handler-key='ticket-action-pause-sla']",
            handler: (btn) => runAsyncAction(handleSlaPauseClick(btn)),
        },
        {
            selector: "[data-action='set-pending-preset']",
            handler: (btn) => runAsyncAction(handlePendingPresetClick(btn)),
        },
    ];

    document.addEventListener("click", (e) => {
        if (!e.target || typeof e.target.closest !== "function") return;
        for (const rule of CLICK_DISPATCH_RULES) {
            const btn = e.target.closest(rule.selector);
            if (btn) {
                e.preventDefault();
                rule.handler(btn);
                return;
            }
        }
    });

    for (const evt of ["recordsMerged", "ticketSplitCreated", "kbArticlePublished", "smartRecordCreated"]) {
        document.body.addEventListener(evt, () => closeSharedModalAndReload());
    }

    globalThis.AmmonlyBulkMerge = { openMergeModal, toggleRecordLock, loadHtmlIntoSharedModal };
})();
