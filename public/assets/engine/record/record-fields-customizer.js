/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** Ammonly Record Fields & 360° Relations Personalization Controller (`record-fields-customizer.js`). */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundDrawers = new WeakSet(), drawerOriginForms = new WeakMap();
    const notify = (msg, type = "success") => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    const csrfHeader = () => globalThis.AmmonlyApiClient?.getCsrfToken?.() || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document === "undefined" ? ""
            : (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || ""));
    const jsonReqHeaders = () => ({
        "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfHeader(),
    });
    const delReqHeaders = () => ({ Accept: "application/json", "X-CSRF-Token": csrfHeader() });

    function prefixPath(rawPath, el) {
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(rawPath);
        const base = el?.dataset?.basePath || document.body?.dataset?.basePath || "";
        return base && !rawPath.startsWith(`${base}/`) ? `${base}${rawPath}` : rawPath;
    }
    function refreshSurface() {
        const nav = globalThis.AmmonlySurfaceNavigator;
        const curUrl = (globalThis.location?.pathname || "/") + (globalThis.location?.search || "");
        if (document.getElementById?.("ammonly-workspace-outlet") && typeof nav?.navigateWorkspace === "function") {
            nav.navigateWorkspace(curUrl, { pushHistory: false, skipDirtyCheck: true });
        } else globalThis.location?.reload?.();
    }
    function mkEl(tag, cls, text = null) {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== null) el.textContent = text;
        return el;
    }
    function syncMoveButtonStates(listEl, moveSel = ".js-r360-block-move") {
        const rows = Array.from(listEl?.children || []);
        rows.forEach((r, idx) => (r.querySelectorAll?.(moveSel) || []).forEach((b) => {
            const dir = Number.parseInt(b.dataset?.dir || "0", 10);
            b.disabled = (dir < 0 && idx === 0) || (dir > 0 && idx === rows.length - 1);
        }));
    }
    function mountSortable(listEl, handleSel, moveSel) {
        if (!listEl || typeof globalThis.Sortable?.create !== "function") return;
        listEl._ammonlySortable?.destroy?.();
        listEl._ammonlySortable = globalThis.Sortable.create(listEl, {
            handle: handleSel, animation: 150, ghostClass: "bg-primary-lt",
            onEnd: () => syncMoveButtonStates(listEl, moveSel),
        });
    }

    function bindModalPortalAndStacking(modalEl) {
        const parentForm = modalEl.closest?.("form")
            || modalEl.parentElement?.closest?.(".modal")?.querySelector?.("form");
        if (parentForm) drawerOriginForms.set(modalEl, parentForm);
        let stacked = false;
        const onBeforeShow = () => {
            stacked = Array.from(document.querySelectorAll?.(".modal.show") || []).some((m) => m !== modalEl);
            if (!document.body || modalEl.parentElement === document.body) return;
            if (modalEl.id) {
                const escId = globalThis.CSS?.escape ? globalThis.CSS.escape(modalEl.id) : modalEl.id;
                (document.querySelectorAll?.(`body > #${escId}`) || [])
                    .forEach((o) => { if (o !== modalEl) o.remove?.(); });
            }
            document.body.appendChild(modalEl);
        };
        modalEl.addEventListener?.("show.bs.modal", onBeforeShow);
        modalEl.addEventListener?.("show.bs.offcanvas", onBeforeShow);
        modalEl.addEventListener?.("shown.bs.modal", () => {
            if (!stacked) return;
            const bds = document.querySelectorAll?.(".modal-backdrop") || [];
            bds[bds.length - 1]?.classList?.add("engine-r360-stacked-backdrop");
        });
        modalEl.addEventListener?.("hidden.bs.modal", () => {
            if (document.querySelector?.(".modal.show")) document.body?.classList?.add("modal-open");
        });
    }

    function closeCustomizerModal(modalEl) {
        globalThis.bootstrap?.Modal?.getInstance?.(modalEl)?.hide?.();
        globalThis.bootstrap?.Offcanvas?.getInstance?.(modalEl)?.hide?.();
        modalEl.classList?.remove("show");
    }
    async function sendPreferenceRequest(drawer, url, options, okMsgKey, errMsgKey) {
        if (!globalThis.AmmonlyApiClient?.raw) return false;
        const res = await globalThis.AmmonlyApiClient.raw(url, options);
        if (!res.ok) { notify(__t(errMsgKey), "danger"); return false; }
        closeCustomizerModal(drawer);
        notify(__t(okMsgKey), "success");
        return true;
    }
    function togglePressedButton(btn, activeClasses, iconOn, iconOff, row = null, visSelector = "") {
        const next = btn.getAttribute("aria-pressed") !== "true";
        btn.setAttribute("aria-pressed", next ? "true" : "false");
        activeClasses.split(" ").filter(Boolean).forEach((c) => btn.classList.toggle(c, next));
        btn.classList.toggle("active", next);
        if (!btn.classList.contains("engine-cust-icon-btn")) btn.classList.toggle("btn-ghost-secondary", !next);
        const icon = btn.querySelector?.("i");
        if (icon && iconOn && iconOff) icon.className = next ? iconOn : iconOff;
        row?.classList?.add("engine-r360-customizer-row--changed");
        const vis = next && row && visSelector ? row.querySelector?.(visSelector) : null;
        if (vis && !vis.checked) vis.checked = true;
    }
    function moveRow(row, direction, moveSel = "") {
        const parent = row?.parentElement;
        if (!parent) return;
        if (direction < 0 && row.previousElementSibling) row.previousElementSibling.before(row);
        else if (direction > 0 && row.nextElementSibling) row.nextElementSibling.after(row);
        else return;
        row.classList?.add("engine-r360-customizer-row--changed");
        if (moveSel) syncMoveButtonStates(parent, moveSel);
    }

    function reorderFormStackRows(form, visibleFields) {
        const orderIndex = new Map((visibleFields || []).map((k, i) => [k, i]));
        (form.querySelectorAll?.(".js-section-collapse-inner") || []).forEach((stack) => {
            const rows = Array.from(stack.children || []).filter((c) => c.classList?.contains("js-engine-field-row"));
            if (rows.length <= 1) return;
            rows.sort((a, b) => {
                const ka = a.dataset?.fieldKey || (a.id || "").replace(/^field-group-/, "");
                const kb = b.dataset?.fieldKey || (b.id || "").replace(/^field-group-/, "");
                return (orderIndex.get(ka) ?? 999) - (orderIndex.get(kb) ?? 999);
            }).forEach((el) => stack.appendChild(el));
        });
    }
    function resolveFormLayoutMode(mode) {
        if (mode === "accordion" || mode === "flat") return "accordion";
        return mode === "highlights_only" ? "summary" : "tabs";
    }

    function applyLiveFormChanges(drawer, payload) {
        const mod = drawer.dataset?.module || "", originForm = drawerOriginForms.get(drawer);
        const formSel = `#record-modal-form[data-module="${mod}"], `
            + `#record-form[data-module="${mod}"], form[data-module="${mod}"]`;
        const form = (originForm?.isConnected ? originForm : null)
            || drawer.closest?.("form") || document.querySelector?.(formSel);
        if (!form) return false;
        const visSet = new Set(payload.visible_fields || []), hlSet = new Set(payload.highlighted_fields || []);
        const mode = payload.fields_display_mode || "tabs_icons";
        (form.querySelectorAll?.(".js-engine-field-row") || []).forEach((row) => {
            const key = row.dataset?.fieldKey || (row.id || "").replace(/^field-group-/, "");
            if (!key) return;
            const isReq = row.querySelector?.("[required]") !== null, isHl = hlSet.has(key);
            const visChoice = visSet.size === 0 || visSet.has(key) || isReq;
            const visMode = mode !== "highlights_only" || hlSet.size === 0 || isHl || isReq;
            row.dataset.summaryField = isHl ? "1" : "0";
            row.dataset.prefHidden = visChoice ? "0" : "1";
            row.classList.toggle("d-none", !(visChoice && visMode) || row.dataset.depHidden === "1");
            row.classList.toggle("engine-r360-field-highlighted", isHl);
        });
        reorderFormStackRows(form, payload.visible_fields);
        form.querySelector?.(".engine-fields-mode-container .js-section-tabs-header")
            ?.classList?.toggle("engine-section-tabs--icons-only", mode === "tabs_icons");
        globalThis.AmmonlyRecordFormWidgets?.applyFieldsDisplayMode?.(form, resolveFormLayoutMode(mode));
        if (mode === "flat") (form.querySelectorAll?.(".js-section-collapse-header") || [])
            .forEach((h) => h.classList.add("d-none"));
        return true;
    }

    function collectFieldsPayload(drawer) {
        const role = (r) => drawer.querySelector?.(`[data-fld-cust-role="${r}"]`);
        const hideHdrEl = role("hide-header-duplicates"), visibleFields = [], highlightedFields = [];
        (drawer.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
            const key = (row.dataset?.fieldKey || "").trim();
            if (!key) return;
            const vis = row.querySelector?.(".js-fld-cust-visible");
            const isHl = row.querySelector?.(".js-fld-cust-highlight")?.getAttribute("aria-pressed") === "true";
            if (Boolean(vis?.checked) || row.dataset?.isMandatory === "1" || isHl) visibleFields.push(key);
            if (isHl) highlightedFields.push(key);
        });
        return {
            fields_display_mode: role("display-mode")?.value || "tabs_icons",
            hide_empty_fields: Boolean(role("hide-empty")?.checked),
            hide_header_duplicates: hideHdrEl ? Boolean(hideHdrEl.checked) : true,
            visible_fields: visibleFields, highlighted_fields: highlightedFields,
        };
    }

    function mountFieldsDrawer(drawer) {
        if (!drawer || boundDrawers.has(drawer) || drawer.dataset?.fldCustBound === "1") return;
        boundDrawers.add(drawer);
        if (drawer.dataset) drawer.dataset.fldCustBound = "1";
        bindModalPortalAndStacking(drawer);
        const listEl = drawer.querySelector?.('[data-fld-cust-role="list"]');
        if (listEl) syncMoveButtonStates(listEl, ".js-fld-cust-move");
        mountSortable(listEl, ".js-fld-cust-handle", ".js-fld-cust-move");

        const searchInput = drawer.querySelector?.('[data-fld-cust-role="search"]');
        searchInput?.addEventListener("input", () => {
            const q = (searchInput.value || "").trim().toLowerCase();
            (drawer.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
                const hay = `${row.dataset?.fieldLabel || ""} ${row.dataset?.fieldKey || ""}`.toLowerCase();
                row.classList.toggle("d-none", q !== "" && !hay.includes(q));
            });
        });
        drawer.addEventListener("click", (e) => {
            const hl = e.target?.closest?.(".js-fld-cust-highlight"), mv = e.target?.closest?.(".js-fld-cust-move");
            if (hl) {
                e.preventDefault?.();
                togglePressedButton(hl, "is-active-star", "bi bi-star-fill", "bi bi-star",
                    hl.closest?.(".js-fld-cust-row"), ".js-fld-cust-visible");
            } else if (mv) {
                e.preventDefault?.();
                moveRow(mv.closest?.(".js-fld-cust-row"),
                    Number.parseInt(mv.dataset?.dir || "0", 10), ".js-fld-cust-move");
            }
        });
        const mod = encodeURIComponent(drawer.dataset?.module || "");
        const slug = encodeURIComponent(drawer.dataset?.viewSlug || "summary_360");
        const ctxMode = drawer.dataset?.viewContext || "detail";
        const endpoint = prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/preferences`, drawer);
        drawer.querySelector?.('[data-fld-cust-role="save"]')?.addEventListener("click", async () => {
            if (!mod) return;
            const payload = collectFieldsPayload(drawer);
            const ok = await sendPreferenceRequest(drawer, endpoint, {
                method: "PUT", headers: jsonReqHeaders(), body: JSON.stringify(payload),
            }, "r360_fields_saved", "r360_fields_save_error");
            if (ok && !(ctxMode === "create" && applyLiveFormChanges(drawer, payload))) refreshSurface();
        });
        drawer.querySelector?.('[data-fld-cust-role="reset"]')?.addEventListener("click", async () => {
            if (!mod) return;
            const ok = await sendPreferenceRequest(drawer, `${endpoint}?scope=fields`, {
                method: "DELETE", headers: delReqHeaders(),
            }, "r360_fields_reset", "r360_fields_save_error");
            if (!ok) return;
            const defaults = { fields_display_mode: "tabs_icons", visible_fields: [], highlighted_fields: [] };
            if (ctxMode === "create") applyLiveFormChanges(drawer, defaults); else refreshSurface();
        });
    }

    function appendRelationRowControls(right, isHl, isOverflow) {
        [-1, 1].forEach((dir) => {
            const lbl = __t(dir < 0 ? "r360_move_up" : "r360_move_down");
            const mv = mkEl("button", "engine-cust-icon-btn js-r360-block-move");
            mv.type = "button"; mv.dataset.dir = String(dir); mv.title = lbl;
            mv.setAttribute("aria-label", lbl);
            mv.appendChild(mkEl("i", dir < 0 ? "bi bi-chevron-up" : "bi bi-chevron-down"));
            right.appendChild(mv);
        });
        const mkToggleBtn = (on, activeCls, btnCls, titleKey, iconOn, iconOff) => {
            const lbl = __t(titleKey), stateSuffix = on ? ` ${activeCls} active` : "";
            const b = mkEl("button", `engine-cust-icon-btn${stateSuffix} ${btnCls}`);
            b.type = "button"; b.title = lbl; b.setAttribute("aria-label", lbl);
            b.setAttribute("aria-pressed", on ? "true" : "false");
            b.appendChild(mkEl("i", on ? iconOn : iconOff));
            right.appendChild(b);
        };
        mkToggleBtn(isOverflow, "is-active-more", "js-r360-block-overflow",
            "r360_place_under_more", "bi bi-box-arrow-in-down", "bi bi-box-arrow-in-down");
        mkToggleBtn(isHl, "is-active-star", "js-r360-block-highlight",
            "r360_highlight_relation", "bi bi-star-fill", "bi bi-star");
    }

    function buildRelationBlockRow(block, highlightedSet, overflowSet) {
        const isRel = block.category === "relation" && Boolean(block.target_module);
        const item = mkEl("div", "engine-fld-cust-item js-r360-cust-row");
        item.dataset.blockKey = block.block_key || ""; item.dataset.targetModule = block.target_module || "";
        const initialChecked = Boolean(block.is_visible), labelText = __t(block.label || block.block_key);
        const left = mkEl("div", "hstack gap-2 min-w-0 flex-grow-1");
        if (isRel) {
            const grip = mkEl("span", "text-secondary cursor-grab px-1 js-r360-drag-handle");
            grip.appendChild(mkEl("i", "bi bi-grip-vertical"));
            left.appendChild(grip);
        }
        left.appendChild(mkEl("i", `${block.icon_class || "bi bi-folder2"} text-primary flex-shrink-0 fs-6`));
        const lblEl = mkEl("span", "small fw-medium text-body text-truncate", labelText);
        lblEl.title = labelText; left.appendChild(lblEl);

        const right = mkEl("div", "hstack gap-1 flex-shrink-0");
        if (isRel) {
            appendRelationRowControls(
                right, highlightedSet.has(block.target_module), overflowSet.has(block.target_module)
            );
        }
        const swWrap = mkEl("div", "form-check form-switch m-0 ms-1");
        const visCheck = mkEl("input", "form-check-input m-0 js-r360-block-visible");
        visCheck.type = "checkbox"; visCheck.checked = initialChecked; visCheck.setAttribute("aria-label", labelText);
        visCheck.addEventListener("change", () => {
            item.classList.toggle("engine-r360-customizer-row--changed", visCheck.checked !== initialChecked);
        });
        swWrap.appendChild(visCheck); right.appendChild(swWrap);
        item.appendChild(left); item.appendChild(right);
        return item;
    }

    function bindRelationsDrawerActions(drawer) {
        drawer.addEventListener("click", (e) => {
            const mv = e.target?.closest?.(".js-r360-block-move");
            const more = e.target?.closest?.(".js-r360-block-overflow");
            const star = e.target?.closest?.(".js-r360-block-highlight");
            if (!mv && !more && !star) return;
            e.preventDefault?.(); e.stopPropagation?.();
            if (mv) {
                moveRow(mv.closest?.(".js-r360-cust-row"),
                    Number.parseInt(mv.dataset?.dir || "0", 10), ".js-r360-block-move");
            } else if (more) {
                togglePressedButton(more, "is-active-more", "bi bi-box-arrow-in-down", "bi bi-box-arrow-in-down",
                    more.closest?.(".js-r360-cust-row"), ".js-r360-block-visible");
            } else if (star) {
                togglePressedButton(star, "is-active-star", "bi bi-star-fill", "bi bi-star",
                    star.closest?.(".js-r360-cust-row"), ".js-r360-block-visible");
            }
        });
    }

    function mountRelationsDrawer(drawer, workspaceEl = null) {
        if (!drawer || boundDrawers.has(drawer) || drawer.dataset?.r360CustBound === "1") return;
        boundDrawers.add(drawer);
        if (drawer.dataset) drawer.dataset.r360CustBound = "1";
        bindModalPortalAndStacking(drawer);
        bindRelationsDrawerActions(drawer);

        const host = workspaceEl || drawer.closest?.('[data-r360-workspace="1"]') || drawer;
        const mod = encodeURIComponent(drawer.dataset.module || host.dataset?.module || "");
        const slug = encodeURIComponent(drawer.dataset.viewSlug || host.dataset?.viewSlug || "summary_360");
        const relList = drawer.querySelector?.('[data-r360-role="relation-blocks-list"]');
        const sysList = drawer.querySelector?.('[data-r360-role="system-blocks-list"]');
        const archSelect = drawer.querySelector?.('[data-r360-role="archetype-select"]');
        let blocksLoaded = false, loadPromise = null;

        const loadPalette = () => {
            if (blocksLoaded || !mod || !globalThis.AmmonlyApiClient?.raw) return Promise.resolve();
            if (loadPromise) return loadPromise;
            loadPromise = (async () => {
                const res = await globalThis.AmmonlyApiClient.raw(
                    prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/blocks`, host), { method: "GET" }
                );
                if (!res.ok) return;
                const json = await res.json();
                blocksLoaded = true;
                if (archSelect && json?.data?.layout_archetype) archSelect.value = json.data.layout_archetype;
                if (relList) relList.textContent = "";
                if (sysList) sysList.textContent = "";
                const hlSet = new Set(json?.data?.highlighted_relations || []);
                const ovSet = new Set(json?.data?.overflow_relations || []);
                (json?.data?.blocks || []).forEach((b) => {
                    if (b.category === "relation") relList?.appendChild(buildRelationBlockRow(b, hlSet, ovSet));
                    else if (b.category === "system") sysList?.appendChild(buildRelationBlockRow(b, hlSet, ovSet));
                });
                if (relList) syncMoveButtonStates(relList, ".js-r360-block-move");
                mountSortable(relList, ".js-r360-drag-handle", ".js-r360-block-move");
            })().finally(() => { loadPromise = null; });
            return loadPromise;
        };

        new Set([
            ...(host.querySelectorAll?.('[data-r360-action="open-customizer"]') || []),
            ...(document.querySelectorAll?.('[data-r360-action="open-customizer"]') || []),
        ]).forEach((btn) => btn.addEventListener("click", loadPalette));
        drawer.addEventListener?.("show.bs.modal", loadPalette);
        drawer.addEventListener?.("show.bs.offcanvas", loadPalette);

        const endpoint = prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/preferences`, host);
        drawer.querySelector?.('[data-r360-role="save-preferences"]')?.addEventListener("click", async () => {
            const hiddenBlocks = [], pinnedRelations = [], highlightedRelations = [], overflowRelations = [];
            (drawer.querySelectorAll?.("[data-block-key]") || []).forEach((row) => {
                const vis = row.querySelector?.(".js-r360-block-visible");
                const star = row.querySelector?.(".js-r360-block-highlight");
                const more = row.querySelector?.(".js-r360-block-overflow");
                const tgt = row.dataset.targetModule;
                if (vis && !vis.checked && row.dataset.blockKey) hiddenBlocks.push(row.dataset.blockKey);
                if (tgt) {
                    pinnedRelations.push(tgt);
                    if (star?.getAttribute("aria-pressed") === "true") highlightedRelations.push(tgt);
                    if (more?.getAttribute("aria-pressed") === "true") overflowRelations.push(tgt);
                }
            });
            const ok = await sendPreferenceRequest(drawer, endpoint, {
                method: "PUT", headers: jsonReqHeaders(),
                body: JSON.stringify({
                    layout_archetype: archSelect?.value || "crm_three_column",
                    pinned_relations: pinnedRelations, highlighted_relations: highlightedRelations,
                    overflow_relations: overflowRelations, hidden_blocks: hiddenBlocks,
                }),
            }, "Record view layout saved.", "Failed to save view layout.");
            if (ok) refreshSurface();
        });
        drawer.querySelector?.('[data-r360-role="reset-preferences"]')?.addEventListener("click", async () => {
            const ok = await sendPreferenceRequest(drawer, `${endpoint}?scope=relations`, {
                method: "DELETE", headers: delReqHeaders(),
            }, "Default record view layout restored.", "Failed to save view layout.");
            if (ok) refreshSurface();
        });
    }
    function init(scope = document) {
        (scope?.querySelectorAll?.('[data-fields-customizer="1"]') || []).forEach(mountFieldsDrawer);
        (scope?.querySelectorAll?.('[data-r360-customizer="1"]') || []).forEach((d) => mountRelationsDrawer(d));
    }
    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener("htmx:afterSwap", (e) => init(e?.detail?.elt || e?.target || document));
        document.addEventListener("amm:surfaceSwapped", () => init(document));
    }
    root.AmmonlyRecordFieldsCustomizer = Object.freeze({
        init, mountFieldsDrawer, mountRelationsDrawer, collectFieldsPayload, applyLiveFormChanges,
    });
})(globalThis);
