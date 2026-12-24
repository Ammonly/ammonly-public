/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** @file ai-copilot.js - Coordinator for Multi-Model AI Copilot Drawer, attachments, threads, voice & Workspace. */
(function () {
    const tr = (key, fallback) => {
        const scoped = `ai_copilot.${key}`;
        if (typeof globalThis.AmmonlyUtils?.t === "function") {
            const sv = globalThis.AmmonlyUtils.t(scoped);
            if (sv && sv !== scoped) return sv;
            const v = globalThis.AmmonlyUtils.t(key);
            if (v && v !== key) return v;
        }
        const dict = globalThis.__AMMONLY_I18N__;
        return (dict && typeof dict === "object" && (dict[scoped] || dict[key])) || fallback;
    };
    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    };
    const orNull = (val) => (val === undefined || val === null || val === "" ? null : val);
    const stripSlashes = (v) => {
        let s = String(v || "").trim();
        while (s.startsWith("/")) s = s.slice(1);
        while (s.endsWith("/")) s = s.slice(0, -1);
        return s;
    };
    const resolveCsrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    const resolveBasePath = () => {
        if (typeof globalThis.AmmonlyUtils?.resolveBasePath === "function") {
            return globalThis.AmmonlyUtils.resolveBasePath();
        }
        const raw = document.body?.dataset?.basePath
            || document.body?.dataset?.tierPrefix || globalThis.AMMONLY_TIER_PREFIX || "";
        let norm = String(raw).trim();
        while (norm.length > 1 && norm.endsWith("/")) norm = norm.slice(0, -1);
        return (/^[a-z]+_$/.test(norm) || norm === "/") ? "" : norm;
    };
    const resolveApiBase = (drawer) => drawer?.dataset?.aiApiBase || `${resolveBasePath()}/api/v1`;
    const resolveTier = (drawer) => drawer?.dataset?.aiTier || document.body?.dataset?.appTier || "panel";
    const apiFetch = async (apiBase, tier, path, method = "GET", body = null) => {
        const resp = await globalThis.AmmonlyApiClient.raw(`${apiBase}${path}`, {
            method, body, headers: { "X-App-Tier": tier },
        });
        const json = await resp.json().catch(() => ({ success: false, error: `HTTP ${resp.status}` }));
        return { status: resp.status, ok: resp.ok && json.success !== false, json };
    };
    const isLeadingTierSegment = (seg) => {
        const clean = String(seg || "").toLowerCase();
        if (!clean) return false;
        const rawPfx = document.body?.dataset?.tierPrefix || globalThis.AMMONLY_TIER_PREFIX;
        const tierPfx = stripSlashes(rawPfx).toLowerCase();
        const baseSeg = stripSlashes(document.body?.dataset?.basePath).toLowerCase();
        const appTier = String(document.body?.dataset?.appTier || "").toLowerCase();
        return clean === tierPfx || clean === baseSeg || clean === appTier
            || Boolean(globalThis.AmmonlyUtils?.isValidTierSlug?.(clean));
    };
    const detectPageContext = () => {
        const grid = document.querySelector("[data-module-name],[data-module]");
        const modFromDom = grid ? (grid.getAttribute("data-module-name") || grid.getAttribute("data-module")) : "";
        const pathname = globalThis.location ? globalThis.location.pathname : "";
        const parts = pathname.split("/").filter(Boolean);
        const numPart = [...parts].reverse().find((p) => /^\d+$/.test(p));
        const recordId = numPart ? Number.parseInt(numPart, 10) : 0;
        const trimmed = parts.length > 0 && isLeadingTierSegment(parts[0]) ? parts.slice(1) : parts;
        const clean = trimmed.filter((p) => !/^\d+$/.test(p) && !["edit", "create", "view"].includes(p));
        const mod = modFromDom || (clean.length > 0 ? clean.join("_").replaceAll("-", "_") : "");
        if (!mod || ["login", "logout", "api"].includes(mod)) return null;
        return { module: mod.slice(0, 64), record_id: recordId > 0 ? recordId : null, path: pathname.slice(0, 160) };
    };
    const syncPromptHeight = (ta) => {
        if (!ta?.style) return;
        ta.style.height = "auto";
        const sh = Number(ta.scrollHeight || 0);
        if (sh > 0) ta.style.height = `${Math.min(156, Math.max(36, sh))}px`;
    };
    const appendPlainBubble = (messagesBox, variantCls, text, metaItems = []) => {
        const emptyState = messagesBox.querySelector("#ai-copilot-empty-state");
        if (emptyState) emptyState.hidden = true;
        const bubble = el("div", `ai-copilot-bubble ${variantCls}`);
        bubble.appendChild(el("div", "", text));
        const list = el("ul", "mb-0 mt-2 ps-3 small text-body-secondary");
        if (Array.isArray(metaItems) && metaItems.length > 0) {
            metaItems.forEach((hint) => list.appendChild(el("li", "", String(hint))));
            bubble.appendChild(list);
        }
        messagesBox.appendChild(bubble);
        messagesBox.scrollTop = messagesBox.scrollHeight;
    };
    const renderUserTurn = (ctx, text, attachments = []) => {
        const A = globalThis.AmmonlyAiAttachments;
        if (typeof A?.appendUserBubble === "function") A.appendUserBubble(ctx.messagesBox, text, attachments);
        else appendPlainBubble(ctx.messagesBox, "ai-copilot-bubble--user", text);
    };
    const renderAssistantTurn = (ctx, text, hints = [], cards = [], uiAction = null, speakIfAuto = false) => {
        const R = globalThis.AmmonlyAiRenderer;
        if (!R) return appendPlainBubble(ctx.messagesBox, "ai-copilot-bubble--assistant", text, hints);
        const bubble = R.appendAssistantBubble(ctx.messagesBox, text, hints, {
            basePath: ctx.basePath, tr, cards, uiAction,
            onSpeakToggle: ctx.speech ? (plain, btn) => ctx.speech.speak(plain, btn) : null,
        });
        if (speakIfAuto && ctx.speech?.isAutoReadEnabled()) {
            const plain = R.extractPlainSpeechText(text, cards, uiAction);
            if (plain) ctx.speech.speak(plain, bubble ? bubble.querySelector(".ai-copilot-tts-btn") : null);
        }
    };
    const extractThreadTurns = (data) => {
        if (Array.isArray(data?.turns)) return data.turns;
        try { const p = JSON.parse(String(data?.turns_json || "[]")); return Array.isArray(p) ? p : []; }
        catch { return []; }
    };
    const renderCardsWithRecordOpener = (ctx, cards) => {
        globalThis.AmmonlyAiRenderer?.renderUiCardsInto(ctx.messagesBox, cards, {
            basePath: ctx.basePath, tr,
            onOpenRecord: (mod, recId) => globalThis.AmmonlyAiWorkspace?.executeUiAction({
                action_type: "record_form", mode: "edit", module: mod, record_id: recId,
                modal_url: `/${mod}/${recId}/edit?modal=1`, full_page_url: `/${mod}/${recId}/edit`, prefill: {},
            }, ctx.workspaceHelpers, false),
        });
    };
    const readSessionItem = (key) => {
        try { return globalThis.sessionStorage?.getItem(key) || ""; } catch { return ""; }
    };
    const writeSessionItem = (key, val) => {
        const onErr = (e) => { if (e) return; };
        try {
            if (val) globalThis.sessionStorage?.setItem(key, val); else globalThis.sessionStorage?.removeItem(key);
        } catch (e) { onErr(e); }
    };
    const createThreadController = (ctx) => {
        const storageKey = `ammonly_ai_thread_${ctx.tier}`;
        const persistThread = (uuid) => writeSessionItem(storageKey, uuid);
        const clearConversationDom = () => {
            ctx.state.activeThreadUuid = "";
            ctx.speech?.stopSpeaking();
            if (ctx.dom.threadSelect) ctx.dom.threadSelect.value = "";
            if (ctx.dom.btnArchiveThread) ctx.dom.btnArchiveThread.hidden = true;
            Array.from(ctx.messagesBox?.children || []).forEach((ch) => {
                if (ch.id === "ai-copilot-empty-state") ch.hidden = false; else ch.remove();
            });
        };
        const resetConversationUi = () => { persistThread(""); ctx.attachments?.clear?.(); clearConversationDom(); };
        const loadThreadHistory = async (uuid) => {
            clearConversationDom();
            if (!uuid) return persistThread("");
            ctx.state.activeThreadUuid = uuid;
            persistThread(uuid);
            if (ctx.dom.threadSelect) ctx.dom.threadSelect.value = uuid;
            if (ctx.dom.btnArchiveThread) ctx.dom.btnArchiveThread.hidden = false;
            const res = await apiFetch(ctx.apiBase, ctx.tier, `/ai/threads/${encodeURIComponent(uuid)}`, "GET");
            if (!res.ok || !res.json.data) return;
            extractThreadTurns(res.json.data).forEach((turn) => {
                const meta = turn.meta || {};
                if (turn.role === "assistant") {
                    renderAssistantTurn(ctx, turn.content || "", meta.hints || [], meta.ui_cards || [], meta.ui_action);
                } else renderUserTurn(ctx, turn.content || "", meta.attachments || []);
                if (Array.isArray(meta.ui_cards) && meta.ui_cards.length > 0) {
                    renderCardsWithRecordOpener(ctx, meta.ui_cards);
                }
                if (meta.ui_action) {
                    globalThis.AmmonlyAiWorkspace?.renderActionSummaryCard?.(
                        ctx.messagesBox, meta.ui_action, ctx.workspaceHelpers
                    );
                }
            });
        };
        const refreshThreads = async () => {
            const aiId = ctx.dom.assistantSelect ? ctx.dom.assistantSelect.value : "";
            const qs = aiId ? `?ai_user_id=${encodeURIComponent(aiId)}` : "";
            const res = await apiFetch(ctx.apiBase, ctx.tier, `/ai/threads${qs}`, "GET");
            const sel = ctx.dom.threadSelect;
            if (!res.ok || !sel) return;
            const firstOpt = sel.querySelector('option[value=""]');
            sel.replaceChildren(...(firstOpt ? [firstOpt] : []));
            const items = res.json.data?.items || [];
            items.forEach((t) => sel.appendChild(Object.assign(el("option", "", t.title || t.thread_uuid), {
                value: t.thread_uuid,
            })));
            const stored = !ctx.state.activeThreadUuid ? readSessionItem(storageKey) : "";
            if (stored && items.some((t) => t.thread_uuid === stored)) return loadThreadHistory(stored);
            sel.value = ctx.state.activeThreadUuid;
            if (ctx.dom.btnArchiveThread) ctx.dom.btnArchiveThread.hidden = !ctx.state.activeThreadUuid;
        };
        return { refreshThreads, resetConversationUi, loadThreadHistory, persistThread };
    };
    const buildChatRequestPayload = (ctx, promptText, apiAttachments) => {
        const liveForm = globalThis.AmmonlyAiWorkspace?.getOpenFormSnapshot?.() || ctx.state.activeOpenForm || {};
        const rawAiId = ctx.dom.assistantSelect ? ctx.dom.assistantSelect.value : "";
        const att = ctx.state.attachedContext, clip = ctx.state.attachedWebClip;
        const defPrompt = tr("attachment_default_prompt", "Analyze the attached material in the current context.");
        const payload = {
            prompt: promptText || (apiAttachments.length > 0 ? defPrompt : ""),
            ai_user_id: rawAiId ? Number.parseInt(rawAiId, 10) : null,
            thread_uuid: orNull(ctx.state.activeThreadUuid),
            context_module: orNull(att?.module), context_record_id: orNull(att?.record_id),
            open_form_module: orNull(liveForm.module), open_form_mode: orNull(liveForm.mode),
            open_form_record_id: orNull(liveForm.record_id), open_form_values: orNull(liveForm.values),
            external_clip: orNull(clip?.text), external_clip_url: orNull(clip?.url),
            locale: document.documentElement?.lang || "pl",
        };
        if (apiAttachments.length > 0) payload.attachments = apiAttachments;
        return payload;
    };
    const renderResponseArtifacts = async (ctx, data) => {
        if (data.thread_uuid) {
            ctx.state.activeThreadUuid = data.thread_uuid;
            ctx.threads.persistThread?.(data.thread_uuid);
            ctx.threads.refreshThreads();
        }
        if (data.message) {
            renderAssistantTurn(ctx, data.message, data.hints || [], data.ui_cards || [], data.ui_action || null, true);
        }
        const R = globalThis.AmmonlyAiRenderer;
        if (R) {
            renderCardsWithRecordOpener(ctx, data.ui_cards || []);
            R.renderTierSwitchCardInto(ctx.messagesBox, data.tier_switch, { basePath: ctx.basePath, tr });
            data.proposal && R.renderProposalCardInto(ctx.messagesBox, data.proposal, {
                apiPost: ctx.apiPost, tier: ctx.tier, tr,
            });
        }
        if (data.ui_action) {
            await globalThis.AmmonlyAiWorkspace?.executeUiAction(data.ui_action, ctx.workspaceHelpers, true);
        }
    };
    const setBusyState = (ctx, b) => {
        ctx.state.isSubmitting = b;
        if (ctx.dom.loadingBar) ctx.dom.loadingBar.hidden = !b;
        if (ctx.dom.sendBtn) ctx.dom.sendBtn.disabled = b;
    };
    const bindFormSubmission = (ctx) => {
        const { form, promptInput, charCounter, btnMic } = ctx.dom;
        const submitTurn = async () => {
            if (ctx.state.isSubmitting) return;
            ctx.speech?.stopAll(btnMic);
            const promptText = promptInput?.value.trim() || "";
            const stagedViews = ctx.attachments?.getAttachments?.() || [];
            const apiAttachments = ctx.attachments?.buildApiAttachments?.() || [];
            if (!promptText && apiAttachments.length === 0) return;
            const payload = buildChatRequestPayload(ctx, promptText, apiAttachments);
            if (promptInput) { promptInput.value = ""; syncPromptHeight(promptInput); }
            if (charCounter) charCounter.textContent = `0 / ${ctx.maxChars}`;
            ctx.clearWebClip(); ctx.attachments?.clear?.(); ctx.setStatus("");
            renderUserTurn(ctx, promptText, stagedViews);
            setBusyState(ctx, true);
            try {
                const res = await ctx.apiPost("/ai/chat/messages", payload);
                const errMsg = res.json?.error || tr("request_failed", "Request could not be completed.");
                if (res.ok && res.json.data) await renderResponseArtifacts(ctx, res.json.data);
                else renderAssistantTurn(ctx, errMsg);
            } finally { setBusyState(ctx, false); }
        };
        form?.addEventListener("submit", (ev) => { ev.preventDefault(); return submitTurn(); });
        promptInput?.addEventListener("keydown", (ev) => {
            if (ev.key !== "Enter" || ev.shiftKey || ev.isComposing) return;
            ev.preventDefault();
            if (typeof form?.requestSubmit === "function") form.requestSubmit(); else submitTurn();
        });
    };
    const bindWebClipAndLifecycle = (drawer, ctx) => {
        const { dom, state, threads } = ctx;
        const syncWebClipPill = () => {
            if (!dom.webClipPill || !dom.webClipText) return;
            const c = state.attachedWebClip;
            dom.webClipPill.hidden = !c;
            if (c) dom.webClipText.textContent = (c.title || c.url || c.text || "").slice(0, 48);
        };
        const syncContextPill = () => {
            if (!dom.ctxPill || !dom.ctxText) return;
            const a = state.attachedContext;
            dom.ctxPill.hidden = !a?.module;
            if (a?.module) dom.ctxText.textContent = a.module + (a.record_id ? " #" + a.record_id : "");
        };
        ctx.clearWebClip = () => { state.attachedWebClip = null; syncWebClipPill(); };
        syncContextPill();
        dom.btnDetachWebClip?.addEventListener("click", ctx.clearWebClip);
        dom.btnDetachCtx?.addEventListener("click", () => { state.attachedContext = null; syncContextPill(); });
        dom.promptInput?.addEventListener("input", () => {
            syncPromptHeight(dom.promptInput);
            if (dom.charCounter) dom.charCounter.textContent = `${dom.promptInput.value.length} / ${ctx.maxChars}`;
        });
        dom.btnNewThread?.addEventListener("click", threads.resetConversationUi);
        dom.threadSelect?.addEventListener("change", () => threads.loadThreadHistory(dom.threadSelect.value));
        const onModelChange = () => { threads.resetConversationUi(); threads.refreshThreads(); };
        dom.assistantSelect?.addEventListener("change", onModelChange);
        dom.btnArchiveThread?.addEventListener("click", async () => {
            if (!state.activeThreadUuid) return;
            const path = `/ai/threads/${encodeURIComponent(state.activeThreadUuid)}`;
            await apiFetch(ctx.apiBase, ctx.tier, path, "DELETE");
            onModelChange();
        });
        globalThis.addEventListener?.("ammonly:bext-webclip", (ev) => {
            const text = String(ev?.detail?.text || "").trim().slice(0, 6000);
            if (!text) return;
            state.attachedWebClip = {
                text, url: String(ev.detail?.url || "").trim().slice(0, 2048),
                title: String(ev.detail?.title || "").trim().slice(0, 120),
            };
            syncWebClipPill();
            if (dom.promptInput && !dom.promptInput.value.trim()) {
                dom.promptInput.value = tr("webclip_default_prompt", "Analyze the attached web clip.");
                syncPromptHeight(dom.promptInput);
                if (dom.charCounter) dom.charCounter.textContent = `${dom.promptInput.value.length} / ${ctx.maxChars}`;
            }
        });
        drawer.addEventListener("shown.bs.offcanvas", () => {
            state.attachedContext = detectPageContext(); syncContextPill();
            ctx.updateOpenFormIndicator(globalThis.AmmonlyAiWorkspace?.getOpenFormSnapshot?.() || null);
            globalThis.AmmonlyAiWorkspace?.syncSplitScreenState?.(); threads.refreshThreads();
        });
        drawer.addEventListener("hidden.bs.offcanvas", () => {
            ctx.speech?.stopAll(dom.btnMic); globalThis.AmmonlyAiWorkspace?.syncSplitScreenState?.();
        });
    };
    const DOM_SELECTORS = [
        ["assistantSelect", "#ai-copilot-assistant-select"], ["threadSelect", "#ai-copilot-thread-select"],
        ["btnNewThread", "#btn-ai-copilot-new-thread"], ["btnArchiveThread", "#btn-ai-copilot-archive-thread"],
        ["btnTtsAuto", "#btn-ai-copilot-tts-auto"], ["btnMic", "#btn-ai-copilot-mic"],
        ["voiceStatus", "#ai-copilot-voice-status"], ["messagesBox", "#ai-copilot-messages"],
        ["loadingBar", "#ai-copilot-loading"], ["form", "#ai-copilot-form"],
        ["promptInput", "#ai-copilot-prompt"], ["charCounter", "#ai-copilot-char-counter"],
        ["sendBtn", "#ai-copilot-send"], ["ctxPill", "#ai-copilot-context-pill"],
        ["ctxText", "#ai-copilot-context-text"], ["btnDetachCtx", "#btn-ai-copilot-detach-context"],
        ["openFormPill", "#ai-copilot-open-form-pill"], ["openFormText", "#ai-copilot-open-form-text"],
        ["webClipPill", "#ai-copilot-webclip-pill"], ["webClipText", "#ai-copilot-webclip-text"],
        ["btnDetachWebClip", "#btn-ai-copilot-detach-webclip"], ["composerBox", "#ai-copilot-composer-box"],
        ["dropOverlay", "#ai-copilot-drop-overlay"], ["attachmentsList", "#ai-copilot-attachments-list"],
        ["fileInput", "#ai-copilot-file-input"], ["btnAttach", "#btn-ai-copilot-attach"],
        ["btnPasteClip", "#btn-ai-copilot-paste-clip"],
    ];
    let activeCopilotCtx = null;
    const initDrawer = () => {
        const drawer = document.getElementById("aiCopilotDrawer");
        if (!drawer || drawer.dataset.aiCopilotBound === "1") return;
        drawer.dataset.aiCopilotBound = "1";
        const basePath = resolveBasePath(), apiBase = resolveApiBase(drawer), tier = resolveTier(drawer);
        const maxChars = Number.parseInt(drawer.dataset.aiMaxChars || "4000", 10) || 4000;
        const apiPost = (path, payload) => apiFetch(apiBase, tier, path, "POST", payload);
        const dom = Object.fromEntries(DOM_SELECTORS.map(([k, sel]) => [k, drawer.querySelector(sel)]));
        const state = {
            activeThreadUuid: "", attachedContext: detectPageContext(),
            activeOpenForm: null, attachedWebClip: null, isSubmitting: false,
        };
        const setStatus = (msg) => {
            if (dom.voiceStatus) Object.assign(dom.voiceStatus, { textContent: String(msg || ""), hidden: !msg });
        };
        const updateOpenFormIndicator = (snap) => {
            state.activeOpenForm = snap || null;
            if (dom.openFormPill) dom.openFormPill.hidden = !snap?.module;
            const mode = snap?.mode || "create";
            if (dom.openFormText && snap?.module) dom.openFormText.textContent = `${snap.module} (${mode})`;
        };
        const attachments = globalThis.AmmonlyAiAttachments?.createAttachmentController?.({
            drawer, composerBox: dom.composerBox || dom.form, dropOverlay: dom.dropOverlay,
            listEl: dom.attachmentsList, fileInput: dom.fileInput, btnAttach: dom.btnAttach,
            btnPasteClip: dom.btnPasteClip, promptInput: dom.promptInput, tr, onStatus: setStatus,
        }) || null;
        const speech = globalThis.AmmonlyAiSpeech?.bindDrawerVoice?.(
            dom, maxChars, apiPost, tr, setStatus, syncPromptHeight
        ) || null;
        const ctx = {
            drawer, basePath, apiBase, tier, maxChars, apiPost, dom, messagesBox: dom.messagesBox,
            state, attachments, setStatus, speech, updateOpenFormIndicator, clearWebClip: () => {},
        };
        ctx.workspaceHelpers = {
            basePath, tr, messagesBox: dom.messagesBox, getCsrfToken: resolveCsrfToken,
            onOpenFormChanged: updateOpenFormIndicator,
            onActionConfirmed: (confirmMsg) => renderAssistantTurn(ctx, confirmMsg, [], [], null, true),
        };
        ctx.threads = createThreadController(ctx);
        bindWebClipAndLifecycle(drawer, ctx);
        bindFormSubmission(ctx);
        activeCopilotCtx = ctx;
    };
    const openCopilot = (initialPrompt = "", autoSend = false) => {
        initDrawer();
        const drawer = document.getElementById("aiCopilotDrawer");
        if (!drawer) return false;
        const input = drawer.querySelector("#ai-copilot-prompt");
        const cleanInit = String(initialPrompt).trim();
        if (input && cleanInit !== "") {
            input.value = cleanInit.slice(0, activeCopilotCtx?.maxChars || 4000);
            input.dispatchEvent(new Event("input", { bubbles: true }));
        }
        globalThis.bootstrap?.Offcanvas?.getOrCreateInstance(drawer).show();
        setTimeout(() => {
            input?.focus?.();
            if (autoSend && input?.value.trim()) drawer.querySelector("#ai-copilot-form")?.requestSubmit?.();
        }, 160);
        return true;
    };
    globalThis.AmmonlyAiCopilot = Object.freeze({
        open: openCopilot, isAvailable: () => Boolean(document.getElementById("aiCopilotDrawer")),
    });
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initDrawer); else initDrawer();
})();
