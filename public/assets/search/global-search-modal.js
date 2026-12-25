/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** @file global-search-modal.js - Command palette modal controller with scope chips, recent searches & AI handoff. */
(function () {
    const RECENT_KEY = "ammonly_recent_searches";
    const MAX_RECENT = 6;
    const I18n = () => globalThis.AmmonlySearchI18n;
    const localEsc = (val) => String(val ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;").replaceAll("'", "&#039;");
    const escapeHtmlSafe = (val) => (globalThis.AmmonlyUtils?.escapeHtml || I18n()?.escapeHtml || localEsc)(val);
    const sanitizeSearchHref = (rawHref) => {
        if (typeof globalThis.AmmonlySafeRedirector?.sanitizeUrl === "function") {
            return globalThis.AmmonlySafeRedirector.sanitizeUrl(rawHref, "#");
        }
        return /^\/(?![/\\])[^\u0000-\u001F\u007F\\]*$/.test(rawHref) ? rawHref : "#";
    };
    const isAiCopilotAvailable = () => Boolean(document.getElementById("aiCopilotDrawer"));
    function readRecentSearches() {
        try {
            const parsed = JSON.parse(globalThis.sessionStorage?.getItem(RECENT_KEY) || "[]");
            return Array.isArray(parsed) ? parsed.filter((x) => typeof x === "string" && x.trim() !== "") : [];
        } catch { return []; }
    }
    function saveRecentSearch(term) {
        const clean = String(term || "").trim();
        if (clean.length < 2) return;
        try {
            const next = [clean, ...readRecentSearches().filter((x) => x.toLowerCase() !== clean.toLowerCase())]
                .slice(0, MAX_RECENT);
            globalThis.sessionStorage?.setItem(RECENT_KEY, JSON.stringify(next));
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
    }
    function clearRecentSearches() {
        try { globalThis.sessionStorage?.removeItem(RECENT_KEY); } catch (err) { globalThis.AmmonlyDebug?.(err); }
    }

    function handoffToAiAssistant(ctx, rawQuery = "") {
        const query = String(rawQuery || ctx?.input?.value || "").trim();
        ctx?.bsModal?.hide?.();
        if (typeof globalThis.AmmonlyAiCopilot?.open === "function") return globalThis.AmmonlyAiCopilot.open(query);
        const drawer = document.getElementById("aiCopilotDrawer");
        if (!drawer) return;
        const promptInput = drawer.querySelector("#ai-copilot-prompt");
        if (promptInput && query !== "") {
            promptInput.value = query;
            promptInput.dispatchEvent(new Event("input", { bubbles: true }));
        }
        globalThis.bootstrap?.Offcanvas?.getOrCreateInstance(drawer).show();
        setTimeout(() => promptInput?.focus?.(), 180);
    }
    function syncScopeButtons(ctx) {
        const detected = String(ctx.detectedPageModule || "");
        const hasCurrent = detected !== "";
        if (ctx.scopeCurrentBtn) {
            ctx.scopeCurrentBtn.classList.toggle("d-none", !hasCurrent);
            ctx.scopeCurrentBtn.dataset.scopeModule = detected;
            if (ctx.scopeCurrentLabel && hasCurrent) {
                ctx.scopeCurrentLabel.textContent = I18n()?.getModuleLabel?.(detected, detected) || detected;
            }
        }
        if (!hasCurrent && ctx.modalScopeModule === detected) ctx.modalScopeModule = "";
        const isAll = !ctx.modalScopeModule;
        ctx.scopeAllBtn?.classList.toggle("active", isAll);
        ctx.scopeAllBtn?.setAttribute("aria-pressed", isAll ? "true" : "false");
        ctx.scopeCurrentBtn?.classList.toggle("active", !isAll);
        ctx.scopeCurrentBtn?.setAttribute("aria-pressed", !isAll ? "true" : "false");
        ctx.btnAskAi?.classList.toggle("d-none", !isAiCopilotAvailable());
    }
    function bindScopeAndAiButtons(ctx) {
        const applyScope = (mod) => {
            ctx.modalScopeModule = mod || "";
            syncScopeButtons(ctx);
            const val = ctx.input?.value.trim() || "";
            if (val !== "") executeSearch(ctx, val); else resetToInitialState(ctx);
        };
        ctx.scopeAllBtn?.addEventListener("click", () => applyScope(""));
        ctx.scopeCurrentBtn?.addEventListener("click", () => applyScope(ctx.detectedPageModule || ""));
        ctx.btnAskAi?.addEventListener("click", () => handoffToAiAssistant(ctx));
    }
    function open(ctx, initialQuery = "") {
        syncScopeButtons(ctx);
        if (ctx.bsModal) ctx.bsModal.show(); else ctx.modalEl?.classList.add("show");
        setTimeout(() => {
            if (!ctx.input) return;
            if (initialQuery !== "") {
                ctx.input.value = initialQuery;
                ctx.btnClear?.classList.remove("d-none");
                executeSearch(ctx, initialQuery);
            } else if (!ctx.input.value.trim()) resetToInitialState(ctx);
            ctx.input.focus();
            ctx.input.select?.();
        }, 120);
    }
    function bindInputEvents(ctx) {
        if (!ctx.input) return;
        ctx.input.addEventListener("input", () => {
            const val = ctx.input.value.trim();
            ctx.btnClear?.classList.toggle("d-none", val === "");
            clearTimeout(ctx.debounceTimer);
            if (val.length < 2 && !/^\d+$/.test(val)) return resetToInitialState(ctx);
            ctx.debounceTimer = setTimeout(() => executeSearch(ctx, val), val.length >= 4 ? 150 : 220);
        });
        ctx.btnClear?.addEventListener("click", () => {
            ctx.input.value = "";
            ctx.btnClear.classList.add("d-none");
            resetToInitialState(ctx);
            ctx.input.focus();
        });
        ctx.input.addEventListener("keydown", (e) => handleKeyNavigation(ctx, e));
    }
    function activateModePill(ctx, btn) {
        for (const b of ctx.modeButtons) { b.classList.remove("active"); b.setAttribute("aria-checked", "false"); }
        btn.classList.add("active");
        btn.setAttribute("aria-checked", "true");
        ctx.activeMode = btn.dataset.mode || "smart";
        if (ctx.topbarModeSelect) ctx.topbarModeSelect.value = ctx.activeMode;
        if (globalThis.AmmonlyPreferenceManager) globalThis.AmmonlyPreferenceManager.set("search_mode", ctx.activeMode);
        else globalThis.localStorage?.setItem("ammonly_search_mode", ctx.activeMode);
        const val = ctx.input?.value.trim() || "";
        if (val !== "") executeSearch(ctx, val);
    }
    function bindModeButtons(ctx) {
        for (const btn of ctx.modeButtons) btn.addEventListener("click", () => activateModePill(ctx, btn));
    }
    function activateSelectedItem(ctx, item) {
        if (!item) return;
        const recentTerm = item.dataset?.recentQuery;
        if (recentTerm && ctx.input) {
            ctx.input.value = recentTerm;
            ctx.btnClear?.classList.remove("d-none");
            return executeSearch(ctx, recentTerm);
        }
        if (item.dataset?.askAi === "1") handoffToAiAssistant(ctx, ctx.input?.value || "");
        else if (item.href) globalThis.AmmonlySafeRedirector?.safeRedirect(item.href, "/");
    }
    function handleKeyNavigation(ctx, e) {
        if (e.key === "Escape") { e.preventDefault(); ctx.bsModal?.hide?.(); return; }
        if (ctx.itemsList.length === 0) return;
        if (e.key === "ArrowDown" || e.key === "ArrowUp") {
            e.preventDefault();
            const step = e.key === "ArrowDown" ? 1 : -1;
            ctx.activeIndex = (ctx.activeIndex + step + ctx.itemsList.length) % ctx.itemsList.length;
            updateActiveItem(ctx);
        } else if (e.key === "Enter" && ctx.activeIndex >= 0 && ctx.activeIndex < ctx.itemsList.length) {
            e.preventDefault();
            activateSelectedItem(ctx, ctx.itemsList[ctx.activeIndex]);
        }
    }
    function updateActiveItem(ctx) {
        for (let i = 0; i < ctx.itemsList.length; i++) {
            const isActive = i === ctx.activeIndex;
            ctx.itemsList[i].classList.toggle("is-active", isActive);
            if (isActive) ctx.itemsList[i].scrollIntoView?.({ block: "nearest" });
        }
    }
    async function executeSearch(ctx, term) {
        if (term === "") return resetToInitialState(ctx);
        ctx.currentController?.abort();
        ctx.currentController = new AbortController();
        ctx.spinner?.classList.remove("d-none");
        if (ctx.metricsBadge) ctx.metricsBadge.textContent = I18n()?.t?.("searching") || "Searching...";
        try {
            const selectedModule = ctx.modalScopeModule || ctx.topbarModuleSelect?.value || "";
            const apiBase = globalThis.AmmonlyUtils?.prefixPath?.("/api/v1/search")
                || `${document.body?.dataset?.basePath || ""}/api/v1/search`;
            let url = `${apiBase}?q=${encodeURIComponent(term)}&mode=${encodeURIComponent(ctx.activeMode)}`;
            if (selectedModule !== "") url += `&modules=${encodeURIComponent(selectedModule)}`;
            const json = await globalThis.AmmonlyApiClient.get(
                url, { Accept: "application/json" }, { signal: ctx.currentController.signal }
            );
            saveRecentSearch(term);
            renderResults(ctx, json?.data || {}, term);
        } catch (err) { if (err.name !== "AbortError") renderError(ctx, err.message); }
        finally { ctx.spinner?.classList.add("d-none"); }
    }

    function renderSecondaryFields(item, term, esc, highlight) {
        const fields = Array.isArray(item.fields) ? item.fields : [];
        const titleNorm = String(item.title || "").trim().toLowerCase();
        const secondary = fields.filter((f) => {
            const valNorm = String(f.value || "").trim().toLowerCase();
            return valNorm !== "" && valNorm !== titleNorm;
        });
        if (secondary.length > 0) {
            const itemsHtml = secondary.map((f) => {
                if (f.uitype === "tags") {
                    const tags = String(f.value || "").split(",").map((s) => s.trim()).filter(Boolean);
                    return tags.map((tag) => (
                        `<span class="badge bg-blue-lt text-blue fw-normal">`
                        + `<i class="bi bi-tag-fill me-1" aria-hidden="true"></i>${highlight(tag, term)}</span>`
                    )).join(" ");
                }
                return `<span class="search-field-meta small text-secondary">`
                    + `<span class="fw-medium text-body-secondary">${esc(f.label)}:</span> `
                    + `${highlight(f.value, term)}</span>`;
            }).join('<span class="text-secondary opacity-50 mx-1">•</span>');
            return `<div class="search-result-fields d-flex flex-wrap align-items-center gap-1 mt-1">`
                + `${itemsHtml}</div>`;
        }
        const snippetNorm = String(item.snippet || "").trim().toLowerCase();
        return snippetNorm.length > 0 && snippetNorm !== titleNorm
            ? `<div class="search-result-snippet text-truncate">${highlight(item.snippet, term)}</div>` : "";
    }

    function renderResultItem(item, term) {
        const esc = escapeHtmlSafe;
        const t = I18n()?.t || ((k) => k);
        const highlight = I18n()?.highlightMatch || ((txt) => esc(txt));
        const highlightedTitle = highlight(item.title, term);
        const detailsMarkup = renderSecondaryFields(item, term, esc, highlight);
        if (item.is_accessible === false || !item.url) {
            return `<div class="search-result-item is-restricted opacity-75" role="option" aria-disabled="true">`
                + `<div class="overflow-hidden me-2"><div class="search-result-title text-truncate text-secondary">`
                + `<i class="bi bi-lock-fill me-1 small" aria-hidden="true"></i>${highlightedTitle}</div>`
                + `${detailsMarkup}</div><div class="d-flex align-items-center gap-2 flex-shrink-0">`
                + `<span class="badge bg-secondary-subtle text-secondary border small">`
                + `<i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${esc(t("noAccess"))}</span></div></div>`;
        }
        const base = document.body?.dataset?.basePath || "";
        const rawHref = globalThis.AmmonlyUtils?.prefixPath?.(item.url)
            || (base && String(item.url).startsWith("/") && !String(item.url).startsWith(`${base}/`)
                ? `${base}${item.url}` : String(item.url || ""));
        const itemHref = sanitizeSearchHref(rawHref);
        return `<a href="${esc(itemHref)}" class="search-result-item" role="option">`
            + `<div class="overflow-hidden me-2"><div class="search-result-title text-truncate">`
            + `${highlightedTitle}</div>${detailsMarkup}</div>`
            + `<div class="d-flex align-items-center gap-2 flex-shrink-0">`
            + `<span class="badge bg-body-tertiary text-secondary border font-monospace small">`
            + `${esc(item.matched_field_label || item.matched_field)}</span>`
            + `<i class="bi bi-chevron-right text-secondary small" aria-hidden="true"></i></div></a>`;
    }

    function renderGroupItems(results, term) {
        if (!Array.isArray(results) || results.length === 0) return "";
        const esc = escapeHtmlSafe;
        const t = I18n()?.t || ((k) => k);
        const assigned = results.filter((r) => Boolean(r.is_assigned));
        const others = results.filter((r) => !r.is_assigned);
        if (assigned.length === 0) return results.map((r) => renderResultItem(r, term)).join("");
        const subCls = "search-subgroup-header px-3 py-1 small fw-semibold d-flex align-items-center gap-1";
        let html = `<div class="${subCls} text-primary bg-primary-subtle">`
            + `<i class="bi bi-person-check-fill" aria-hidden="true"></i><span>${esc(t("assignedToMe"))}</span>`
            + `<span class="badge bg-primary text-white ms-auto">${assigned.length}</span></div>`
            + assigned.map((r) => renderResultItem(r, term)).join("");
        if (others.length > 0) {
            html += `<div class="${subCls} text-secondary bg-body-tertiary border-top">`
                + `<i class="bi bi-collection" aria-hidden="true"></i><span>${esc(t("otherRecords"))}</span>`
                + `<span class="badge bg-secondary-subtle text-secondary ms-auto">${others.length}</span></div>`
                + others.map((r) => renderResultItem(r, term)).join("");
        }
        return html;
    }

    function formatFoundResultsText(t, totalCnt) {
        const tp = I18n()?.tp;
        return typeof tp === "function" ? tp("foundResults", totalCnt) : t("foundResults", { count: totalCnt });
    }

    function renderResults(ctx, data, term) {
        const esc = escapeHtmlSafe;
        const t = I18n()?.t || ((k) => k);
        const getLabel = I18n()?.getModuleLabel || ((m, l) => l || m);
        const groups = data.groups || [];
        if (ctx.metricsBadge) {
            ctx.metricsBadge.textContent = formatFoundResultsText(t, data.total_results || 0);
        }
        if (ctx.execTime) ctx.execTime.textContent = `${data.execution_time_ms || 0} ms`;
        if (groups.length === 0) {
            const aiBtnHtml = isAiCopilotAvailable()
                ? `<div class="mt-3"><button type="button" class="btn btn-sm btn-outline-primary rounded-pill `
                    + `js-search-ask-ai-inline"><i class="bi bi-stars me-1" aria-hidden="true"></i>`
                    + `${esc(t("askAiWithQuery", { term }))}</button></div>` : "";
            ctx.results.innerHTML = `<div class="text-center py-5 text-secondary">`
                + `<i class="bi bi-search-heart fs-1 opacity-25 d-block mb-2"></i>`
                + `<div class="fw-medium text-body">${esc(t("noResultsTitle", { term }))}</div>`
                + `<div class="small text-secondary mt-1">${esc(t("noResultsHint"))}</div>${aiBtnHtml}</div>`;
            ctx.results.querySelector(".js-search-ask-ai-inline")
                ?.addEventListener("click", () => handoffToAiAssistant(ctx, term));
            ctx.itemsList = [];
            ctx.activeIndex = -1;
            return;
        }
        const sanitizeIconCls = (raw) => /^[a-zA-Z0-9_\s-]+$/.test(String(raw || "")) ? String(raw) : "bi bi-box";
        ctx.results.innerHTML = groups.map((group) => {
            const label = getLabel(group.module_name, group.module_label);
            const safeGroupIcon = esc(sanitizeIconCls(group.icon_class));
            return `<div class="search-module-group"><div class="search-group-header d-flex align-items-center `
                + `justify-content-between"><span class="d-flex align-items-center gap-1.5">`
                + `<i class="${safeGroupIcon}" aria-hidden="true"></i>${esc(label)}</span>`
                + `<span class="badge bg-secondary-subtle text-secondary">${Number(group.count || 0)}</span></div>`
                + `<div class="search-group-items">${renderGroupItems(group.results, term)}</div></div>`;
        }).join("");
        ctx.itemsList = Array.from(ctx.results.querySelectorAll(".search-result-item:not(.is-restricted)"));
        ctx.activeIndex = ctx.itemsList.length > 0 ? 0 : -1;
        updateActiveItem(ctx);
    }

    function makeNode(tag, cls = "", text = null, attrs = null) {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== null) el.textContent = String(text);
        if (attrs) Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, v));
        return el;
    }

    function buildInitialRowLead(iconCls, titleText) {
        const lead = makeNode("div", "d-flex align-items-center gap-2");
        lead.append(
            makeNode("i", iconCls, null, { "aria-hidden": "true" }),
            makeNode("span", "search-result-title", titleText)
        );
        return lead;
    }

    function buildRecentSearchesGroup(ctx, recents, t) {
        const grp = makeNode("div", "search-module-group");
        const hdr = makeNode("div", "search-group-header d-flex align-items-center justify-content-between");
        const clrCls = "btn btn-link btn-sm p-0 text-decoration-none js-clear-recent-searches";
        const clr = makeNode("button", clrCls, t("clearRecent"), { type: "button" });
        clr.addEventListener("click", () => { clearRecentSearches(); resetToInitialState(ctx); });
        hdr.append(makeNode("span", "", t("recentSearches")), clr);
        const itemsWrap = makeNode("div", "search-group-items");
        for (const q of recents) {
            const cls = "search-result-item w-100 text-start border-0 bg-transparent";
            const btn = makeNode("button", cls, null, { type: "button", role: "option" });
            btn.dataset.recentQuery = q;
            const trail = makeNode("i", "bi bi-arrow-return-left text-secondary small", null, {
                "aria-hidden": "true",
            });
            btn.append(buildInitialRowLead("bi bi-clock-history text-secondary", q), trail);
            btn.addEventListener("click", () => activateSelectedItem(ctx, btn));
            itemsWrap.appendChild(btn);
        }
        grp.append(hdr, itemsWrap);
        return grp;
    }

    function buildQuickModulesGroup(mods, t, getLabel) {
        const sanitizeIconCls = (raw) => /^[a-zA-Z0-9_\s-]+$/.test(String(raw || "")) ? String(raw) : "bi bi-box";
        const grp = makeNode("div", "search-module-group");
        const itemsWrap = makeNode("div", "search-group-items");
        for (const m of mods) {
            const rawUrl = `/${String(m.module_name || "").replaceAll("_", "-")}`;
            const href = sanitizeSearchHref(globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl);
            const a = makeNode("a", "search-result-item", null, { href, role: "option" });
            const iconCls = `${sanitizeIconCls(m.icon_class)} text-primary`;
            const trail = makeNode("i", "bi bi-chevron-right text-secondary small", null, { "aria-hidden": "true" });
            a.append(buildInitialRowLead(iconCls, getLabel(m.module_name, m.label)), trail);
            itemsWrap.appendChild(a);
        }
        grp.append(makeNode("div", "search-group-header", t("quickModuleJump")), itemsWrap);
        return grp;
    }

    function resetToInitialState(ctx) {
        if (!ctx.results) return;
        const t = I18n()?.t || ((k) => k);
        const getLabel = I18n()?.getModuleLabel || ((m, l) => l || m);
        const recents = readRecentSearches();
        const mods = Array.isArray(ctx.availableModules) ? ctx.availableModules.slice(0, 8) : [];
        const nodes = [];
        if (recents.length > 0) nodes.push(buildRecentSearchesGroup(ctx, recents, t));
        if (mods.length > 0) nodes.push(buildQuickModulesGroup(mods, t, getLabel));
        if (nodes.length === 0) {
            const cls = "text-center py-5 text-secondary global-search-empty-state";
            const empty = makeNode("div", cls, null, { id: "search-initial-state" });
            const icon = makeNode("i", "bi bi-search fs-1 opacity-25 d-block mb-2", null, { "aria-hidden": "true" });
            empty.append(icon, makeNode("div", "fw-semibold text-body mb-1", t("ready")));
            nodes.push(empty);
        }
        if (typeof ctx.results.replaceChildren === "function") ctx.results.replaceChildren(...nodes);
        else { ctx.results.textContent = ""; nodes.forEach((n) => ctx.results.appendChild(n)); }
        ctx.itemsList = Array.from(ctx.results.querySelectorAll(".search-result-item:not(.is-restricted)"));
        ctx.activeIndex = ctx.itemsList.length > 0 ? 0 : -1;
        updateActiveItem(ctx);
        if (ctx.metricsBadge) ctx.metricsBadge.textContent = t("ready");
    }

    function renderError(ctx, msg) {
        if (!ctx.results) return;
        const t = I18n()?.t || ((k) => k);
        ctx.results.innerHTML = `<div class="text-center py-5 text-danger">`
            + `<i class="bi bi-exclamation-triangle fs-1 d-block mb-2"></i>`
            + `<div class="fw-medium">${escapeHtmlSafe(t("searchError", { msg }))}</div></div>`;
    }

    globalThis.AmmonlySearchModal = {
        open, bindInputEvents, bindModeButtons, bindScopeAndAiButtons, syncScopeButtons, handoffToAiAssistant,
        handleKeyNavigation, updateActiveItem, executeSearch, renderResults, renderResultItem, renderGroupItems,
        resetToInitialState, renderError, readRecentSearches, saveRecentSearch, clearRecentSearches,
    };
})();
