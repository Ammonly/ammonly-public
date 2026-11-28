/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file ai-copilot-workspace.js
 * @description Live Action Workspace bridge for AI Copilot:
 *              - Split-Screen Co-Browsing (`body.ai-workspace-split`) alongside `#aiCopilotDrawer`.
 *              - Opens & prefills real module create/edit modals (`AmmonlyGridModals.openCreateModal`)
 *                with resolved `TomSelect` relation labels, AI badges, and live voice/text refinement.
 *              - Opens interactive Dictionary Value Editor modal (`system_picklists/{id}/values`).
 */
(function (root) {
    const el = (tag, cls, text) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    };

    const PICKLIST_COLORS = ["", "primary", "success", "warning", "danger", "info", "secondary"];

    const getOpenModals = () => {
        if (typeof document.querySelectorAll === "function") {
            return Array.from(document.querySelectorAll(".modal.show") || []);
        }
        const single = document.querySelector?.(".modal.show");
        return single ? [single] : [];
    };

    const syncSplitScreenState = () => {
        const drawer = document.getElementById("aiCopilotDrawer");
        const drawerOpen = Boolean(drawer?.classList.contains("show"));
        const openModals = getOpenModals();
        const splitActive = drawerOpen && openModals.length > 0;
        document.body?.classList.toggle("ai-workspace-split", splitActive);
        const drawerInst = drawer ? globalThis.bootstrap?.Offcanvas?.getInstance?.(drawer) : null;
        if (splitActive) {
            drawerInst?._focustrap?.deactivate?.();
            openModals.forEach((m) => globalThis.bootstrap?.Modal?.getInstance?.(m)?._focustrap?.deactivate?.());
        } else if (drawerOpen) {
            drawerInst?._focustrap?.activate?.();
        } else if (openModals.length > 0) {
            globalThis.bootstrap?.Modal?.getInstance?.(openModals.at(-1))?._focustrap?.activate?.();
        }
    };

    ["shown.bs.modal", "hidden.bs.modal", "shown.bs.offcanvas", "hidden.bs.offcanvas"].forEach((evt) => {
        document.addEventListener?.(evt, syncSplitScreenState);
    });

    const getOpenFormSnapshot = () => {
        const modal = document.getElementById("engine-record-modal");
        if (!modal || !modal.classList.contains("show")) return null;
        const form = modal.querySelector("#record-modal-form") || modal.querySelector("form");
        const mod = form?.dataset?.module || modal.dataset?.aiModule || "";
        if (!form || !mod) return null;
        const values = globalThis.AmmonlyGridModals?.extractModalFormData
            ? globalThis.AmmonlyGridModals.extractModalFormData(form)
            : {};
        return {
            module: String(mod),
            mode: modal.dataset?.aiMode || "create",
            record_id: modal.dataset?.aiRecordId ? Number.parseInt(modal.dataset.aiRecordId, 10) : null,
            values,
        };
    };

    const applySingleRelationOption = (form, fieldKey, info) => {
        if (!info || !info.id) return;
        const input = form.querySelector(`[name="${fieldKey}"], [name="${fieldKey}[]"], #field-${fieldKey}`);
        if (!input) return;
        const strId = String(info.id);
        const text = String(info.label || `#${strId}`);
        if (input.tomselect) {
            try {
                input.tomselect.addOption({ value: strId, text });
                input.tomselect.setValue(strId, true);
            } catch (tsErr) {
                if (tsErr) input.value = strId;
            }
            return;
        }
        if (input.tagName === "SELECT") {
            let opt = input.querySelector(`option[value="${CSS.escape(strId)}"]`);
            if (!opt) {
                opt = el("option", "", text);
                opt.value = strId;
                input.appendChild(opt);
            }
            input.value = strId;
        }
    };

    const injectRelationOptionsAndHighlight = (modalEl, prefill, relationLabels, warnings, tr) => {
        const form = modalEl.querySelector("#record-modal-form") || modalEl.querySelector("form");
        if (!form) return;
        if (relationLabels && typeof relationLabels === "object") {
            Object.entries(relationLabels).forEach(([k, info]) => applySingleRelationOption(form, k, info));
        }
        if (prefill && typeof prefill === "object") {
            Object.keys(prefill).forEach((k) => {
                const selector = `[name="${k}"], [name="${k}[]"], #field-${k}, #quick-field-${k}`;
                form.querySelector(selector)?.classList.add("ai-prefilled-input");
            });
        }
        const body = modalEl.querySelector(".modal-body");
        if (!body) return;
        body.querySelector(".ai-prefilled-banner")?.remove();
        const banner = el("div", "ai-prefilled-banner alert alert-info py-2 px-3 small mb-3");
        const head = el("div", "fw-semibold d-flex align-items-center gap-1");
        const bannerTxt = tr("ai_form_banner", "Filled by AI Copilot — verify data and click Save to confirm.");
        head.append(el("i", "bi bi-stars text-primary"), el("span", "", bannerTxt));
        banner.appendChild(head);
        if (Array.isArray(warnings) && warnings.length > 0) {
            const warnList = el("ul", "mb-0 mt-1 ps-3 text-warning-emphasis");
            warnings.forEach((w) => warnList.appendChild(el("li", "", String(w))));
            banner.appendChild(warnList);
        }
        body.prepend(banner);
    };

    const tryRefineExistingOpenModal = (uiAction, helpers, tr) => {
        const existingModal = document.getElementById("engine-record-modal");
        const isOpenSameMod = Boolean(
            existingModal
            && existingModal.classList.contains("show")
            && existingModal.dataset?.aiModule === uiAction.module
        );
        if (!isOpenSameMod && uiAction.action_type !== "refine_open_form") return false;
        const form = existingModal?.querySelector("#record-modal-form") || existingModal?.querySelector("form");
        if (!form || !globalThis.AmmonlyGridModals?.applyPayloadToForm) return false;

        globalThis.AmmonlyGridModals.applyPayloadToForm(form, uiAction.prefill || {});
        injectRelationOptionsAndHighlight(
            existingModal, uiAction.prefill, uiAction.relation_labels, uiAction.warnings, tr
        );
        helpers.onOpenFormChanged?.(getOpenFormSnapshot());
        return true;
    };

    const openOrRefineRecordForm = async (uiAction, helpers) => {
        const tr = helpers.tr || ((_, fb) => fb);
        if (tryRefineExistingOpenModal(uiAction, helpers, tr)) return;

        const fallbackUrl = uiAction.full_page_url || `/${uiAction.module}/create`;
        if (!globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModalFormSync?.storeModalPrefill?.(uiAction.module, uiAction.prefill || {});
            globalThis.AmmonlyAiRenderer?.safeNavigateUrl(fallbackUrl, helpers.basePath);
            return;
        }

        await globalThis.AmmonlyGridModals.openCreateModal(
            uiAction.modal_url,
            uiAction.module,
            (savedJson) => {
                syncSplitScreenState();
                helpers.onOpenFormChanged?.(null);
                const newId = savedJson?.data?.id || savedJson?.id || uiAction.record_id || "";
                const baseRoute = String(uiAction.full_page_url || "").replace(/\/(create|\d+\/edit)$/, "");
                const label = uiAction.module_label || uiAction.module;
                const linkPart = newId && baseRoute ? ` [${label} #${newId}](${baseRoute}/${newId})` : "";
                helpers.onActionConfirmed?.(`${tr("record_saved_confirm", "Saved and confirmed:")}${linkPart}`);
            },
            uiAction.mode || "create",
            uiAction.prefill || {},
            "center"
        );

        const openedModal = document.getElementById("engine-record-modal");
        if (!openedModal || !openedModal.classList.contains("show")) {
            globalThis.AmmonlyGridModalFormSync?.storeModalPrefill?.(uiAction.module, uiAction.prefill || {});
            globalThis.AmmonlyAiRenderer?.safeNavigateUrl(fallbackUrl, helpers.basePath);
            return;
        }
        openedModal.dataset.aiModule = String(uiAction.module || "");
        openedModal.dataset.aiMode = String(uiAction.mode || "create");
        openedModal.dataset.aiRecordId = uiAction.record_id ? String(uiAction.record_id) : "";
        injectRelationOptionsAndHighlight(
            openedModal, uiAction.prefill, uiAction.relation_labels, uiAction.warnings, tr
        );
        syncSplitScreenState();
        helpers.onOpenFormChanged?.(getOpenFormSnapshot());
        openedModal.addEventListener("hidden.bs.modal", () => {
            syncSplitScreenState();
            helpers.onOpenFormChanged?.(null);
        }, { once: true });
    };

    const slugifyKey = (text) => {
        let s = String(text || "").toLowerCase().trim().replace(/[^a-z0-9]+/g, "_");
        while (s.startsWith("_")) s = s.slice(1);
        while (s.endsWith("_")) s = s.slice(0, -1);
        return s;
    };

    const buildPicklistExistingPills = (existing, tr) => {
        const existBox = el("div", "");
        const existLbl = tr("existing_values", "Current values in dictionary");
        existBox.appendChild(el("div", "form-label small text-body-secondary mb-1", existLbl));
        const pillsWrap = el("div", "d-flex flex-wrap gap-1 p-2 border rounded bg-body-tertiary");
        const pillCls = "badge bg-secondary-lt text-secondary-emphasis";
        existing.slice(0, 30).forEach((it) => pillsWrap.appendChild(el("span", pillCls, `${it.label} (${it.value})`)));
        existBox.appendChild(pillsWrap);
        return existBox;
    };

    const openPicklistValueModal = (uiAction, helpers) => {
        const tr = helpers.tr || ((_, fb) => fb);
        document.getElementById("ai-picklist-workspace-modal")?.remove();
        const modalEl = el("div", "modal fade");
        modalEl.id = "ai-picklist-workspace-modal";
        modalEl.tabIndex = -1;
        modalEl.setAttribute("aria-modal", "true");
        modalEl.setAttribute("role", "dialog");
        const dialog = el("div", "modal-dialog modal-dialog-centered");
        const content = el("div", "modal-content");
        const header = el("div", "modal-header py-2 px-3");
        const titleTxt = `${tr("dictionary_modal_title", "Dictionary:")} ${uiAction.picklist_label || ""}`;
        header.appendChild(el("h3", "modal-title h4 mb-0", titleTxt));
        const closeBtn = el("button", "btn-close");
        closeBtn.type = "button";
        closeBtn.setAttribute("data-bs-dismiss", "modal");
        closeBtn.setAttribute("aria-label", tr("reject_change", "Cancel"));
        header.appendChild(closeBtn);

        const body = el("div", "modal-body vstack gap-3");
        const infoBanner = el("div", "ai-prefilled-banner alert alert-info py-2 px-3 small mb-0");
        infoBanner.textContent = tr(
            "ai_picklist_banner",
            "Review the new dictionary option below and click Add to Dictionary to confirm."
        );
        body.appendChild(infoBanner);

        if (Array.isArray(uiAction.warnings) && uiAction.warnings.length > 0) {
            const warnAlert = el("div", "alert alert-warning py-2 px-3 small mb-0");
            uiAction.warnings.forEach((w) => warnAlert.appendChild(el("div", "", String(w))));
            body.appendChild(warnAlert);
        }
        const existing = Array.isArray(uiAction.existing_values) ? uiAction.existing_values : [];
        if (existing.length > 0) body.appendChild(buildPicklistExistingPills(existing, tr));

        const prop = uiAction.proposed_value || {};
        const lblWrap = el("div", "");
        const lblTitle = el("label", "form-label fw-semibold", tr("value_label_field", "Display Label"));
        lblTitle.setAttribute("for", "ai-pk-label-input");
        const lblInput = el("input", "form-control ai-prefilled-input");
        lblInput.id = "ai-pk-label-input";
        lblInput.type = "text";
        lblInput.value = String(prop.label || "");
        lblWrap.append(lblTitle, lblInput);

        const keyWrap = el("div", "");
        const keyTitle = el("label", "form-label fw-semibold", tr("value_key_field", "System Key (slug)"));
        keyTitle.setAttribute("for", "ai-pk-key-input");
        const keyInput = el("input", "form-control font-monospace ai-prefilled-input");
        keyInput.id = "ai-pk-key-input";
        keyInput.type = "text";
        keyInput.value = String(prop.value || slugifyKey(prop.label));
        lblInput.addEventListener("input", () => {
            if (!keyInput.dataset.manual) keyInput.value = slugifyKey(lblInput.value);
        });
        keyInput.addEventListener("input", () => { keyInput.dataset.manual = "1"; });
        keyWrap.append(keyTitle, keyInput);

        const colorWrap = el("div", "");
        const colorTitle = el("label", "form-label fw-semibold", tr("badge_color_field", "Badge Color"));
        colorTitle.setAttribute("for", "ai-pk-color-select");
        const colorSelect = el("select", "form-select form-select-sm");
        colorSelect.id = "ai-pk-color-select";
        PICKLIST_COLORS.forEach((c) => {
            const opt = el("option", "", c || "default");
            opt.value = c;
            if (c === (prop.color || "")) opt.selected = true;
            colorSelect.appendChild(opt);
        });
        colorWrap.append(colorTitle, colorSelect);

        const errBox = el("div", "alert alert-danger py-1 px-2 small mb-0");
        errBox.hidden = true;
        body.append(lblWrap, keyWrap, colorWrap, errBox);

        const footer = el("div", "modal-footer py-2 px-3");
        const cancelBtn = el("button", "btn btn-sm btn-outline-secondary", tr("reject_change", "Cancel"));
        cancelBtn.type = "button";
        cancelBtn.setAttribute("data-bs-dismiss", "modal");
        const saveBtn = el("button", "btn btn-sm btn-success", tr("add_to_dictionary", "Add to Dictionary"));
        saveBtn.type = "button";
        footer.append(cancelBtn, saveBtn);

        content.append(header, body, footer);
        dialog.appendChild(content);
        modalEl.appendChild(dialog);
        document.body.appendChild(modalEl);

        const bsModal = globalThis.bootstrap?.Modal ? globalThis.bootstrap.Modal.getOrCreateInstance(modalEl) : null;
        const closeCleanly = () => {
            if (bsModal) bsModal.hide();
            else modalEl.remove();
            syncSplitScreenState();
        };
        if (!bsModal) {
            modalEl.classList.add("show");
            modalEl.style.display = "block";
            cancelBtn.addEventListener("click", closeCleanly);
            closeBtn.addEventListener("click", closeCleanly);
        } else {
            modalEl.addEventListener("hidden.bs.modal", () => {
                modalEl.remove();
                syncSplitScreenState();
            }, { once: true });
            bsModal.show();
        }
        syncSplitScreenState();

        saveBtn.addEventListener("click", async () => {
            const finalLabel = lblInput.value.trim();
            const finalKey = keyInput.value.trim() || slugifyKey(finalLabel);
            if (!finalLabel) {
                errBox.textContent = tr("label_required", "Display label is required.");
                errBox.hidden = false;
                return;
            }
            saveBtn.disabled = true;
            errBox.hidden = true;
            const rawTarget = uiAction.save_endpoint || uiAction.api_endpoint;
            const endpoint = globalThis.AmmonlyAiRenderer?.prefixTierUrl(rawTarget, helpers.basePath) || rawTarget;
            try {
                const resp = await fetch(endpoint, {
                    method: "POST", credentials: "same-origin",
                    headers: {
                        "Content-Type": "application/json", "Accept": "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-CSRF-Token": helpers.getCsrfToken ? helpers.getCsrfToken() : "",
                    },
                    body: JSON.stringify({
                        label: finalLabel, value: finalKey, color: colorSelect.value || null,
                        is_default: prop.is_default ? 1 : 0, is_active: 1, is_editable: 1,
                    }),
                });
                const json = await resp.json().catch(() => ({ success: false }));
                if (!resp.ok || json.success === false) {
                    const failFb = tr("request_failed", "Failed to save dictionary value.");
                    errBox.textContent = String(json.error?.message || json.error || failFb);
                    errBox.hidden = false;
                    saveBtn.disabled = false;
                    return;
                }
                closeCleanly();
                const link = uiAction.manage_url ? ` [${uiAction.picklist_label}](${uiAction.manage_url})` : "";
                const okPrefix = tr("picklist_saved_confirm", "Added dictionary value:");
                helpers.onActionConfirmed?.(`${okPrefix} **${finalLabel}**${link}`);
            } catch (netErr) {
                errBox.textContent = tr("request_failed", netErr ? "Network error." : "Network error.");
                errBox.hidden = false;
                saveBtn.disabled = false;
            }
        });
    };

    const renderActionSummaryCard = (messagesBox, uiAction, helpers) => {
        if (!uiAction || !messagesBox) return;
        const tr = helpers.tr || ((_, fb) => fb);
        const cls = "p-2 border rounded bg-body d-flex align-items-center justify-content-between gap-2 small";
        const card = el("div", cls);
        const left = el("div", "d-flex align-items-center gap-2 min-w-0");
        const summaryTxt = String(uiAction.summary || tr("open_workspace_window", "Open window"));
        left.append(
            el("i", "bi bi-window-plus text-primary fs-4 flex-shrink-0"),
            el("span", "fw-medium text-truncate", summaryTxt)
        );
        const btnLbl = tr("open_window_btn", "Open Window");
        const reopenBtn = el("button", "btn btn-sm btn-outline-primary flex-shrink-0", btnLbl);
        reopenBtn.type = "button";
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
        } else {
            await openOrRefineRecordForm(uiAction, helpers);
        }
    };

    root.AmmonlyAiWorkspace = Object.freeze({
        executeUiAction,
        getOpenFormSnapshot,
        syncSplitScreenState,
    });
})(globalThis);
