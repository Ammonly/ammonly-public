/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly 360° Record Workspace Pagination Controller:
 * - DataGrid-style pagination & page-size selector for Unified 360° Timeline (`[data-r360-timeline="1"]`)
 * - Compact mini-pagination (shown only above active limit) & hover 3-dots state for right-column/portfolio tabs
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundNodes = new WeakSet();

    function markOnce(el) {
        if (!el || typeof el !== "object" || boundNodes.has(el)) return false;
        boundNodes.add(el);
        return true;
    }

    const csrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    function prefixPath(rawPath, workspaceEl) {
        let scoped = String(workspaceEl?.dataset?.basePath || "").trim();
        while (scoped.endsWith("/")) scoped = scoped.slice(0, -1);
        const globalBase = globalThis.AmmonlyUtils.resolveBasePath();
        if (scoped && scoped !== globalBase) {
            return rawPath.startsWith(`${scoped}/`) || rawPath === scoped ? rawPath : `${scoped}${rawPath}`;
        }
        return globalThis.AmmonlyUtils.prefixPath(rawPath);
    }

    function resolveScopedTier(el) {
        return String(el?.dataset?.tier || document.body?.dataset?.managedTier || "").trim();
    }
    function persistPreferencePatch(workspaceEl, patch) {
        if (!workspaceEl || !globalThis.AmmonlyApiClient?.raw) return;
        const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
        const slug = encodeURIComponent(workspaceEl.dataset?.viewSlug || "summary_360");
        if (!mod) return;
        const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
        const url = prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/preferences`, workspaceEl);
        globalThis.AmmonlyApiClient.raw(url, {
            method: "PUT", ...tierOpt,
            headers: {
                "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfToken(),
            },
            body: JSON.stringify(patch),
        }).catch?.((err) => globalThis.AmmonlyDebug?.(err));
    }

    function collectBlockConfigsWithUpdate(workspaceEl, targetMod, nextLimit) {
        const configs = {};
        (workspaceEl?.querySelectorAll?.(".js-r360-block-settings-btn[data-block-settings]") || []).forEach((btn) => {
            try {
                const parsed = JSON.parse(btn.dataset.blockSettings || "{}");
                const mod = parsed?.target_module || btn.dataset.targetModule || "";
                if (!mod) return;
                const cfg = parsed.active_config || { filter_id: 0, status: "", limit: 5, columns: [] };
                if (mod === targetMod) {
                    cfg.limit = nextLimit;
                    parsed.active_config = cfg;
                    btn.dataset.blockSettings = JSON.stringify(parsed);
                }
                configs[mod] = cfg;
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        });
        if (!configs[targetMod]) {
            configs[targetMod] = { filter_id: 0, status: "", limit: nextLimit, columns: [] };
        }
        return configs;
    }

    function createPageItem(labelOrIcon, targetPage, disabled, active, title) {
        const li = Object.assign(document.createElement("li"), {
            className: `page-item${disabled ? " disabled" : ""}${active ? " active" : ""}`,
        });
        const a = Object.assign(document.createElement("a"), { className: "page-link", href: "#" });
        a.dataset.page = String(targetPage);
        if (title) { a.title = title; a.setAttribute("aria-label", title); }
        if (active) a.setAttribute("aria-current", "page");
        if (typeof labelOrIcon === "string" && labelOrIcon.startsWith("bi-")) {
            const icon = Object.assign(document.createElement("i"), { className: `bi ${labelOrIcon}` });
            icon.setAttribute("aria-hidden", "true");
            a.appendChild(icon);
        } else a.textContent = String(labelOrIcon);
        li.appendChild(a);
        return li;
    }

    function buildSlidingWindow(page, totalPages, windowSize) {
        let start = Math.max(1, page - Math.floor(windowSize / 2));
        const end = Math.min(totalPages, start + windowSize - 1);
        start = Math.max(1, end - windowSize + 1);
        return { start, end };
    }
    function replaceListChildren(parentEl, items) {
        if (!parentEl) return;
        if (typeof parentEl.replaceChildren === "function") { parentEl.replaceChildren(...items); return; }
        parentEl.textContent = "";
        if (Array.isArray(parentEl.children)) parentEl.children.length = 0;
        items.forEach((item) => parentEl.appendChild(item));
    }
    const resolveActiveTimelineFilter = (tc) =>
        tc?.querySelector?.("[data-r360-timeline-filter].active")?.dataset?.r360TimelineFilter || "all";
    function itemMatchesTimelineFilter(item, filterType) {
        if (filterType === "all") return true;
        const ds = item?.dataset || {};
        if (filterType === "call") {
            const evType = String(ds.r360EventType || "").toLowerCase();
            return ds.r360TimelineSubtype === "call"
                || (ds.r360TimelineType === "calendar" && (evType === "call" || evType === "phone"));
        }
        return ds.r360TimelineType === filterType;
    }
    function syncTimelineFilterEmptyState(feedEl, totalAll, totalMatched, filterType) {
        const emptyBox = feedEl?.querySelector?.('[data-r360-role="timeline-filter-empty"]');
        if (!emptyBox) return;
        const showEmpty = totalAll > 0 && totalMatched === 0;
        emptyBox.classList?.toggle?.("d-none", !showEmpty);
        if (!showEmpty) return;
        const txtEl = emptyBox.querySelector?.('[data-r360-role="timeline-filter-empty-text"]');
        const msg = filterType === "call"
            ? (emptyBox.dataset?.emptyCall || __t("r360_no_call_timeline_entries"))
            : (emptyBox.dataset?.emptyDefault || __t("r360_no_filtered_timeline_entries"));
        if (txtEl) txtEl.textContent = msg;
    }

    function renderTimelinePageControls(footerEl, page, totalPages, total, limit) {
        if (!footerEl) return;
        const ds = footerEl.dataset || {};
        const [lblOf, lblZero, lblFirst, lblPrev, lblNext, lblLast, lblPage] = [
            ds.labelOf || __t("of"), ds.labelZero || __t("0 records"),
            ds.labelFirst || __t("First page"), ds.labelPrev || __t("Previous page"),
            ds.labelNext || __t("Next page"), ds.labelLast || __t("Last page"), ds.labelPage || __t("Page"),
        ];
        const infoEl = footerEl.querySelector?.('[data-r360-tl-pager="info"]');
        if (infoEl) {
            infoEl.textContent = total === 0
                ? lblZero : `${((page - 1) * limit) + 1}–${Math.min(total, page * limit)} ${lblOf} ${total}`;
        }

        const pagesEl = footerEl.querySelector?.('[data-r360-tl-pager="pages"]');
        if (!pagesEl) return;
        const items = [
            createPageItem("bi-chevron-double-left", 1, page <= 1, false, lblFirst),
            createPageItem("bi-chevron-left", Math.max(1, page - 1), page <= 1, false, lblPrev),
        ];
        const { start, end } = buildSlidingWindow(page, totalPages, 5);
        for (let p = start; p <= end; p += 1) {
            items.push(createPageItem(String(p), p, false, p === page, `${lblPage} ${p}`));
        }
        items.push(
            createPageItem("bi-chevron-right", Math.min(totalPages, page + 1), page >= totalPages, false, lblNext),
            createPageItem("bi-chevron-double-right", totalPages, page >= totalPages, false, lblLast)
        );
        replaceListChildren(pagesEl, items);
    }

    function syncTimelinePagination(timelineCard, options = {}) {
        if (!timelineCard) return { total: 0, page: 1, limit: 10, totalPages: 1 };
        const filterType = options.filterType || resolveActiveTimelineFilter(timelineCard);
        const footerEl = timelineCard.querySelector?.('[data-r360-tl-pager="footer"]');
        const limitSelect = footerEl?.querySelector?.('[data-r360-tl-pager="limit"]');
        const rawLimit = options.limit
            ?? (limitSelect ? Number.parseInt(limitSelect.value, 10) : null)
            ?? Number.parseInt(timelineCard.dataset?.r360TlPerPage || "10", 10);
        const limit = Number.isInteger(rawLimit) && rawLimit > 0 ? rawLimit : 10;
        if (limitSelect && String(limitSelect.value) !== String(limit)) {
            limitSelect.value = String(limit);
        }

        const feedEl = timelineCard.querySelector?.('[data-r360-role="timeline-feed"]');
        const allItems = Array.from(feedEl?.querySelectorAll?.("[data-r360-timeline-type]") || []);
        const matched = [];
        allItems.forEach((item) => {
            if (itemMatchesTimelineFilter(item, filterType)) matched.push(item);
            else item.classList?.add?.("d-none");
        });

        const total = matched.length;
        syncTimelineFilterEmptyState(feedEl, allItems.length, total, filterType);
        const totalPages = Math.max(1, Math.ceil(total / limit));
        const reqPage = options.page ?? (Number.parseInt(timelineCard.dataset?.r360TlPage || "1", 10) || 1);
        const page = Math.max(1, Math.min(totalPages, reqPage));
        const startIdx = (page - 1) * limit;
        const endIdx = startIdx + limit;

        matched.forEach((item, idx) => {
            item.classList?.toggle?.("d-none", idx < startIdx || idx >= endIdx);
        });

        if (timelineCard.dataset) {
            timelineCard.dataset.r360TlPage = String(page);
            timelineCard.dataset.r360TlPerPage = String(limit);
        }
        const countBadge = timelineCard.querySelector?.('[data-r360-role="timeline-count"]');
        if (countBadge) countBadge.textContent = String(total);
        renderTimelinePageControls(footerEl, page, totalPages, total, limit);

        return { total, page, limit, totalPages };
    }

    const applyTimelineFilterAndPaginate = (tc, filterType) => syncTimelinePagination(tc, { filterType, page: 1 });
    function bindPageLinkClicks(pagesEl, onPage) {
        pagesEl?.addEventListener?.("click", (e) => {
            const link = e.target?.closest?.("[data-page]");
            if (!link) return;
            e.preventDefault?.();
            if (link.closest?.(".disabled")) return;
            const nextPage = Number.parseInt(link.dataset.page || "1", 10);
            if (Number.isInteger(nextPage) && nextPage >= 1) onPage(nextPage);
        });
    }
    function bindTimelinePagination(workspaceEl, timelineCard) {
        const footerEl = timelineCard?.querySelector?.('[data-r360-tl-pager="footer"]');
        if (!footerEl || !markOnce(footerEl)) return;
        const limitSelect = footerEl.querySelector?.('[data-r360-tl-pager="limit"]');
        limitSelect?.addEventListener?.("change", () => {
            const nextLimit = Number.parseInt(limitSelect.value || "10", 10) || 10;
            syncTimelinePagination(timelineCard, { limit: nextLimit, page: 1 });
            persistPreferencePatch(workspaceEl, { timeline_limit: nextLimit });
        });
        bindPageLinkClicks(footerEl.querySelector?.('[data-r360-tl-pager="pages"]'), (p) =>
            syncTimelinePagination(timelineCard, { page: p }));
        syncTimelinePagination(timelineCard);
    }
    function resolveMiniPagerLimit(pagerEl, limitSelect, explicitLimit) {
        const raw = explicitLimit ?? (limitSelect ? Number.parseInt(limitSelect.value, 10) : null)
            ?? Number.parseInt(pagerEl.dataset?.limit || "5", 10);
        const limit = Number.isInteger(raw) && raw > 0 ? raw : 5;
        if (limitSelect && String(limitSelect.value) !== String(limit)) limitSelect.value = String(limit);
        return limit;
    }
    function renderMiniPageControls(pagerEl, page, totalPages, total, startIdx, endIdx) {
        const infoEl = pagerEl.querySelector?.('[data-r360-mini-role="info"]');
        if (infoEl) infoEl.textContent = total > 0 ? `${startIdx + 1}–${Math.min(total, endIdx)} / ${total}` : "0";
        const pagesEl = pagerEl.querySelector?.('[data-r360-mini-role="pages"]');
        if (!pagesEl) return;
        const ds = pagerEl.dataset || {};
        const [lblPrev, lblNext, lblPage] = [
            ds.labelPrev || __t("Previous page"), ds.labelNext || __t("Next page"), ds.labelPage || __t("Page"),
        ];
        const items = [createPageItem("bi-chevron-left", Math.max(1, page - 1), page <= 1, false, lblPrev)];
        const { start, end } = buildSlidingWindow(page, totalPages, 3);
        for (let p = start; p <= end; p += 1) {
            items.push(createPageItem(String(p), p, false, p === page, `${lblPage} ${p}`));
        }
        items.push(createPageItem(
            "bi-chevron-right", Math.min(totalPages, page + 1), page >= totalPages, false, lblNext
        ));
        replaceListChildren(pagesEl, items);
    }

    function syncMiniPagerScope(scopeEl, options = {}) {
        const pagerEl = scopeEl?.querySelector?.('[data-r360-mini-pager="1"]');
        const listEl = scopeEl?.querySelector?.('[data-r360-paged-list="1"]');
        if (!pagerEl || !listEl) return { total: 0, page: 1, limit: 5, visible: false };

        const limitSelect = pagerEl.querySelector?.('[data-r360-mini-role="limit"]');
        const limit = resolveMiniPagerLimit(pagerEl, limitSelect, options.limit);
        const allRows = Array.from(listEl.querySelectorAll?.('[data-r360-paged-row="1"]') || []);
        const rows = [];
        allRows.forEach((row) => {
            if (row.dataset?.r360SearchHidden === "1") row.classList?.add?.("d-none");
            else rows.push(row);
        });
        const total = rows.length;
        const totalPages = Math.max(1, Math.ceil(total / limit));
        const reqPage = options.page ?? (Number.parseInt(pagerEl.dataset?.page || "1", 10) || 1);
        const page = Math.max(1, Math.min(totalPages, reqPage));
        const startIdx = (page - 1) * limit;
        const endIdx = startIdx + limit;

        rows.forEach((row, idx) => {
            row.classList?.toggle?.("d-none", idx < startIdx || idx >= endIdx);
        });

        const showPager = total > limit;
        pagerEl.classList?.toggle?.("d-none", !showPager);
        if (pagerEl.dataset) {
            pagerEl.dataset.page = String(page);
            pagerEl.dataset.limit = String(limit);
            pagerEl.dataset.total = String(total);
        }
        renderMiniPageControls(pagerEl, page, totalPages, total, startIdx, endIdx);

        return { total, page, limit, visible: showPager };
    }

    function bindMiniPagerScope(workspaceEl, scopeEl) {
        const pagerEl = scopeEl?.querySelector?.('[data-r360-mini-pager="1"]');
        if (!pagerEl || !markOnce(pagerEl)) return;
        const limitSelect = pagerEl.querySelector?.('[data-r360-mini-role="limit"]');
        limitSelect?.addEventListener?.("change", () => {
            const nextLimit = Number.parseInt(limitSelect.value || "5", 10) || 5;
            syncMiniPagerScope(scopeEl, { limit: nextLimit, page: 1 });
            const targetMod = (pagerEl.dataset?.targetModule || "").trim();
            if (targetMod) {
                const allConfigs = collectBlockConfigsWithUpdate(workspaceEl, targetMod, nextLimit);
                persistPreferencePatch(workspaceEl, { relation_block_configs: allConfigs });
            }
        });
        bindPageLinkClicks(pagerEl.querySelector?.('[data-r360-mini-role="pages"]'), (p) =>
            syncMiniPagerScope(scopeEl, { page: p }));
        syncMiniPagerScope(scopeEl);
    }
    const isSafeRelativeUrl = (raw) => {
        const val = String(raw || "").trim();
        return val.startsWith("/") && !val.startsWith("//");
    };
    function appendLazyMenuItem(menu, tag, iconCls, labelText, setupFn) {
        const li = document.createElement("li");
        const el = Object.assign(document.createElement(tag), {
            className: "dropdown-item hstack gap-2 py-1 px-3 small",
        });
        setupFn(el);
        const ico = Object.assign(document.createElement("i"), { className: iconCls });
        ico.setAttribute("aria-hidden", "true");
        const sp = Object.assign(document.createElement("span"), {
            className: "text-truncate", textContent: labelText,
        });
        el.appendChild(ico); el.appendChild(sp); li.appendChild(el); menu.appendChild(li);
    }
    function composeLazyRowEmail(workspaceEl, ds, ev) {
        ev.preventDefault?.(); ev.stopPropagation?.();
        const mod = ds.parentModule || workspaceEl?.dataset?.module || "";
        const recId = Number.parseInt(ds.parentId || workspaceEl?.dataset?.recordId || "0", 10) || 0;
        if (typeof globalThis.openMailComposer === "function") {
            globalThis.openMailComposer({ to: ds.rowEmail, presentation: "modal", module: mod, recordId: recId });
            return;
        }
        const url = prefixPath(`/webmail?compose=1&to=${encodeURIComponent(ds.rowEmail)}`, workspaceEl);
        globalThis.AmmonlySafeRedirector?.safeRedirect?.(url, "/webmail");
    }
    function resolveLazyMenuElements(targetEl) {
        const wrap = targetEl?.classList?.contains?.("dropdown") ? targetEl : targetEl?.closest?.(".dropdown");
        const btn = wrap?.querySelector?.('[data-r360-row-menu-btn="1"]');
        const menu = wrap?.querySelector?.('[data-r360-lazy-menu="1"]');
        const row = wrap?.closest?.(".engine-r360-single-row-item");
        return (btn && menu && !(menu.children && menu.children.length > 0)) ? { btn, menu, row } : null;
    }
    function hydrateLazyRowDropdownMenu(workspaceEl, targetEl) {
        const pair = resolveLazyMenuElements(targetEl);
        if (!pair) return;
        const { btn, menu, row } = pair, ds = btn.dataset || {};
        const primaryLink = row?.querySelector?.(".engine-r360-row-primary");
        const openUrl = ds.rowOpenUrl || primaryLink?.getAttribute?.("href") || primaryLink?.href || "";
        if (ds.rowEmail) {
            appendLazyMenuItem(menu, "button", "bi bi-envelope text-primary", __t("r360_send_email"), (b) => {
                b.type = "button";
                b.addEventListener("click", (ev) => composeLazyRowEmail(workspaceEl, ds, ev));
            });
        }
        const safePhone = String(ds.rowPhone || "").trim();
        if (safePhone && /^[+0-9()\-\s.]{3,32}$/.test(safePhone)) {
            const callLbl = `${__t("r360_call_phone")} (${safePhone})`;
            appendLazyMenuItem(menu, "a", "bi bi-telephone text-success", callLbl, (a) => {
                a.href = `tel:${safePhone}`;
            });
        }
        if (isSafeRelativeUrl(ds.rowEditUrl)) {
            appendLazyMenuItem(menu, "a", "bi bi-pencil text-primary", __t("r360_edit_record"), (a) => {
                a.href = ds.rowEditUrl;
            });
        }
        if (isSafeRelativeUrl(openUrl)) {
            const openIco = "bi bi-box-arrow-up-right text-body-secondary";
            appendLazyMenuItem(menu, "a", openIco, __t("r360_open_full_record"), (a) => { a.href = openUrl; });
        }
    }
    function bindRowActionMenus(workspaceEl) {
        if (!markOnce(workspaceEl)) return;
        workspaceEl.addEventListener?.("show.bs.dropdown", (e) => {
            hydrateLazyRowDropdownMenu(workspaceEl, e.target);
            e.target?.closest?.(".engine-r360-single-row-item")?.classList?.add?.("is-menu-open");
        });
        workspaceEl.addEventListener?.("hide.bs.dropdown", (e) => {
            e.target?.closest?.(".engine-r360-single-row-item")?.classList?.remove?.("is-menu-open");
        });
    }
    function mountWorkspacePagination(workspaceEl) {
        if (!workspaceEl) return;
        const tlCard = workspaceEl.querySelector?.('[data-r360-timeline="1"]');
        if (tlCard) bindTimelinePagination(workspaceEl, tlCard);
        (workspaceEl.querySelectorAll?.('[data-r360-paged-scope="1"]') || [])
            .forEach((s) => bindMiniPagerScope(workspaceEl, s));
        bindRowActionMenus(workspaceEl);
    }
    root.AmmonlyRecord360Pagination = Object.freeze({
        mountWorkspacePagination, syncTimelinePagination, applyTimelineFilterAndPaginate, syncMiniPagerScope,
    });
})(globalThis);
