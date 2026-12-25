/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/** @file ai-copilot-workspace.js - Live Action Workspace bridge for AI Copilot modals, forms & picklists. */
(function (root) {
    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text != null) n.textContent = String(text);
        return n;
    };
    const cssEsc = (v) => globalThis.CSS?.escape?.(String(v ?? "")) ?? String(v ?? "").replace(/([^\w-])/g, "\\$1");
    const PICKLIST_COLORS = ["", "primary", "success", "warning", "danger", "info", "secondary"];
    const AI_PREFILL_PREFIX = "ammonly_ai_prefill_";
    const isModalActive = (m) => Boolean(m && (m.classList?.contains("show")
        || m.dataset?.aiOpening === "1" || globalThis.bootstrap?.Modal?.getInstance?.(m)?._isShown));
    const getOpenModals = () => {
        const shown = typeof document.querySelectorAll === "function"
            ? Array.from(document.querySelectorAll(".modal.show") || [])
            : [document.querySelector?.(".modal.show")].filter(Boolean);
        const rec = document.getElementById?.("engine-record-modal");
        if (rec && !shown.includes(rec) && isModalActive(rec)) shown.push(rec);
        return shown;
    };
    const syncSplitScreenState = () => {
        const drawer = document.getElementById("aiCopilotDrawer");
        const drawerOpen = Boolean(drawer?.classList.contains("show")), openModals = getOpenModals();
        const splitActive = drawerOpen && openModals.length > 0;
        document.body?.classList?.toggle?.("ai-workspace-split", splitActive);
        const drawerInst = drawer ? globalThis.bootstrap?.Offcanvas?.getInstance?.(drawer) : null;
        if (splitActive) {
            drawerInst?._focustrap?.deactivate?.();
            openModals.forEach((m) => globalThis.bootstrap?.Modal?.getInstance?.(m)?._focustrap?.deactivate?.());
        } else if (drawerOpen) drawerInst?._focustrap?.activate?.();
        else if (openModals.length > 0) {
            globalThis.bootstrap?.Modal?.getInstance?.(openModals.at(-1))?._focustrap?.activate?.();
        }
    };
    ["shown.bs.modal", "hidden.bs.modal", "shown.bs.offcanvas", "hidden.bs.offcanvas"]
        .forEach((evt) => document.addEventListener?.(evt, syncSplitScreenState));
    const readModalSnapshot = () => {
        const modal = document.getElementById("engine-record-modal");
        const form = isModalActive(modal) ? modal.querySelector("#record-modal-form, form") : null;
        const mod = form?.dataset?.module || modal?.dataset?.aiModule || "";
        if (!form || !mod) return null;
        const recId = modal.dataset?.aiRecordId ? Number.parseInt(modal.dataset.aiRecordId, 10) : null;
        return {
            module: String(mod), mode: modal.dataset?.aiMode || "create", record_id: recId,
            values: globalThis.AmmonlyGridModals?.extractModalFormData?.(form) || {},
        };
    };
    const getOpenFormSnapshot = () => {
        const fromModal = readModalSnapshot();
        if (fromModal) return fromModal;
        const pageForm = document.getElementById("record-form"), pageMod = pageForm?.dataset?.module || "";
        if (!pageForm || !pageMod) return null;
        const secRecId = document.querySelector(".engine-module-section[data-record-id]")?.dataset?.recordId;
        return {
            module: String(pageMod), mode: pageForm.dataset?.mode || "create",
            record_id: secRecId ? Number.parseInt(secRecId, 10) : null,
            values: globalThis.AmmonlyRecordFormPayload?.extractFormData?.(pageForm)
                || globalThis.AmmonlyGridModals?.extractModalFormData?.(pageForm) || {},
        };
    };
    const syncSelectOption = (selectEl, strId, text) => {
        const ts = selectEl?.tomselect || selectEl?._tomSelectInstance;
        if (ts) {
            try { ts.addOption({ value: strId, text }); ts.setValue(strId, true); } catch { selectEl.value = strId; }
            ts.wrapper?.classList?.add("ai-prefilled-input");
        } else if (selectEl) {
            if (!selectEl.querySelector(`option[value="${cssEsc(strId)}"]`)) {
                selectEl.appendChild(Object.assign(el("option", "", text), { value: strId }));
            }
            Object.assign(selectEl, { value: strId }).dispatchEvent(new Event("change", { bubbles: true }));
        }
    };
    const applyPolymorphicRelationOption = (form, esc, info, text) => {
        const polyGroup = form.querySelector?.(`.engine-polymorphic-group[data-field-key="${esc}"]`);
        const polyApi = globalThis.AmmonlyRelationPolymorphic;
        if (!polyGroup || !polyApi || !info?.target_module) return false;
        const tMod = String(info.target_module);
        if (Number(info.id) > 0 && polyApi.setPolymorphicGroupValue) {
            polyApi.setPolymorphicGroupValue(polyGroup, tMod, String(info.id), text);
        } else {
            const itemSel = `.engine-polymorphic-module-item[data-module-name="${cssEsc(tMod)}"]`;
            const btn = polyGroup.querySelector?.(itemSel);
            if (btn) polyApi.handlePolymorphicModuleSelect?.(btn);
        }
        polyGroup.querySelector?.(".ts-wrapper")?.classList?.add("ai-prefilled-input");
        polyGroup.querySelector?.(".engine-poly-dropdown-wrapper")?.classList?.add("ai-prefilled-input");
        return true;
    };
    const applySingleRelationOption = (form, fieldKey, info) => {
        if (!info || (!info.id && !info.target_module)) return;
        const esc = cssEsc(fieldKey), strId = info.id ? String(info.id) : "";
        const text = String(info.label || (strId ? `#${strId}` : ""));
        globalThis.AmmonlyEntityPicker?.initAllEntityRelationSelects?.(form);
        if (applyPolymorphicRelationOption(form, esc, info, text) || !strId) return;
        const hidden = form.querySelector(`[name="${esc}"], #field-${esc}`);
        if (hidden && hidden.tagName !== "SELECT") {
            hidden.value = strId;
            if (typeof Event === "function") hidden.dispatchEvent?.(new Event("change", { bubbles: true }));
        }
        const disp = form.querySelector(`#display-${esc}`);
        if (disp) { disp.value = text; disp.classList.add("ai-prefilled-input"); }
        const sel = `#select-${esc}, select[data-field-key="${esc}"], select[name="${esc}"], select[name="${esc}[]"]`;
        syncSelectOption(form.querySelector(sel), strId, text);
    };
    const txtNode = (s) => (document.createTextNode ? document.createTextNode(s) : el("span", "", s));
    const h = (tag, cls, attrs, ...kids) => {
        const n = el(tag, cls);
        if (attrs) Object.entries(attrs).forEach(([k, v]) => (k in n ? (n[k] = v) : n.setAttribute(k, String(v))));
        kids.flat().forEach((k) => k && n.appendChild(typeof k === "string" ? txtNode(k) : k));
        return n;
    };
    const unhideSummaryRowAndDecorateTabs = (form, prefill) => {
        if (!prefill || typeof prefill !== "object") return;
        const filledKeys = Object.entries(prefill)
            .filter(([k, v]) => !k.startsWith("_") && v != null && String(v).trim() !== "")
            .map(([k]) => k.replace(/\[\]$/, ""));
        filledKeys.forEach((rawKey) => {
            const e = cssEsc(rawKey);
            const sel = `[name="${e}"], [name="${e}[]"], #field-${e}, #quick-field-${e}, #select-${e}, #display-${e}`;
            const targets = form.querySelectorAll?.(sel) || [];
            targets.forEach((inp) => {
                inp.classList?.add("ai-prefilled-input");
                (inp.tomselect || inp._tomSelectInstance)?.wrapper?.classList?.add("ai-prefilled-input");
            });
            const row = form.querySelector?.(`#field-group-${e}, [data-field-key="${e}"]`)
                || targets[0]?.closest?.(".js-engine-field-row, .engine-summary-hidden");
            row?.classList?.remove?.("engine-summary-hidden", "d-none");
            const pane = row?.closest?.(".js-section-pane");
            if (pane?.classList?.contains("d-none")) {
                pane.classList.remove("d-none");
                pane.classList.add("show", "active", "d-block", "opacity-100");
            }
        });
        const scope = form.closest?.(".modal-content, .card") || form;
        scope.querySelectorAll?.(".ai-tab-prefill-badge").forEach((b) => b.remove());
        const bCls = "badge bg-primary-lt text-primary-emphasis rounded-pill ms-1 ai-tab-prefill-badge";
        (form.querySelectorAll?.(".tab-pane, .js-section-pane") || []).forEach((pane) => {
            if (!pane.id) return;
            const count = filledKeys.filter((k) => {
                const e = cssEsc(k);
                return Boolean(pane.querySelector?.(`#field-group-${e}, [data-field-key="${e}"], [name="${e}"]`));
            }).length;
            if (count <= 0) return;
            const p = cssEsc(pane.id);
            const nav = scope.querySelector?.(
                `.nav-link[data-bs-target="#${p}"], .nav-link[data-section-target="#${p}"], .nav-link[href="#${p}"]`
            );
            if (nav) nav.appendChild(h("span", bCls, null, el("i", "bi bi-stars me-1"), String(count)));
        });
    };
    const injectRelationOptionsAndHighlight = (surfaceEl, prefill, relationLabels, warnings, tr) => {
        const form = surfaceEl.querySelector?.("#record-modal-form")
            || surfaceEl.querySelector?.("#record-form") || surfaceEl.querySelector?.("form") || surfaceEl;
        if (!form) return;
        Object.entries(relationLabels || {}).forEach(([k, info]) => applySingleRelationOption(form, k, info));
        unhideSummaryRowAndDecorateTabs(form, prefill);
        const body = surfaceEl.querySelector?.(".modal-body") || surfaceEl.querySelector?.("#form-alert-container")
            || form.querySelector?.("#form-alert-container");
        if (!body) return;
        body.querySelector?.(".ai-prefilled-banner")?.remove();
        const bTxt = tr("ai_form_banner", "Filled by AI Copilot — verify data and click Save to confirm.");
        const warnNode = Array.isArray(warnings) && warnings.length > 0
            ? h("ul", "mb-0 mt-1 ps-3 text-warning-emphasis", null, warnings.map((w) => el("li", "", w))) : null;
        const head = h("div", "fw-semibold d-flex align-items-center gap-1", null,
            el("i", "bi bi-stars text-primary"), bTxt);
        body.classList?.remove("d-none");
        body.prepend(h("div", "ai-prefilled-banner alert alert-info py-2 px-3 small mb-3", null, head, warnNode));
    };
    const storePendingAiPrefill = (uiAction) => {
        if (!uiAction?.module) return;
        globalThis.AmmonlyGridModalFormSync?.storeModalPrefill?.(uiAction.module, uiAction.prefill || {});
        try {
            globalThis.sessionStorage?.setItem(AI_PREFILL_PREFIX + uiAction.module, JSON.stringify({
                prefill: uiAction.prefill || {}, relation_labels: uiAction.relation_labels || {},
                warnings: uiAction.warnings || [],
            }));
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
    };
    const consumePendingPagePrefill = () => {
        const pageForm = document.getElementById("record-form"), mod = pageForm?.dataset?.module || "";
        if (!pageForm || !mod) return false;
        let env = null;
        try {
            const raw = globalThis.sessionStorage?.getItem(AI_PREFILL_PREFIX + mod);
            if (raw) { globalThis.sessionStorage?.removeItem(AI_PREFILL_PREFIX + mod); env = JSON.parse(raw); }
        } catch { env = null; }
        if (!env || typeof env !== "object") return false;
        const tr = (k, fb) => globalThis.AmmonlyUtils?.t?.(`ai_copilot.${k}`, fb) || fb;
        globalThis.AmmonlyGridModalFormSync?.applyPayloadToForm?.(pageForm, env.prefill || {});
        const surface = pageForm.closest(".card") || pageForm;
        injectRelationOptionsAndHighlight(surface, env.prefill, env.relation_labels, env.warnings, tr);
        return true;
    };
    const tryRefineExistingOpenModal = (uiAction, helpers, tr) => {
        const modal = document.getElementById("engine-record-modal");
        const isOpenSame = Boolean(isModalActive(modal) && modal.dataset?.aiModule === uiAction.module);
        const pageForm = document.getElementById("record-form");
        const isPageSame = !isOpenSame && pageForm?.dataset?.module === uiAction.module;
        if (!isOpenSame && !isPageSame && uiAction.action_type !== "refine_open_form") return false;
        const surface = isOpenSame ? modal : (pageForm?.closest(".card") || pageForm);
        const modalForm = modal?.querySelector("#record-modal-form") || modal?.querySelector("form");
        const form = isOpenSame ? modalForm : pageForm;
        if (!form || !globalThis.AmmonlyGridModals?.applyPayloadToForm) return false;
        globalThis.AmmonlyGridModals.applyPayloadToForm(form, uiAction.prefill || {});
        injectRelationOptionsAndHighlight(surface, uiAction.prefill, uiAction.relation_labels, uiAction.warnings, tr);
        helpers.onOpenFormChanged?.(getOpenFormSnapshot());
        return true;
    };
    const buildSaveConfirmHandler = (uiAction, helpers, tr) => (savedJson) => {
        syncSplitScreenState();
        helpers.onOpenFormChanged?.(null);
        const newId = savedJson?.data?.id || savedJson?.id || uiAction.record_id || "";
        const baseRoute = String(uiAction.full_page_url || "").replace(/\/(create|\d+\/edit)$/, "");
        const label = uiAction.module_label || uiAction.module;
        const linkPart = newId && baseRoute ? ` [${label} #${newId}](${baseRoute}/${newId})` : "";
        helpers.onActionConfirmed?.(`${tr("record_saved_confirm", "Saved and confirmed:")}${linkPart}`);
    };
    const isModalDomMounted = (ok, m) => ok !== false && Boolean(m && (
        isModalActive(m) || m.querySelector?.("#record-modal-form")
        || m.querySelector?.("form") || m.querySelector?.(".modal-body")
    ));
    const navigateToFallbackForm = (uiAction, helpers) => {
        storePendingAiPrefill(uiAction);
        return globalThis.AmmonlyAiRenderer?.safeNavigateUrl(
            uiAction.full_page_url || `/${uiAction.module}/create`, helpers.basePath
        );
    };
    const openOrRefineRecordForm = async (uiAction, helpers) => {
        const tr = helpers.tr || ((_, fb) => fb);
        if (tryRefineExistingOpenModal(uiAction, helpers, tr)) return;
        if (!globalThis.AmmonlyGridModals?.openCreateModal) return navigateToFallbackForm(uiAction, helpers);
        if (!document.getElementById("engine-modal-container") && document.body) {
            document.body.appendChild(h("div", "", { id: "engine-modal-container" }));
        }
        const openedOk = await globalThis.AmmonlyGridModals.openCreateModal(
            uiAction.modal_url, uiAction.module, buildSaveConfirmHandler(uiAction, helpers, tr),
            uiAction.mode || "create", uiAction.prefill || {}, "center"
        );
        const openedModal = document.getElementById("engine-record-modal");
        if (!isModalDomMounted(openedOk, openedModal)) return navigateToFallbackForm(uiAction, helpers);
        Object.assign(openedModal.dataset, {
            aiOpening: "1", aiModule: String(uiAction.module || ""), aiMode: String(uiAction.mode || "create"),
            aiRecordId: uiAction.record_id ? String(uiAction.record_id) : "",
        });
        injectRelationOptionsAndHighlight(
            openedModal, uiAction.prefill, uiAction.relation_labels, uiAction.warnings, tr
        );
        syncSplitScreenState();
        helpers.onOpenFormChanged?.(getOpenFormSnapshot());
        const syncOpen = (snap) => {
            delete openedModal.dataset.aiOpening; syncSplitScreenState(); helpers.onOpenFormChanged?.(snap);
        };
        openedModal.addEventListener("shown.bs.modal", () => syncOpen(getOpenFormSnapshot()), { once: true });
        openedModal.addEventListener("hidden.bs.modal", () => syncOpen(null), { once: true });
    };
    const slugifyKey = (t) => {
        let s = String(t || "").toLowerCase().trim().replace(/[^a-z0-9]+/g, "_");
        while (s.startsWith("_")) s = s.slice(1);
        while (s.endsWith("_")) s = s.slice(0, -1);
        return s;
    };
    const buildPicklistModalDom = (uiAction, tr) => {
        const prop = uiAction.proposed_value || {}, cancelLbl = tr("reject_change", "Cancel");
        const closeAttrs = { type: "button", "data-bs-dismiss": "modal", "aria-label": cancelLbl };
        const closeBtn = h("button", "btn-close", closeAttrs);
        const mTitle = `${tr("dictionary_modal_title", "Dictionary:")} ${uiAction.picklist_label || ""}`.trim();
        const warns = Array.isArray(uiAction.warnings) && uiAction.warnings.length > 0
            ? h("div", "alert alert-warning py-2 px-3 small mb-0", null, uiAction.warnings.map((w) => el("div", "", w)))
            : null;
        const existing = Array.isArray(uiAction.existing_values) ? uiAction.existing_values : [];
        const pCls = "badge bg-secondary-lt text-secondary-emphasis";
        const existBox = existing.length > 0 ? h("div", "", null,
            el("div", "form-label small text-body-secondary mb-1", tr("existing_values", "Current values")),
            h("div", "d-flex flex-wrap gap-1 p-2 border rounded bg-body-tertiary", null,
                existing.slice(0, 30).map((it) => el("span", pCls, `${it.label} (${it.value})`))
            )
        ) : null;
        const lblAttrs = { id: "ai-pk-label-input", type: "text", value: String(prop.label || "") };
        const keyAttrs = { id: "ai-pk-key-input", type: "text", value: String(prop.value || slugifyKey(prop.label)) };
        const lblInput = h("input", "form-control ai-prefilled-input", lblAttrs);
        const keyInput = h("input", "form-control font-monospace ai-prefilled-input", keyAttrs);
        lblInput.addEventListener("input", () => {
            if (!keyInput.dataset.manual) keyInput.value = slugifyKey(lblInput.value);
        });
        keyInput.addEventListener("input", () => { keyInput.dataset.manual = "1"; });
        const opts = PICKLIST_COLORS.map((c) => (
            h("option", "", { value: c, selected: c === (prop.color || "") }, c || "default")
        ));
        const colorSelect = h("select", "form-select form-select-sm", { id: "ai-pk-color-select" }, opts);
        const errBox = h("div", "alert alert-danger py-1 px-2 small mb-0", { hidden: true });
        const mkF = (l, id, inp) => h("div", "", null, h("label", "form-label fw-semibold", { htmlFor: id }, l), inp);
        const bTxt = tr("ai_picklist_banner", "Review the new dictionary option below and click Add to Dictionary.");
        const cAttrs = { type: "button", "data-bs-dismiss": "modal" };
        const cancelBtn = h("button", "btn btn-sm btn-outline-secondary", cAttrs, cancelLbl);
        const saveBtn = h("button", "btn btn-sm btn-success", { type: "button" }, tr("add_to_dictionary", "Add"));
        const body = h("div", "modal-body vstack gap-3", null,
            el("div", "ai-prefilled-banner alert alert-info py-2 px-3 small mb-0", bTxt), warns, existBox,
            mkF(tr("value_label_field", "Display Label"), "ai-pk-label-input", lblInput),
            mkF(tr("value_key_field", "System Key (slug)"), "ai-pk-key-input", keyInput),
            mkF(tr("badge_color_field", "Badge Color"), "ai-pk-color-select", colorSelect), errBox
        );
        const head = h("div", "modal-header py-2 px-3", null, el("h3", "modal-title h4 mb-0", mTitle), closeBtn);
        const foot = h("div", "modal-footer py-2 px-3", null, cancelBtn, saveBtn);
        const mAttrs = { id: "ai-picklist-workspace-modal", tabIndex: -1, "aria-modal": "true", role: "dialog" };
        const modalEl = h("div", "modal fade", mAttrs,
            h("div", "modal-dialog modal-dialog-centered", null, h("div", "modal-content", null, head, body, foot))
        );
        return { modalEl, closeBtn, cancelBtn, saveBtn, lblInput, keyInput, colorSelect, errBox, prop };
    };
    const showPicklistError = (dom, msg) => {
        Object.assign(dom.errBox, { textContent: msg, hidden: false }) && (dom.saveBtn.disabled = false);
    };
    const submitPicklistValue = async (dom, uiAction, helpers, tr, closeCleanly) => {
        const finalLabel = dom.lblInput.value.trim();
        if (!finalLabel) return showPicklistError(dom, tr("label_required", "Display label is required."));
        Object.assign(dom.saveBtn, { disabled: true }) && (dom.errBox.hidden = true);
        const rawTarget = uiAction.save_endpoint || uiAction.api_endpoint;
        const endpoint = globalThis.AmmonlyAiRenderer?.prefixTierUrl(rawTarget, helpers.basePath) || rawTarget;
        try {
            const csrf = helpers.getCsrfToken?.() || "";
            const body = {
                label: finalLabel, value: dom.keyInput.value.trim() || slugifyKey(finalLabel),
                color: dom.colorSelect.value || null, is_default: dom.prop.is_default ? 1 : 0,
                is_active: 1, is_editable: 1,
            };
            const resp = await globalThis.AmmonlyApiClient.raw(endpoint, {
                method: "POST", ...(csrf ? { headers: { "X-CSRF-Token": csrf } } : {}), body,
            });
            const json = await resp.json().catch(() => ({ success: false }));
            if (!resp.ok || json.success === false) {
                const failMsg = String(json.error?.message || json.error || tr("request_failed", "Failed."));
                return showPicklistError(dom, failMsg);
            }
            closeCleanly();
            const link = uiAction.manage_url ? ` [${uiAction.picklist_label}](${uiAction.manage_url})` : "";
            helpers.onActionConfirmed?.(`${tr("record_saved_confirm", "Added:")} **${finalLabel}**${link}`);
        } catch { showPicklistError(dom, tr("request_failed", "Network error.")); }
    };
    const openPicklistValueModal = (uiAction, helpers) => {
        const tr = helpers.tr || ((_, fb) => fb);
        document.getElementById("ai-picklist-workspace-modal")?.remove();
        const dom = buildPicklistModalDom(uiAction, tr);
        document.body.appendChild(dom.modalEl);
        const bsModal = globalThis.bootstrap?.Modal?.getOrCreateInstance?.(dom.modalEl) || null;
        const closeCleanly = () => { (bsModal ? bsModal.hide() : dom.modalEl.remove()); syncSplitScreenState(); };
        if (!bsModal) {
            Object.assign(dom.modalEl.style, { display: "block" }) && dom.modalEl.classList.add("show");
            [dom.cancelBtn, dom.closeBtn].forEach((b) => b.addEventListener("click", closeCleanly));
        } else {
            dom.modalEl.addEventListener("hidden.bs.modal", () => {
                dom.modalEl.remove(); syncSplitScreenState();
            }, { once: true });
            bsModal.show();
        }
        syncSplitScreenState();
        dom.saveBtn.addEventListener("click", () => submitPicklistValue(dom, uiAction, helpers, tr, closeCleanly));
    };
    const renderActionSummaryCard = (messagesBox, uiAction, helpers) => {
        if (!uiAction || !messagesBox) return;
        const tr = helpers.tr || ((_, fb) => fb);
        const cls = "p-2 border rounded bg-body d-flex align-items-center justify-content-between gap-2 small";
        const card = el("div", cls), left = el("div", "d-flex align-items-center gap-2 min-w-0");
        const sumTxt = String(uiAction.summary || tr("open_workspace_window", "Open window"));
        left.append(
            el("i", "bi bi-window-plus text-primary fs-4 flex-shrink-0"),
            el("span", "fw-medium text-truncate", sumTxt)
        );
        const btnLbl = tr("open_window_btn", "Open Window");
        const reopenBtn = h("button", "btn btn-sm btn-outline-primary flex-shrink-0", { type: "button" }, btnLbl);
        reopenBtn.addEventListener("click", () => executeUiAction(uiAction, helpers, false));
        card.append(left, reopenBtn);
        messagesBox.appendChild(card);
        messagesBox.scrollTop = messagesBox.scrollHeight;
    };
    const executeUiAction = async (uiAction, helpers, appendCard = true) => {
        if (!uiAction || typeof uiAction !== "object") return;
        if (appendCard && helpers.messagesBox) renderActionSummaryCard(helpers.messagesBox, uiAction, helpers);
        const type = String(uiAction.action_type || "record_form");
        if (type === "picklist_value") openPicklistValueModal(uiAction, helpers);
        else if (type === "navigate_list" && uiAction.target_url) {
            globalThis.AmmonlyAiRenderer?.safeNavigateUrl(uiAction.target_url, helpers.basePath);
        } else if (type === "print_pdf" && uiAction.print_url) {
            globalThis.AmmonlyAiRenderer?.safeNavigateUrl(uiAction.print_url, helpers.basePath);
        } else await openOrRefineRecordForm(uiAction, helpers);
    };
    const scheduleSoon = root.setTimeout || ((fn) => fn());
    if (typeof document !== "undefined") {
        const onReady = () => scheduleSoon(consumePendingPagePrefill, 60);
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", onReady); else onReady();
    }
    root.AmmonlyAiWorkspace = Object.freeze({
        executeUiAction, renderActionSummaryCard, getOpenFormSnapshot, syncSplitScreenState,
        consumePendingPagePrefill, applySingleRelationOption, unhideSummaryRowAndDecorateTabs,
    });
})(globalThis);
