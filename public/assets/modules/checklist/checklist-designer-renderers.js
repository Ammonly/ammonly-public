/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file checklist-designer-renderers.js
 * @description Pure HTML renderers for the 3-Pane Admin Checklist Designer (`?view_mode=tree`).
 * @module Checklist/DesignerRenderers
 */

(function () {
    const t = (key, fallback) => String((globalThis.AmmonlyUtils?.t || globalThis.t)?.(key) ?? (fallback ?? key));
    const ALLOWED_COLORS = new Set([
        "primary", "secondary", "success", "danger", "warning", "info",
        "blue", "azure", "indigo", "purple", "pink", "red", "orange", "yellow", "lime", "green", "teal", "cyan",
    ]);

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function sanitizeColorToken(rawColor) {
        const clean = String(rawColor || "").trim().toLowerCase();
        return ALLOWED_COLORS.has(clean) ? clean : "secondary";
    }

    function parseConditionRules(rawConditions) {
        if (!rawConditions) return [];
        let parsed = rawConditions;
        if (typeof parsed === "string") {
            try {
                parsed = JSON.parse(parsed);
            } catch {
                return [];
            }
        }
        if (Array.isArray(parsed)) return parsed;
        return parsed && typeof parsed === "object" && Array.isArray(parsed.rules) ? parsed.rules : [];
    }

    function renderStageRailHtml(stages, items, activeStage) {
        const counts = new Map();
        (items || []).forEach((it) => {
            const key = String(it.stage_value || "");
            counts.set(key, (counts.get(key) || 0) + 1);
        });

        const allActive = activeStage === "__all__" ? "active" : "";
        let html = `<button type="button" class="list-group-item list-group-item-action d-flex ` +
            `align-items-center justify-content-between py-2 px-3 chk-designer-stage-btn ${allActive}" ` +
            `data-designer-stage="__all__">` +
            `<span class="d-flex align-items-center gap-2 text-truncate">` +
            `<i class="bi bi-collection text-primary" aria-hidden="true"></i>` +
            `<span class="text-truncate">${escapeHtml(t("All Stages", "All Stages"))}</span></span>` +
            `<span class="badge bg-secondary-subtle text-body chk-tabular-nums">` +
            `${Number((items || []).length)}</span></button>`;

        (stages || []).forEach((st) => {
            const val = String(st.value || "");
            const isAct = activeStage === val ? "active" : "";
            const cnt = counts.get(val) || 0;
            const color = sanitizeColorToken(st.color);
            html += `<button type="button" class="list-group-item list-group-item-action d-flex ` +
                `align-items-center justify-content-between py-2 px-3 chk-designer-stage-btn ${isAct}" ` +
                `data-designer-stage="${escapeHtml(val)}">` +
                `<span class="d-flex align-items-center gap-2 min-w-0 text-truncate">` +
                `<span class="badge bg-${color} p-1 rounded-circle flex-shrink-0"></span>` +
                `<span class="text-truncate">${escapeHtml(st.label)}</span></span>` +
                `<span class="badge bg-secondary-subtle text-secondary chk-tabular-nums">${cnt}</span></button>`;
        });

        return html;
    }

    function renderEnforcementPill(mode) {
        if (mode === "hard_block") {
            return `<span class="badge bg-danger-subtle text-danger">${escapeHtml(t("Required", "Required"))}</span>`;
        }
        if (mode === "soft_warning") {
            return `<span class="badge bg-warning-subtle text-warning">${escapeHtml(t("Warning", "Warning"))}</span>`;
        }
        return `<span class="badge bg-secondary-subtle text-secondary">${escapeHtml(t("Optional", "Optional"))}</span>`;
    }

    function filterDesignerItems(items, activeStage, searchQuery) {
        const q = String(searchQuery || "").trim().toLowerCase();
        return (items || []).filter((it) => {
            const stageMatch = activeStage === "__all__" || String(it.stage_value || "") === activeStage;
            if (!stageMatch || q === "") return stageMatch;
            const hay = [it.name, it.task_code, it.hint_text, it.stage_value].join(" ").toLowerCase();
            return hay.includes(q);
        });
    }

    function renderDesignerItemActions(id, idx, totalVisible, canUpdate) {
        if (!canUpdate) return "";
        const dupLabel = escapeHtml(t("Duplicate", "Duplicate"));
        const upLabel = escapeHtml(t("Move up", "Move up"));
        const downLabel = escapeHtml(t("Move down", "Move down"));
        return `<div class="btn-group btn-group-sm ms-2 flex-shrink-0">` +
            `<button type="button" class="btn btn-icon btn-ghost-secondary py-0 px-1" ` +
            `data-designer-duplicate="${id}" title="${dupLabel}" aria-label="${dupLabel}">` +
            `<i class="bi bi-copy" aria-hidden="true"></i></button>` +
            `<button type="button" class="btn btn-icon btn-ghost-secondary py-0 px-1" ` +
            `data-designer-move="up" data-item-id="${id}" ${idx === 0 ? "disabled" : ""} ` +
            `title="${upLabel}" aria-label="${upLabel}">` +
            `<i class="bi bi-chevron-up" aria-hidden="true"></i></button>` +
            `<button type="button" class="btn btn-icon btn-ghost-secondary py-0 px-1" ` +
            `data-designer-move="down" data-item-id="${id}" ${idx === totalVisible - 1 ? "disabled" : ""} ` +
            `title="${downLabel}" aria-label="${downLabel}">` +
            `<i class="bi bi-chevron-down" aria-hidden="true"></i></button></div>`;
    }

    function renderDesignerItemsHtml(items, stages, activeStage, selectedId, canUpdate, searchQuery) {
        const stageMap = new Map((stages || []).map((s) => [String(s.value), s]));
        const visible = filterDesignerItems(items, activeStage, searchQuery);

        if (visible.length === 0) {
            const emptyTitle = escapeHtml(t("No checklist items in this stage", "No items in this stage"));
            const emptySub = escapeHtml(
                t("Type a task name above and press Enter to add one.", "Type above and press Enter.")
            );
            return `<div class="text-center text-secondary py-5">` +
                `<i class="bi bi-list-check fs-1 d-block mb-2 opacity-50" aria-hidden="true"></i>` +
                `<div class="fw-medium text-body">${emptyTitle}</div>` +
                `<div class="small">${emptySub}</div></div>`;
        }

        return visible.map((it, idx) => {
            const id = Number(it.id);
            const isSel = id === Number(selectedId) ? "is-selected" : "";
            const isSub = it.parent_id ? "is-subtask" : "";
            const inactiveBadge = !it.is_active
                ? `<span class="badge bg-secondary text-white ms-1">${escapeHtml(t("Inactive", "Inactive"))}</span>`
                : "";
            const stMeta = stageMap.get(String(it.stage_value || ""));
            const stColor = stMeta ? sanitizeColorToken(stMeta.color) : "secondary";
            const stBadge = activeStage === "__all__" && stMeta
                ? `<span class="badge bg-${stColor}-subtle text-${stColor}">${escapeHtml(stMeta.label)}</span>`
                : "";
            const ruleCnt = parseConditionRules(it.visibility_conditions).length
                + parseConditionRules(it.completion_conditions).length;
            const rulesBadge = ruleCnt > 0
                ? `<span class="badge bg-azure-subtle text-azure">` +
                  `<i class="bi bi-funnel me-1" aria-hidden="true"></i>${ruleCnt}</span>`
                : "";
            const depBadge = it.depends_on_id
                ? `<span class="badge bg-purple-subtle text-purple"><i class="bi bi-link-45deg me-1" ` +
                  `aria-hidden="true"></i>#${Number(it.depends_on_id)}</span>`
                : "";
            const hintIcon = it.hint_text
                ? `<i class="bi bi-lightbulb-fill text-warning" title="${escapeHtml(it.hint_text)}" ` +
                  `aria-hidden="true"></i>`
                : "";

            return `<div class="chk-designer-item-card ${isSel} ${isSub}" data-designer-item="${id}">` +
                `<div class="d-flex align-items-center justify-content-between gap-2">` +
                `<div class="min-w-0">` +
                `<div class="fw-semibold text-body d-flex align-items-center gap-1 flex-wrap">` +
                `<span>${escapeHtml(it.name)}</span>${hintIcon}${inactiveBadge}</div>` +
                `<div class="d-flex align-items-center gap-1 flex-wrap mt-1">` +
                `${stBadge}${renderEnforcementPill(it.enforcement_mode)}` +
                `<span class="badge bg-secondary-subtle text-secondary chk-tabular-nums">` +
                `${Number(it.weight || 10)} pts</span>${depBadge}${rulesBadge}</div>` +
                `</div>${renderDesignerItemActions(id, idx, visible.length, canUpdate)}</div></div>`;
        }).join("");
    }

    function populateRelationSelect(selectEl, items, currentItemId, selectedValue, noneLabel) {
        if (!selectEl) return;
        const opts = [globalThis.AmmonlyDom.el("option", { value: "", textContent: noneLabel })];
        (items || []).forEach((it) => {
            if (Number(it.id) === Number(currentItemId)) return;
            opts.push(globalThis.AmmonlyDom.el("option", {
                value: String(Number(it.id)),
                selected: Number(it.id) === Number(selectedValue),
                textContent: `#${Number(it.id)} · ${it.name || ""}`,
            }));
        });
        globalThis.AmmonlyDom.setChildren(selectEl, opts);
    }

    function hydrateInspectorFields(board, state, item) {
        board.querySelector("#chk-insp-id").value = String(item.id);
        board.querySelector("#chk-insp-code").textContent = item.task_code || `#${item.id}`;
        board.querySelector("#chk-insp-name").value = item.name || "";
        board.querySelector("#chk-insp-mode").value = item.enforcement_mode || "optional";
        board.querySelector("#chk-insp-weight").value = String(item.weight ?? 10);
        board.querySelector("#chk-insp-active").checked = Boolean(item.is_active);
        board.querySelector("#chk-insp-hint").value = item.hint_text || "";
        board.querySelector("#chk-insp-stage-hint").value = item.stage_hint_text || "";

        const recLink = board.querySelector("#chk-insp-record-link");
        if (recLink) {
            const route = board.dataset.moduleRoute || "/automation/checklist";
            recLink.setAttribute("href", `${route}/${Number(item.id)}`);
        }

        const stageSel = board.querySelector("#chk-insp-stage");
        if (stageSel) {
            globalThis.AmmonlyDom.setChildren(stageSel, state.stages.map((s) => globalThis.AmmonlyDom.el("option", {
                value: String(s.value ?? ""),
                selected: String(s.value) === String(item.stage_value),
                textContent: String(s.label ?? ""),
            })));
        }

        populateRelationSelect(
            board.querySelector("#chk-insp-parent"), state.items, item.id, item.parent_id,
            t("— Top-level item —", "— Top-level item —")
        );
        populateRelationSelect(
            board.querySelector("#chk-insp-depends"), state.items, item.id, item.depends_on_id,
            t("— No prerequisite —", "— No prerequisite —")
        );
        hydrateInspectorConditions(board, state, item);
    }

    function hydrateInspectorConditions(board, state, item) {
        const FB = globalThis.AmmonlyFilterBuilderConditions;
        if (!FB) return;
        const visJson = board.querySelector("#chk-insp-vis-json");
        const compJson = board.querySelector("#chk-insp-comp-json");
        const visRules = parseConditionRules(item.visibility_conditions);
        const compRules = parseConditionRules(item.completion_conditions);
        visJson.value = JSON.stringify(visRules);
        compJson.value = JSON.stringify(compRules);
        FB.populateLoadedConditions(
            board.querySelector("#chk-insp-vis-rows"), visRules, state.conditionFields, visJson
        );
        FB.populateLoadedConditions(
            board.querySelector("#chk-insp-comp-rows"), compRules, state.conditionFields, compJson
        );
    }

    function populateToolbarSelects(tierSelect, modSelect, fldSelect, state) {
        if (tierSelect && state.tier) tierSelect.value = state.tier;
        if (modSelect) {
            globalThis.AmmonlyDom.setChildren(modSelect, state.modules.map((m) => {
                const cnt = m.checklist_count > 0 ? ` (${m.checklist_count})` : "";
                return globalThis.AmmonlyDom.el("option", {
                    value: String(m.name ?? ""),
                    selected: m.name === state.selectedModule,
                    textContent: `${m.label ?? ""}${cnt}`,
                });
            }));
        }
        if (fldSelect) {
            globalThis.AmmonlyDom.setChildren(fldSelect, state.picklistFields.map((f) => globalThis.AmmonlyDom.el(
                "option",
                {
                    value: String(f.field_key ?? ""),
                    selected: f.field_key === state.selectedStageField,
                    textContent: `${f.label ?? ""} (${f.field_key ?? ""})`,
                }
            )));
        }
    }

    function buildInspectorUpdatePayload(board, state, cur, visJson, compJson) {
        const val = (sel) => board.querySelector(sel)?.value || "";
        const numOrNull = (sel) => {
            const raw = val(sel);
            return raw !== "" ? Number(raw) : null;
        };
        return {
            _level: state.tier || undefined,
            task_code: cur.task_code,
            name: val("#chk-insp-name") || cur.name,
            target_module: state.selectedModule,
            stage_field: state.selectedStageField || cur.stage_field,
            stage_value: val("#chk-insp-stage") || cur.stage_value,
            enforcement_mode: val("#chk-insp-mode") || "optional",
            weight: Number(val("#chk-insp-weight") || 10),
            sort_order: cur.sort_order,
            is_active: board.querySelector("#chk-insp-active")?.checked ? 1 : 0,
            parent_id: numOrNull("#chk-insp-parent"),
            depends_on_id: numOrNull("#chk-insp-depends"),
            hint_text: val("#chk-insp-hint") || null,
            stage_hint_text: val("#chk-insp-stage-hint") || null,
            visibility_conditions: visJson?.value || "[]",
            completion_conditions: compJson?.value || "[]",
        };
    }

    globalThis.AmmonlyChecklistDesignerRenderers = {
        escapeHtml,
        sanitizeColorToken,
        parseConditionRules,
        filterDesignerItems,
        renderStageRailHtml,
        renderDesignerItemsHtml,
        populateRelationSelect,
        hydrateInspectorFields,
        populateToolbarSelects,
        buildInspectorUpdatePayload,
    };
})();
