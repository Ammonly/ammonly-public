/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Workflow Visual DAG Graph Editor Controller.
 *
 * Integrates Drawflow library into Ammonly detail view, providing node creation,
 * conditional branching, offcanvas parameter inspection, and full-screen mode.
 *
 * @package public/assets/js/workflow
 */
(function initWorkflowEditor() {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const notify = (type, msg) => globalThis.showToast?.(type, msg);
    let editor = null;
    let selectedNodeId = null;
    let loadedWorkflowId = 0;
    let isDirty = false;
    let isImporting = false;
    let loadFailed = false;

    const markDirty = () => { if (!isImporting) isDirty = true; };
    const setSaveEnabled = (enabled) => {
        const btn = document.getElementById("btn-wf-save-graph");
        if (btn) btn.disabled = !enabled;
    };
    const extractErrorMessage = (json, fallback) => {
        const paramMsg = Array.isArray(json?.invalid_params) && json.invalid_params[0]?.reason;
        return String(json?.detail || json?.error?.message || json?.message || paramMsg || fallback);
    };

    function setupEditor() {
        if (editor) return;
        const container = document.getElementById("drawflow-canvas");
        if (!container || typeof globalThis.Drawflow !== "function") return;
        editor = new globalThis.Drawflow(container);
        editor.reroute = true;
        editor.curvature = 0.5;
        editor.reroute_fix_curvature = true;
        editor.start();
        loadedWorkflowId = Number.parseInt(container.dataset.workflowId || "0", 10) || 0;
        loadInitialGraph(container.dataset.graphData || "");
        bindCanvasEvents();
        bindToolbarEvents();
        globalThis.addEventListener?.("beforeunload", (ev) => {
            if (!isDirty) return;
            ev.preventDefault();
            ev.returnValue = "";
        });
    }

    /** Loads existing graph JSON or instantiates a default trigger node. */
    function loadInitialGraph(rawJson) {
        isImporting = true;
        try {
            if (rawJson && rawJson.trim() !== "" && rawJson !== "{}" && rawJson !== "null") {
                let parsed = JSON.parse(rawJson);
                if (typeof parsed === "string") parsed = JSON.parse(parsed);
                if (parsed?.drawflow) {
                    editor.import(parsed);
                    isDirty = false;
                    return;
                }
            }
            globalThis.AmmonlyWorkflowNodes?.renderDefaultTrigger(editor);
            isDirty = false;
        } catch (err) {
            console.error("Failed to parse workflow graph JSON:", err);
            globalThis.AmmonlyWorkflowNodes?.renderDefaultTrigger(editor);
            isDirty = false;
        } finally {
            isImporting = false;
        }
    }

    function bindCanvasEvents() {
        editor.on("nodeSelected", (id) => { selectedNodeId = id; openNodeInspector(id); });
        editor.on("nodeUnselected", () => { selectedNodeId = null; });
        ["nodeCreated", "nodeRemoved", "nodeMoved", "connectionCreated", "connectionRemoved"]
            .forEach((evt) => editor.on(evt, markDirty));

        const inputIds = [
            "inspector-field-key", "inspector-operator", "inspector-value",
            "inspector-template-code", "inspector-recipient", "inspector-language-code",
            "inspector-pending-status", "inspector-offset-hours", "inspector-delay-unit",
            "inspector-comment-body", "inspector-convert-source", "inspector-convert-target",
            "inspector-convert-mark-source", "inspector-convert-recalc-prices",
        ];
        for (const id of inputIds) {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener("input", syncActiveNodeData);
                el.addEventListener("change", syncActiveNodeData);
            }
        }
    }

    function syncEmailTemplateNodeData(node) {
        const tplEl = document.getElementById("inspector-template-code");
        if (!tplEl || node.name !== "action_send_email_template") {
            return;
        }
        const recEl = document.getElementById("inspector-recipient");
        const langEl = document.getElementById("inspector-language-code");
        node.data.template_code = tplEl.value;
        node.data.recipient = recEl ? recEl.value : "requester";
        node.data.language_code = langEl ? langEl.value : "";
    }

    function syncTimerNodeData(node) {
        const pendEl = document.getElementById("inspector-pending-status");
        const hrsEl = document.getElementById("inspector-offset-hours");
        const unitEl = document.getElementById("inspector-delay-unit");
        if (pendEl && (node.name === "action_set_pending_timer" || node.name === "action_pause_resume_sla")) {
            node.data.pending_status = pendEl.value;
            node.data.mode = pendEl.value === "resume" ? "resume" : "pause";
            node.data.offset_hours = hrsEl ? Number.parseInt(hrsEl.value || "24", 10) : 24;
        }
        if (hrsEl && node.name === "node_delay_timer") {
            node.data.delay_amount = Number.parseInt(hrsEl.value || "24", 10);
            node.data.delay_unit = unitEl ? unitEl.value : "hours";
        }
    }

    function syncCommentNodeData(node) {
        const bodyEl = document.getElementById("inspector-comment-body");
        if (bodyEl && (node.name === "action_create_comment" || node.name === "action_send_notification")) {
            node.data.body = bodyEl.value.trim();
            node.data.message = node.data.body;
        }
    }

    function syncConvertRecordNodeData(node) {
        if (node.name !== "action_convert_record") return;
        const srcEl = document.getElementById("inspector-convert-source");
        const dstEl = document.getElementById("inspector-convert-target");
        const markEl = document.getElementById("inspector-convert-mark-source");
        const recalcEl = document.getElementById("inspector-convert-recalc-prices");
        if (srcEl) node.data.source_module = srcEl.value.trim();
        if (dstEl) node.data.target_module = dstEl.value.trim();
        if (markEl) node.data.mark_source_converted = Boolean(markEl.checked);
        if (recalcEl) node.data.recalculate_catalog_prices = Boolean(recalcEl.checked);
    }

    function formatNodeSubtitleText(node) {
        if (node.name === "action_abort") return node.data.error_message || __t("Abort transaction");
        if (node.name === "action_convert_record") {
            return `${node.data.source_module || "source"} -> ${node.data.target_module || "target"}`;
        }
        if (node.name === "action_send_email_template") {
            return `${node.data.template_code} (${node.data.language_code || "auto"})`;
        }
        if (node.name === "action_set_pending_timer") {
            return `${node.data.pending_status} (+${node.data.offset_hours}h)`;
        }
        if (node.name === "node_delay_timer") return `+${node.data.delay_amount} ${node.data.delay_unit}`;
        return `${node.data.field_key || "field"} ${node.data.operator} ${node.data.value}`;
    }

    function syncActiveNodeData() {
        const node = selectedNodeId ? editor.getNodeFromId(selectedNodeId) : null;
        if (!node) {
            return;
        }
        const opEl = document.getElementById("inspector-operator");
        const valEl = document.getElementById("inspector-value");
        const fieldEl = document.getElementById("inspector-field-key");
        const valText = valEl ? valEl.value.trim() : "";

        if (node.name === "action_abort") {
            node.data.error_message = valText;
        } else if (node.name !== "action_convert_record") {
            node.data.field_key = fieldEl ? fieldEl.value.trim() : "";
            node.data.operator = opEl ? opEl.value : "equals";
            node.data.value = valText;
            node.data.field_value = valText;
        }
        syncEmailTemplateNodeData(node);
        syncTimerNodeData(node);
        syncCommentNodeData(node);
        syncConvertRecordNodeData(node);
        markDirty();

        const nodeKey = node.id ?? selectedNodeId;
        const subtitleEl = document.getElementById(`node-subtitle-${nodeKey}`)
            || document.querySelector(`#node-${nodeKey} .workflow-node-subtitle`);
        if (subtitleEl) {
            subtitleEl.textContent = formatNodeSubtitleText(node);
        }
    }

    function bindToolbarEvents() {
        document.getElementById("btn-wf-fullscreen")?.addEventListener("click", toggleFullscreen);
        document.getElementById("btn-wf-zoom-in")?.addEventListener("click", () => editor.zoom_in());
        document.getElementById("btn-wf-zoom-out")?.addEventListener("click", () => editor.zoom_out());
        document.getElementById("btn-wf-zoom-reset")?.addEventListener("click", () => editor.zoom_reset());
        document.getElementById("btn-wf-save-graph")?.addEventListener("click", saveWorkflowGraph);
        globalThis.AmmonlyWorkflowNodes?.bindAddNodeButtons(editor);
    }

    function toggleFullscreen() {
        const wrapper = document.getElementById("workflow-canvas-container");
        const btn = document.getElementById("btn-wf-fullscreen");
        if (!wrapper || !btn) {
            return;
        }
        const isFullscreen = wrapper.classList.toggle("workflow-canvas-container--fullscreen");
        const icon = btn.querySelector("i");
        if (icon) {
            icon.className = isFullscreen ? "bi bi-fullscreen-exit" : "bi bi-arrows-fullscreen";
        }
    }

    function setInputValueIfPresent(id, value) {
        const el = document.getElementById(id);
        if (el) el.value = value;
    }

    function toggleInspectorSections(nodeName) {
        const isEmail = nodeName === "action_send_email_template";
        const isSlaOrPending = [
            "action_set_pending_timer", "action_pause_resume_sla", "node_delay_timer",
        ].includes(nodeName);
        const isBody = ["action_create_comment", "action_send_notification"].includes(nodeName);
        const isConvert = nodeName === "action_convert_record";
        const hideGeneric = isConvert
            || ["cadence_step", "action_cadence_step", "assign_round_robin", "action_assign_round_robin"]
                .includes(nodeName);
        const toggle = (sel, show) => document.querySelectorAll?.(sel)?.forEach((el) => {
            el.classList.toggle("d-none", !show);
        });
        toggle(".js-inspector-section-generic", !hideGeneric);
        toggle(".js-inspector-section-email", isEmail);
        toggle(".js-inspector-section-sla-pending", isSlaOrPending);
        toggle(".js-inspector-section-body", isBody);
        toggle(".js-inspector-section-convert", isConvert);
    }

    function populateInspectorSpecializedInputs(data) {
        if (data.template_code) setInputValueIfPresent("inspector-template-code", data.template_code);
        if (data.recipient) setInputValueIfPresent("inspector-recipient", data.recipient);
        setInputValueIfPresent("inspector-language-code", data.language_code || "");
        setInputValueIfPresent("inspector-pending-status", data.pending_status || data.mode || "pending_reminder");
        setInputValueIfPresent("inspector-offset-hours", String(data.offset_hours || data.delay_amount || 24));
        setInputValueIfPresent("inspector-delay-unit", data.delay_unit || "hours");
        setInputValueIfPresent("inspector-comment-body", data.body || data.message || "");
        setInputValueIfPresent("inspector-convert-source", data.source_module || "");
        setInputValueIfPresent("inspector-convert-target", data.target_module || "");
        const markEl = document.getElementById("inspector-convert-mark-source");
        const recalcEl = document.getElementById("inspector-convert-recalc-prices");
        if (markEl) markEl.checked = data.mark_source_converted !== false;
        if (recalcEl) recalcEl.checked = Boolean(data.recalculate_catalog_prices);
    }

    function openNodeInspector(id) {
        const nodeData = editor.getNodeFromId(id);
        const inspectorEl = nodeData ? document.getElementById("workflow-node-inspector") : null;
        if (!inspectorEl) return;
        const data = nodeData.data;
        const titleEl = document.getElementById("inspector-node-title");
        const typeEl = document.getElementById("inspector-node-type");
        if (titleEl) titleEl.textContent = data.title || nodeData.name;
        if (typeEl) typeEl.textContent = nodeData.name;
        setInputValueIfPresent("inspector-field-key", data.field_key || "");
        setInputValueIfPresent("inspector-operator", data.operator || "equals");
        const valueVal = nodeData.name === "action_abort"
            ? (data.error_message || "")
            : (data.value || data.field_value || data.error_message || "");
        setInputValueIfPresent("inspector-value", valueVal);
        toggleInspectorSections(nodeData.name);
        populateInspectorSpecializedInputs(data);
        globalThis.bootstrap?.Offcanvas?.getOrCreateInstance(inspectorEl).show();
    }

    function setButtonStateNodes(btn, iconTag, iconClass, label) {
        if (!btn) return;
        if (typeof document?.createElement !== "function" || typeof btn.replaceChildren !== "function") {
            btn.textContent = label;
            return;
        }
        const icon = document.createElement(iconTag);
        icon.className = iconClass;
        icon.setAttribute("aria-hidden", "true");
        const text = document.createElement("span");
        text.textContent = label;
        btn.replaceChildren(icon, text);
    }

    function finishSaveButtonState(btnSave, origLabel, isSuccess, reason) {
        if (!btnSave) return;
        if (isSuccess) {
            setButtonStateNodes(btnSave, "i", "bi bi-check2 me-1", __t("Saved!"));
        } else {
            btnSave.title = reason;
            setButtonStateNodes(btnSave, "i", "bi bi-exclamation-triangle me-1", __t("Error!"));
        }
        setTimeout(() => {
            setButtonStateNodes(btnSave, "i", "bi bi-cloud-arrow-up me-1", origLabel);
            btnSave.disabled = loadFailed;
        }, isSuccess ? 2000 : 2500);
    }

    async function saveWorkflowGraph() {
        const container = document.getElementById("drawflow-canvas");
        const workflowId = Number.parseInt(container?.dataset?.workflowId || "0", 10) || 0;
        if (loadFailed || workflowId <= 0 || workflowId !== loadedWorkflowId) {
            notify("danger", __t("Cannot save workflow graph because the active graph failed to load."));
            return;
        }
        const csrfToken = document.querySelector?.('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const btnSave = document.getElementById("btn-wf-save-graph");
        const origLabel = (btnSave?.textContent || "").trim() || __t("Save diagram");
        if (btnSave) {
            btnSave.disabled = true;
            setButtonStateNodes(btnSave, "span", "spinner-border spinner-border-sm me-1", __t("Saving..."));
        }
        try {
            const response = await globalThis.AmmonlyApiClient.raw(`/api/v1/workflows/${workflowId}/graph`, {
                method: "PUT",
                headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
                body: JSON.stringify({ graph_data: editor.export() }),
            });
            const json = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(extractErrorMessage(json, `HTTP ${response.status}`));
            isDirty = false;
            notify("success", __t("Saved!"));
            finishSaveButtonState(btnSave, origLabel, true, "");
        } catch (err) {
            const reason = err instanceof Error ? err.message : String(err);
            console.error("Failed to save workflow graph:", err);
            notify("danger", `${__t("Error!")} ${reason}`);
            finishSaveButtonState(btnSave, origLabel, false, reason);
        }
    }

    async function loadWorkflowGraph(workflowId) {
        const id = Number.parseInt(String(workflowId || "0"), 10);
        if (id <= 0) return false;
        setupEditor();
        const container = document.getElementById("drawflow-canvas");
        if (!container || !editor) return false;
        try {
            const response = await globalThis.AmmonlyApiClient.raw(`/api/v1/workflows/${id}/graph`, {
                headers: { "Accept": "application/json" },
            });
            const json = await response.json().catch(() => ({}));
            if (!response.ok || !json?.data || typeof json.data.graph_data === "undefined") {
                throw new Error(extractErrorMessage(json, `HTTP ${response.status}`));
            }
            const graph = json.data.graph_data;
            isImporting = true;
            try { editor.clear(); } finally { isImporting = false; }
            loadInitialGraph(typeof graph === "string" ? graph : JSON.stringify(graph || {}));
            container.dataset.workflowId = String(id);
            loadedWorkflowId = id; loadFailed = false; isDirty = false;
            setSaveEnabled(true);
            return true;
        } catch (err) {
            const reason = err instanceof Error ? err.message : String(err);
            console.error("Failed to load workflow graph:", err);
            loadFailed = true; setSaveEnabled(false);
            notify("danger", `${__t("Failed to load workflow graph.")} ${reason}`);
            return false;
        }
    }

    globalThis.AmmonlyWorkflowEditor = {
        setupEditor,
        loadWorkflowGraph,
        saveWorkflowGraph,
        openNodeInspector,
        hasUnsavedChanges: () => isDirty,
        getLoadedWorkflowId: () => loadedWorkflowId,
    };
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", setupEditor);
    } else {
        setupEditor();
    }
})();
