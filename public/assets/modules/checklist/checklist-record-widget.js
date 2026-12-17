/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Interactive controller for the Checklist Record Widget (`widget-checklist`) and Related Execution Tab.
 * @module Checklist/RecordWidget
 */
(function () {
    const t = (key, fallback) => String((globalThis.AmmonlyUtils?.t || globalThis.t)?.(key) ?? (fallback ?? key));
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "") : "");

    function extractApiErrorMessage(json) {
        if (json?.errors && typeof json.errors === "object") {
            const msgs = Object.values(json.errors).flatMap((v) => {
                if (Array.isArray(v)) return v.map(String);
                return v ? [String(v)] : [];
            });
            if (msgs.length > 0) return msgs.join(" ");
        }
        return String(json?.message || json?.error || t("Operation failed.", "Operation failed."));
    }

    async function sendJsonRequest(url, method, payload) {
        const resolvedUrl = globalThis.AmmonlyUtils?.prefixPath?.(url) || url;
        const headers = {
            "Accept": "application/json", "Content-Type": "application/json", "X-CSRF-Token": getCsrfToken(),
        };
        const appTier = globalThis.document?.body?.dataset?.appTier || "";
        if (appTier) headers["X-App-Tier"] = appTier;
        const res = await globalThis.AmmonlyApiClient.raw(resolvedUrl, {
            method, headers, body: payload !== undefined ? JSON.stringify(payload) : undefined,
        });
        const json = await res.json().catch(() => ({}));
        return { ok: res.ok, status: res.status, json };
    }

    function parseInitialState(rawJson) {
        if (!rawJson) return null;
        try { return JSON.parse(rawJson); } catch { return null; }
    }

    function toggleSetEntry(setObj, key) {
        if (setObj.has(key)) setObj.delete(key);
        else setObj.add(key);
    }

    function announceStatus(root, text) {
        const srEl = root?.querySelector("[data-chk-sr-status]");
        if (srEl) srEl.textContent = text;
    }

    function updateProgressBarWidth(fillEl, percent) {
        if (!fillEl) return;
        const step = globalThis.AmmonlyChecklistRecordRenderers.clampWidthStep(percent);
        Array.from(fillEl.classList).forEach((c) => { if (c.startsWith("chk-w-")) fillEl.classList.remove(c); });
        fillEl.classList.add(`chk-w-${step}`);
    }

    function updateFilterCounts(root, stages) {
        const items = (stages || []).flatMap((st) => st.items || []);
        const counts = {
            all: items.length,
            pending: items.filter((it) => !it.is_completed).length,
            required: items.filter((it) => Boolean(it.is_required) && !it.is_completed).length,
        };
        Object.entries(counts).forEach(([mode, val]) => {
            const el = root.querySelector(`[data-chk-filter-count="${mode}"]`);
            if (el) el.textContent = String(val);
        });
    }

    function syncRelatedTab(state, uiState) {
        const relRoot = globalThis.document?.getElementById("ammonly-checklist-rel-tab");
        const relations = Array.isArray(state?.relations) ? state.relations : [];
        const completedCnt = relations.filter((r) => Boolean(r.is_completed)).length;
        const tabBtnBadge = globalThis.document?.querySelector("#tab-btn-related_checklist .badge");
        if (tabBtnBadge) tabBtnBadge.textContent = String(relations.length);
        if (!relRoot) return;
        const setTxt = (sel, val) => { const el = relRoot.querySelector(sel); if (el) el.textContent = String(val); };
        setTxt('[data-chk-rel-count="all"]', relations.length);
        setTxt('[data-chk-rel-count="completed"]', completedCnt);
        setTxt('[data-chk-rel-count="revoked"]', relations.length - completedCnt);
        const tbody = relRoot.querySelector("[data-chk-rel-tbody]");
        if (tbody && globalThis.AmmonlyChecklistRecordRenderers) {
            tbody.innerHTML = globalThis.AmmonlyChecklistRecordRenderers.renderRelationsTableRows(
                relations, uiState.relFilter, uiState.relSearch
            );
        }
    }

    function renderAlert(alertWrap, type, message, confirmStageValue) {
        if (!alertWrap) return;
        alertWrap.classList.toggle("d-none", !message);
        alertWrap.innerHTML = message
            ? globalThis.AmmonlyChecklistRecordRenderers.renderAlertBannerHtml(type, message, confirmStageValue) : "";
    }

    function renderProgressHeader(root, prog) {
        const total = Number(prog.total_count || 0);
        const done = Number(prog.completed_count || 0);
        const counterEl = root.querySelector("[data-chk-counter]");
        if (counterEl) {
            counterEl.textContent = `${done} / ${total}`;
            if (counterEl.classList.contains("engine-r360-count-circle")) {
                const isDone = total > 0 && done >= total;
                counterEl.classList.toggle("engine-r360-count-circle--success", isDone);
                counterEl.classList.toggle("engine-r360-count-circle--active", !isDone);
            }
        }
        const pct = Number(prog.percent || 0);
        const pctEl = root.querySelector("[data-chk-percent]");
        if (pctEl) pctEl.textContent = `${pct}%`;
        root.querySelector("[data-chk-progressbar]")?.setAttribute("aria-valuenow", String(pct));
        updateProgressBarWidth(root.querySelector("[data-chk-progress-fill]"), pct);
    }

    function renderStageControls(root, state, cur, nxt, canUpdate, R) {
        const dotEl = root.querySelector("[data-chk-stage-dot]");
        const safeColor = R.sanitizeColorToken ? R.sanitizeColorToken(cur.color) : "secondary";
        if (dotEl) dotEl.className = `chk-stage-dot bg-${safeColor}`;

        const stageLbl = root.querySelector("[data-chk-stage-label]");
        if (stageLbl) stageLbl.textContent = cur.label || t("Open", "Open");

        const stepperEl = root.querySelector("[data-chk-stepper]");
        if (stepperEl && R.renderStageStepper) {
            stepperEl.innerHTML = R.renderStageStepper(state.stages || [], cur.value);
        }

        const nextBtn = root.querySelector('[data-chk-action="advance-next-stage"]');
        if (nextBtn) {
            const showNext = Boolean(state.can_advance_current_stage && canUpdate && nxt);
            nextBtn.classList.toggle("d-none", !showNext);
            nextBtn.dataset.stageValue = nxt?.value || "";
            const nextTxt = root.querySelector("[data-chk-next-stage-text]");
            if (nextTxt && nxt) nextTxt.textContent = nxt.label;
        }

        const menuEl = root.querySelector("[data-chk-stage-menu]");
        if (menuEl) menuEl.innerHTML = R.renderStageMenuOptions(state.stage_options || [], cur.value);
    }

    function renderStagesBodyHtml(stages, curVal, uiState, canUpdate, isCurrentStageOnly, R) {
        if (isCurrentStageOnly && R.renderCurrentStageItems) {
            return R.renderCurrentStageItems(stages, curVal, uiState, canUpdate);
        }
        return stages.map((st) => R.renderStageAccordion(st, uiState, canUpdate)).join("");
    }

    function renderWidget(root, state, uiState) {
        const R = globalThis.AmmonlyChecklistRecordRenderers;
        if (!root || !state || !R) return;

        const cur = state.current_stage || {};
        const curVal = String(cur.value || "");
        const canUpdate = Boolean(state.can_update_record);
        const isCurrentOnly = root.dataset?.chkMode === "current-stage";
        if (curVal && curVal !== uiState.lastStageValue) {
            uiState.openStages.add(curVal);
            uiState.lastStageValue = curVal;
        }
        const stages = state.stages || [];
        const effectiveProg = isCurrentOnly && R.resolveCurrentStageProgress
            ? R.resolveCurrentStageProgress(state, curVal)
            : (state.progress || {});
        if (isCurrentOnly) root.classList.toggle("d-none", Number(effectiveProg.total_count || 0) === 0);
        renderProgressHeader(root, effectiveProg);
        renderStageControls(root, state, cur, state.next_stage || null, canUpdate, R);
        updateFilterCounts(root, stages);

        const stagesList = root.querySelector("[data-chk-stages-list]");
        if (stagesList) {
            stagesList.innerHTML = renderStagesBodyHtml(stages, curVal, uiState, canUpdate, isCurrentOnly, R);
        }
        syncRelatedTab(state, uiState);
    }

    function locateItemInWidget(root, currentState, uiState, targetItemId) {
        if (!targetItemId) return;
        uiState.filterMode = "all";
        root.querySelectorAll("[data-chk-filter]").forEach((b) => {
            b.classList.toggle("active", b.dataset.chkFilter === "all");
        });
        (currentState.stages || []).forEach((st) => {
            if ((st.items || []).some((it) => Number(it.id) === targetItemId)) uiState.openStages.add(String(st.value));
        });
        renderWidget(root, currentState, uiState);
        const row = root.querySelector(`[data-chk-item-row="${targetItemId}"]`);
        if (row) {
            row.classList.add("is-highlighted");
            row.scrollIntoView?.({ behavior: "smooth", block: "nearest" });
            row.querySelector?.("[data-chk-toggle]")?.focus?.();
            setTimeout(() => row.classList.remove("is-highlighted"), 1600);
        }
    }

    function bindRelatedTabControls(root, getCurrentState, uiState) {
        const relRoot = globalThis.document?.getElementById("ammonly-checklist-rel-tab");
        if (!relRoot) return;
        relRoot.addEventListener("click", (ev) => {
            const locateBtn = ev.target.closest("[data-chk-rel-locate]");
            if (locateBtn) {
                locateItemInWidget(root, getCurrentState(), uiState, Number(locateBtn.dataset.chkRelLocate || 0));
                return;
            }
            const btn = ev.target.closest("[data-chk-rel-filter]");
            if (!btn) return;
            uiState.relFilter = btn.dataset.chkRelFilter || "all";
            relRoot.querySelectorAll("[data-chk-rel-filter]").forEach((b) => b.classList.toggle("active", b === btn));
            syncRelatedTab(getCurrentState(), uiState);
        });
        relRoot.querySelector("[data-chk-rel-search]")?.addEventListener("input", (ev) => {
            uiState.relSearch = ev.target.value || "";
            syncRelatedTab(getCurrentState(), uiState);
        });
    }

    function mountWidget(root) {
        if (!root || root.dataset.chkMounted === "1") return;
        root.dataset.chkMounted = "1";

        const moduleName = root.dataset.module || "";
        const recordId = Number(root.dataset.recordId || 0);
        const tier = root.dataset.tier || "";
        const alertWrap = root.querySelector("[data-chk-alert-wrap]");
        let currentState = parseInitialState(root.dataset.initialState) || { stages: [], relations: [] };
        const uiState = {
            filterMode: "all", relFilter: "all", relSearch: "",
            lastStageValue: String(currentState?.current_stage?.value || ""),
            openStages: new Set(currentState?.current_stage?.value ? [String(currentState.current_stage.value)] : []),
            openHints: new Set(), openNotes: new Set(),
        };

        renderWidget(root, currentState, uiState);

        async function requestStageChange(targetStageValue, confirmWarnings) {
            if (!targetStageValue || !currentState.stage_field) return;
            const payload = {
                stage_field: currentState.stage_field, stage_value: targetStageValue,
                confirm_warnings: Boolean(confirmWarnings), tier: tier || undefined,
            };
            const url = `/api/v1/engine/${encodeURIComponent(moduleName)}/${recordId}/checklist/stage`;
            const res = await sendJsonRequest(url, "PATCH", payload);
            if (!res.ok) {
                renderAlert(alertWrap, "danger", extractApiErrorMessage(res.json), null);
                return;
            }
            const data = res.json?.data || {};
            if (data.requires_confirmation) {
                const names = (data.warning_items || []).map((w) => w.name).join(", ");
                const warnTxt = `${t("Recommended items pending", "Recommended items pending")}: ${names}`;
                renderAlert(alertWrap, "warning", warnTxt, targetStageValue);
                return;
            }
            renderAlert(alertWrap, "info", "", null);
            if (data.checklist) {
                currentState = data.checklist;
                renderWidget(root, currentState, uiState);
                announceStatus(root, currentState.current_stage?.label || "");
                globalThis.document?.dispatchEvent(new CustomEvent("ammonly:checklist:updated", {
                    detail: { module: moduleName, recordId, state: currentState },
                }));
            }
        }

        async function saveItemNote(itemId) {
            const noteInput = root.querySelector(`[data-note-input="${itemId}"]`);
            const url = `/api/v1/engine/${encodeURIComponent(moduleName)}/${recordId}/checklist/${itemId}/note`;
            const res = await sendJsonRequest(url, "PATCH", {
                note: noteInput ? noteInput.value : "", tier: tier || undefined,
            });
            if (!res.ok || !res.json?.data) {
                renderAlert(alertWrap, "danger", extractApiErrorMessage(res.json), null);
                return;
            }
            uiState.openNotes.delete(itemId);
            currentState = res.json.data;
            renderWidget(root, currentState, uiState);
        }

        function locateItem(id) { locateItemInWidget(root, currentState, uiState, id); }
        const actionHandlers = {
            "toggle-hint": (el, ev) => {
                ev.stopPropagation();
                toggleSetEntry(uiState.openHints, el.dataset.hintKey || "");
                renderWidget(root, currentState, uiState);
            },
            "toggle-stage": (el) => {
                toggleSetEntry(uiState.openStages, el.dataset.stageValue || "");
                renderWidget(root, currentState, uiState);
            },
            "jump-stage": (el) => {
                const stg = el.dataset.stageValue || "";
                uiState.openStages.add(stg);
                renderWidget(root, currentState, uiState);
                root.querySelector(`[data-stage-group="${stg}"]`)?.scrollIntoView?.({ behavior: "smooth" });
            },
            "toggle-all-stages": () => {
                const allKeys = (currentState.stages || []).map((s) => String(s.value));
                if (uiState.openStages.size >= allKeys.length) uiState.openStages.clear();
                else allKeys.forEach((k) => uiState.openStages.add(k));
                renderWidget(root, currentState, uiState);
            },
            "toggle-note": (el) => {
                const id = Number(el.dataset.itemId || 0);
                toggleSetEntry(uiState.openNotes, id);
                renderWidget(root, currentState, uiState);
                if (uiState.openNotes.has(id)) root.querySelector(`[data-note-input="${id}"]`)?.focus?.();
            },
            "save-note": (el) => saveItemNote(Number(el.dataset.itemId || 0)),
            "advance-next-stage": (el) => requestStageChange(el.dataset.stageValue || "", false),
            "select-stage": (el) => requestStageChange(el.dataset.stageValue || "", false),
            "confirm-stage": (el) => requestStageChange(el.dataset.stageValue || "", true),
            "dismiss-alert": () => renderAlert(alertWrap, "info", "", null),
            "open-related-tab": () => {
                const tabBtn = globalThis.document?.getElementById("tab-btn-related_checklist");
                tabBtn?.click();
                tabBtn?.scrollIntoView?.({ behavior: "smooth", block: "nearest" });
            },
            "focus-prereq": (el) => locateItem(Number(el.dataset.prereqId || 0)),
        };

        root.addEventListener("change", async (event) => {
            const checkbox = event.target.closest("[data-chk-toggle]");
            if (!checkbox) return;
            const chkId = Number(checkbox.dataset.chkToggle || 0);
            const completed = Boolean(checkbox.checked);
            checkbox.disabled = true;
            const res = await sendJsonRequest(
                `/api/v1/engine/${encodeURIComponent(moduleName)}/${recordId}/checklist/${chkId}/toggle`,
                "POST",
                { completed, tier: tier || undefined }
            );
            if (!res.ok) {
                checkbox.checked = !completed;
                checkbox.disabled = false;
                renderAlert(alertWrap, "danger", extractApiErrorMessage(res.json), null);
                return;
            }
            renderAlert(alertWrap, "info", "", null);
            currentState = res.json?.data || currentState;
            renderWidget(root, currentState, uiState);
            announceStatus(root, completed ? t("Completed", "Completed") : t("Undone", "Undone"));
        });

        root.addEventListener("keydown", async (event) => {
            const noteInput = event.target?.closest?.("[data-note-input]");
            if (!noteInput) return;
            const id = Number(noteInput.dataset.noteInput || 0);
            if ((event.ctrlKey || event.metaKey) && event.key === "Enter") {
                event.preventDefault();
                await saveItemNote(id);
            } else if (event.key === "Escape") {
                event.preventDefault();
                uiState.openNotes.delete(id);
                renderWidget(root, currentState, uiState);
            }
        });

        root.addEventListener("click", async (event) => {
            const filterBtn = event.target.closest("[data-chk-filter]");
            if (filterBtn) {
                uiState.filterMode = filterBtn.dataset.chkFilter || "all";
                root.querySelectorAll("[data-chk-filter]").forEach((b) => {
                    b.classList.toggle("active", b === filterBtn);
                });
                renderWidget(root, currentState, uiState);
                return;
            }
            const actionEl = event.target.closest("[data-chk-action]");
            const handler = actionEl ? actionHandlers[actionEl.dataset.chkAction] : null;
            if (handler) await handler(actionEl, event);
        });

        bindRelatedTabControls(root, () => currentState, uiState);
    }

    function initAll() {
        const root = globalThis.document?.getElementById("ammonly-checklist-widget");
        if (root) mountWidget(root);
    }

    if (globalThis.document?.readyState === "loading") {
        globalThis.document.addEventListener("DOMContentLoaded", initAll);
    } else if (globalThis.document) initAll();
    globalThis.document?.addEventListener?.("htmx:afterSwap", initAll);
    globalThis.document?.addEventListener?.("amm:surfaceSwapped", initAll);

    globalThis.AmmonlyChecklistWidget = {
        mountWidget, extractApiErrorMessage, parseInitialState, renderWidget, syncRelatedTab,
    };
})();
