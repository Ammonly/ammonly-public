/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/workflow/workflow_nodes.js
 * @description Node creation templates and palette button bindings for workflow visual DAG.
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#39;");

    const byId = (id) => (typeof document !== "undefined" && typeof document.getElementById === "function"
        ? document.getElementById(id) : null);
    const queryOne = (sel) => (typeof document !== "undefined" && typeof document.querySelector === "function"
        ? document.querySelector(sel) : null);
    const queryAll = (sel) => (typeof document !== "undefined" && typeof document.querySelectorAll === "function"
        ? document.querySelectorAll(sel) : []);

    /** Resolves Bootstrap Icon class for a node category. */
    function getNodeIcon(category) {
        const icons = {
            trigger: "bi bi-lightning-charge-fill", condition: "bi bi-question-diamond-fill",
            action: "bi bi-gear-wide-connected", abort: "bi bi-x-octagon-fill",
        };
        return icons[category] || "bi bi-puzzle";
    }

    /** Creates and registers a new Drawflow node with Tabler UI card markup. */
    function createNode(editor, config) {
        if (!editor || typeof editor.addNode !== "function") {
            return null;
        }

        const iconClass = getNodeIcon(config.category);
        const safeCategory = escapeHtml(config.category);
        const safeTitle = escapeHtml(config.title);
        const safeName = escapeHtml(config.name);
        const safeSubtitle = escapeHtml(config.subtitle);
        const html = `
            <div class="workflow-node-card">
                <div class="workflow-node-header workflow-node-header--${safeCategory}">
                    <i class="${iconClass}" aria-hidden="true"></i>
                    <span>${safeTitle}</span>
                </div>
                <div class="workflow-node-body">
                    <div class="workflow-node-title">${safeTitle}</div>
                    <div class="workflow-node-subtitle" data-node-subtitle="${safeName}">${safeSubtitle}</div>
                </div>
            </div>
        `;

        const payload = {
            ...config.data,
            node_type: config.name,
            category: config.category,
            title: config.title,
        };

        const createdId = editor.addNode(
            config.name,
            config.inputs,
            config.outputs,
            config.posX,
            config.posY,
            config.category,
            payload,
            html
        );
        if (createdId !== undefined && createdId !== null) {
            const subEl = queryOne(`#node-${createdId} .workflow-node-subtitle`);
            if (subEl) {
                subEl.id = `node-subtitle-${createdId}`;
            }
        }

        return createdId;
    }

    /**
     * Renders default root trigger node on empty canvas.
     *
     * @param {object} editor Drawflow instance.
     */
    function renderDefaultTrigger(editor) {
        const container = byId("drawflow-canvas");
        const moduleName = container ? (container.dataset.targetModule || "tickets") : "tickets";
        const triggerType = container ? (container.dataset.triggerType || "after_create") : "after_create";

        createNode(editor, {
            name: "trigger_record_event",
            posX: 100,
            posY: 200,
            title: __t("Record Trigger"),
            subtitle: `${moduleName} (${triggerType})`,
            inputs: 0,
            outputs: 1,
            category: "trigger",
            data: { module: moduleName, trigger_type: triggerType },
        });
    }

    function bindConditionButtons(editor) {
        byId("btn-add-node-condition")?.addEventListener("click", () => {
            createNode(editor, {
                name: "condition_if", posX: 380, posY: 200, title: __t("Condition (IF / ELSE)"),
                subtitle: "Check rule fields", inputs: 1, outputs: 2, category: "condition",
                data: { field_key: "status", operator: "equals", value: "closed" },
            });
        });
        byId("btn-add-node-check-prefix")?.addEventListener("click", () => {
            createNode(editor, {
                name: "condition_ticket_prefix", posX: 750, posY: 220, title: "Prefix Tickets",
                subtitle: __t("Verify ID in subject"), inputs: 1, outputs: 2, category: "condition",
                data: { field_key: "subject", pattern: "TICK-" },
            });
        });
    }

    function bindActionButtons(editor) {
        byId("btn-add-node-set-field")?.addEventListener("click", () => {
            createNode(editor, {
                name: "action_set_field", posX: 680, posY: 150, title: "Set Field",
                subtitle: __t("Modify record fields"), inputs: 1, outputs: 1, category: "action",
                data: { field_key: "status", field_value: "in_progress" },
            });
        });
        byId("btn-add-node-abort")?.addEventListener("click", () => {
            createNode(editor, {
                name: "action_abort", posX: 680, posY: 320, title: "Block Entry (Error)",
                subtitle: __t("Abort transaction"), inputs: 1, outputs: 0, category: "abort",
                data: { error_message: __t("Business condition was not met.") },
            });
        });
    }

    function bindIntegrationButtons(editor) {
        byId("btn-add-node-lookup-contact")?.addEventListener("click", () => {
            createNode(editor, {
                name: "action_lookup_contact", posX: 500, posY: 220, title: __t("Lookup Contact"),
                subtitle: __t("Match client by email"), inputs: 1, outputs: 1, category: "action",
                data: { source_field: "from_email", target_module: "contacts" },
            });
        });
        byId("btn-add-node-create-ticket")?.addEventListener("click", () => {
            createNode(editor, {
                name: "action_create_ticket", posX: 1000, posY: 150, title: "Create Ticket",
                subtitle: "New ticket helpdesk", inputs: 1, outputs: 1, category: "action",
                data: { target_module: "tickets" },
            });
        });
        byId("btn-add-node-send-email")?.addEventListener("click", () => {
            createNode(editor, {
                name: "action_send_email_template", posX: 1250, posY: 150, title: "Send E-mail",
                subtitle: "HD_TICKET_CREATED", inputs: 1, outputs: 1, category: "action",
                data: { template_code: "HD_TICKET_CREATED", recipient: "requester", language_code: "" },
            });
        });
    }

    function bindExtendedHelpdeskButtons(editor) {
        const defs = [
            {
                id: "btn-add-node-business-hours", name: "condition_business_hours", posX: 480, posY: 320,
                title: __t("Business Hours Check"), subtitle: "SLA Calendar Window", inputs: 1, outputs: 2,
                category: "condition", data: { field_key: "id", operator: "is_business_hours", value: "1" },
            },
            {
                id: "btn-add-node-delay-timer", name: "node_delay_timer", posX: 680, posY: 260,
                title: __t("Delay / Wait Timer"), subtitle: "+24 hours", inputs: 1, outputs: 1,
                category: "action", data: { delay_amount: 24, delay_unit: "hours" },
            },
            {
                id: "btn-add-node-pending-timer", name: "action_set_pending_timer", posX: 820, posY: 260,
                title: __t("Set Pending Timer"), subtitle: "pending_reminder (+24h)", inputs: 1, outputs: 1,
                category: "action", data: { pending_status: "pending_reminder", offset_hours: 24 },
            },
            {
                id: "btn-add-node-pause-sla", name: "action_pause_resume_sla", posX: 820, posY: 360,
                title: __t("Pause / Resume SLA"), subtitle: "SLA Clock: pause", inputs: 1, outputs: 1,
                category: "action", data: { mode: "pause" },
            },
            {
                id: "btn-add-node-lock-ticket", name: "action_lock_ticket", posX: 980, posY: 260,
                title: __t("Lock Ticket"), subtitle: "Exclusive Agent Lock", inputs: 1, outputs: 1,
                category: "action", data: { lock: true },
            },
            {
                id: "btn-add-node-round-robin", name: "assign_round_robin", posX: 980, posY: 360,
                title: __t("Round-Robin Assign"), subtitle: "Least-loaded agent", inputs: 1, outputs: 1,
                category: "action", data: { strategy: "least_loaded", candidate_user_ids: "" },
            },
            {
                id: "btn-add-node-cadence-step", name: "cadence_step", posX: 1060, posY: 310,
                title: __t("Cadence Follow-up"), subtitle: "call (+2d)", inputs: 1, outputs: 1,
                category: "action",
                data: { channel: "call", delay_days: 2, subject: "Cadence Follow-up", stop_on_reply: true },
            },
            {
                id: "btn-add-node-create-comment", name: "action_create_comment", posX: 1140, posY: 260,
                title: __t("Add Comment"), subtitle: "Automated timeline note", inputs: 1, outputs: 1,
                category: "action", data: { body: "Automated workflow note" },
            },
            {
                id: "btn-add-node-append-email", name: "action_append_email_to_ticket", posX: 1140, posY: 360,
                title: __t("Append Email to Ticket"), subtitle: "Add reply + wake pending", inputs: 1, outputs: 1,
                category: "action", data: { wake_pending: true },
            },
            {
                id: "btn-add-node-send-notification", name: "action_send_notification", posX: 1280, posY: 280,
                title: __t("In-App Notification"), subtitle: "Alert assigned owner", inputs: 1, outputs: 1,
                category: "action",
                data: { title: "Ticket Alert", message: "SLA or status update requires attention." },
            },
            {
                id: "btn-add-node-switch", name: "condition_switch", posX: 520, posY: 180,
                title: "n8n Switch Router", subtitle: "Multi-branch routing (1..3)", inputs: 1, outputs: 3,
                category: "condition",
                data: { field_key: "priority", cases: [{ operator: "equals", value: "urgent", output: "output_1" }] },
            },
            {
                id: "btn-add-node-filter-gate", name: "condition_filter_gate", posX: 520, posY: 300,
                title: "n8n Filter Gate", subtitle: "Pass or stop branch", inputs: 1, outputs: 1,
                category: "condition", data: { field_key: "special_access", operator: "equals", value: "1" },
            },
            {
                id: "btn-add-node-edit-fields", name: "action_edit_fields", posX: 760, posY: 180,
                title: "n8n Edit Fields (Set)", subtitle: "Expressions & field mutations", inputs: 1, outputs: 1,
                category: "action", data: { fields: { subject: "{{ $json.subject | trim }}" }, keep_only_set: false },
            },
            {
                id: "btn-add-node-merge-branches", name: "action_merge_branches", posX: 960, posY: 220,
                title: "n8n Merge Branches", subtitle: "Combine upstream node outputs", inputs: 2, outputs: 1,
                category: "action", data: { mode: "combine", source_nodes: ["1", "2"] },
            },
            {
                id: "btn-add-node-split-batches", name: "action_split_batches", posX: 960, posY: 340,
                title: "n8n Split In Batches", subtitle: "Chunk items (batch_size: 10)", inputs: 1, outputs: 1,
                category: "action", data: { source_field: "items", batch_size: 10 },
            },
            {
                id: "btn-add-node-code-transform", name: "action_code_transform", posX: 1120, posY: 180,
                title: "n8n Code Transform", subtitle: "Rename, compute & SHA-256", inputs: 1, outputs: 1,
                category: "action", data: { compute_hash: true, target_hash_field: "_payload_sha256" },
            },
            {
                id: "btn-add-node-sub-workflow", name: "action_execute_workflow", posX: 1280, posY: 180,
                title: "n8n Sub-Workflow", subtitle: "Execute modular workflow", inputs: 1, outputs: 1,
                category: "action", data: { sub_workflow_id: 1 },
            },
            {
                id: "btn-add-node-convert-record", name: "action_convert_record", posX: 1280, posY: 320,
                title: __t("Convert Record"), subtitle: "Data Mapping (A -> B)", inputs: 1, outputs: 1,
                category: "action",
                data: {
                    source_module: "quotes", target_module: "orders",
                    mark_source_converted: true, recalculate_catalog_prices: false,
                },
            },
            {
                id: "btn-add-node-nwl-resolve-contact", name: "action_newsletter_resolve_contact",
                posX: 360, posY: 180, title: __t("Resolve / Create Contact"), subtitle: "Email -> Contacts",
                inputs: 1, outputs: 1, category: "action", data: {},
            },
            {
                id: "btn-add-node-nwl-eval-campaign", name: "action_newsletter_evaluate_campaign",
                posX: 620, posY: 180, title: __t("Validate Campaign"), subtitle: "Active / Prior check",
                inputs: 1, outputs: 1, category: "action", data: {},
            },
            {
                id: "btn-add-node-nwl-link-mm", name: "action_newsletter_link_campaign_mm",
                posX: 1120, posY: 120, title: __t("Link Campaign (M:M)"), subtitle: "Contacts <-> Campaigns",
                inputs: 1, outputs: 1, category: "action", data: {},
            },
            {
                id: "btn-add-node-nwl-finalize", name: "action_newsletter_finalize_status",
                posX: 1380, posY: 180, title: __t("Finalize Consent Status"),
                subtitle: "Subscribed / Confirmed / Error",
                inputs: 1, outputs: 1, category: "action", data: {},
            },
        ];

        for (const def of defs) {
            byId(def.id)?.addEventListener("click", () => createNode(editor, def));
        }
    }

    function bindCadenceAndRoundRobinInspector(editor) {
        if (!editor || typeof editor.on !== "function") { return; }
        let activeId = null;
        const setVal = (id, val) => { const el = byId(id); if (el) { el.value = val; } };
        const toggleCls = (sel, show) => queryAll(sel).forEach((el) => {
            el.classList.toggle("d-none", !show);
        });

        editor.on("nodeSelected", (id) => {
            activeId = id;
            const node = editor.getNodeFromId?.(id);
            const name = node?.name || "";
            const isCadence = name === "cadence_step" || name === "action_cadence_step";
            const isRr = name === "assign_round_robin" || name === "action_assign_round_robin";
            const isConvert = name === "action_convert_record";
            toggleCls(".js-inspector-section-cadence", isCadence);
            toggleCls(".js-inspector-section-round-robin", isRr);
            toggleCls(".js-inspector-section-generic", !(isCadence || isRr || isConvert));
            if (isCadence && node?.data) {
                setVal("inspector-cadence-channel", node.data.channel || "call");
                setVal("inspector-cadence-delay-days", String(node.data.delay_days ?? 2));
                setVal("inspector-cadence-subject", node.data.subject || "Cadence Follow-up");
                const stopEl = byId("inspector-cadence-stop-on-reply");
                if (stopEl) { stopEl.checked = node.data.stop_on_reply !== false; }
            }
            if (isRr && node?.data) {
                setVal("inspector-rr-strategy", node.data.strategy || "least_loaded");
                setVal("inspector-rr-candidates", node.data.candidate_user_ids || "");
            }
        });
        editor.on("nodeUnselected", () => { activeId = null; });

        const sync = () => {
            const node = activeId ? editor.getNodeFromId?.(activeId) : null;
            if (!node) { return; }
            if (node.name === "cadence_step" || node.name === "action_cadence_step") {
                const rawDays = Number.parseInt(byId("inspector-cadence-delay-days")?.value || "2", 10) || 2;
                node.data.channel = byId("inspector-cadence-channel")?.value || "call";
                node.data.delay_days = Math.max(1, rawDays);
                node.data.subject = byId("inspector-cadence-subject")?.value?.trim() || "Cadence Follow-up";
                node.data.stop_on_reply = Boolean(byId("inspector-cadence-stop-on-reply")?.checked);
            }
            if (node.name === "assign_round_robin" || node.name === "action_assign_round_robin") {
                node.data.strategy = byId("inspector-rr-strategy")?.value || "least_loaded";
                node.data.candidate_user_ids = byId("inspector-rr-candidates")?.value?.trim() || "";
            }
        };
        const ids = [
            "inspector-cadence-channel", "inspector-cadence-delay-days", "inspector-cadence-subject",
            "inspector-cadence-stop-on-reply", "inspector-rr-strategy", "inspector-rr-candidates",
        ];
        for (const id of ids) {
            byId(id)?.addEventListener("input", sync);
            byId(id)?.addEventListener("change", sync);
        }
    }

    function bindAddNodeButtons(editor) {
        bindConditionButtons(editor);
        bindActionButtons(editor);
        bindIntegrationButtons(editor);
        bindExtendedHelpdeskButtons(editor);
        bindCadenceAndRoundRobinInspector(editor);
    }

    globalThis.AmmonlyWorkflowNodes = {
        renderDefaultTrigger,
        createNode,
        getNodeIcon,
        bindAddNodeButtons,
    };
})();
