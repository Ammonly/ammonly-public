/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly 360° Related Block Collapse/Expand, "More" Overflow, 3-Dots Settings Modal & Widget Menu Controller
 * (`record-relation-block-settings.js`).
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const expandTimers = new WeakMap();

    const notify = (msg, type = "success") => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    const csrfHeader = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();
    function resolveScopedTier(el) {
        return String(el?.dataset?.tier || document.body?.dataset?.managedTier || "").trim();
    }
    function prefixPath(rawPath, el) {
        let scoped = String(el?.dataset?.basePath || "").trim();
        while (scoped.endsWith("/")) scoped = scoped.slice(0, -1);
        const globalBase = globalThis.AmmonlyUtils.resolveBasePath();
        if (scoped && scoped !== globalBase) {
            return rawPath.startsWith(`${scoped}/`) || rawPath === scoped ? rawPath : `${scoped}${rawPath}`;
        }
        return globalThis.AmmonlyUtils.prefixPath(rawPath);
    }
    function refreshSurface() {
        const nav = globalThis.AmmonlySurfaceNavigator;
        const curUrl = (globalThis.location?.pathname || "/") + (globalThis.location?.search || "");
        if (document.getElementById?.("ammonly-workspace-outlet") && typeof nav?.navigateWorkspace === "function") {
            nav.navigateWorkspace(curUrl, { pushHistory: false, skipDirtyCheck: true });
        } else globalThis.location?.reload?.();
    }
    function mkEl(tag, cls = "", text = null) {
        const el = Object.assign(document.createElement(tag), cls ? { className: cls } : {});
        if (text !== null) el.textContent = text;
        return el;
    }

    function collectExpandedBlockKeys(workspaceEl) {
        return Array.from(workspaceEl?.querySelectorAll?.(".js-r360-collapse-btn[data-block-key]") || [])
            .filter((btn) => btn.getAttribute("aria-expanded") === "true" && btn.dataset.blockKey)
            .map((btn) => btn.dataset.blockKey);
    }

    function persistExpandedBlocks(workspaceEl) {
        if (!workspaceEl || !globalThis.AmmonlyApiClient?.raw) return;
        const prev = expandTimers.get(workspaceEl);
        if (prev) clearTimeout(prev);
        const timer = setTimeout(async () => {
            const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
            const slug = encodeURIComponent(workspaceEl.dataset?.viewSlug || "summary_360");
            const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
            if (!mod) return;
            const prefUrl = prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/preferences`, workspaceEl);
            await globalThis.AmmonlyApiClient.raw(prefUrl, {
                method: "PUT", ...tierOpt,
                headers: {
                    "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfHeader(),
                },
                body: JSON.stringify({ expanded_blocks: collectExpandedBlockKeys(workspaceEl) }),
            });
        }, 240);
        expandTimers.set(workspaceEl, timer);
    }

    function toggleRelationBlockCollapse(triggerEl) {
        const blockKey = triggerEl?.dataset?.blockKey || "";
        const card = triggerEl?.closest?.("[data-r360-block-key]") || triggerEl?.closest?.(".engine-r360-rel-block");
        if (!blockKey || !card) return;
        const body = card.querySelector?.(".js-r360-block-body");
        const btn = card.querySelector?.(".js-r360-collapse-btn");
        const hdr = card.querySelector?.(".engine-r360-rel-hdr");
        if (!body || !btn) return;

        const nextExpanded = body.classList.contains("d-none");
        body.classList.toggle("d-none", !nextExpanded);
        hdr?.classList?.toggle("border-bottom-0", !nextExpanded);
        btn.setAttribute("aria-expanded", nextExpanded ? "true" : "false");
        const icon = btn.querySelector?.("i");
        if (icon) icon.className = nextExpanded ? "bi bi-chevron-up" : "bi bi-chevron-down";

        persistExpandedBlocks(card.closest?.('[data-r360-workspace="1"]'));
    }

    function toggleMoreOverflowSection(btn) {
        const container = btn?.closest?.(".engine-r360-more-section")?.querySelector?.(".js-r360-more-container");
        if (!container) return;
        const nextOpen = container.classList.contains("d-none");
        container.classList.toggle("d-none", !nextOpen);
        btn.setAttribute("aria-expanded", nextOpen ? "true" : "false");
        const icon = btn.querySelector?.(".js-r360-more-icon");
        if (icon) icon.className = `bi ${nextOpen ? "bi-chevron-up" : "bi-chevron-down"} js-r360-more-icon`;
        const labelEl = btn.querySelector?.(".js-r360-more-text");
        if (labelEl) {
            labelEl.textContent = nextOpen
                ? (btn.dataset.labelLess || __t("r360_show_less_relations"))
                : `${btn.dataset.labelMore || __t("r360_more_relations")} (${btn.dataset.moreCount || "0"})`;
        }
    }

    function collectAllBlockConfigsFromDom(workspaceEl) {
        const configs = {};
        (workspaceEl?.querySelectorAll?.(".js-r360-block-settings-btn[data-block-settings]") || []).forEach((b) => {
            try {
                const parsed = JSON.parse(b.dataset.blockSettings || "{}");
                const tMod = parsed?.target_module || b.dataset.targetModule;
                const cfg = parsed?.active_config;
                if (tMod && cfg) configs[tMod] = cfg;
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        });
        return configs;
    }

    function syncColumnCheckboxLimit(modalEl) {
        const checks = Array.from(modalEl.querySelectorAll?.(".js-blk-col-check") || []);
        const checkedCount = checks.filter((c) => c.checked).length;
        const counter = modalEl.querySelector?.(".js-blk-col-counter");
        if (counter) counter.textContent = `${checkedCount} / 3`;
        checks.forEach((c) => { c.disabled = !c.checked && checkedCount >= 3; });
    }

    function buildSelectField(labelText, role, options, activeVal) {
        const group = mkEl("div");
        group.appendChild(mkEl("label", "form-label fs-xs fw-semibold text-body-secondary mb-1", labelText));
        const sel = mkEl("select", "form-select form-select-sm");
        sel.dataset.blkRole = role;
        options.forEach((opt) => {
            const o = mkEl("option", "", opt.label);
            o.value = String(opt.value);
            if (String(opt.value) === String(activeVal)) o.selected = true;
            sel.appendChild(o);
        });
        group.appendChild(sel);
        return { group, select: sel };
    }

    function buildColumnsChecklist(settings, activeColumns) {
        const wrap = mkEl("div");
        const hdrRow = mkEl("div", "hstack justify-content-between align-items-center gap-2 mb-1");
        hdrRow.appendChild(mkEl("div", "fs-xs fw-semibold text-body-secondary", __t("r360_block_columns_label")));
        hdrRow.appendChild(mkEl(
            "span", "badge bg-secondary-subtle text-secondary-emphasis fs-xs js-blk-col-counter", "0 / 3"
        ));
        wrap.appendChild(hdrRow);
        wrap.appendChild(mkEl("div", "text-body-secondary fs-xs mb-2", __t("r360_block_columns_hint")));
        const grid = mkEl("div", "engine-fld-cust-grid");
        const activeSet = new Set(activeColumns || []);
        (settings.available_columns || []).forEach((col) => {
            const row = mkEl("label", "engine-fld-cust-item cursor-pointer m-0");
            const colText = __t(col.label || col.key);
            const left = mkEl("span", "fs-xs fw-medium text-body text-truncate", colText);
            left.title = colText;
            const chk = mkEl("input", "form-check-input m-0 flex-shrink-0 js-blk-col-check");
            chk.type = "checkbox";
            chk.value = col.key;
            chk.checked = activeSet.has(col.key);
            row.appendChild(left);
            row.appendChild(chk);
            grid.appendChild(row);
        });
        wrap.appendChild(grid);
        return wrap;
    }

    function buildBlockSettingsModalDom(blockLabel, settings, activeCfg) {
        const modalEl = mkEl("div", "modal fade engine-r360-block-settings-modal");
        modalEl.id = "r360-dynamic-block-settings-modal";
        modalEl.tabIndex = -1;
        const dialog = mkEl("div", "modal-dialog modal-dialog-centered modal-dialog-scrollable");
        const content = mkEl("div", "modal-content shadow-xl border border-secondary-subtle");

        const header = mkEl("div", "modal-header bg-body-tertiary border-bottom py-2 px-3");
        const titleWrap = mkEl("div", "hstack gap-2 min-w-0");
        const iconAv = mkEl("span", "avatar avatar-xs bg-primary-lt text-primary rounded flex-shrink-0");
        iconAv.appendChild(mkEl("i", "bi bi-sliders"));
        titleWrap.appendChild(iconAv);
        const modalTitleText = `${__t("r360_block_settings")} — ${blockLabel}`;
        titleWrap.appendChild(mkEl("h2", "modal-title h5 m-0 fw-semibold text-truncate", modalTitleText));
        const closeX = Object.assign(mkEl("button", "btn-close"), { type: "button" });
        closeX.dataset.bsDismiss = "modal";
        header.appendChild(titleWrap); header.appendChild(closeX);

        const body = mkEl("div", "modal-body p-3 vstack gap-2");
        const filterOpts = [
            { value: "0", label: __t("r360_block_filter_all") },
            ...(settings.filters || []).map((f) => ({ value: String(f.id), label: f.label })),
        ];
        const filterCtrl = buildSelectField(
            __t("r360_block_filter_label"), "filter", filterOpts, activeCfg.filter_id || 0
        );
        body.appendChild(filterCtrl.group);

        const topRow = mkEl("div", "row g-2");
        if (settings.status_field || (settings.statuses || []).length > 0) {
            const stCol = mkEl("div", "col-7");
            const stOpts = [
                { value: "", label: __t("r360_block_status_all") },
                ...(settings.statuses || []).map((s) => ({ value: s.value, label: __t(s.label || s.value) })),
            ];
            stCol.appendChild(buildSelectField(
                __t("r360_block_status_label"), "status", stOpts, activeCfg.status || ""
            ).group);
            topRow.appendChild(stCol);
        }
        const limCol = mkEl("div", topRow.children.length > 0 ? "col-5" : "col-12");
        const limValues = Array.from(new Set([3, 5, 10, 15, 25, Number(activeCfg.limit || 5)])).sort((a, b) => a - b);
        limCol.appendChild(buildSelectField(
            __t("r360_block_limit_label"), "limit",
            limValues.map((n) => ({ value: String(n), label: String(n) })), activeCfg.limit || 5
        ).group);
        topRow.appendChild(limCol);
        body.appendChild(topRow);

        if ((settings.available_columns || []).length > 0) {
            const colsWrap = buildColumnsChecklist(settings, activeCfg.columns || []);
            colsWrap.addEventListener("change", () => syncColumnCheckboxLimit(modalEl));
            body.appendChild(colsWrap);
        }
        const ctrlSwitch = mkEl("label", "form-check form-switch d-flex align-items-center gap-2 m-0 pt-1");
        const ctrlChk = Object.assign(mkEl("input", "form-check-input m-0"), {
            type: "checkbox", checked: Boolean(activeCfg.show_controls),
        });
        ctrlChk.dataset.blkRole = "show-controls";
        ctrlSwitch.appendChild(ctrlChk);
        ctrlSwitch.appendChild(mkEl("span", "fs-xs text-body", __t("r360_block_show_controls_label")));
        body.appendChild(ctrlSwitch);

        const footer = mkEl("div", "modal-footer border-top py-2 px-3 bg-body-tertiary justify-content-between");
        const resetBtn = Object.assign(mkEl("button", "btn btn-sm btn-ghost-danger", __t("Reset to default")), {
            type: "button",
        });
        resetBtn.dataset.blkRole = "reset";
        const rightActions = mkEl("div", "hstack gap-2");
        const cancelBtn = Object.assign(mkEl("button", "btn btn-sm btn-ghost-secondary", __t("Cancel")), {
            type: "button",
        });
        cancelBtn.dataset.bsDismiss = "modal";
        const saveBtn = Object.assign(mkEl("button", "btn btn-sm btn-primary", __t("Save")), { type: "button" });
        saveBtn.dataset.blkRole = "save";
        rightActions.appendChild(cancelBtn); rightActions.appendChild(saveBtn);
        footer.appendChild(resetBtn); footer.appendChild(rightActions);
        content.appendChild(header); content.appendChild(body); content.appendChild(footer);
        dialog.appendChild(content); modalEl.appendChild(dialog);
        return { modalEl, filterSelect: filterCtrl.select, saveBtn, resetBtn };
    }

    function bindFilterColumnAutoPreview(filterSelect, modalEl, filters) {
        filterSelect.addEventListener("change", () => {
            const chosenId = Number.parseInt(filterSelect.value || "0", 10);
            const matched = (filters || []).find((f) => Number(f.id) === chosenId);
            const checks = Array.from(modalEl.querySelectorAll?.(".js-blk-col-check") || []);
            if (matched && Array.isArray(matched.visible_fields) && checks.every((c) => !c.checked)) {
                const visSet = new Set(matched.visible_fields.slice(0, 3));
                checks.forEach((c) => { c.checked = visSet.has(c.value); });
                syncColumnCheckboxLimit(modalEl);
            }
        });
    }

    const mapTuples = (list, fn) => (Array.isArray(list) ? list.map((x) => (Array.isArray(x) ? fn(x) : x)) : null);
    function normalizeParsedSettings(p) {
        if (!p || typeof p !== "object") return {};
        p.status_field = p.status_field || p.sf || "";
        p.available_columns = p.available_columns || mapTuples(p.c, (x) => ({ key: x[0], label: x[1] ?? x[0] })) || [];
        p.statuses = p.statuses || mapTuples(p.s, (x) => ({ value: x[0], label: x[1] ?? x[0] })) || [];
        p.filters = p.filters
            || mapTuples(p.f, (x) => ({ id: x[0], label: x[1], visible_fields: x[2] || [] })) || [];
        return p;
    }
    function parseSettingsAttr(raw) {
        try { return normalizeParsedSettings(JSON.parse(raw || "{}")); } catch (err) {
            globalThis.AmmonlyDebug?.(err); return {};
        }
    }

    function openBlockSettingsModal(btn) {
        const workspaceEl = btn.closest?.('[data-r360-workspace="1"]');
        const settings = parseSettingsAttr(btn.dataset.blockSettings);
        const targetMod = settings.target_module || btn.dataset.targetModule || "";
        if (!workspaceEl || !targetMod) return;
        const blockLabel = btn.dataset.blockLabel || settings.label || targetMod;
        const activeCfg = settings.active_config || { filter_id: 0, status: "", limit: 5, columns: [] };

        document.getElementById?.("r360-dynamic-block-settings-modal")?.remove?.();
        const { modalEl, filterSelect, saveBtn, resetBtn } = buildBlockSettingsModalDom(
            blockLabel, settings, activeCfg
        );
        bindFilterColumnAutoPreview(filterSelect, modalEl, settings.filters);
        document.body.appendChild(modalEl);
        syncColumnCheckboxLimit(modalEl);

        const mod = encodeURIComponent(workspaceEl.dataset?.module || "");
        const slug = encodeURIComponent(workspaceEl.dataset?.viewSlug || "summary_360");
        const tier = resolveScopedTier(workspaceEl), tierOpt = tier ? { tier } : {};
        const endpoint = prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/preferences`, workspaceEl);
        const bsModal = globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl);
        modalEl.addEventListener("hidden.bs.modal", () => modalEl.remove?.());

        saveBtn.addEventListener("click", async () => {
            if (!mod || !globalThis.AmmonlyApiClient?.raw) return;
            const allConfigs = collectAllBlockConfigsFromDom(workspaceEl);
            const selectedCols = Array.from(modalEl.querySelectorAll?.(".js-blk-col-check:checked") || [])
                .map((c) => c.value).slice(0, 3);
            const prevCfg = allConfigs[targetMod] || activeCfg || {};
            const nextEntry = {
                filter_id: Number.parseInt(filterSelect.value || "0", 10) || 0,
                status: modalEl.querySelector?.('[data-blk-role="status"]')?.value || "",
                limit: Number.parseInt(modalEl.querySelector?.('[data-blk-role="limit"]')?.value || "5", 10) || 5,
                columns: selectedCols,
            };
            if (modalEl.querySelector?.('[data-blk-role="show-controls"]')?.checked) nextEntry.show_controls = true;
            if (prevCfg.sort_by) {
                nextEntry.sort_by = prevCfg.sort_by;
                nextEntry.sort_dir = prevCfg.sort_dir || "asc";
            }
            allConfigs[targetMod] = nextEntry;
            const res = await globalThis.AmmonlyApiClient.raw(endpoint, {
                method: "PUT", ...tierOpt,
                headers: {
                    "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfHeader(),
                },
                body: JSON.stringify({ relation_block_configs: allConfigs }),
            });
            if (!res.ok) { notify(__t("r360_fields_save_error"), "danger"); return; }
            bsModal?.hide?.(); modalEl.remove?.();
            notify(__t("r360_block_settings_saved"), "success");
            refreshSurface();
        });

        resetBtn.addEventListener("click", async () => {
            if (!mod || !globalThis.AmmonlyApiClient?.raw) return;
            const scopeParam = encodeURIComponent(`block:${targetMod}`);
            const res = await globalThis.AmmonlyApiClient.raw(`${endpoint}?scope=${scopeParam}`, {
                method: "DELETE", ...tierOpt,
                headers: { Accept: "application/json", "X-CSRF-Token": csrfHeader() },
            });
            if (!res.ok) { notify(__t("r360_fields_save_error"), "danger"); return; }
            bsModal?.hide?.();
            modalEl.remove?.();
            notify(__t("r360_block_settings_reset"), "success");
            refreshSurface();
        });

        if (bsModal) bsModal.show();
        else modalEl.classList.add("show");
    }

    function handleStandardWidgetMenuAction(actionBtn) {
        const action = actionBtn.dataset.action || "";
        const card = actionBtn.closest?.(".card, .grid-stack-item-content");
        if (!card) return;
        const body = card.querySelector?.(".card-body, .tab-content");
        if (action === "hide" && body) body.classList.toggle("d-none");
        else if (action === "pin") card.classList.toggle("border-primary");
        else if (action === "auto-height") {
            (card.querySelectorAll?.(".widget-scroll-body") || []).forEach((el) => {
                el.classList.toggle("overflow-visible");
            });
        } else if (action === "reset" || action === "clear-cache") {
            body?.classList?.remove("d-none");
            card.classList.remove("border-primary");
            refreshSurface();
        }
    }

    function handleDocumentClick(e) {
        const settingsBtn = e.target?.closest?.(".js-r360-block-settings-btn");
        if (settingsBtn) { e.preventDefault?.(); e.stopPropagation?.(); openBlockSettingsModal(settingsBtn); return; }
        const collapseBtn = e.target?.closest?.(".js-r360-collapse-btn, .js-r360-collapse-trigger");
        if (collapseBtn && !e.target?.closest?.("a, .js-r360-open-modal, .js-r360-block-settings-btn")) {
            e.preventDefault?.(); toggleRelationBlockCollapse(collapseBtn); return;
        }
        const moreBtn = e.target?.closest?.(".js-r360-more-toggle");
        if (moreBtn) { e.preventDefault?.(); toggleMoreOverflowSection(moreBtn); return; }
        const stdWidgetBtn = e.target?.closest?.(".js-widget-action");
        if (stdWidgetBtn) { e.preventDefault?.(); handleStandardWidgetMenuAction(stdWidgetBtn); }
    }

    if (typeof document !== "undefined") document.addEventListener("click", handleDocumentClick);

    root.AmmonlyRecordRelationBlockSettings = Object.freeze({
        toggleRelationBlockCollapse, toggleMoreOverflowSection, openBlockSettingsModal, collectExpandedBlockKeys,
    });
})(globalThis);
