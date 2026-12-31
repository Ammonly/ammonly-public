/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** Ammonly Record Fields & Sections Personalization Controller (`record-fields-customizer.js`). */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const boundDrawers = new WeakSet(), drawerOriginForms = new WeakMap();
    const notify = (msg, type = "success") => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    const csrfHeader = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";
    const jsonReqHeaders = () => ({
        "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": csrfHeader(),
    });
    const delReqHeaders = () => ({ Accept: "application/json", "X-CSRF-Token": csrfHeader() });

    function resolveScopedTier(el) {
        const ws = el?.closest?.('[data-r360-workspace="1"]');
        return String(el?.dataset?.tier || ws?.dataset?.tier || document.body?.dataset?.managedTier || "").trim();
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
    function syncMoveButtonStates(listEl, moveSel = ".js-fld-cust-move") {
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
        if (!globalThis.AmmonlyApiClient?.raw) return null;
        const res = await globalThis.AmmonlyApiClient.raw(url, options);
        if (!res.ok) { notify(__t(errMsgKey), "danger"); return null; }
        const json = await res.json?.().catch?.(() => ({})) ?? {};
        closeCustomizerModal(drawer);
        notify(__t(okMsgKey), "success");
        return json?.data || {};
    }

    function setRowHighlight(row, active) {
        const btn = row?.querySelector?.(".js-fld-cust-highlight");
        if (!btn) return;
        btn.setAttribute("aria-pressed", active ? "true" : "false");
        btn.classList.toggle("is-active-star", active);
        btn.classList.toggle("active", active);
        const icon = btn.querySelector?.("i");
        if (icon) icon.className = active ? "bi bi-star-fill" : "bi bi-star";
    }
    function toggleRowHighlight(btn, row) {
        const next = btn.getAttribute("aria-pressed") !== "true";
        setRowHighlight(row, next);
        row?.classList?.add("engine-r360-customizer-row--changed");
        const vis = next && row ? row.querySelector?.(".js-fld-cust-visible") : null;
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

    function syncSectionState(secEl) {
        if (!secEl) return;
        const rows = Array.from(secEl.querySelectorAll?.(".js-fld-cust-row") || []);
        let visCount = 0, togCount = 0, togVis = 0;
        rows.forEach((row) => {
            const inp = row.querySelector?.(".js-fld-cust-visible");
            const locked = row.dataset?.isMandatory === "1" || Boolean(inp?.disabled);
            const isOn = locked || Boolean(inp?.checked);
            if (isOn) visCount += 1;
            if (!locked) {
                togCount += 1;
                if (isOn) togVis += 1;
            }
        });
        const countEl = secEl.querySelector?.(".js-fld-cust-sec-count");
        if (countEl) {
            countEl.textContent = `${visCount}/${rows.length}`;
            const hasOn = visCount > 0;
            countEl.classList.toggle("bg-primary-subtle", hasOn);
            countEl.classList.toggle("text-primary-emphasis", hasOn);
            countEl.classList.toggle("border-primary-subtle", hasOn);
            countEl.classList.toggle("bg-secondary-subtle", !hasOn);
            countEl.classList.toggle("text-secondary-emphasis", !hasOn);
            countEl.classList.toggle("border-secondary-subtle", !hasOn);
        }
        const secToggle = secEl.querySelector?.(".js-fld-cust-section-toggle");
        if (secToggle) {
            secToggle.disabled = togCount === 0;
            secToggle.checked = togCount > 0 ? togVis > 0 : visCount > 0;
        }
        secEl.classList?.toggle("is-section-off", visCount === 0);
    }

    function toggleWholeSection(secEl, enable) {
        if (!secEl) return;
        (secEl.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
            const vis = row.querySelector?.(".js-fld-cust-visible");
            const locked = row.dataset?.isMandatory === "1" || Boolean(vis?.disabled);
            if (locked || !vis) return;
            vis.checked = enable;
            if (!enable) setRowHighlight(row, false);
            row.classList?.add("engine-r360-customizer-row--changed");
        });
        syncSectionState(secEl);
    }

    function filterFieldsAndSections(drawer, rawQuery) {
        const q = (rawQuery || "").trim().toLowerCase();
        const sections = Array.from(drawer.querySelectorAll?.(".js-fld-cust-section") || []);
        if (sections.length === 0) {
            (drawer.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
                const hay = `${row.dataset?.fieldLabel || ""} ${row.dataset?.fieldKey || ""}`.toLowerCase();
                row.classList.toggle("d-none", q !== "" && !hay.includes(q));
            });
            return;
        }
        sections.forEach((secEl) => {
            const secMatch = q !== "" && (secEl.dataset?.sectionLabel || "").toLowerCase().includes(q);
            let matchCount = 0;
            (secEl.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
                const hay = `${row.dataset?.fieldLabel || ""} ${row.dataset?.fieldKey || ""}`.toLowerCase();
                const show = q === "" || secMatch || hay.includes(q);
                row.classList.toggle("d-none", !show);
                if (show) matchCount += 1;
            });
            secEl.classList.toggle("d-none", q !== "" && matchCount === 0);
            const body = secEl.querySelector?.(".js-fld-cust-section-body");
            if (q !== "" && matchCount > 0) body?.classList.remove("d-none");
            else if (q === "") body?.classList.toggle("d-none", secEl.classList.contains("is-collapsed"));
        });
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
        const visList = payload.visible_fields || [];
        const hasExplicit = payload.has_explicit_visible_fields !== undefined
            ? Boolean(payload.has_explicit_visible_fields) : visList.length > 0;
        const visSet = new Set(visList), hlSet = new Set(payload.highlighted_fields || []);
        const mode = payload.fields_display_mode || "tabs_icons";
        (form.querySelectorAll?.(".js-engine-field-row") || []).forEach((row) => {
            const key = row.dataset?.fieldKey || (row.id || "").replace(/^field-group-/, "");
            if (!key) return;
            const isReq = row.querySelector?.("[required]") !== null, isHl = hlSet.has(key);
            const visChoice = !hasExplicit || visSet.has(key) || isReq;
            const visMode = mode !== "highlights_only" || hlSet.size === 0 || isHl || isReq;
            row.dataset.summaryField = isHl ? "1" : "0";
            row.dataset.prefHidden = visChoice ? "0" : "1";
            row.classList.toggle("d-none", !(visChoice && visMode) || row.dataset.depHidden === "1");
            row.classList.toggle("engine-r360-field-highlighted", isHl);
        });
        reorderFormStackRows(form, visList);
        form.querySelector?.(".js-section-tabs-header")
            ?.classList?.toggle("engine-section-tabs--icons-only", mode === "tabs_icons");
        globalThis.AmmonlyRecordFormWidgets?.applyFieldsDisplayMode?.(form, resolveFormLayoutMode(mode));
        if (mode === "flat") (form.querySelectorAll?.(".js-section-collapse-header") || [])
            .forEach((h) => h.classList.add("d-none"));
        return true;
    }

    function resetDrawerDomState(drawer) {
        const modeEl = drawer.querySelector?.('[data-fld-cust-role="display-mode"]');
        if (modeEl) modeEl.value = "tabs_icons";
        (drawer.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
            const vis = row.querySelector?.(".js-fld-cust-visible");
            if (vis) vis.checked = row.dataset?.defaultVisible !== "0" || row.dataset?.isMandatory === "1";
            setRowHighlight(row, false);
        });
        (drawer.querySelectorAll?.(".js-fld-cust-section") || []).forEach(syncSectionState);
    }

    function collectFieldsPayload(drawer) {
        const role = (r) => drawer.querySelector?.(`[data-fld-cust-role="${r}"]`);
        const hideHdrEl = role("hide-header-duplicates"), showColEl = role("show-fields-column");
        const visibleFields = [], highlightedFields = [];
        (drawer.querySelectorAll?.(".js-fld-cust-row") || []).forEach((row) => {
            const key = (row.dataset?.fieldKey || "").trim();
            if (!key) return;
            const vis = row.querySelector?.(".js-fld-cust-visible");
            const isHl = row.querySelector?.(".js-fld-cust-highlight")?.getAttribute("aria-pressed") === "true";
            if (Boolean(vis?.checked) || row.dataset?.isMandatory === "1" || isHl) visibleFields.push(key);
            if (isHl) highlightedFields.push(key);
        });
        const out = {
            fields_display_mode: role("display-mode")?.value || "tabs_icons",
            hide_empty_fields: Boolean(role("hide-empty")?.checked),
            hide_header_duplicates: hideHdrEl ? Boolean(hideHdrEl.checked) : true,
            visible_fields: visibleFields, highlighted_fields: highlightedFields,
        };
        if (showColEl) out.show_fields_column = Boolean(showColEl.checked);
        return out;
    }

    function mountFieldsDrawer(drawer) {
        if (!drawer || boundDrawers.has(drawer) || drawer.dataset?.fldCustBound === "1") return;
        boundDrawers.add(drawer);
        if (drawer.dataset) drawer.dataset.fldCustBound = "1";
        bindModalPortalAndStacking(drawer);

        const secLists = Array.from(drawer.querySelectorAll?.('[data-fld-cust-role="section-list"]') || []);
        const lists = secLists.length > 0
            ? secLists : [drawer.querySelector?.('[data-fld-cust-role="list"]')].filter(Boolean);
        lists.forEach((l) => {
            syncMoveButtonStates(l, ".js-fld-cust-move");
            mountSortable(l, ".js-fld-cust-handle", ".js-fld-cust-move");
        });
        (drawer.querySelectorAll?.(".js-fld-cust-section") || []).forEach(syncSectionState);

        const searchInput = drawer.querySelector?.('[data-fld-cust-role="search"]');
        searchInput?.addEventListener("input", () => filterFieldsAndSections(drawer, searchInput.value));

        drawer.addEventListener("change", (e) => {
            const secSw = e.target?.closest?.(".js-fld-cust-section-toggle");
            const rowSw = e.target?.closest?.(".js-fld-cust-visible");
            if (secSw) {
                toggleWholeSection(secSw.closest?.(".js-fld-cust-section"), Boolean(secSw.checked));
            } else if (rowSw) {
                const row = rowSw.closest?.(".js-fld-cust-row");
                if (!rowSw.checked && row) setRowHighlight(row, false);
                row?.classList?.add("engine-r360-customizer-row--changed");
                syncSectionState(row?.closest?.(".js-fld-cust-section"));
            }
        });
        drawer.addEventListener("click", (e) => {
            const colBtn = e.target?.closest?.(".js-fld-cust-section-collapse");
            const hl = e.target?.closest?.(".js-fld-cust-highlight");
            const mv = e.target?.closest?.(".js-fld-cust-move");
            if (colBtn) {
                e.preventDefault?.();
                const secEl = colBtn.closest?.(".js-fld-cust-section");
                if (!secEl) return;
                const collapsed = !secEl.classList.contains("is-collapsed");
                secEl.classList.toggle("is-collapsed", collapsed);
                secEl.querySelector?.(".js-fld-cust-section-body")?.classList.toggle("d-none", collapsed);
                colBtn.setAttribute("aria-expanded", collapsed ? "false" : "true");
            } else if (hl) {
                e.preventDefault?.();
                const row = hl.closest?.(".js-fld-cust-row");
                toggleRowHighlight(hl, row);
                syncSectionState(row?.closest?.(".js-fld-cust-section"));
            } else if (mv) {
                e.preventDefault?.();
                moveRow(mv.closest?.(".js-fld-cust-row"),
                    Number.parseInt(mv.dataset?.dir || "0", 10), ".js-fld-cust-move");
            }
        });

        const rawMod = drawer.dataset?.module || "", mod = encodeURIComponent(rawMod);
        const rawSlug = drawer.dataset?.viewSlug || "summary_360", slug = encodeURIComponent(rawSlug);
        const ctxMode = drawer.dataset?.viewContext || "detail";
        const isModDef = drawer.dataset?.configScope === "module_default";
        const tier = resolveScopedTier(drawer), tierOpt = tier ? { tier } : {};
        const modDefUrl = prefixPath(
            `/api/v1/system/modules/${encodeURIComponent(tier || "panel")}/${mod}/view-defaults`, drawer
        );
        const endpoint = prefixPath(`/api/v1/engine/${mod}/record-views/${slug}/preferences`, drawer);
        drawer.querySelector?.('[data-fld-cust-role="save"]')?.addEventListener("click", async () => {
            if (!mod) return;
            const payload = collectFieldsPayload(drawer);
            const url = isModDef ? modDefUrl : endpoint;
            const body = isModDef ? { scope: "surface", view_slug: rawSlug, preferences: payload } : payload;
            const data = await sendPreferenceRequest(drawer, url, {
                method: "PUT", headers: jsonReqHeaders(), ...(isModDef ? {} : tierOpt), body: JSON.stringify(body),
            }, "r360_fields_saved", "r360_fields_save_error");
            if (!data) return;
            const liveApplied = !isModDef && ctxMode === "create"
                && applyLiveFormChanges(drawer, { ...payload, has_explicit_visible_fields: true });
            if (!liveApplied) refreshSurface();
        });
        drawer.querySelector?.('[data-fld-cust-role="reset"]')?.addEventListener("click", async () => {
            if (!mod) return;
            const reqOpt = isModDef
                ? {
                    method: "PUT", headers: jsonReqHeaders(),
                    body: JSON.stringify({ scope: "surface", view_slug: rawSlug, reset_scope: true }),
                }
                : { method: "DELETE", headers: delReqHeaders(), ...tierOpt };
            const data = await sendPreferenceRequest(
                drawer, isModDef ? modDefUrl : `${endpoint}?scope=fields`, reqOpt,
                "r360_fields_reset", "r360_fields_save_error"
            );
            if (!data) return;
            if (!isModDef && ctxMode === "create") {
                const md = data.module_defaults || {};
                resetDrawerDomState(drawer);
                applyLiveFormChanges(drawer, {
                    fields_display_mode: md.fields_display_mode || "tabs_icons",
                    visible_fields: md.visible_fields || [],
                    has_explicit_visible_fields: Boolean(md.has_explicit_visible_fields),
                    highlighted_fields: md.highlighted_fields || [],
                });
            } else refreshSurface();
        });
    }

    function mountRelationsDrawer(drawer, workspaceEl = null) {
        root.AmmonlyRecordRelationsCustomizer?.mountRelationsDrawer?.(drawer, workspaceEl);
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
        init, mountFieldsDrawer, mountRelationsDrawer, collectFieldsPayload,
        applyLiveFormChanges, syncSectionState, toggleWholeSection,
    });
})(globalThis);
