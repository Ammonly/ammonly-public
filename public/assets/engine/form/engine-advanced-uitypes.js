/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-advanced-uitypes.js
 * @description Advanced UiTypes controller: Recurrence builder, Reminders builder, and Polymorphic relations.
 * @module Form/AdvancedUiTypes
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function syncReminderWidget(widget) {
        if (!widget) return;
        const hiddenInp = widget.querySelector(".engine-reminder-json");
        if (!hiddenInp) return;

        const rows = widget.querySelectorAll(".engine-reminder-row");
        const list = [];

        rows.forEach((row) => {
            const type = row.querySelector(".engine-reminder-type")?.value || "notification";
            const val = Number.parseInt(row.querySelector(".engine-reminder-val")?.value, 10) || 10;
            const unit = row.querySelector(".engine-reminder-unit")?.value || "min";
            list.push({ type, value: val, unit });
        });

        hiddenInp.value = JSON.stringify(list);
    }

    function collectRecurrenceWeekdays(freq, daysContainer) {
        if (freq !== "weekly" || !daysContainer) {
            return [];
        }
        return Array.from(daysContainer.querySelectorAll(".engine-recurrence-day-check:checked"))
            .map((cb) => cb.value);
    }

    function resolveRecurrenceEndBounds(widget, endType) {
        if (endType === "count") {
            const countInp = widget.querySelector(".engine-recurrence-count-input");
            const count = countInp ? (Number.parseInt(countInp.value, 10) || 10) : 10;
            return { count, until: undefined };
        }
        if (endType === "until") {
            const untilInp = widget.querySelector(".engine-recurrence-until-input");
            return { count: undefined, until: untilInp ? untilInp.value : "" };
        }
        return { count: undefined, until: undefined };
    }

    function syncRecurrenceWidget(widget) {
        if (!widget) return;
        if (widget.querySelector(".engine-recurrence-rrule-input") && root.AmmonlyRecurrenceRruleEngine?.syncWidget) {
            root.AmmonlyRecurrenceRruleEngine.syncWidget(widget);
            return;
        }
        const hiddenInp = widget.querySelector(".engine-recurrence-json");
        if (!hiddenInp) return;

        const presetSel = widget.querySelector(".engine-recurrence-preset-select");
        const freq = presetSel ? presetSel.value : "none";

        const daysContainer = widget.querySelector(".engine-recurrence-days");
        daysContainer?.classList.toggle("d-none", freq !== "weekly");

        const customContainer = widget.querySelector(".engine-recurrence-custom");
        customContainer?.classList.toggle("d-none", freq === "none");

        if (freq === "none") {
            hiddenInp.value = "";
            return;
        }

        const days = collectRecurrenceWeekdays(freq, daysContainer);
        const endRadio = widget.querySelector(".engine-recurrence-end-radio:checked");
        const endType = endRadio ? endRadio.value : "never";
        const { count, until } = resolveRecurrenceEndBounds(widget, endType);

        hiddenInp.value = JSON.stringify({
            freq,
            days: days.length > 0 ? days : undefined,
            end_type: endType,
            count,
            until,
        });
    }

    function initAdvancedUiTypes() {
        document.addEventListener("change", function (e) {
            const target = e.target;
            if (!target || !target.classList.contains("engine-polymorphic-module-select")) return;
            if (target.tagName === "INPUT" && target.type === "hidden") return;

            const group = target.closest(".engine-polymorphic-group");
            if (!group) return;

            const targetMod = target.value;
            const hiddenInp = group.querySelector('input[type="hidden"]');
            const selectEl = group.querySelector(".engine-entity-relation-select");
            const pickerBtn = group.querySelector(".btn-entity-relation-picker");

            if (hiddenInp) hiddenInp.value = "";
            if (selectEl) {
                selectEl.dataset.targetModule = targetMod;
                selectEl.dataset.autocompleteUrl = `/api/v1/engine/${targetMod}/relation-options?field_key=id`;
                if (selectEl.tomselect) {
                    selectEl.tomselect.clear();
                    selectEl.tomselect.clearOptions();
                }
            }
            if (pickerBtn) pickerBtn.dataset.targetModule = targetMod;
        });

        document.addEventListener("click", function (e) {
            const btn = e.target.closest(
                ".engine-section-tab-btn, [data-bs-toggle=\"pill\"], [data-bs-toggle=\"tab\"]"
            );
            if (!btn) return;

            const targetSelector = btn.getAttribute("data-bs-target")
                || btn.getAttribute("data-section-target")
                || btn.getAttribute("href");
            if (!targetSelector || targetSelector === "#") return;

            const formScope = btn.closest(
                "form, .offcanvas, .modal, .card, .engine-modal-content"
            ) || document;
            const targetPane = formScope.querySelector(targetSelector)
                || document.querySelector(targetSelector);
            if (!targetPane || e.__ammonlySectionTabHandled) return;
            e.__ammonlySectionTabHandled = true;

            e.preventDefault();

            const navList = btn.closest(".nav-pills, .nav-tabs, .nav");
            if (navList) {
                navList.querySelectorAll(".nav-link").forEach((link) => {
                    link.classList.remove("active");
                    link.setAttribute("aria-selected", "false");
                });
                btn.classList.add("active");
                btn.setAttribute("aria-selected", "true");
            }

            const tabContent = targetPane.closest(".tab-content")
                || formScope.querySelector(".tab-content");
            if (tabContent) {
                tabContent.querySelectorAll(".tab-pane").forEach((pane) => {
                    pane.classList.remove("show", "active");
                });
                targetPane.classList.add("show", "active");
            }
        });

        document.addEventListener("click", function (e) {
            const addBtn = e.target.closest(".engine-add-reminder-btn");
            if (addBtn) {
                const targetContainerId = addBtn.dataset.targetContainer;
                const container = document.getElementById(targetContainerId);
                if (container) {
                    const dom = globalThis.AmmonlyDom;
                    const newRow = dom.el("div", "d-flex align-items-center gap-2 engine-reminder-row", [
                        dom.el("select", {
                            className: "form-select form-select-sm engine-reminder-type",
                            style: "width: 140px;",
                        }, [
                            dom.el("option", { value: "notification", selected: true }, [__t("Notification")]),
                            dom.el("option", { value: "email" }, [__t("Email")]),
                        ]),
                        dom.el("input", {
                            type: "number", min: "1", step: "1", value: "10", style: "width: 70px;",
                            className: "form-control form-control-sm text-center engine-reminder-val font-monospace",
                        }),
                        dom.el("select", {
                            className: "form-select form-select-sm engine-reminder-unit",
                            style: "width: 100px;",
                        }, [
                            dom.el("option", { value: "min", selected: true }, [__t("min.")]),
                            dom.el("option", { value: "hours" }, [__t("hrs")]),
                            dom.el("option", { value: "days" }, [__t("days")]),
                            dom.el("option", { value: "weeks" }, [__t("weeks")]),
                        ]),
                        dom.el("button", {
                            type: "button",
                            className: "btn btn-sm btn-ghost-danger p-1 engine-remove-reminder-btn",
                            title: __t("Delete"),
                            "aria-label": __t("Delete"),
                        }, [dom.icon("bi bi-x-lg")]),
                    ]);
                    container.appendChild(newRow);
                    syncReminderWidget(container.closest(".engine-reminder-builder-widget"));
                }
                return;
            }

            const removeBtn = e.target.closest(".engine-remove-reminder-btn");
            if (removeBtn) {
                const row = removeBtn.closest(".engine-reminder-row");
                const widget = removeBtn.closest(".engine-reminder-builder-widget");
                if (row) row.remove();
                if (widget) syncReminderWidget(widget);
            }
        });

        document.addEventListener("change", function (e) {
            const widget = e.target.closest(".engine-reminder-builder-widget");
            if (widget) syncReminderWidget(widget);
        });

        document.addEventListener("change", function (e) {
            const widget = e.target.closest(".engine-recurrence-widget");
            if (!widget) return;

            if (
                e.target.classList.contains("engine-recurrence-preset-select") ||
                e.target.classList.contains("engine-recurrence-end-radio") ||
                e.target.classList.contains("engine-recurrence-day-check") ||
                e.target.classList.contains("js-recurrence-interval-input")
            ) {
                if (e.target.classList.contains("engine-recurrence-day-check")) {
                    const label = e.target.closest(".engine-recurrence-day-label");
                    if (label) label.classList.toggle("active", e.target.checked);
                }
                syncRecurrenceWidget(widget);
            }
        });

        document.addEventListener("input", function (e) {
            const widget = e.target.closest(".engine-recurrence-widget");
            if (!widget) return;
            if (
                e.target.classList.contains("engine-recurrence-count-input") ||
                e.target.classList.contains("engine-recurrence-until-input") ||
                e.target.classList.contains("js-recurrence-interval-input")
            ) {
                syncRecurrenceWidget(widget);
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAdvancedUiTypes);
    } else {
        initAdvancedUiTypes();
    }

    root.AmmonlyAdvancedUiTypees = {
        syncReminderWidget,
        syncRecurrenceWidget,
        syncAttendeesWidget: (widget) => root.AmmonlyAttendeesUiType?.syncAttendeesWidget(widget),
        getUserWorkingHours: () => root.AmmonlyDurationUiType?.getUserWorkingHours(),
        updateDurationHours: (form) => root.AmmonlyDurationUiType?.updateDurationHours(form),
        parseDateTime: (val) => root.AmmonlyDurationUiType?.parseDateTime(val),
        initAllDurationFields: (rootEl) => root.AmmonlyDurationUiType?.initAllDurationFields(rootEl)
    };
})(globalThis);
