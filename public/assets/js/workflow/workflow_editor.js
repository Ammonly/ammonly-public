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
    let editor = null;
    let selectedNodeId = null;

    /**
     * Initializes the Drawflow canvas container and loads workflow graph data.
     */
    function setupEditor() {
        if (editor) {
            return;
        }
        const container = document.getElementById("drawflow-canvas");
        if (!container || typeof globalThis.Drawflow !== "function") {
            return;
        }

        editor = new globalThis.Drawflow(container);
        editor.reroute = true;
        editor.curvature = 0.5;
        editor.reroute_fix_curvature = true;
        editor.start();

        const rawGraph = container.dataset.graphData || "";
        loadInitialGraph(rawGraph);
        bindCanvasEvents();
        bindToolbarEvents();
    }

    /**
     * Loads existing graph or instantiates a default trigger node.
     *
     * @param {string} rawJson Serialized JSON data.
     */
    function loadInitialGraph(rawJson) {
        if (rawJson && rawJson.trim() !== "" && rawJson !== "{}" && rawJson !== "null") {
            try {
                let parsed = JSON.parse(rawJson);
                if (typeof parsed === "string") {
                    parsed = JSON.parse(parsed);
                }
                if (parsed && parsed.drawflow) {
                    editor.import(parsed);
                    return;
                }
            } catch (err) {
                console.error("Failed to parse workflow graph JSON:", err);
            }
        }

        globalThis.AmmonlyWorkflowNodes?.renderDefaultTrigger(editor);
    }

    /**
     * Attaches Drawflow selection and interaction events.
     */
    function bindCanvasEvents() {
        editor.on("nodeSelected", (id) => {
            selectedNodeId = id;
            openNodeInspector(id);
        });

        editor.on("nodeUnselected", () => {
            selectedNodeId = null;
        });

        const inputIds = [
            "inspector-field-key",
            "inspector-operator",
            "inspector-value",
            "inspector-template-code",
            "inspector-recipient",
            "inspector-language-code",
            "inspector-pending-status",
            "inspector-offset-hours",
            "inspector-delay-unit",
            "inspector-comment-body",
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

    function formatNodeSubtitleText(node) {
        if (node.name === "action_send_email_template") {
            return `${node.data.template_code} (${node.data.language_code || "auto"})`;
        }
        if (node.name === "action_set_pending_timer") {
            return `${node.data.pending_status} (+${node.data.offset_hours}h)`;
        }
        if (node.name === "node_delay_timer") {
            return `+${node.data.delay_amount} ${node.data.delay_unit}`;
        }
        return `${node.data.field_key || "field"} ${node.data.operator} ${node.data.value}`;
    }

    /**
     * Synchronizes inspector form inputs back to the selected Drawflow node model.
     */
    function syncActiveNodeData() {
        const node = selectedNodeId ? editor.getNodeFromId(selectedNodeId) : null;
        if (!node) {
            return;
        }

        const opEl = document.getElementById("inspector-operator");
        const valEl = document.getElementById("inspector-value");
        const fieldEl = document.getElementById("inspector-field-key");

        node.data.field_key = fieldEl ? fieldEl.value.trim() : "";
        node.data.operator = opEl ? opEl.value : "equals";
        node.data.value = valEl ? valEl.value.trim() : "";
        node.data.field_value = node.data.value;

        syncEmailTemplateNodeData(node);
        syncTimerNodeData(node);
        syncCommentNodeData(node);

        const subtitleEl = document.getElementById(`node-subtitle-${node.name}`);
        if (subtitleEl) {
            subtitleEl.textContent = formatNodeSubtitleText(node);
        }
    }

    /**
     * Binds toolbar buttons for adding nodes, full-screen toggle, zoom, and saving.
     */
    function bindToolbarEvents() {
        document.getElementById("btn-wf-fullscreen")?.addEventListener("click", toggleFullscreen);
        document.getElementById("btn-wf-zoom-in")?.addEventListener("click", () => editor.zoom_in());
        document.getElementById("btn-wf-zoom-out")?.addEventListener("click", () => editor.zoom_out());
        document.getElementById("btn-wf-zoom-reset")?.addEventListener("click", () => editor.zoom_reset());
        document.getElementById("btn-wf-save-graph")?.addEventListener("click", saveWorkflowGraph);
        globalThis.AmmonlyWorkflowNodes?.bindAddNodeButtons(editor);
    }

    /**
     * Toggles the visual canvas into full-screen mode.
     */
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
        if (el) {
            el.value = value;
        }
    }

    function toggleInspectorSections(nodeName) {
        const isEmail = nodeName === "action_send_email_template";
        const isSlaOrPending = [
            "action_set_pending_timer",
            "action_pause_resume_sla",
            "node_delay_timer",
        ].includes(nodeName);
        const isBody = ["action_create_comment", "action_send_notification"].includes(nodeName);

        document.querySelectorAll(".js-inspector-section-email").forEach((el) => {
            el.classList.toggle("d-none", !isEmail);
        });
        document.querySelectorAll(".js-inspector-section-sla-pending").forEach((el) => {
            el.classList.toggle("d-none", !isSlaOrPending);
        });
        document.querySelectorAll(".js-inspector-section-body").forEach((el) => {
            el.classList.toggle("d-none", !isBody);
        });
    }

    function populateInspectorSpecializedInputs(data) {
        if (data.template_code) {
            setInputValueIfPresent("inspector-template-code", data.template_code);
        }
        if (data.recipient) {
            setInputValueIfPresent("inspector-recipient", data.recipient);
        }
        setInputValueIfPresent("inspector-language-code", data.language_code || "");
        setInputValueIfPresent(
            "inspector-pending-status",
            data.pending_status || data.mode || "pending_reminder"
        );
        setInputValueIfPresent(
            "inspector-offset-hours",
            String(data.offset_hours || data.delay_amount || 24)
        );
        setInputValueIfPresent("inspector-delay-unit", data.delay_unit || "hours");
        setInputValueIfPresent("inspector-comment-body", data.body || data.message || "");
    }

    /**
     * Opens the offcanvas inspector to configure the active node.
     *
     * @param {string} id Selected node ID.
     */
    function openNodeInspector(id) {
        const nodeData = editor.getNodeFromId(id);
        const inspectorEl = nodeData ? document.getElementById("workflow-node-inspector") : null;
        if (!inspectorEl) {
            return;
        }

        const data = nodeData.data;
        const titleEl = document.getElementById("inspector-node-title");
        const typeEl = document.getElementById("inspector-node-type");
        if (titleEl) {
            titleEl.textContent = data.title || nodeData.name;
        }
        if (typeEl) {
            typeEl.textContent = nodeData.name;
        }

        setInputValueIfPresent("inspector-field-key", data.field_key || "");
        setInputValueIfPresent("inspector-operator", data.operator || "equals");
        setInputValueIfPresent(
            "inspector-value",
            data.value || data.field_value || data.error_message || ""
        );

        toggleInspectorSections(nodeData.name);
        populateInspectorSpecializedInputs(data);

        if (globalThis.bootstrap?.Offcanvas) {
            globalThis.bootstrap.Offcanvas.getOrCreateInstance(inspectorEl).show();
        }
    }

    /**
     * Persists the Drawflow graph JSON to the backend REST API endpoint.
     */
    async function saveWorkflowGraph() {
        const container = document.getElementById("drawflow-canvas");
        const workflowId = container ? Number.parseInt(container.dataset.workflowId || "0", 10) : 0;
        if (workflowId <= 0) {
            return;
        }

        const exportData = editor.export();
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = csrfMeta ? csrfMeta.getAttribute("content") : "";

        const btnSave = document.getElementById("btn-wf-save-graph");
        const originalHtml = btnSave ? btnSave.innerHTML : "";
        if (btnSave) {
            btnSave.disabled = true;
            btnSave.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span> ${__t("Saving...")}`;
        }

        try {
            const response = await globalThis.AmmonlyApiClient.raw(`/api/v1/workflows/${workflowId}/graph`, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrfToken,
                },
                body: JSON.stringify({
                    graph_data: exportData,
                }),
            });

            if (!response.ok) {
                throw new Error("HTTP " + response.status);
            }

            if (btnSave) {
                btnSave.innerHTML = '<i class="bi bi-check2 me-1"></i> Saved!';
                setTimeout(() => {
                    btnSave.innerHTML = originalHtml;
                    btnSave.disabled = false;
                }, 2000);
            }
        } catch (err) {
            console.error("Failed to save workflow graph:", err);
            if (btnSave) {
                btnSave.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i> Error!';
                setTimeout(() => {
                    btnSave.innerHTML = originalHtml;
                    btnSave.disabled = false;
                }, 2500);
            }
        }
    }

    async function loadWorkflowGraph(workflowId) {
        const id = Number.parseInt(String(workflowId || "0"), 10);
        if (id <= 0) {
            return;
        }
        setupEditor();
        const container = document.getElementById("drawflow-canvas");
        if (!container || !editor) {
            return;
        }
        container.dataset.workflowId = String(id);
        try {
            const response = await globalThis.AmmonlyApiClient.raw(`/api/v1/workflows/${id}/graph`, {
                headers: { "Accept": "application/json" },
            });
            const json = await response.json();
            const graph = json?.data?.graph_data;
            editor.clear();
            const serialized = typeof graph === "string" ? graph : JSON.stringify(graph || {});
            loadInitialGraph(serialized);
        } catch (err) {
            console.error("Failed to load workflow graph:", err);
        }
    }

    globalThis.AmmonlyWorkflowEditor = { setupEditor, loadWorkflowGraph };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", setupEditor);
    } else {
        setupEditor();
    }
})();
