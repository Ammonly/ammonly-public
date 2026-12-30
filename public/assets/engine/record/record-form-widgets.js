/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Record Form - Interactive Form Widgets & Controls.
 *
 * Handles specialized UI form controls: color palette swatches, icon radio choices,
 * interactive priority sliders, calendar status quick actions, unified quick/full view toggle,
 * and sessionStorage field prefill.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const mkStatus = (badgeClass, iconClass, label, value) => ({ badgeClass, iconClass, label: __t(label), value });
    const CALENDAR_STATUS_MAP = Object.freeze({
        completed: mkStatus("bg-success-lt text-success", "bi bi-check2-circle text-success me-1",
            "Completed", "completed"),
        cancelled: mkStatus("bg-secondary-lt text-secondary", "bi bi-x-circle text-secondary me-1",
            "Cancelled", "cancelled"),
        in_progress: mkStatus("bg-warning-lt text-warning", "bi bi-play-circle text-warning me-1",
            "In progress", "in_progress"),
        planned: mkStatus("bg-info-lt text-info", "bi bi-calendar-event text-info me-1",
            "Planned", "planned"),
    });

    function handleColorSwatchClick(e) {
        const swatch = e.target.closest(".engine-color-swatch-inline, .engine-color-swatch");
        if (!swatch || e.__ammonlyColorSwatchHandled) return;
        e.__ammonlyColorSwatchHandled = true;
        e.preventDefault?.();
        const colorVal = swatch.dataset.colorValue;
        const colorLabel = swatch.dataset.colorLabel || colorVal;
        const fieldKey = swatch.dataset.fieldKey;
        const targetInputId = swatch.dataset.targetInput;
        let input = null;
        if (targetInputId) input = document.getElementById(targetInputId);
        else if (fieldKey) {
            input = document.querySelector(`input[name="${fieldKey}"]`) || document.getElementById(`field-${fieldKey}`);
        }
        if (input) {
            input.value = colorVal;
            input.dispatchEvent(new Event("change", { bubbles: true }));
            input.dispatchEvent(new Event("input", { bubbles: true }));
        }
        if (fieldKey) {
            globalThis.AmmonlyColorPicker?.syncCompanionInputs?.(
                fieldKey,
                swatch.dataset.colorHex || colorVal,
                swatch
            );
        }
        const container = swatch.closest(".engine-color-inline-container, .engine-color-picker-control")
            || swatch.parentElement;
        if (container) {
            container.querySelectorAll(".engine-swatch-check").forEach((c) => c.classList.add("d-none"));
            container.querySelectorAll(".engine-color-swatch, .engine-color-swatch-inline").forEach((s) => {
                s.classList.remove("active", "selected", "border-primary");
                s.setAttribute("aria-pressed", "false");
            });
            swatch.querySelector(".engine-swatch-check")?.classList.remove("d-none");
            swatch.classList.add("active");
            swatch.setAttribute("aria-pressed", "true");
            const labelEl = container.querySelector(".engine-color-active-label, .engine-color-active-badge");
            if (labelEl) {
                labelEl.textContent = colorLabel;
                labelEl.style.backgroundColor = colorVal;
            }
        }
    }

    function handleIconChoiceClick(e) {
        const btn = e.target.closest(".engine-icon-choice-btn");
        if (!btn || e.__ammonlyIconChoiceHandled) {
            return;
        }
        e.__ammonlyIconChoiceHandled = true;
        e.preventDefault?.();
        const fieldKey = btn.dataset.fieldKey;
        const value = btn.dataset.value;
        const color = btn.dataset.color || "primary";
        const group = btn.closest(".engine-icon-group") || btn.parentElement;
        const input = group?.querySelector(`input[name="${fieldKey}"], input[name="${fieldKey}[]"]`)
            || (fieldKey ? document.getElementById(`field-${fieldKey}`) : null);
        if (input) {
            input.value = value;
            input.dispatchEvent(new Event("change", { bubbles: true }));
            input.dispatchEvent(new Event("input", { bubbles: true }));
        }
        group?.querySelectorAll(".engine-icon-choice-btn").forEach((b) => {
            const btnColor = b.dataset.color || "primary";
            b.classList.remove(`btn-${btnColor}`, `btn-outline-${btnColor}`, "active", "text-white");
            b.classList.add("btn-ghost-secondary", "text-body");
            b.setAttribute("aria-pressed", "false");
        });
        btn.classList.remove("btn-ghost-secondary", "text-body", `btn-outline-${color}`);
        btn.classList.add(`btn-${color}`, "active", "text-white");
        btn.setAttribute("aria-pressed", "true");
    }

    function handlePriorityAndStatusOptions(e) {
        const stepBtn = e.target.closest(".engine-priority-step-btn");
        if (stepBtn) {
            const widget = stepBtn.closest(".engine-priority-slider-widget");
            const stepIdx = Number.parseInt(stepBtn.dataset.stepIndex, 10);
            const range = widget?.querySelector(".engine-priority-range");
            if (range && !Number.isNaN(stepIdx)) {
                range.value = String(stepIdx);
                range.dispatchEvent(new Event("input", { bubbles: true }));
                range.dispatchEvent(new Event("change", { bubbles: true }));
            }
            return;
        }
        const optBtn = e.target.closest(".btn-cal-status-opt");
        if (optBtn && !e.__ammonlyCalStatusHandled) {
            e.__ammonlyCalStatusHandled = true;
            e.preventDefault?.();
            const statusKey = optBtn.dataset.statusKey;
            const form = optBtn.closest("form") || document;
            const statusInput = form.querySelector('input[name="status"], #field-status');
            if (statusInput && statusKey) {
                statusInput.value = statusKey;
                statusInput.dispatchEvent(new Event("change", { bubbles: true }));
                statusInput.dispatchEvent(new Event("input", { bubbles: true }));
            }
            if (CALENDAR_STATUS_MAP[statusKey]) {
                updateCalendarStatusUI(statusKey);
            }
        }
    }

    function updateCalendarStatusUI(action) {
        const cfg = CALENDAR_STATUS_MAP[action];
        if (!cfg) {
            return;
        }
        const badge = document.getElementById("cal-field-status-badge");
        const icon = document.getElementById("cal-field-status-icon");
        const label = document.getElementById("cal-field-status-label");
        const input = document.getElementById("field-status");
        if (badge) badge.className = `badge ${cfg.badgeClass}`;
        if (icon) icon.className = cfg.iconClass;
        if (label) label.textContent = cfg.label;
        if (input) input.value = cfg.value;
    }

    async function executeCalendarStatusAction(targetBtn, action, extraPayload = {}) {
        const eventId = Number.parseInt(targetBtn.dataset.eventId || "", 10);
        if (Number.isNaN(eventId)) {
            return;
        }

        const utils = root.AmmonlyCalendarUtils;
        const csrf = utils?.getCsrfToken?.()
            || globalThis.AmmonlyApiClient?.getCsrfToken?.() || globalThis.AmmonlyUtils?.getCsrfToken?.();
        const notify = (type, msg) => (
            utils?.showNotification?.(type, msg)
            ?? globalThis.AmmonlyUtils?.showToast?.(type === "error" ? "danger" : type, msg)
        );
        targetBtn.disabled = true;

        try {
            const rawUrl = `/api/v1/dashboard/events/${eventId}/action`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf,
                },
                body: JSON.stringify({ action, ...extraPayload }),
            });

            if (resp.ok) {
                updateCalendarStatusUI(action);
                notify("success", __t("Status has been updated."));
            } else {
                notify("error", __t("Error updating status."));
            }
        } catch {
            notify("error", __t("Server connection error."));
        } finally {
            targetBtn.disabled = false;
        }
    }

    function handleCalendarActionClicks(e) {
        const completeBtn = e.target.closest(".btn-cal-field-complete");
        if (completeBtn) {
            e.preventDefault();
            executeCalendarStatusAction(completeBtn, "completed");
            return;
        }

        const cancelBtn = e.target.closest(".btn-cal-field-cancel");
        if (cancelBtn) {
            e.preventDefault();
            executeCalendarStatusAction(cancelBtn, "cancelled");
            return;
        }

        const postponeOpt = e.target.closest(".btn-cal-field-postpone-opt");
        if (postponeOpt) {
            e.preventDefault();
            const minutes = Number.parseInt(postponeOpt.dataset.offsetMinutes || "1440", 10);
            executeCalendarStatusAction(postponeOpt, "postpone", { offset_minutes: minutes });
        }
    }

    const FIELDS_MODES_ORDER = ["tabs", "accordion", "summary"];
    const FIELDS_MODE_META = Object.freeze({
        tabs: { icon: "bi bi-sliders2 fs-4", label: "Sections with tab switching" },
        accordion: { icon: "bi bi-view-stacked fs-4", label: "Collapsible sections" },
        summary: { icon: "bi bi-card-checklist fs-4", label: "Summary fields only" },
    });

    function normalizeFieldsMode(rawMode) {
        if (rawMode === "accordion" || rawMode === "summary" || rawMode === "tabs") {
            return rawMode;
        }
        return rawMode === "quick" ? "summary" : "tabs";
    }

    function applyFieldsDisplayMode(scope, targetMode) {
        const rootEl = scope || document;
        const container = rootEl.querySelector(".engine-fields-mode-container");
        if (!container) return;
        const mode = normalizeFieldsMode(targetMode);
        container.dataset.fieldsMode = mode;

        const tabsHeader = container.querySelector(".js-section-tabs-header");
        const panesWrapper = container.querySelector(".js-section-panes-wrapper");
        const panes = Array.from(container.querySelectorAll(".js-section-pane"));
        const allRows = Array.from(container.querySelectorAll(".js-engine-field-row"));
        const hasAnySummary = allRows.some((r) => r.dataset.summaryField === "1");

        allRows.forEach((row) => {
            const hideInSummary = mode === "summary" && hasAnySummary && row.dataset.summaryField !== "1";
            const hideByRule = row.dataset.prefHidden === "1" || row.dataset.depHidden === "1";
            row.classList.toggle("engine-summary-hidden", hideInSummary);
            row.classList.toggle("d-none", hideInSummary || hideByRule);
        });

        const paneVis = panes.map((pane) => {
            const rows = Array.from(pane.querySelectorAll(".js-engine-field-row"));
            return rows.length === 0 || rows.some((r) => !r.classList.contains("d-none"));
        });
        const visPaneCount = paneVis.filter(Boolean).length;
        const tabBtns = Array.from(tabsHeader?.querySelectorAll(".engine-section-tab-btn") || []);
        const btnTarget = (b) => (b.getAttribute?.("data-bs-target") || b.dataset?.bsTarget || "").replace(/^#/, "");
        let activeTargetId = "";
        const curActiveBtn = tabsHeader?.querySelector(".engine-section-tab-btn.active");
        if (curActiveBtn) activeTargetId = btnTarget(curActiveBtn);
        const activeIdx = panes.findIndex((p, i) => paneVis[i] && p.id && p.id === activeTargetId);
        const resolvedIdx = activeIdx >= 0 ? activeIdx : paneVis.findIndex(Boolean);

        tabBtns.forEach((b) => {
            const tgt = btnTarget(b);
            const pIdx = panes.findIndex((p) => p.id === tgt);
            const showTab = pIdx < 0 || paneVis[pIdx];
            (b.closest?.(".nav-item") || b).classList.toggle("d-none", !showTab);
            if (mode === "tabs" && pIdx >= 0) {
                const isAct = pIdx === resolvedIdx;
                b.classList.toggle("active", isAct);
                b.setAttribute?.("aria-selected", isAct ? "true" : "false");
            }
        });
        if (tabsHeader) tabsHeader.classList.toggle("d-none", mode !== "tabs" || visPaneCount <= 1);
        if (panesWrapper) {
            const isAcc = mode === "accordion" && visPaneCount > 0;
            panesWrapper.classList.toggle("d-flex", isAcc);
            panesWrapper.classList.toggle("flex-column", isAcc);
            panesWrapper.classList.toggle("gap-2", isAcc);
            panesWrapper.classList.toggle("w-100", isAcc);
        }

        panes.forEach((pane, idx) => {
            const hasVis = paneVis[idx];
            const hdr = pane.querySelector(".js-section-collapse-header");
            const body = pane.querySelector(".js-section-collapse-body");
            const inner = pane.querySelector(".js-section-collapse-inner");
            body?.classList.add("show");
            hdr?.classList.remove("collapsed");
            hdr?.setAttribute("aria-expanded", "true");

            if (!hasVis) {
                hdr?.classList.add("d-none");
                inner?.classList.remove("engine-section-accordion__body");
                pane.classList.remove("show", "active", "d-block", "opacity-100",
                    "engine-section-accordion__item", "mb-1");
                pane.classList.add("d-none");
            } else if (mode === "tabs") {
                hdr?.classList.add("d-none");
                inner?.classList.remove("engine-section-accordion__body");
                pane.classList.remove("d-block", "opacity-100", "engine-section-accordion__item", "mb-1", "d-none");
                const isActive = idx === resolvedIdx;
                pane.classList.toggle("show", isActive);
                pane.classList.toggle("active", isActive);
            } else if (mode === "accordion") {
                hdr?.classList.remove("d-none");
                inner?.classList.add("engine-section-accordion__body");
                pane.classList.remove("mb-1", "d-none");
                pane.classList.add("show", "active", "d-block", "opacity-100", "engine-section-accordion__item");
            } else {
                hdr?.classList.add("d-none");
                inner?.classList.remove("engine-section-accordion__body");
                pane.classList.remove("engine-section-accordion__item", "d-none");
                pane.classList.add("show", "active", "d-block", "opacity-100", "mb-1");
            }
        });

        const meta = FIELDS_MODE_META[mode] || FIELDS_MODE_META.tabs;
        rootEl.querySelectorAll(".btn-toggle-create-mode").forEach((b) => {
            b.dataset.mode = mode;
            const titleText = __t(meta.label);
            b.title = titleText;
            b.setAttribute("aria-label", titleText);
            const icon = b.querySelector("i");
            if (icon) icon.className = meta.icon;
        });
    }

    function cycleFieldsDisplayMode(btn, event) {
        if (!btn || event?._createModeHandled) {
            return;
        }
        if (event) {
            event._createModeHandled = true;
            event.preventDefault();
        }
        const scope = btn.closest(
            ".engine-form-unified-container, .modal-content, .offcanvas, .card, form, " +
            ".engine-calendar-side-form-container"
        ) || document;
        const container = scope.querySelector(".engine-fields-mode-container");
        const cur = normalizeFieldsMode(container?.dataset.fieldsMode || btn.dataset.mode || "tabs");
        const next = FIELDS_MODES_ORDER[(FIELDS_MODES_ORDER.indexOf(cur) + 1) % FIELDS_MODES_ORDER.length];
        applyFieldsDisplayMode(scope, next);
        document.dispatchEvent(new CustomEvent("ammonly:create-mode-toggled", { detail: { mode: next } }));
    }

    function initUnifiedFormContainers(scope = document) {
        const rootEl = scope || document;
        rootEl.querySelectorAll(".engine-fields-mode-container").forEach((container) => {
            const cardScope = container.closest(
                ".modal-content, .offcanvas, .card, form, .engine-calendar-side-form-container"
            ) || container.parentElement || document;
            applyFieldsDisplayMode(cardScope, container.dataset.fieldsMode || "tabs");
        });
    }

    function applySessionPrefill(formEl) {
        const form = formEl || document.getElementById("record-form");
        const moduleName = form?.dataset?.module;
        if (!form || !moduleName) return;
        const storageKey = `ammonly_prefill_${moduleName}`;
        try {
            const raw = sessionStorage.getItem(storageKey);
            if (!raw) return;
            sessionStorage.removeItem(storageKey);
            const data = JSON.parse(raw);
            if (!data || typeof data !== "object") return;
            Object.entries(data).forEach(([key, val]) => {
                form.querySelectorAll(`[name="${key}"], [name="${key}[]"], #field-${key}`).forEach((input) => {
                    if (input.type === "checkbox") input.checked = Boolean(val);
                    else input.value = val;
                    input.dispatchEvent(new Event("change", { bubbles: true }));
                });
            });
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    root.AmmonlyRecordFormWidgets = Object.freeze({
        handleColorSwatchClick, handleIconChoiceClick, handlePriorityAndStatusOptions,
        handleCalendarActionClicks, applyFieldsDisplayMode, cycleFieldsDisplayMode,
        initUnifiedFormContainers, applySessionPrefill,
    });
})(globalThis);
