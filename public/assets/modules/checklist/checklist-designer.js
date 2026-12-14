/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file checklist-designer.js
 * @description 3-Pane Admin Stage & Checklist Visual Designer (`?view_mode=tree`) for Module #108 (`checklist`).
 * @module Checklist/Designer
 */

(function () {
    const t = (key, fallback) => String((globalThis.AmmonlyUtils?.t || globalThis.t)?.(key) ?? (fallback ?? key));

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    async function apiFetch(url, method, body, tier = "") {
        const resolvedUrl = globalThis.AmmonlyUtils?.prefixPath?.(url) || url;
        const headers = {
            "Accept": "application/json", "Content-Type": "application/json", "X-CSRF-Token": getCsrfToken(),
        };
        const appTier = globalThis.document?.body?.dataset?.appTier || "";
        if (appTier) headers["X-App-Tier"] = appTier;
        const res = await globalThis.AmmonlyApiClient.raw(resolvedUrl, {
            method, headers, ...(tier ? { tier } : {}), body: body !== undefined ? JSON.stringify(body) : undefined,
        });
        const json = await res.json().catch(() => ({}));
        return { ok: res.ok, status: res.status, json };
    }

    function showFeedback(el, type, text) {
        if (!el) return;
        if (!text) {
            el.classList.add("d-none");
            el.textContent = "";
            return;
        }
        el.className = `px-3 py-2 small alert alert-${type} mb-0 rounded-0`;
        el.textContent = text;
    }

    function syncActiveStageFromPayload(state, data) {
        if (data.focused_record_id) {
            state.selectedItemId = Number(data.focused_record_id);
            const focused = state.items.find((it) => Number(it.id) === state.selectedItemId);
            if (focused?.stage_value) state.activeStage = String(focused.stage_value);
            return;
        }
        const hasValidActive = state.activeStage === "__all__"
            || state.stages.some((s) => String(s.value) === state.activeStage);
        if (!hasValidActive) state.activeStage = state.stages[0]?.value || "__all__";
    }

    function mountDesigner(board) {
        if (!board || board.dataset.designerMounted === "1") return;
        board.dataset.designerMounted = "1";

        const R = globalThis.AmmonlyChecklistDesignerRenderers;
        const modSelect = board.querySelector("#chk-designer-module-select");
        const fldSelect = board.querySelector("#chk-designer-field-select");
        const stageRail = board.querySelector("#chk-designer-stage-rail");
        const itemsList = board.querySelector("#chk-designer-items-list");
        const searchInput = board.querySelector("#chk-designer-search");
        const feedbackEl = board.querySelector("#chk-designer-feedback");
        const inspEmpty = board.querySelector("#chk-designer-inspector-empty");
        const inspForm = board.querySelector("#chk-designer-inspector-form");
        const deleteBtn = board.querySelector("#chk-insp-delete-btn");
        let deleteConfirmTimer = null;

        const state = {
            tier: board.dataset.tier || "", selectedModule: "", selectedStageField: "",
            activeStage: "__all__", searchQuery: "", selectedItemId: null, isDirty: false,
            modules: [], picklistFields: [], stages: [], conditionFields: [], items: [],
            permissions: { can_create: true, can_update: true, can_delete: true },
        };

        function setDirty(dirty) {
            state.isDirty = Boolean(dirty);
            board.querySelector("#chk-insp-dirty-badge")?.classList.toggle("d-none", !state.isDirty);
        }

        function resetDeleteConfirm() {
            if (deleteConfirmTimer) clearTimeout(deleteConfirmTimer);
            deleteConfirmTimer = null;
            if (deleteBtn) deleteBtn.dataset.confirming = "0";
            board.querySelector("#chk-insp-delete-confirm-lbl")?.classList.add("d-none");
        }

        function hydrateInspector(item) {
            resetDeleteConfirm();
            setDirty(false);
            if (!inspForm || !inspEmpty) return;
            inspForm.classList.toggle("d-none", !item);
            inspEmpty.classList.toggle("d-none", Boolean(item));
            if (item) R.hydrateInspectorFields(board, state, item);
        }

        function renderWorkspace() {
            R.populateToolbarSelects(null, modSelect, fldSelect, state);
            const totalBadge = board.querySelector("#chk-designer-total-badge");
            const stgBadge = board.querySelector("#chk-designer-stage-count");
            if (totalBadge) totalBadge.textContent = `${state.items.length}`;
            if (stgBadge) stgBadge.textContent = `${state.stages.length}`;
            if (stageRail) stageRail.innerHTML = R.renderStageRailHtml(state.stages, state.items, state.activeStage);
            if (itemsList) {
                itemsList.innerHTML = R.renderDesignerItemsHtml(
                    state.items, state.stages, state.activeStage, state.selectedItemId,
                    Boolean(state.permissions.can_update), state.searchQuery
                );
            }
            hydrateInspector(state.items.find((it) => Number(it.id) === Number(state.selectedItemId)) || null);
        }

        function applyPayload(data) {
            if (!data) return;
            state.tier = data.tier || state.tier;
            state.modules = data.modules || [];
            state.selectedModule = data.selected_module || "";
            state.picklistFields = data.picklist_fields || [];
            state.selectedStageField = data.selected_stage_field || "";
            state.stages = data.stages || [];
            state.conditionFields = data.condition_fields || [];
            state.items = data.items || [];
            state.permissions = data.permissions || state.permissions;
            syncActiveStageFromPayload(state, data);
            renderWorkspace();
        }

        async function loadDesigner(opts = {}) {
            const params = new URLSearchParams();
            if (opts.targetModule) params.set("target_module", opts.targetModule);
            if (opts.stageField) params.set("stage_field", opts.stageField);
            if (opts.recordId) params.set("record_id", String(opts.recordId));

            const qs = params.toString();
            const url = qs ? `/api/v1/engine/checklist/designer?${qs}` : "/api/v1/engine/checklist/designer";
            const res = await apiFetch(url, "GET", undefined, state.tier);
            if (res.ok && res.json?.data) {
                showFeedback(feedbackEl, "info", "");
                applyPayload(res.json.data);
            } else {
                showFeedback(feedbackEl, "danger", res.json?.message || t("Failed to load designer.", "Error"));
            }
        }

        async function duplicateItem(itemId) {
            const src = state.items.find((it) => Number(it.id) === Number(itemId));
            if (!src || !state.selectedModule) return;
            const res = await apiFetch("/api/v1/engine/checklist/quick-create", "POST", {
                target_module: state.selectedModule,
                stage_field: state.selectedStageField || src.stage_field || "status",
                stage_value: src.stage_value,
                name: `${src.name} (${t("Copy", "Copy")})`,
                enforcement_mode: src.enforcement_mode || "optional",
                weight: Number(src.weight || 10),
                parent_id: src.parent_id ? Number(src.parent_id) : null,
                hint_text: src.hint_text || null,
                stage_hint_text: src.stage_hint_text || null,
                tier: state.tier || undefined,
            });
            if (res.ok && res.json?.data?.designer) applyPayload(res.json.data.designer);
        }

        async function reorderDesignerItem(moveBtn) {
            const itemId = Number(moveBtn.dataset.itemId || 0);
            const dir = moveBtn.dataset.designerMove;
            const visible = R.filterDesignerItems(state.items, state.activeStage, state.searchQuery);
            const idx = visible.findIndex((it) => Number(it.id) === itemId);
            const swapIdx = dir === "up" ? idx - 1 : idx + 1;
            if (idx < 0 || swapIdx < 0 || swapIdx >= visible.length) return;

            const swapped = [...visible];
            [swapped[idx], swapped[swapIdx]] = [swapped[swapIdx], swapped[idx]];
            const items = swapped.map((it, i) => ({
                id: Number(it.id), sort_order: (i + 1) * 10, stage_value: it.stage_value,
                parent_id: it.parent_id ? Number(it.parent_id) : null,
            }));
            const res = await apiFetch("/api/v1/engine/checklist/reorder", "POST", {
                target_module: state.selectedModule, items, tier: state.tier || undefined,
            });
            if (res.ok && res.json?.data) applyPayload(res.json.data);
        }

        modSelect?.addEventListener("change", () => {
            state.selectedItemId = null;
            state.activeStage = "__all__";
            loadDesigner({ targetModule: modSelect.value });
        });
        fldSelect?.addEventListener("change", () => {
            loadDesigner({ targetModule: state.selectedModule, stageField: fldSelect.value });
        });
        searchInput?.addEventListener("input", () => {
            state.searchQuery = searchInput.value || "";
            renderWorkspace();
        });
        board.querySelector("#chk-designer-refresh-btn")?.addEventListener("click", () => {
            loadDesigner({ targetModule: state.selectedModule, stageField: state.selectedStageField });
        });
        stageRail?.addEventListener("click", (ev) => {
            const btn = ev.target.closest("[data-designer-stage]");
            if (btn) {
                state.activeStage = btn.dataset.designerStage || "__all__";
                renderWorkspace();
            }
        });

        board.querySelector("#chk-designer-quick-form")?.addEventListener("submit", async (ev) => {
            ev.preventDefault();
            const quickName = board.querySelector("#chk-designer-quick-name");
            const nameVal = (quickName?.value || "").trim();
            const targetStage = state.activeStage !== "__all__"
                ? state.activeStage
                : (state.stages[0]?.value || "open");
            if (!nameVal || !state.selectedModule) return;

            const res = await apiFetch("/api/v1/engine/checklist/quick-create", "POST", {
                target_module: state.selectedModule,
                stage_field: state.selectedStageField || "status",
                stage_value: targetStage,
                name: nameVal,
                enforcement_mode: board.querySelector("#chk-designer-quick-mode")?.value || "optional",
                tier: state.tier || undefined,
            });
            if (res.ok && res.json?.data?.designer) {
                quickName.value = "";
                showFeedback(feedbackEl, "info", "");
                applyPayload(res.json.data.designer);
            } else {
                showFeedback(feedbackEl, "danger", res.json?.message || t("Could not add item.", "Error"));
            }
        });

        itemsList?.addEventListener("click", async (ev) => {
            const dupBtn = ev.target.closest("[data-designer-duplicate]");
            if (dupBtn) {
                ev.stopPropagation();
                await duplicateItem(Number(dupBtn.dataset.designerDuplicate || 0));
                return;
            }
            const moveBtn = ev.target.closest("[data-designer-move]");
            if (moveBtn) {
                ev.stopPropagation();
                await reorderDesignerItem(moveBtn);
                return;
            }
            const card = ev.target.closest("[data-designer-item]");
            if (card) {
                state.selectedItemId = Number(card.dataset.designerItem || 0);
                renderWorkspace();
            }
        });

        board.querySelector("#chk-add-vis-cond-btn")?.addEventListener("click", () => {
            setDirty(true);
            globalThis.AmmonlyFilterBuilderConditions?.addConditionRow(
                board.querySelector("#chk-insp-vis-rows"),
                state.conditionFields,
                board.querySelector("#chk-insp-vis-json")
            );
        });
        board.querySelector("#chk-add-comp-cond-btn")?.addEventListener("click", () => {
            setDirty(true);
            globalThis.AmmonlyFilterBuilderConditions?.addConditionRow(
                board.querySelector("#chk-insp-comp-rows"),
                state.conditionFields,
                board.querySelector("#chk-insp-comp-json")
            );
        });

        inspForm?.addEventListener("input", () => setDirty(true));
        inspForm?.addEventListener("change", () => setDirty(true));
        inspForm?.addEventListener("keydown", (ev) => {
            if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === "s") {
                ev.preventDefault();
                if (inspForm.trigger) inspForm.trigger("submit", ev);
                else inspForm.requestSubmit?.();
            } else if (ev.key === "Escape") {
                resetDeleteConfirm();
            }
        });

        inspForm?.addEventListener("submit", async (ev) => {
            ev.preventDefault();
            const id = Number(board.querySelector("#chk-insp-id")?.value || 0);
            const cur = state.items.find((it) => Number(it.id) === id);
            if (!id || !cur) return;

            const FB = globalThis.AmmonlyFilterBuilderConditions;
            const visJson = board.querySelector("#chk-insp-vis-json");
            const compJson = board.querySelector("#chk-insp-comp-json");
            FB?.syncConditionsInput(board.querySelector("#chk-insp-vis-rows"), visJson);
            FB?.syncConditionsInput(board.querySelector("#chk-insp-comp-rows"), compJson);

            const body = R.buildInspectorUpdatePayload(board, state, cur, visJson, compJson);
            const res = await apiFetch(`/api/v1/engine/checklist/${id}`, "PUT", body);
            if (res.ok) {
                setDirty(false);
                showFeedback(feedbackEl, "success", t("Checklist item saved.", "Checklist item saved."));
                await loadDesigner({
                    targetModule: state.selectedModule, stageField: state.selectedStageField, recordId: id,
                });
            } else {
                showFeedback(feedbackEl, "danger", res.json?.message || t("Validation failed.", "Validation failed."));
            }
        });

        board.querySelector("#chk-insp-duplicate-btn")?.addEventListener("click", async () => {
            await duplicateItem(Number(board.querySelector("#chk-insp-id")?.value || 0));
        });

        deleteBtn?.addEventListener("click", async () => {
            const id = Number(board.querySelector("#chk-insp-id")?.value || 0);
            if (!id) return;
            if (deleteBtn.dataset?.confirming !== "1") {
                deleteBtn.dataset.confirming = "1";
                board.querySelector("#chk-insp-delete-confirm-lbl")?.classList.remove("d-none");
                deleteConfirmTimer = setTimeout(resetDeleteConfirm, 4000);
                return;
            }
            resetDeleteConfirm();
            const res = await apiFetch(`/api/v1/engine/checklist/${id}`, "DELETE");
            if (res.ok) {
                state.selectedItemId = null;
                await loadDesigner({ targetModule: state.selectedModule, stageField: state.selectedStageField });
            }
        });

        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        state.tier = urlParams.get("tier") || urlParams.get("level") || state.tier;
        loadDesigner({
            targetModule: urlParams.get("target_module") || undefined,
            recordId: urlParams.get("record_id") || urlParams.get("workflow_id") || undefined,
        });
    }

    function initDesigner() {
        const board = globalThis.document?.getElementById("view-tree-container-checklist");
        if (board) mountDesigner(board);
    }

    if (globalThis.document) {
        if (globalThis.document.readyState === "loading") {
            globalThis.document.addEventListener("DOMContentLoaded", initDesigner);
        } else {
            initDesigner();
        }
    }

    globalThis.AmmonlyChecklistDesigner = { mountDesigner };
})();
