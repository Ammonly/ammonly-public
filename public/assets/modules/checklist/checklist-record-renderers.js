/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file checklist-record-renderers.js
 * @description Escaped HTML renderers for the Checklist Record Widget (`widget-checklist`)
 *              and Related Checklist Execution History Tab (`related_checklist`).
 * @module Checklist/RecordRenderers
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

    function clampWidthStep(percent) {
        const num = Number.isFinite(Number(percent)) ? Math.max(0, Math.min(100, Number(percent))) : 0;
        return Math.round(num / 5) * 5;
    }

    function matchesFilter(item, filterMode) {
        if (filterMode === "pending") {
            return !item.is_completed;
        }
        return filterMode === "required" ? Boolean(item.is_required) : true;
    }

    function renderStageStepper(stages, currentStageValue) {
        const list = Array.isArray(stages) ? stages : [];
        if (list.length === 0) {
            return "";
        }
        return list.map((st) => {
            const val = String(st.value || "");
            const isCurrent = val === String(currentStageValue || "") || Boolean(st.is_current);
            const done = Number(st.completed_count || 0);
            const total = Number(st.total_count || 0);
            const isComplete = Boolean(st.is_complete) || (total > 0 && done >= total);
            let stateCls = "";
            if (isCurrent) stateCls = "is-current";
            else if (isComplete) stateCls = "is-complete";
            const icon = isComplete && !isCurrent
                ? '<i class="bi bi-check2" aria-hidden="true"></i>'
                : `<span class="badge bg-${sanitizeColorToken(st.color)} p-0.5 rounded-circle"></span>`;
            const tip = `${st.label || val} (${done}/${total})`;
            return `<button type="button" role="listitem" class="chk-stepper-step ${stateCls}" ` +
                `data-chk-action="jump-stage" data-stage-value="${escapeHtml(val)}" ` +
                `title="${escapeHtml(tip)}" aria-label="${escapeHtml(tip)}">` +
                `${icon}<span>${escapeHtml(st.label || val)}</span></button>`;
        }).join("");
    }

    function renderEnforcementBadge(item) {
        if (item.is_required) {
            return `<span class="badge bg-danger-subtle text-danger-emphasis border border-danger-subtle ms-1">` +
                `${escapeHtml(t("Required", "Required"))}</span>`;
        }
        return item.is_warning
            ? `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1">` +
              `${escapeHtml(t("Warning", "Warning"))}</span>`
            : "";
    }

    function formatAttributionActor(name, timestamp) {
        const who = name ? escapeHtml(name) : "";
        const when = timestamp ? escapeHtml(timestamp) : "";
        const sep = who && when ? " · " : "";
        return `${who}${sep}${when}`;
    }

    function renderItemAttribution(item) {
        if (item.is_completed && (item.completed_by_name || item.completed_at)) {
            const summary = formatAttributionActor(item.completed_by_name, item.completed_at);
            return `<div class="text-secondary small mt-1"><i class="bi bi-check2-circle text-success me-1" ` +
                `aria-hidden="true"></i>${summary}</div>`;
        }
        if (item.was_revoked && (item.revoked_by_name || item.revoked_at)) {
            const summary = formatAttributionActor(item.revoked_by_name, item.revoked_at);
            return `<div class="text-secondary small mt-1"><i class="bi bi-arrow-counterclockwise text-warning me-1" ` +
                `aria-hidden="true"></i>${escapeHtml(t("Undone", "Undone"))}: ${summary}</div>`;
        }
        return "";
    }

    function renderItemBlockers(item) {
        if (item.is_completed) {
            return "";
        }
        let html = "";
        if (item.locked_by_task_id) {
            const prereqTxt = item.locked_by_task_name || `#${item.locked_by_task_id}`;
            const lockLabel = `${t("Requires", "Requires")}: ${prereqTxt}`;
            html += `<button type="button" class="chk-lock-chip" ` +
                `data-chk-action="focus-prereq" data-prereq-id="${escapeHtml(item.locked_by_task_id)}">` +
                `<i class="bi bi-lock-fill text-warning" aria-hidden="true"></i>` +
                `<span>${escapeHtml(lockLabel)}</span></button>`;
        }
        if (Number(item.locked_by_subtasks_count || 0) > 0) {
            const subLbl = t("Complete required sub-tasks first", "Complete required sub-tasks first");
            html += `<div class="text-warning small mt-1"><i class="bi bi-diagram-2 me-1" ` +
                `aria-hidden="true"></i>${escapeHtml(subLbl)}</div>`;
        }
        if (Array.isArray(item.missing_conditions) && item.missing_conditions.length > 0) {
            const list = item.missing_conditions.map((msg) => `<div>• ${escapeHtml(msg)}</div>`).join("");
            html += `<div class="text-danger small mt-1">${list}</div>`;
        }
        return html;
    }

    function renderItemActionButtons(item, id, hasNote, canUpdate) {
        const hintBtn = item.hint_text
            ? `<button type="button" class="chk-hint-btn" data-chk-action="toggle-hint" ` +
              `data-hint-key="item-${id}" title="${escapeHtml(t("Show hint", "Show hint"))}" ` +
              `aria-label="${escapeHtml(t("Show hint", "Show hint"))}">` +
              `<i class="bi bi-lightbulb" aria-hidden="true"></i></button>`
            : "";
        if (!canUpdate && !hasNote) {
            return hintBtn;
        }
        const noteIcon = hasNote ? "bi-chat-left-text-fill" : "bi-chat-left-text";
        const noteCls = hasNote ? "has-note" : "";
        const noteBtn = `<button type="button" class="chk-note-btn ${noteCls}" data-chk-action="toggle-note" ` +
            `data-item-id="${id}" title="${escapeHtml(t("Execution Note", "Execution Note"))}" ` +
            `aria-label="${escapeHtml(t("Execution Note", "Execution Note"))}">` +
            `<i class="bi ${noteIcon}" aria-hidden="true"></i></button>`;
        return `${hintBtn}${noteBtn}`;
    }

    function renderItemNoteWidgets(item, id, hasNote, isNoteOpen, canUpdate) {
        const notePreview = hasNote && !isNoteOpen
            ? `<div class="small text-secondary fst-italic mt-1">` +
              `<i class="bi bi-quote me-1" aria-hidden="true"></i>${escapeHtml(item.completion_note)}</div>`
            : "";
        if (!canUpdate) {
            return notePreview;
        }
        const notePlaceholder = escapeHtml(t("Add execution note...", "Add execution note..."));
        const hiddenCls = isNoteOpen ? "" : "d-none";
        const noteEditor = `<div class="chk-note-editor ${hiddenCls}" data-note-box="${id}">` +
            `<textarea class="form-control form-control-sm mb-1" rows="2" maxlength="500" ` +
            `data-note-input="${id}" placeholder="${notePlaceholder}">` +
            `${escapeHtml(item.completion_note || "")}</textarea>` +
            `<div class="d-flex justify-content-between align-items-center gap-1">` +
            `<span class="text-secondary chk-eyebrow opacity-75">Ctrl+Enter</span>` +
            `<div class="d-flex gap-1">` +
            `<button type="button" class="btn btn-sm btn-ghost-secondary py-0 px-2" ` +
            `data-chk-action="toggle-note" data-item-id="${id}">${escapeHtml(t("Cancel", "Cancel"))}</button>` +
            `<button type="button" class="btn btn-sm btn-primary py-0 px-2" ` +
            `data-chk-action="save-note" data-item-id="${id}">${escapeHtml(t("Save", "Save"))}</button>` +
            `</div></div></div>`;
        return `${notePreview}${noteEditor}`;
    }

    function renderItemRow(item, uiState, canUpdate) {
        const id = Number(item.id) || 0;
        const isHintOpen = Boolean(uiState.openHints?.has(`item-${id}`));
        const isNoteOpen = Boolean(uiState.openNotes?.has(id));
        const hasNote = Boolean(item.completion_note && String(item.completion_note).trim() !== "");
        const isEditable = canUpdate && (item.is_completed || item.can_complete);
        const disabledAttr = isEditable ? "" : "disabled";
        const checkedAttr = item.is_completed ? "checked" : "";
        const rowClasses = [item.depth > 0 ? "is-subtask" : "", item.is_completed ? "is-completed" : ""].join(" ");
        const childRollup = item.children_total > 0
            ? `<span class="badge bg-secondary-subtle text-secondary ms-1 chk-tabular-nums">` +
              `${Number(item.children_completed)}/${Number(item.children_total)}</span>`
            : "";
        const itemHintVis = isHintOpen ? "" : "d-none";
        const hintBox = item.hint_text
            ? `<div class="chk-hint-box ${itemHintVis}" data-hint-box="item-${id}">` +
              `${escapeHtml(item.hint_text)}</div>`
            : "";

        return `<div class="chk-item-row ${rowClasses}" data-chk-item-row="${id}">` +
            `<div class="d-flex align-items-start gap-2">` +
            `<input type="checkbox" class="form-check-input chk-checkbox" data-chk-toggle="${id}" ` +
            `${checkedAttr} ${disabledAttr} aria-label="${escapeHtml(item.name)}">` +
            `<div class="flex-grow-1 min-w-0">` +
            `<div class="d-flex align-items-start justify-content-between gap-1">` +
            `<div class="fw-medium small text-body chk-item-title">${escapeHtml(item.name)}` +
            `${renderEnforcementBadge(item)}${childRollup}</div>` +
            `<div class="d-flex align-items-center flex-shrink-0">` +
            `${renderItemActionButtons(item, id, hasNote, canUpdate)}</div>` +
            `</div>` +
            `${renderItemBlockers(item)}${renderItemNoteWidgets(item, id, hasNote, isNoteOpen, canUpdate)}` +
            `${renderItemAttribution(item)}${hintBox}` +
            `</div></div></div>`;
    }

    function renderStageAccordion(stage, uiState, canUpdate) {
        const stageVal = String(stage.value || "");
        const filtered = (stage.items || []).filter((it) => matchesFilter(it, uiState.filterMode));
        if (filtered.length === 0 && uiState.filterMode !== "all") {
            return "";
        }

        const isOpen = uiState.openStages.has(stageVal);
        const curClass = stage.is_current ? "is-current" : "";
        const doneClass = stage.is_complete ? "is-complete" : "";
        const chevron = isOpen ? "bi-chevron-down" : "bi-chevron-right";
        const isStageHintOpen = Boolean(uiState.openHints?.has(`stage-${stageVal}`));

        const stageHintBtn = stage.stage_hint_text
            ? `<button type="button" class="chk-hint-btn chk-stage-hint-trigger" data-chk-action="toggle-hint" ` +
              `data-hint-key="stage-${escapeHtml(stageVal)}" ` +
              `title="${escapeHtml(t("Stage Guidance Hint", "Stage Guidance Hint"))}" ` +
              `aria-label="${escapeHtml(t("Stage Guidance Hint", "Stage Guidance Hint"))}">` +
              `<i class="bi bi-lightbulb" aria-hidden="true"></i></button>`
            : "";

        const stageHintVis = isStageHintOpen ? "" : "d-none";
        const stageHintBox = stage.stage_hint_text
            ? `<div class="chk-hint-box mx-1 ${stageHintVis}" ` +
              `data-hint-box="stage-${escapeHtml(stageVal)}">${escapeHtml(stage.stage_hint_text)}</div>`
            : "";

        const itemsHtml = filtered.length > 0
            ? filtered.map((it) => renderItemRow(it, uiState, canUpdate)).join("")
            : `<div class="text-secondary small px-2 py-1 fst-italic">` +
              `${escapeHtml(t("No checklist items configured for this stage.", "No items for this stage."))}</div>`;

        return `<div class="chk-stage-group" data-stage-group="${escapeHtml(stageVal)}">` +
            `<div class="chk-stage-header-bar">` +
            `<button type="button" class="chk-stage-header ${curClass} ${doneClass}" ` +
            `data-chk-action="toggle-stage" data-stage-value="${escapeHtml(stageVal)}" ` +
            `aria-expanded="${isOpen ? "true" : "false"}">` +
            `<span class="d-flex align-items-center gap-2 min-w-0 text-truncate">` +
            `<i class="bi ${chevron} flex-shrink-0" aria-hidden="true"></i>` +
            `<span class="text-truncate">${escapeHtml(stage.label)}</span>` +
            `</span>` +
            `<span class="small opacity-75 chk-tabular-nums flex-shrink-0">` +
            `${Number(stage.completed_count || 0)}/${Number(stage.total_count || 0)}</span></button>` +
            `${stageHintBtn}</div>` +
            `${stageHintBox}` +
            `<div class="chk-stage-items ${isOpen ? "" : "d-none"}">${itemsHtml}</div>` +
            `</div>`;
    }

    function renderStageMenuOptions(stageOptions, currentStageValue) {
        return (stageOptions || []).map((opt) => {
            const isActive = String(opt.value) === String(currentStageValue);
            const activeCls = isActive ? "active fw-semibold" : "";
            const color = sanitizeColorToken(opt.color);
            return `<button type="button" class="dropdown-item d-flex align-items-center gap-2 ${activeCls}" ` +
                `data-chk-action="select-stage" data-stage-value="${escapeHtml(opt.value)}">` +
                `<span class="badge bg-${color} p-1 rounded-circle"></span>` +
                `<span class="text-truncate">${escapeHtml(opt.label)}</span></button>`;
        }).join("");
    }

    function matchesRelationSearch(rel, relFilter, query) {
        if ((relFilter === "completed" && !rel.is_completed) || (relFilter === "revoked" && rel.is_completed)) {
            return false;
        }
        if (query === "") {
            return true;
        }
        const hay = [
            rel.current_item_name, rel.item_title_snapshot, rel.stage_label,
            rel.completion_note, rel.completed_by_name, rel.revoked_by_name,
        ].join(" ").toLowerCase();
        return hay.includes(query);
    }

    function renderRelationsTableRows(relations, relFilter, searchQuery) {
        const q = String(searchQuery || "").trim().toLowerCase();
        const filtered = (relations || []).filter((rel) => matchesRelationSearch(rel, relFilter, q));

        if (filtered.length === 0) {
            return `<tr><td colspan="7" class="text-center text-secondary py-4">` +
                `${escapeHtml(t("No checklist items executed yet", "No checklist items executed yet"))}</td></tr>`;
        }

        const locateLbl = escapeHtml(t("Locate in widget", "Locate in widget"));
        return filtered.map((rel) => {
            const doneLbl = escapeHtml(t("Completed", "Completed"));
            const statusBadge = rel.is_completed
                ? `<span class="badge bg-success-subtle text-success">` +
                  `<i class="bi bi-check-circle me-1" aria-hidden="true"></i>${doneLbl}</span>`
                : `<span class="badge bg-warning-subtle text-warning">` +
                  `<i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>` +
                  `${escapeHtml(t("Undone", "Undone"))}</span>`;
            const doneInfo = rel.completed_at
                ? `<div class="small fw-medium">${escapeHtml(rel.completed_by_name || "-")}</div>` +
                  `<div class="text-secondary small chk-tabular-nums">${escapeHtml(rel.completed_at)}</div>`
                : '<span class="text-secondary">—</span>';
            const undoneInfo = rel.revoked_at
                ? `<div class="small fw-medium">${escapeHtml(rel.revoked_by_name || "-")}</div>` +
                  `<div class="text-secondary small chk-tabular-nums">${escapeHtml(rel.revoked_at)}</div>`
                : '<span class="text-secondary">—</span>';
            const itemTitle = escapeHtml(rel.current_item_name || rel.item_title_snapshot);
            const stColor = sanitizeColorToken(rel.stage_color);
            const stLabel = escapeHtml(rel.stage_label || rel.stage_value);
            const chkId = Number(rel.checklist_id || rel.id || 0);

            return `<tr>` +
                `<td><div class="fw-medium text-body">${itemTitle}</div>` +
                `<div class="text-secondary small chk-tabular-nums">#${Number(rel.id)} · ` +
                `${escapeHtml(t("Runs", "Runs"))}: ${Number(rel.execution_count || 1)}</div></td>` +
                `<td class="text-nowrap"><span class="badge bg-${stColor}-subtle text-${stColor}">` +
                `${stLabel}</span></td>` +
                `<td class="text-nowrap">${statusBadge}</td>` +
                `<td class="text-nowrap">${doneInfo}</td>` +
                `<td class="text-nowrap">${undoneInfo}</td>` +
                `<td class="small text-secondary">${escapeHtml(rel.completion_note || "—")}</td>` +
                `<td class="text-end"><button type="button" class="btn btn-icon btn-sm btn-ghost-secondary" ` +
                `data-chk-rel-locate="${chkId}" title="${locateLbl}" aria-label="${locateLbl}">` +
                `<i class="bi bi-crosshair" aria-hidden="true"></i></button></td>` +
                `</tr>`;
        }).join("");
    }

    function renderAlertBannerHtml(type, message, confirmStageValue) {
        const cls = type === "warning" ? "alert-warning" : "alert-danger";
        const confirmBtn = confirmStageValue
            ? `<div class="mt-2"><button type="button" class="btn btn-sm btn-warning" ` +
              `data-chk-action="confirm-stage" data-stage-value="${escapeHtml(confirmStageValue)}">` +
              `${escapeHtml(t("Proceed anyway", "Proceed anyway"))}</button></div>`
            : "";
        return `<div class="alert ${cls} alert-dismissible py-2 px-3 mb-0 small">` +
            `<div>${escapeHtml(message)}</div>${confirmBtn}` +
            `<button type="button" class="btn-close" data-chk-action="dismiss-alert" ` +
            `aria-label="${escapeHtml(t("Close", "Close"))}"></button></div>`;
    }

    function resolveCurrentStageProgress(state, curVal) {
        if (state?.current_stage_progress && typeof state.current_stage_progress === "object") {
            return state.current_stage_progress;
        }
        const st = (state?.stages || []).find((s) => Boolean(s.is_current) || String(s.value || "") === curVal);
        const total = Number(st?.total_count ?? (st?.items || []).length);
        const done = Number(st?.completed_count ?? (st?.items || []).filter((i) => Boolean(i.is_completed)).length);
        return {
            total_count: total, completed_count: done, percent: total > 0 ? Math.round((done * 100) / total) : 0,
        };
    }

    function renderCurrentStageItems(stages, currentStageValue, uiState, canUpdate) {
        const list = Array.isArray(stages) ? stages : [];
        const curVal = String(currentStageValue || "");
        const activeStage = list.find((st) => Boolean(st.is_current) || String(st.value || "") === curVal);
        const filtered = (activeStage?.items || []).filter((it) => matchesFilter(it, uiState?.filterMode || "all"));
        if (filtered.length === 0) {
            return `<div class="text-body-secondary small px-2 py-2 fst-italic">` +
                `${escapeHtml(t("No checklist items configured for this stage.", "No items for this stage."))}</div>`;
        }
        const hintHtml = activeStage?.stage_hint_text
            ? `<div class="chk-hint-box mb-2">${escapeHtml(activeStage.stage_hint_text)}</div>`
            : "";
        return `${hintHtml}<div class="d-flex flex-column gap-1">` +
            `${filtered.map((it) => renderItemRow(it, uiState || {}, canUpdate)).join("")}</div>`;
    }

    globalThis.AmmonlyChecklistRecordRenderers = {
        escapeHtml,
        sanitizeColorToken,
        clampWidthStep,
        matchesFilter,
        renderAlertBannerHtml,
        renderStageStepper,
        renderStageAccordion,
        resolveCurrentStageProgress,
        renderCurrentStageItems,
        renderStageMenuOptions,
        renderRelationsTableRows,
    };
})();
