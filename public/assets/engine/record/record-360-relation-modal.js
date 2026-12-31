/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly 360° Relation Block Table Controls (Toggleable Headers, Column Sorting & Inline Quick Search)
 * and Full Relation List Modal DataGrid Controller (`record-360-relation-modal.js`).
 */
(function (root) {
    const MODAL_ID = "r360-relation-list-modal";
    const boundScopes = new WeakSet();
    let searchDebounceTimer = null;

    const csrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.() || globalThis.AmmonlyUtils?.getCsrfToken?.();
    function prefixPath(rawPath, workspaceEl) {
        let scoped = String(workspaceEl?.dataset?.basePath || "").trim();
        while (scoped.endsWith("/")) scoped = scoped.slice(0, -1);
        const globalBase = globalThis.AmmonlyUtils.resolveBasePath();
        if (scoped && scoped !== globalBase) {
            return rawPath.startsWith(`${scoped}/`) || rawPath === scoped ? rawPath : `${scoped}${rawPath}`;
        }
        return globalThis.AmmonlyUtils.prefixPath(rawPath);
    }
    const mkEl = (tag, cls = "", txt = null) => {
        const el = Object.assign(document.createElement(tag), cls ? { className: cls } : {});
        if (txt !== null) el.textContent = txt;
        return el;
    };
    function persistBlockConfigPatch(workspaceEl, targetMod, patchFn) {
        if (!workspaceEl || !targetMod) return;
        const configs = {};
        (workspaceEl.querySelectorAll?.(".js-r360-block-settings-btn[data-block-settings]") || []).forEach((btn) => {
            try {
                const parsed = JSON.parse(btn.dataset.blockSettings || "{}");
                const mod = parsed?.target_module || btn.dataset.targetModule || "";
                if (!mod) return;
                const cfg = parsed.active_config || { filter_id: 0, status: "", limit: 5, columns: [] };
                if (mod === targetMod) {
                    patchFn(cfg); parsed.active_config = cfg; btn.dataset.blockSettings = JSON.stringify(parsed);
                }
                configs[mod] = cfg;
            } catch (err) { globalThis.AmmonlyDebug?.(err); }
        });
        if (!configs[targetMod]) {
            const fresh = { filter_id: 0, status: "", limit: 5, columns: [] };
            patchFn(fresh); configs[targetMod] = fresh;
        }
        const modName = encodeURIComponent(workspaceEl.dataset?.module || "");
        const slug = encodeURIComponent(workspaceEl.dataset?.viewSlug || "summary_360");
        if (!modName || !globalThis.AmmonlyApiClient?.raw) return;
        globalThis.AmmonlyApiClient.raw(
            prefixPath(`/api/v1/engine/${modName}/record-views/${slug}/preferences`, workspaceEl),
            {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken(),
                },
                body: JSON.stringify({ relation_block_configs: configs }),
            }
        ).catch?.((err) => globalThis.AmmonlyDebug?.(err));
    }

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function readRowPrimaryText(row) {
        return String(
            row.dataset?.sortPrimary || row.querySelector?.(".engine-r360-row-primary")?.textContent
                || row.textContent || ""
        );
    }
    function extractRowSearchText(row) {
        const primary = readRowPrimaryText(row);
        const cellVals = Array.from(row.querySelectorAll?.("[data-col-key], [data-sort-val]") || [])
            .map((c) => c.dataset?.sortVal ?? c.textContent ?? "").join(" ");
        return `${primary} ${cellVals}`.toLowerCase();
    }
    function extractRowSortValue(row, sortKey) {
        if (sortKey === "primary") return readRowPrimaryText(row).trim();
        const cell = row.querySelector?.(`[data-col-key="${sortKey}"]`);
        return String(cell?.dataset?.sortVal ?? cell?.textContent ?? "").trim();
    }

    function parseLeadingMetricNumber(val) {
        const compact = String(val || "").replace(/\s+/g, "");
        return /^-?\d+(?:\.\d+)?[A-Za-z€$£¥]{0,4}$/.test(compact) ? Number.parseFloat(compact) : Number.NaN;
    }

    function compareSortValues(aVal, bVal, asc) {
        const na = parseLeadingMetricNumber(aVal);
        const nb = parseLeadingMetricNumber(bVal);
        const bothNum = !Number.isNaN(na) && !Number.isNaN(nb);
        const cmp = bothNum
            ? (na - nb)
            : aVal.localeCompare(bVal, undefined, { numeric: true, sensitivity: "base" });
        return asc ? cmp : -cmp;
    }

    function applyBlockSearch(scopeEl, rawQuery) {
        const listEl = scopeEl?.querySelector?.('[data-r360-paged-list="1"]');
        if (!listEl) return;
        const q = String(rawQuery || "").trim().toLowerCase();
        const rows = Array.from(listEl.querySelectorAll?.('[data-r360-paged-row="1"]') || []);
        let matchedCount = 0;
        rows.forEach((row) => {
            const matches = q === "" || extractRowSearchText(row).includes(q);
            if (row.dataset) row.dataset.r360SearchHidden = matches ? "" : "1";
            if (matches) matchedCount += 1;
        });
        const emptyEl = scopeEl.querySelector?.('[data-r360-rel-search-empty="1"]');
        emptyEl?.classList?.toggle?.("d-none", !(rows.length > 0 && matchedCount === 0));
        globalThis.AmmonlyRecord360Pagination?.syncMiniPagerScope?.(scopeEl, { page: 1 });
    }

    function applyBlockSort(workspaceEl, scopeEl, sortKey) {
        const listEl = scopeEl?.querySelector?.('[data-r360-paged-list="1"]');
        if (!listEl || !sortKey) return;
        const prevKey = scopeEl.dataset?.r360SortBy || "";
        const prevDir = scopeEl.dataset?.r360SortDir || "asc";
        const nextDir = (prevKey === sortKey && prevDir === "asc") ? "desc" : "asc";
        const asc = nextDir === "asc";

        if (scopeEl.dataset) {
            scopeEl.dataset.r360SortBy = sortKey;
            scopeEl.dataset.r360SortDir = nextDir;
        }
        const rows = Array.from(listEl.querySelectorAll?.('[data-r360-paged-row="1"]') || []);
        rows.sort((a, b) => compareSortValues(
            extractRowSortValue(a, sortKey), extractRowSortValue(b, sortKey), asc
        ));
        rows.forEach((r) => listEl.appendChild(r));

        (scopeEl.querySelectorAll?.("[data-r360-rel-sort]") || []).forEach((btn) => {
            const active = btn.dataset?.r360RelSort === sortKey;
            btn.classList?.toggle?.("is-sorted", active);
            const icon = btn.querySelector?.('[data-r360-sort-icon="1"]') || btn.querySelector?.("i");
            let nextIcon = "bi bi-arrow-down-up opacity-50";
            if (active) nextIcon = asc ? "bi bi-sort-up" : "bi bi-sort-down";
            if (icon) icon.className = nextIcon;
        });
        globalThis.AmmonlyRecord360Pagination?.syncMiniPagerScope?.(scopeEl, { page: 1 });
        const targetMod = scopeEl.dataset?.r360RelationBlock || "";
        persistBlockConfigPatch(workspaceEl, targetMod, (cfg) => {
            cfg.sort_by = sortKey;
            cfg.sort_dir = nextDir;
        });
    }

    function makeSortButton(sortKey, labelText) {
        const btn = mkEl("button", "engine-r360-rel-sort-btn");
        btn.type = "button"; btn.dataset.r360RelSort = sortKey;
        btn.title = `${__t("r360_rel_sort_by")}: ${labelText}`;
        btn.appendChild(mkEl("span", "text-truncate", labelText));
        const ico = mkEl("i", "bi bi-arrow-down-up opacity-50");
        ico.dataset.r360SortIcon = "1"; ico.setAttribute("aria-hidden", "true");
        btn.appendChild(ico);
        return btn;
    }
    function ensureLazyBlockControlsPanel(scopeEl) {
        const existing = scopeEl?.querySelector?.('[data-r360-rel-controls="1"]');
        if (existing) return existing;
        const bodyEl = scopeEl?.querySelector?.(".js-r360-block-body");
        if (!bodyEl) return null;
        let cols = [];
        try { cols = JSON.parse(scopeEl.dataset?.dispCols || "[]"); } catch (e) { globalThis.AmmonlyDebug?.(e); }
        const panel = mkEl("div", "engine-r360-rel-controls d-none");
        panel.dataset.r360RelControls = "1";
        const bar = mkEl("div", "engine-r360-rel-search-bar");
        const sIco = mkEl("i", "bi bi-search text-body-secondary fs-xs flex-shrink-0");
        sIco.setAttribute("aria-hidden", "true");
        const ph = __t("r360_rel_quick_search_placeholder");
        const inpCls = "form-control form-control-sm engine-r360-rel-search-input flex-grow-1";
        const inp = Object.assign(mkEl("input", inpCls), { type: "search", placeholder: ph });
        inp.dataset.r360RelSearch = "1"; inp.setAttribute("aria-label", ph);
        inp.addEventListener("input", () => applyBlockSearch(scopeEl, inp.value));
        bar.appendChild(sIco); bar.appendChild(inp); panel.appendChild(bar);
        const hdrs = mkEl("div", "engine-r360-rel-col-headers");
        hdrs.dataset.r360RelColHeaders = "1";
        const primWrap = mkEl("div", `hstack min-w-0 ${cols.length > 0 ? "engine-r360-col-primary" : "flex-grow-1"}`);
        primWrap.appendChild(makeSortButton("primary", scopeEl.dataset?.primLabel || "Name"));
        hdrs.appendChild(primWrap);
        if (cols.length > 0) {
            const track = mkEl("div", `hstack engine-r360-col-track engine-r360-col-track--${cols.length}`);
            cols.forEach((c) => {
                const cell = mkEl("div", `engine-r360-col-cell${c.n ? " engine-r360-col-cell--num" : ""}`);
                cell.appendChild(makeSortButton(c.k || "", c.l || c.k || ""));
                track.appendChild(cell);
            });
            const slot = mkEl("div", "engine-r360-row-actions-slot flex-shrink-0");
            slot.setAttribute("aria-hidden", "true"); track.appendChild(slot); hdrs.appendChild(track);
        }
        panel.appendChild(hdrs);
        bodyEl.insertBefore ? bodyEl.insertBefore(panel, bodyEl.firstChild || null) : bodyEl.prepend?.(panel);
        return panel;
    }
    function toggleBlockTableControls(workspaceEl, scopeEl, toggleBtn) {
        const panel = ensureLazyBlockControlsPanel(scopeEl);
        if (!panel) return;
        const nextShow = panel.classList.contains("d-none");
        panel.classList.toggle("d-none", !nextShow);
        toggleBtn?.classList?.toggle?.("active", nextShow);
        toggleBtn?.classList?.toggle?.("btn-ghost-primary", nextShow);
        toggleBtn?.classList?.toggle?.("btn-ghost-secondary", !nextShow);
        toggleBtn?.setAttribute?.("aria-pressed", nextShow ? "true" : "false");
        if (!nextShow) {
            const searchIn = scopeEl.querySelector?.('[data-r360-rel-search="1"]');
            if (searchIn?.value) { searchIn.value = ""; applyBlockSearch(scopeEl, ""); }
        }
        const targetMod = toggleBtn?.dataset?.targetModule || scopeEl.dataset?.r360RelationBlock || "";
        persistBlockConfigPatch(workspaceEl, targetMod, (cfg) => { cfg.show_controls = nextShow; });
    }

    function mountRelationControls(workspaceEl) {
        (workspaceEl?.querySelectorAll?.("[data-r360-relation-block]") || []).forEach((scopeEl) => {
            if (boundScopes.has(scopeEl)) return;
            boundScopes.add(scopeEl);
            const searchIn = scopeEl.querySelector?.('[data-r360-rel-search="1"]');
            searchIn?.addEventListener?.("input", () => applyBlockSearch(scopeEl, searchIn.value));
        });
    }

    function buildModalSkeleton() {
        const content = mkEl("div", "modal-content shadow-xl border border-secondary-subtle placeholder-glow");
        const body = mkEl("div", "modal-body p-4");
        ["col-5 py-2 mb-3", "col-12 py-3 mb-2", "col-10 py-2"].forEach((cls) => {
            const p = mkEl("p", "mb-2");
            p.appendChild(mkEl("span", `placeholder ${cls} rounded`, "\u00A0"));
            body.appendChild(p);
        });
        content.appendChild(body);
        return content;
    }

    function ensureRelationModalDialog() {
        let modalEl = document.getElementById?.(MODAL_ID);
        if (!modalEl) {
            modalEl = Object.assign(mkEl("div", "modal fade engine-r360-relation-list-modal"), {
                id: MODAL_ID, tabIndex: -1,
            });
            const dialog = Object.assign(
                mkEl("div", "modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"),
                { id: `${MODAL_ID}-dialog` }
            );
            modalEl.appendChild(dialog); document.body?.appendChild?.(modalEl);
        }
        return { modalEl, dialogEl: modalEl.querySelector?.(".modal-dialog") || modalEl.children[0] };
    }
    async function loadRelationModalUrl(url) {
        if (!url || !url.startsWith("/") || url.startsWith("//")) return;
        const { modalEl, dialogEl } = ensureRelationModalDialog();
        globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl)?.show?.();
        if (globalThis.htmx?.ajax) await globalThis.htmx.ajax("GET", url, { target: dialogEl, swap: "innerHTML" });
    }
    function buildUpdatedModalQueryUrl(contentEl, overrides = {}) {
        const base = contentEl?.dataset?.modalBaseUrl || "";
        if (!base) return "";
        const q = (role) => contentEl.querySelector?.(`[data-r360-modal-role="${role}"]`)?.value || "";
        const searchVal = overrides.q ?? q("search"), fltVal = overrides.filter_id ?? (q("filter") || "0");
        const stVal = overrides.status ?? q("status"), perVal = overrides.per_page ?? (q("per-page") || "25");
        const sortBy = overrides.sort ?? (contentEl.dataset?.sortBy || "");
        const sortDir = overrides.dir ?? (contentEl.dataset?.sortDir || "desc"), page = overrides.page ?? 1;
        const params = new URLSearchParams();
        if (Number(page) > 1) params.set("page", String(page));
        if (String(perVal) !== "25") params.set("per_page", String(perVal));
        if (String(searchVal).trim() !== "") params.set("q", String(searchVal).trim());
        if (Number(fltVal) > 0) params.set("filter_id", String(fltVal));
        if (String(stVal).trim() !== "") params.set("status", String(stVal).trim());
        if (sortBy) { params.set("sort", sortBy); params.set("dir", sortDir); }
        const qs = params.toString();
        return qs ? `${base}?${qs}` : base;
    }

    function openModalQuickCreate(createBtn, contentEl) {
        const url = createBtn.dataset.modalUrl || "";
        if (!url) return;
        const payload = createBtn.dataset.prefillField && createBtn.dataset.prefillValue
            ? { [createBtn.dataset.prefillField]: createBtn.dataset.prefillValue } : null;
        if (globalThis.AmmonlyGridModals?.openCreateModal) {
            const curPage = Number(contentEl.dataset?.page || 1) || 1;
            globalThis.AmmonlyGridModals.openCreateModal(
                url, createBtn.dataset.targetModule || "",
                () => loadRelationModalUrl(buildUpdatedModalQueryUrl(contentEl, { page: curPage })),
                "create", payload
            );
            return;
        }
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(url.replace("?modal=1", ""), "/");
    }

    function completeModalCalendarEvent(doneBtn, contentEl) {
        const evId = doneBtn.dataset.r360CompleteEvent || "";
        if (!evId || !globalThis.AmmonlyApiClient?.raw) return;
        const ws = document.querySelector?.('[data-r360-workspace="1"]');
        globalThis.AmmonlyApiClient.raw(
            prefixPath(`/api/v1/engine/calendar/${encodeURIComponent(evId)}/complete-and-followup`, ws),
            {
                method: "POST",
                headers: {
                    "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken(),
                },
                body: JSON.stringify({ status: "completed" }),
            }
        ).then?.((res) => {
            if (!res?.ok) return;
            const curPage = Number(contentEl.dataset?.page || 1) || 1;
            loadRelationModalUrl(buildUpdatedModalQueryUrl(contentEl, { page: curPage }));
        });
    }
    function handleModalRowOrCreateActions(e, contentEl) {
        const createBtn = e.target?.closest?.(".js-r360-open-modal");
        if (createBtn) {
            e.preventDefault?.(); e.stopPropagation?.(); openModalQuickCreate(createBtn, contentEl); return true;
        }
        const mailBtn = e.target?.closest?.('[data-r360-action="compose-email"]');
        if (mailBtn) {
            e.preventDefault?.(); e.stopPropagation?.();
            globalThis.openMailComposer?.({
                to: mailBtn.dataset.emailTo || "", presentation: "modal", module: mailBtn.dataset.module || "",
                recordId: Number.parseInt(mailBtn.dataset.recordId || "0", 10) || 0,
            });
            return true;
        }
        const doneBtn = e.target?.closest?.("[data-r360-complete-event]");
        if (doneBtn) { e.preventDefault?.(); completeModalCalendarEvent(doneBtn, contentEl); return true; }
        return false;
    }
    function handleModalInternalClick(e, contentEl) {
        if (handleModalRowOrCreateActions(e, contentEl)) return true;
        const sortBtn = e.target?.closest?.("[data-r360-modal-sort]");
        if (sortBtn) {
            e.preventDefault?.();
            const key = sortBtn.dataset.r360ModalSort || "";
            const nextDir = (contentEl.dataset?.sortBy === key && contentEl.dataset?.sortDir === "asc")
                ? "desc" : "asc";
            loadRelationModalUrl(buildUpdatedModalQueryUrl(contentEl, { sort: key, dir: nextDir, page: 1 }));
            return true;
        }
        const pageLink = e.target?.closest?.("[data-r360-modal-page]");
        if (!pageLink) return false;
        e.preventDefault?.();
        if (!pageLink.closest?.(".disabled")) {
            const p = Number.parseInt(pageLink.dataset.r360ModalPage || "1", 10) || 1;
            loadRelationModalUrl(buildUpdatedModalQueryUrl(contentEl, { page: p }));
        }
        return true;
    }
    function handleDocumentClick(e) {
        const openBtn = e.target?.closest?.(".js-r360-open-relation-modal");
        if (openBtn) {
            e.preventDefault?.(); e.stopPropagation?.();
            const { dialogEl } = ensureRelationModalDialog();
            if (dialogEl?.replaceChildren) dialogEl.replaceChildren(buildModalSkeleton());
            loadRelationModalUrl(openBtn.dataset?.relationModalUrl || "");
            return;
        }
        const toggleBtn = e.target?.closest?.('[data-r360-rel-controls-toggle="1"]');
        if (toggleBtn) {
            e.preventDefault?.(); e.stopPropagation?.();
            const scopeEl = toggleBtn.closest?.("[data-r360-relation-block]");
            toggleBlockTableControls(toggleBtn.closest?.('[data-r360-workspace="1"]'), scopeEl, toggleBtn);
            return;
        }
        const blockSortBtn = e.target?.closest?.("[data-r360-rel-sort]");
        if (blockSortBtn) {
            e.preventDefault?.();
            const scopeEl = blockSortBtn.closest?.("[data-r360-relation-block]");
            applyBlockSort(
                blockSortBtn.closest?.('[data-r360-workspace="1"]'), scopeEl, blockSortBtn.dataset?.r360RelSort || ""
            );
            return;
        }
        const modalContent = e.target?.closest?.('[data-r360-rel-modal-content="1"]');
        if (modalContent) handleModalInternalClick(e, modalContent);
    }
    function handleDocumentChangeOrInput(e) {
        const modalContent = e.target?.closest?.('[data-r360-rel-modal-content="1"]');
        if (!modalContent) return;
        const role = e.target?.dataset?.r360ModalRole || "";
        if (e.type === "change" && (role === "filter" || role === "status" || role === "per-page")) {
            loadRelationModalUrl(buildUpdatedModalQueryUrl(modalContent, { page: 1 }));
        } else if (e.type === "input" && role === "search") {
            if (searchDebounceTimer) clearTimeout(searchDebounceTimer);
            searchDebounceTimer = setTimeout(() => {
                loadRelationModalUrl(buildUpdatedModalQueryUrl(modalContent, { page: 1 }));
            }, 260);
        }
    }
    if (typeof document !== "undefined") {
        document.addEventListener?.("click", handleDocumentClick);
        document.addEventListener?.("change", handleDocumentChangeOrInput);
        document.addEventListener?.("input", handleDocumentChangeOrInput);
    }
    root.AmmonlyRecord360RelationModal = Object.freeze({
        mountRelationControls, toggleBlockTableControls, applyBlockSearch,
        applyBlockSort, loadRelationModalUrl, buildUpdatedModalQueryUrl,
    });
})(globalThis);
