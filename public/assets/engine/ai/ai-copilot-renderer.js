/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** @file ai-copilot-renderer.js - XSS-safe DOM renderer for AI Copilot bubbles, cards & TTS speech. */
(function (root) {
    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    };
    // Browsers read "\" as "/" in http(s) URLs, so "/\host" is protocol-relative: reject backslashes anywhere.
    const isSafeRelativePath = (url) => typeof url === "string"
        && url.trim().startsWith("/") && !url.trim().startsWith("//") && !/[\\\r\n\0\t]/.test(url.trim());
    const trimSlashesEnd = (str) => {
        let s = String(str || "");
        while (s.length > 1 && s.endsWith("/")) s = s.slice(0, -1);
        return s === "/" ? "" : s;
    };
    const resolveEffectiveBasePath = (base) => {
        if (base !== undefined && base !== null) return trimSlashesEnd(base);
        if (typeof globalThis.AmmonlyUtils?.resolveBasePath === "function") {
            return trimSlashesEnd(globalThis.AmmonlyUtils.resolveBasePath());
        }
        const raw = globalThis.document?.body?.dataset?.basePath
            || globalThis.document?.body?.dataset?.tierPrefix || globalThis.AMMONLY_TIER_PREFIX || "";
        return /^[a-z]+_$/.test(String(raw).trim()) ? "" : trimSlashesEnd(String(raw).trim());
    };
    const stripSubdomainTierPrefix = (clean) => {
        const appTier = String(globalThis.document?.body?.dataset?.appTier || "").toLowerCase();
        const isShop = appTier === "shop" || globalThis.document?.documentElement?.dataset?.tier === "shop";
        return appTier && !isShop && clean.startsWith(`/${appTier}/`) ? clean.slice(appTier.length + 1) : clean;
    };
    const isKnownTierSegment = (seg0) => {
        if (!seg0) return false;
        if (root.AmmonlyUtils?.isValidTierSlug?.(seg0)) return true;
        const appTier = String(globalThis.document?.body?.dataset?.appTier || "").toLowerCase();
        let tierPfx = String(
            globalThis.document?.body?.dataset?.tierPrefix || globalThis.AMMONLY_TIER_PREFIX || ""
        ).toLowerCase();
        while (tierPfx.startsWith("/")) tierPfx = tierPfx.slice(1);
        while (tierPfx.endsWith("/")) tierPfx = tierPfx.slice(0, -1);
        return seg0 === appTier || seg0 === tierPfx;
    };
    const prefixTierUrl = (rawUrl, basePath) => {
        if (!isSafeRelativePath(rawUrl)) return "";
        const clean = rawUrl.trim();
        if (basePath == null && typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(clean);
        }
        const base = resolveEffectiveBasePath(basePath);
        if (!base) return stripSubdomainTierPrefix(clean);
        if (clean === base || clean.startsWith(`${base}/`)) return clean;
        return isKnownTierSegment((clean.split("/")[1] || "").toLowerCase()) ? clean : `${base}${clean}`;
    };
    const isRedundantOrApiViewUrl = (rawUrl, basePath) => {
        if (!isSafeRelativePath(rawUrl) || /^\/(?:api|htmx)(?:\/|$|\?)/i.test(rawUrl.trim())) return true;
        const target = prefixTierUrl(rawUrl, basePath);
        if (!target || !globalThis.location?.pathname) return false;
        const curFull = `${trimSlashesEnd(globalThis.location.pathname) || "/"}${globalThis.location.search || ""}`;
        const normTarget = trimSlashesEnd(target) || "/";
        if (normTarget === curFull) return true;
        const base = resolveEffectiveBasePath(basePath), dashPath = `${base}/dashboard`;
        return curFull === dashPath && (normTarget === (base || "/") || normTarget === dashPath);
    };
    const safeNavigateUrl = (url, basePath) => {
        const target = prefixTierUrl(url, basePath);
        if (!target || isRedundantOrApiViewUrl(url, basePath)) return;
        const nav = globalThis.AmmonlySurfaceNavigator;
        if (globalThis.document?.getElementById?.("ammonly-workspace-outlet") && nav?.navigateWorkspace) {
            nav.navigateWorkspace(target, { recordReturnContext: true });
            return;
        }
        const R = globalThis.AmmonlySafeRedirector;
        if (typeof R?.redirect === "function") R.redirect(target);
        else if (typeof R?.safeRedirect === "function") R.safeRedirect(target, "/");
    };
    const renderInlineToken = (tok, opts) => {
        if (tok.startsWith("`") && tok.endsWith("`")) return el("code", "ai-copilot-inline-code", tok.slice(1, -1));
        if (tok.startsWith("[")) {
            const closeBracket = tok.indexOf("](");
            const label = tok.slice(1, closeBracket).replaceAll("**", "");
            const safeHref = prefixTierUrl(tok.slice(closeBracket + 2, -1), opts.basePath);
            if (!safeHref) return document.createTextNode(label);
            const link = el("a", "ai-copilot-internal-link fw-semibold", label);
            link.setAttribute("href", safeHref);
            link.addEventListener("click", (ev) => {
                if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) return;
                ev.preventDefault();
                safeNavigateUrl(safeHref, opts.basePath);
            });
            return link;
        }
        if (tok.startsWith("**") && tok.endsWith("**")) return el("strong", "", tok.slice(2, -2));
        return tok.startsWith("*") && tok.endsWith("*") ? el("em", "", tok.slice(1, -1)) : document.createTextNode(tok);
    };
    const appendInlineFormatted = (parent, line, opts = {}) => {
        const tokenRe = /(`[^`]+`|\[[^\]]+\]\([^)\s]+\)|\*\*[^*]+\*\*|\*[^*\n]+\*)/g;
        let lastIdx = 0;
        let match;
        while ((match = tokenRe.exec(line)) !== null) {
            if (match.index > lastIdx) parent.appendChild(document.createTextNode(line.slice(lastIdx, match.index)));
            parent.appendChild(renderInlineToken(match[0], opts));
            lastIdx = match.index + match[0].length;
        }
        if (lastIdx < line.length) parent.appendChild(document.createTextNode(line.slice(lastIdx)));
    };
    const renderRichText = (container, rawText, opts = {}) => {
        const text = String(rawText ?? "");
        if (!/(\*\*|`[^`]+`|\[[^\]]+\]\(\/|^\s*[-*]\s+|^\s*\d+\.\s+)/m.test(text)) {
            container.textContent = text;
            return;
        }
        const lines = text.split(/\r?\n/);
        let listNode = null;
        let listType = "";
        const flushList = () => {
            if (listNode) container.appendChild(listNode);
            listNode = null;
            listType = "";
        };
        lines.forEach((rawLine, idx) => {
            const itemMatch = /^\s*([-*]|\d+\.)\s+(.+)$/.exec(rawLine);
            if (itemMatch) {
                const wantType = itemMatch[1] === "-" || itemMatch[1] === "*" ? "ul" : "ol";
                if (listType !== wantType) { flushList(); listNode = el(wantType, "mb-1 ps-3"); listType = wantType; }
                const li = el("li", "");
                appendInlineFormatted(li, itemMatch[2], opts);
                listNode.appendChild(li);
                return;
            }
            flushList();
            if (rawLine.trim() === "") {
                if (idx > 0 && idx < lines.length - 1) container.appendChild(el("div", "ai-copilot-spacer"));
                return;
            }
            const p = el("div", idx < lines.length - 1 ? "mb-1" : "");
            appendInlineFormatted(p, rawLine, opts);
            container.appendChild(p);
        });
        flushList();
    };

    const extractPlainSpeechText = (rawText, cards = [], uiAction = null) => {
        let plain = String(rawText ?? "")
            .replace(/\[([^\]]+)\]\([^)]+\)/g, "$1").replace(/`([^`]+)`/g, "$1")
            .replace(/\*\*([^*]+)\*\*/g, "$1").replace(/\*([^*\n]+)\*/g, "$1")
            .replace(/^\s*[-*]\s+/gm, "").replace(/\s+/g, " ").trim();
        if (Array.isArray(cards)) {
            cards.forEach((c) => {
                if (c?.type === "kpi" && c.title && c.value && !plain.includes(String(c.value))) {
                    plain += `${plain ? ". " : ""}${c.title}: ${c.value}`;
                }
            });
        }
        return (!plain && uiAction?.summary) ? String(uiAction.summary) : plain;
    };

    const appendAssistantBubble = (messagesBox, text, metaItems, opts = {}) => {
        const emptyState = messagesBox.querySelector("#ai-copilot-empty-state");
        if (emptyState) emptyState.hidden = true;
        const bubble = el("div", "ai-copilot-bubble ai-copilot-bubble--assistant");
        const contentDiv = el("div", "ai-copilot-bubble__content");
        renderRichText(contentDiv, text, opts);
        bubble.appendChild(contentDiv);
        if (Array.isArray(metaItems) && metaItems.length > 0) {
            const list = el("ul", "mb-0 mt-2 ps-3 small text-body-secondary");
            metaItems.forEach((hint) => list.appendChild(el("li", "", String(hint))));
            bubble.appendChild(list);
        }
        const plainForTts = typeof opts.onSpeakToggle === "function"
            ? extractPlainSpeechText(text, opts.cards, opts.uiAction) : "";
        if (plainForTts) {
            const footer = el("div", "d-flex justify-content-end mt-1");
            const ttsLbl = opts.tr ? opts.tr("read_aloud", "Read aloud") : "Read aloud";
            const ttsBtn = Object.assign(el("button", "btn btn-sm btn-ghost-secondary ai-copilot-tts-btn"), {
                type: "button", title: ttsLbl,
            });
            ttsBtn.setAttribute("aria-label", ttsLbl);
            ttsBtn.setAttribute("aria-pressed", "false");
            ttsBtn.appendChild(el("i", "bi bi-volume-up"));
            ttsBtn.addEventListener("click", () => opts.onSpeakToggle(plainForTts, ttsBtn));
            footer.appendChild(ttsBtn);
            bubble.appendChild(footer);
        }
        messagesBox.appendChild(bubble);
        messagesBox.scrollTop = messagesBox.scrollHeight;
        return bubble;
    };
    const renderKpiCard = (messagesBox, card, opts = {}) => {
        const cls = "p-2 border rounded bg-body small d-flex align-items-center justify-content-between gap-2";
        const box = el("div", cls);
        const left = el("div", "min-w-0");
        const kpiTitle = el("div", "text-body-secondary text-truncate", card.title || "");
        left.append(kpiTitle, el("div", "h4 mb-0 tabular-nums", card.value || "-"));
        if (card.subtitle) left.appendChild(el("div", "text-body-secondary small", String(card.subtitle)));
        box.appendChild(left);
        if (card.action_url && !isRedundantOrApiViewUrl(card.action_url, opts.basePath)) {
            const openLbl = opts.tr ? opts.tr("open_view", "Open view") : "Open view";
            const btn = el("button", "btn btn-sm btn-outline-primary flex-shrink-0", openLbl);
            btn.type = "button";
            btn.addEventListener("click", () => safeNavigateUrl(card.action_url, opts.basePath));
            box.appendChild(btn);
        }
        messagesBox.appendChild(box);
    };
    const renderTableCard = (messagesBox, card, opts = {}) => {
        const cols = Array.isArray(card.columns) ? card.columns.slice(0, 6) : [];
        const rows = Array.isArray(card.rows) ? card.rows.slice(0, 10) : [];
        const rowIds = Array.isArray(card.row_ids) ? card.row_ids : [];
        const hasRowAction = Boolean(card.module && rowIds.length > 0 && typeof opts.onOpenRecord === "function");
        if (cols.length === 0 || rows.length === 0) return;
        const wrap = el("div", "table-responsive border rounded bg-body small");
        if (card.title) {
            wrap.appendChild(el("div", "px-2 py-1 border-bottom fw-semibold text-body-secondary", String(card.title)));
        }
        const tbl = el("table", "table table-sm table-vcenter mb-0");
        const thead = el("thead");
        const hr = el("tr");
        cols.forEach((c) => hr.appendChild(el("th", "", String(c))));
        if (hasRowAction) hr.appendChild(el("th", "w-1", ""));
        thead.appendChild(hr);
        const tbody = el("tbody");
        const editLbl = opts.tr ? opts.tr("open_record", "Open record") : "Open record";
        rows.forEach((r, idx) => {
            const trRow = el("tr");
            (Array.isArray(r) ? r : []).slice(0, cols.length).forEach((val) => {
                trRow.appendChild(el("td", "text-truncate", String(val ?? "-").slice(0, 80)));
            });
            const recId = Number(rowIds[idx] || 0);
            if (hasRowAction && recId > 0) {
                const tdAct = el("td", "text-end");
                const openBtn = Object.assign(el("button", "btn btn-sm btn-ghost-primary py-0 px-1"), {
                    type: "button", title: editLbl,
                });
                openBtn.setAttribute("aria-label", editLbl);
                openBtn.appendChild(el("i", "bi bi-box-arrow-up-right"));
                openBtn.addEventListener("click", () => opts.onOpenRecord(card.module, recId));
                tdAct.appendChild(openBtn);
                trRow.appendChild(tdAct);
            } else if (hasRowAction) trRow.appendChild(el("td", "", ""));
            tbody.appendChild(trRow);
        });
        tbl.append(thead, tbody);
        wrap.appendChild(tbl);
        messagesBox.appendChild(wrap);
    };
    const renderBreakdownCard = (messagesBox, card) => {
        const items = Array.isArray(card.items) ? card.items.slice(0, 8) : [];
        if (items.length === 0) return;
        const box = el("div", "p-2 border rounded bg-body small vstack gap-2");
        if (card.title) box.appendChild(el("div", "fw-semibold text-body-secondary", String(card.title)));
        items.filter((it) => it && typeof it === "object").forEach((it) => {
            const pct = Math.max(0, Math.min(100, Number(it.percent ?? 0) || 0));
            const top = el("div", "d-flex justify-content-between small mb-1");
            const valNode = el("span", "fw-semibold tabular-nums", it.value || "0");
            top.append(el("span", "text-truncate", it.label || "-"), valNode);
            const barWrap = el("div", "progress progress-sm");
            const bar = el("div", "progress-bar bg-primary");
            bar.style.width = `${pct}%`;
            barWrap.appendChild(bar);
            const row = el("div", "");
            row.append(top, barWrap);
            box.appendChild(row);
        });
        messagesBox.appendChild(box);
    };
    const renderUiCardsInto = (messagesBox, cards, opts = {}) => {
        if (!Array.isArray(cards)) return;
        cards.forEach((card) => {
            if (!card || typeof card !== "object") return;
            if (card.type === "kpi") renderKpiCard(messagesBox, card, opts);
            else if (card.type === "breakdown") renderBreakdownCard(messagesBox, card);
            else renderTableCard(messagesBox, card, opts);
        });
        messagesBox.scrollTop = messagesBox.scrollHeight;
    };
    const renderTierSwitchCardInto = (messagesBox, tierSwitch, opts = {}) => {
        if (!tierSwitch?.url) return;
        const tr = opts.tr || ((_, fb) => fb);
        const card = el("div", "p-2 border rounded bg-body d-flex align-items-center justify-content-between gap-2");
        const btn = Object.assign(el("button", "btn btn-sm btn-primary", tr("switch_tier_btn", "Switch Tier")), {
            type: "button",
        });
        btn.addEventListener("click", () => safeNavigateUrl(String(tierSwitch.url), opts.basePath));
        card.append(el("span", "small fw-semibold", `${tierSwitch.target_label || tierSwitch.target_tier}`), btn);
        messagesBox.appendChild(card);
        messagesBox.scrollTop = messagesBox.scrollHeight;
    };
    const appendServerDiffInto = (card, proposal) => {
        if (proposal.target_label) {
            card.appendChild(el("div", "small fw-semibold text-primary-emphasis", String(proposal.target_label)));
        }
        const changes = Array.isArray(proposal.changes) ? proposal.changes.slice(0, 15) : [];
        if (changes.length === 0) return;
        const diffBox = el("div", "border rounded bg-body-tertiary px-2 py-1 small vstack gap-1 mb-1");
        changes.filter((ch) => ch?.field).forEach((ch) => {
            const hasOld = ch.old_value !== undefined && ch.old_value !== null;
            const rhs = hasOld ? `${ch.old_value} -> ${ch.new_value ?? "—"}` : String(ch.new_value ?? "—");
            const row = el("div", "d-flex justify-content-between gap-2");
            row.append(el("code", "text-body-secondary", String(ch.field)), el("span", "text-break text-end", rhs));
            diffBox.appendChild(row);
        });
        card.appendChild(diffBox);
    };
    const appendProposalWarningsAndFollowUps = (card, proposal) => {
        const warnings = proposal.warnings || proposal.duplicate_warnings || [];
        if (Array.isArray(warnings) && warnings.length > 0) {
            const warnBox = el("div", "alert alert-warning py-1 px-2 small mb-2");
            warnings.forEach((w) => warnBox.appendChild(el("div", "", String(w))));
            card.appendChild(warnBox);
        }
        return (Array.isArray(proposal.follow_ups) ? proposal.follow_ups : []).filter((fu) => fu?.code).map((fu) => {
            const chkWrap = el("label", "form-check small mb-2");
            const chk = Object.assign(el("input", "form-check-input"), {
                type: "checkbox", checked: Boolean(fu.default_checked),
            });
            chkWrap.append(chk, el("span", "form-check-label", String(fu.label || fu.code)));
            card.appendChild(chkWrap);
            return { code: String(fu.code), chk };
        });
    };
    const renderProposalCardInto = (messagesBox, proposal, opts = {}) => {
        if (!proposal?.proposal_token || typeof opts.apiPost !== "function") return;
        const tr = opts.tr || ((_, fb) => fb);
        const isDouble = proposal.confirmation_mode === "double_confirm" || proposal.http_method === "DELETE";
        const dblCls = isDouble ? " ai-copilot-proposal-card--double" : "";
        const card = el("div", `ai-copilot-proposal-card p-3 vstack gap-1${dblCls}`);
        const header = el("div", "d-flex align-items-center justify-content-between gap-2 mb-1");
        const badgeTxt = `${proposal.http_method || "POST"} • ${proposal.target_module || ""}`;
        header.append(
            el("span", "badge bg-warning-lt text-warning-emphasis", badgeTxt),
            el("small", "text-body-secondary", proposal.target_tier || opts.tier || "")
        );
        card.appendChild(header);
        appendServerDiffInto(card, proposal);
        const sumTxt = proposal.summary || tr("proposal_summary_fallback", "Review:");
        card.appendChild(el("div", "small text-body-secondary mb-1", sumTxt));
        if (proposal.uitype_info) {
            card.appendChild(el("div", "small text-info-emphasis mb-1", String(proposal.uitype_info)));
        }
        const followUpChecks = appendProposalWarningsAndFollowUps(card, proposal);
        const statusNote = el("div", "small text-body-secondary");
        const actions = el("div", "d-flex align-items-center gap-2 mt-1");
        const btnApprove = el("button", "btn btn-sm btn-success", tr("approve_change", "Approve & Execute"));
        const btnReject = el("button", "btn btn-sm btn-outline-secondary", tr("reject_change", "Cancel"));
        btnApprove.type = btnReject.type = "button";
        let doubleStep = false;
        const setNote = (cls, txt) => Object.assign(statusNote, { className: cls, textContent: txt });
        const armDoubleConfirm = (msg) => {
            doubleStep = true;
            btnApprove.textContent = tr("confirm_final", "Confirm Final Execution");
            btnApprove.className = "btn btn-sm btn-danger";
            statusNote.textContent = msg;
        };
        const tokenEnc = encodeURIComponent(proposal.proposal_token);
        btnApprove.addEventListener("click", async () => {
            const dblPrompt = tr("double_confirm_prompt", "High-impact operation: click Confirm to proceed.");
            btnApprove.disabled = btnReject.disabled = true;
            const res = await opts.apiPost(`/ai/proposals/${tokenEnc}/confirm`, {
                selected_follow_ups: followUpChecks.filter((item) => item.chk.checked).map((item) => item.code),
                second_step_confirmed: doubleStep,
            });
            const respData = res.json?.data || {};
            if (res.ok && respData.requires_second_confirm) {
                btnApprove.disabled = btnReject.disabled = false;
                armDoubleConfirm(String(respData.message || dblPrompt));
            } else if (res.ok) {
                actions.remove();
                setNote("small text-success fw-semibold mt-2", tr("proposal_executed", "Confirmed."));
            } else {
                btnApprove.disabled = btnReject.disabled = false;
                setNote("small text-danger mt-2", String(res.json?.error || tr("request_failed", "Execution failed.")));
            }
        });
        btnReject.addEventListener("click", async () => {
            btnApprove.disabled = btnReject.disabled = true;
            await opts.apiPost(`/ai/proposals/${tokenEnc}/reject`, {});
            actions.remove();
            setNote("small text-body-secondary mt-2", tr("proposal_rejected", "Cancelled."));
        });
        actions.append(btnApprove, btnReject);
        card.append(statusNote, actions);
        messagesBox.appendChild(card);
        messagesBox.scrollTop = messagesBox.scrollHeight;
    };

    root.AmmonlyAiRenderer = Object.freeze({
        renderRichText, extractPlainSpeechText, appendAssistantBubble, renderUiCardsInto,
        renderTierSwitchCardInto, renderProposalCardInto, prefixTierUrl, safeNavigateUrl,
    });
})(globalThis);
