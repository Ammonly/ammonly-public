/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/workflows/workflows-manager.js
 * @description Configuration & Execution Controller for module `workflows` (`#65`).
 */
(() => {
    const POLL_INTERVAL_MS = 2000;
    const VALID_PANES = new Set(["summary", "canvas", "monitor", "wizard"]);
    const MODE_BTN_CLASSES = { disabled: "btn-secondary", manual: "btn-primary", automatic: "btn-success" };
    let currentWorkflowId = 0;
    let activePane = "summary";
    let isInitialized = false;
    let picker = null;
    let pollTimer = null;
    let currentCapabilities = { can_change_mode: false, can_execute: false, can_abort: false };
    let currentMode = "automatic";
    let currentActiveRun = null;

    const byId = (id) => document.getElementById(id);
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const notify = (type, msg) => globalThis.showToast?.(type, msg);
    const getCsrfToken = () => (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || "";

    function prefixApiUrl(url) {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(url);
        }
        let base = String(
            byId("view-tree-container-workflows")?.dataset?.basePath || document.body?.dataset?.basePath || ""
        );
        while (base.endsWith("/")) base = base.slice(0, -1);
        return (!base || url.startsWith(base + "/")) ? url : base + url;
    }

    async function apiJson(url, method = "GET", body = null, extraHeaders = {}) {
        const csrf = getCsrfToken();
        const headers = {
            "Accept": "application/json",
            ...(csrf ? { "X-CSRF-Token": csrf } : {}),
            ...(body !== null ? { "Content-Type": "application/json" } : {}),
            ...extraHeaders,
        };
        const payload = body !== null ? JSON.stringify(body) : undefined;
        const res = await globalThis.AmmonlyApiClient.raw(prefixApiUrl(url), { method, headers, body: payload });
        return { ok: res.ok, status: res.status, json: await res.json().catch(() => ({})) };
    }

    const isRecordViewMode = () => byId("view-tree-container-workflows")?.dataset?.recordViewMode === "1";

    function resolveInitialQueryParams() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const fallbackId = byId("view-tree-container-workflows")?.dataset?.recordId || "0";
        const wfId = Number.parseInt(params.get("workflow_id") || params.get("record_id") || fallbackId, 10);
        const pane = params.get("wf_tab") || "summary";
        return { workflowId: Number.isNaN(wfId) ? 0 : wfId, pane: VALID_PANES.has(pane) ? pane : "summary" };
    }

    function showLoading(show) {
        byId("workflows-loading-spinner")?.classList.toggle("d-none", !show);
        byId("workflows-manager-panes")?.classList.toggle("opacity-50", show);
    }

    function showEmptyState(isEmpty) {
        byId("workflows-empty-state")?.classList.toggle("d-none", !isEmpty);
        byId("workflows-manager-panes")?.classList.toggle("d-none", isEmpty && activePane !== "wizard");
    }

    function updateHeaderLinks(workflowId) {
        const recordBtn = byId("btn-workflows-open-record");
        const container = byId("view-tree-container-workflows");
        if (!recordBtn || !container) { return; }
        const routeUrl = container.dataset.routeUrl || "/automation/workflows";
        const hasId = workflowId > 0;
        if (hasId) { recordBtn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(workflowId))}`); }
        recordBtn.classList.toggle("d-none", !hasId);
        recordBtn.classList.toggle("d-inline-flex", hasId);
    }

    function renderExecutionModeButtons(mode, canChange) {
        currentMode = mode || "automatic";
        const group = byId("wf-exec-mode-group");
        if (!group) { return; }
        group.title = canChange
            ? ""
            : "Read-only: your profile or access scope does not permit changing workflow execution mode";
        group.querySelectorAll(".js-wf-exec-mode-btn").forEach((btn) => {
            const m = btn.dataset.mode || "";
            const isSelected = m === currentMode;
            btn.disabled = !canChange || currentWorkflowId <= 0;
            btn.classList.remove("btn-secondary", "btn-primary", "btn-success", "btn-outline-secondary");
            btn.classList.add(isSelected ? (MODE_BTN_CLASSES[m] || "btn-primary") : "btn-outline-secondary");
            btn.setAttribute("aria-pressed", isSelected ? "true" : "false");
        });
    }

    function formatElapsedSeconds(seconds) {
        const sec = Math.max(0, Number(seconds || 0));
        return `${String(Math.floor(sec / 60)).padStart(2, "0")}:${String(sec % 60).padStart(2, "0")}`;
    }

    function resolveRunButtonTitle(canExecute) {
        if (currentMode === "disabled") {
            return "Switch mode to Manual or Auto before running";
        }
        return canExecute ? "Run workflow now" : "Insufficient permissions to execute workflow";
    }

    function updateActiveRunBadge(isRunning, isStale) {
        const badge = byId("wf-active-run-badge");
        const badgeTxt = byId("wf-active-run-text");
        if (!badge || !badgeTxt) { return; }
        const tone = isStale ? "bg-warning-lt text-warning" : "bg-azure-lt text-azure";
        badge.className = `badge ${tone} ${isRunning ? "d-inline-flex" : "d-none"} align-items-center gap-1 py-1 px-2`;
        if (isRunning) {
            const step = currentActiveRun.progress_step || currentActiveRun.status || "running";
            const elapsed = formatElapsedSeconds(currentActiveRun.elapsed_sec);
            badgeTxt.textContent = isStale ? `Unresponsive (${elapsed}) · ${step}` : `${elapsed} · ${step}`;
        }
    }
    function updateAbortButton(isRunning, canAbort, isStale) {
        const abortBtn = byId("btn-wf-abort-run");
        if (!abortBtn) { return; }
        const showAbort = isRunning && canAbort;
        abortBtn.classList.toggle("d-none", !showAbort);
        abortBtn.classList.toggle("d-inline-flex", showAbort);
        const abortLbl = byId("wf-abort-btn-label");
        if (abortLbl) { abortLbl.textContent = isStale ? "Force Abort" : "Abort"; }
    }
    function renderRunAndAbortControls(activeRun, capabilities) {
        currentActiveRun = activeRun || null;
        const hasExecCap = Boolean(capabilities?.can_execute);
        const canExec = hasExecCap && currentMode !== "disabled" && currentWorkflowId > 0;
        const canAbort = Boolean(capabilities?.can_abort) && currentWorkflowId > 0;
        const isRunning = Boolean(currentActiveRun?.id);
        const isStale = Boolean(currentActiveRun?.is_stale);
        const runBtn = byId("btn-wf-run-now");
        const optBtn = byId("btn-wf-run-options");
        if (runBtn) { runBtn.disabled = !canExec || isRunning; runBtn.title = resolveRunButtonTitle(hasExecCap); }
        if (optBtn) { optBtn.disabled = !canExec || isRunning; }
        updateActiveRunBadge(isRunning, isStale);
        updateAbortButton(isRunning, canAbort, isStale);
        syncStatusPolling(isRunning);
    }

    function syncStatusPolling(shouldPoll) {
        if (!shouldPoll) {
            if (pollTimer !== null) { clearInterval(pollTimer); pollTimer = null; }
            return;
        }
        if (pollTimer !== null) { return; }
        pollTimer = setInterval(async () => {
            if (globalThis.AmmonlyUtils?.isSessionExpired?.()) { syncStatusPolling(false); return; }
            if (currentWorkflowId <= 0) { return; }
            const { ok, status, json } = await apiJson(
                `/api/v1/workflows/${currentWorkflowId}/status`,
                "GET",
                null,
                { "X-Ammonly-Session-Touch": "passive" }
            );
            if (status === 401 || status === 403) { syncStatusPolling(false); return; }
            if (!ok || !json?.data) { return; }
            currentCapabilities = json.data.capabilities || currentCapabilities;
            renderExecutionModeButtons(json.data.execution_mode || currentMode, currentCapabilities.can_change_mode);
            renderRunAndAbortControls(json.data.active_run || null, currentCapabilities);
            if (!json.data.active_run) {
                globalThis.AmmonlyWorkflowSuite?.refreshSummary?.();
                globalThis.AmmonlyWorkflowSuite?.refreshMonitor?.();
            }
        }, POLL_INTERVAL_MS);
    }

    function applySummaryState(summaryData) {
        if (!summaryData) {
            return;
        }
        currentCapabilities = summaryData.capabilities || {
            can_change_mode: false, can_execute: false, can_abort: false,
        };
        const mode = summaryData.execution_mode || (summaryData.is_active ? "automatic" : "disabled");
        renderExecutionModeButtons(mode, Boolean(currentCapabilities.can_change_mode));
        renderRunAndAbortControls(summaryData.active_run || null, currentCapabilities);
        picker?.syncRecordMetadata?.(summaryData);
    }

    function syncUrlQueryState() {
        try {
            const url = new URL(globalThis.location.href);
            if (!isRecordViewMode() && currentWorkflowId > 0) {
                url.searchParams.set("workflow_id", String(currentWorkflowId));
                url.searchParams.set("record_id", String(currentWorkflowId));
            }
            if (activePane && activePane !== "summary") {
                url.searchParams.set("wf_tab", activePane);
            } else {
                url.searchParams.delete("wf_tab");
            }
            globalThis.history?.replaceState?.(null, "", url.toString());
        } catch (err) {
            globalThis.console?.debug?.("Workflow URL state sync skipped:", err);
        }
    }

    function switchPane(paneName) {
        activePane = paneName;
        document.querySelectorAll(".js-wf-mgr-tab").forEach((btn) => {
            const isActive = btn.dataset.wfPane === paneName;
            btn.classList.toggle("btn-primary", isActive);
            btn.classList.toggle("btn-ghost-secondary", !isActive);
            btn.setAttribute("aria-selected", isActive ? "true" : "false");
        });
        document.querySelectorAll(".js-wf-mgr-pane").forEach((pane) => {
            pane.classList.toggle("d-none", pane.id !== `wf-mgr-pane-${paneName}`);
        });

        if (paneName === "wizard") {
            byId("workflows-empty-state")?.classList.add("d-none");
            byId("workflows-manager-panes")?.classList.remove("d-none");
            globalThis.AmmonlyWorkflowSuite?.bootAll?.();
        } else if ((picker?.getItemsCount?.() ?? 0) === 0 && currentWorkflowId <= 0) {
            showEmptyState(true);
        } else if (
            paneName === "canvas"
            && currentWorkflowId > 0
            && !(
                globalThis.AmmonlyWorkflowEditor?.getLoadedWorkflowId?.() === currentWorkflowId
                && globalThis.AmmonlyWorkflowEditor?.hasUnsavedChanges?.()
            )
        ) {
            globalThis.AmmonlyWorkflowEditor?.loadWorkflowGraph?.(currentWorkflowId);
        }
        syncUrlQueryState();
    }

    async function selectWorkflow(workflowId) {
        const id = Number.parseInt(String(workflowId || "0"), 10);
        if (id <= 0) {
            updateHeaderLinks(0);
            return;
        }
        if (currentWorkflowId > 0 && globalThis.AmmonlyWorkflowEditor?.hasUnsavedChanges?.()) {
            const askConfirm = globalThis.AmmonlyModal?.confirm || globalThis.AmmonlyUtils?.confirm;
            const ok = askConfirm
                ? await askConfirm(__t("You have unsaved workflow changes. Discard them and switch?"))
                : true;
            if (!ok) {
                return;
            }
        }
        currentWorkflowId = id;
        updateHeaderLinks(id);
        syncUrlQueryState();
        showEmptyState(false);
        showLoading(true);
        try {
            await Promise.all([
                globalThis.AmmonlyWorkflowSuite?.loadWorkflow?.(id),
                globalThis.AmmonlyWorkflowEditor?.loadWorkflowGraph?.(id),
            ]);
        } finally {
            showLoading(false);
        }
    }

    async function handleModeClick(targetMode) {
        if (currentWorkflowId <= 0 || !currentCapabilities.can_change_mode || targetMode === currentMode) {
            return;
        }
        const { ok, json } = await apiJson(
            `/api/v1/workflows/${currentWorkflowId}/mode`,
            "PATCH",
            { execution_mode: targetMode }
        );
        if (!ok) {
            const fb = "Failed to update execution mode.";
            notify("danger", globalThis.AmmonlyApiClient.extractError(json, fb));
            return;
        }
        renderExecutionModeButtons(targetMode, true);
        renderRunAndAbortControls(currentActiveRun, currentCapabilities);
        picker?.syncRecordMetadata?.({
            workflow_id: currentWorkflowId,
            name: byId("wf-cmd-picker-label")?.textContent?.replace(/^#\d+\s*/, "") || "Workflow",
            execution_mode: targetMode,
            is_active: targetMode !== "disabled",
        });
        notify("success", `Execution mode updated to ${targetMode}.`);
    }

    async function triggerManualRun(options = {}) {
        if (currentWorkflowId <= 0) {
            return;
        }
        renderRunAndAbortControls(
            { id: -1, status: "starting", progress_step: "dispatching", elapsed_sec: 0 },
            currentCapabilities
        );
        const { ok, json } = await apiJson(`/api/v1/workflows/${currentWorkflowId}/run`, "POST", options);
        renderRunAndAbortControls(null, currentCapabilities);
        if (!ok) {
            notify("danger", globalThis.AmmonlyApiClient.extractError(json, "Workflow execution failed."));
            return;
        }
        notify("success", options.dry_run ? "Dry-run completed successfully." : "Workflow executed successfully.");
        await Promise.all([
            globalThis.AmmonlyWorkflowSuite?.refreshSummary?.(),
            globalThis.AmmonlyWorkflowSuite?.refreshMonitor?.(),
        ]);
    }

    async function triggerAbortRun() {
        if (currentWorkflowId <= 0 || !currentActiveRun) {
            return;
        }
        const force = Boolean(currentActiveRun.is_stale);
        const { ok, json } = await apiJson(`/api/v1/workflows/${currentWorkflowId}/abort`, "POST", { force });
        if (!ok) {
            notify("danger", globalThis.AmmonlyApiClient.extractError(json, "Failed to request workflow abort."));
            return;
        }
        const finalStatus = json?.data?.status || "abort_requested";
        notify("warning", finalStatus === "aborted" ? "Workflow run aborted and unlocked." : "Abort signal sent.");
        if (finalStatus === "aborted") {
            renderRunAndAbortControls(null, currentCapabilities);
            globalThis.AmmonlyWorkflowSuite?.refreshSummary?.();
            globalThis.AmmonlyWorkflowSuite?.refreshMonitor?.();
        }
    }

    function bindEvents() {
        document.querySelectorAll(".js-wf-mgr-tab").forEach((btn) => {
            btn.addEventListener("click", () => switchPane(btn.dataset.wfPane || "summary"));
        });
        document.querySelectorAll(".js-wf-exec-mode-btn").forEach((btn) => {
            btn.addEventListener("click", () => handleModeClick(btn.dataset.mode || "automatic"));
        });
        byId("btn-wf-run-now")?.addEventListener("click", () => triggerManualRun({ dry_run: false }));
        byId("btn-wf-run-dry")?.addEventListener("click", () => triggerManualRun({ dry_run: true }));
        byId("btn-wf-run-for-record")?.addEventListener("click", () => {
            const recId = Number.parseInt(byId("wf-run-target-record-id")?.value || "0", 10);
            triggerManualRun({ dry_run: false, record_id: recId > 0 ? recId : null });
        });
        byId("btn-wf-abort-run")?.addEventListener("click", triggerAbortRun);
        byId("btn-workflows-refresh")?.addEventListener("click", () => reloadCatalog(currentWorkflowId));
        byId("btn-workflows-empty-open-wizard")?.addEventListener("click", () => switchPane("wizard"));
    }

    async function reloadCatalog(preferredId = 0) {
        if (isRecordViewMode()) {
            const rawRec = byId("view-tree-container-workflows")?.dataset?.recordId || "0";
            const recId = preferredId || Number.parseInt(rawRec, 10);
            if (recId > 0) { await selectWorkflow(recId); }
            return;
        }
        showLoading(true);
        try {
            const chosenId = (await picker?.loadInitial?.(preferredId)) || 0;
            if (chosenId > 0) {
                await selectWorkflow(chosenId);
            } else {
                updateHeaderLinks(0);
                showEmptyState(true);
            }
        } finally {
            showLoading(false);
        }
    }

    async function init() {
        const container = byId("view-tree-container-workflows");
        if (!container) { return; }
        const initial = resolveInitialQueryParams();
        if (!isInitialized) {
            isInitialized = true;
            picker = globalThis.AmmonlyWorkflowCommandPicker?.createPickerController?.({
                onSelect: (wfId) => selectWorkflow(wfId),
            }) || null;
            picker?.bindEvents?.();
            bindEvents();
            switchPane(initial.pane);
            await reloadCatalog(initial.workflowId);
            return;
        }
        if (initial.workflowId > 0 && initial.workflowId !== currentWorkflowId) {
            await selectWorkflow(initial.workflowId);
        }
    }

    globalThis.AmmonlyWorkflowsManager = { init, reload: reloadCatalog, selectWorkflow, switchPane, applySummaryState };
    document.addEventListener("DOMContentLoaded", () => {
        const container = byId("view-tree-container-workflows");
        if (container && !container.classList.contains("d-none")) { init(); }
    });
})();
