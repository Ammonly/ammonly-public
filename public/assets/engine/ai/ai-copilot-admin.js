/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

(function () {
    const tr = (key, fallback) => {
        if (globalThis.AmmonlyUtils && typeof globalThis.AmmonlyUtils.t === "function") {
            const val = globalThis.AmmonlyUtils.t(key);
            if (val && val !== key) return val;
        }
        const dict = globalThis.__AMMONLY_I18N__;
        return (dict && (dict[`ai_copilot.${key}`] || dict[key])) || fallback;
    };

    const el = (tag, cls, text) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    };

    const csrfToken = () => {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute("content") || "") : "";
    };

    const resolveManagedTier = () => {
        const search = globalThis.location?.search || "";
        const params = new URLSearchParams(search);
        const queryTier = params.get("tier") || params.get("level");
        if (queryTier) return queryTier.trim().toLowerCase();
        const switcher = document.getElementById("sidebar-tier-switcher");
        if (switcher?.value) return String(switcher.value).trim().toLowerCase();
        return document.body?.dataset.appTier || "panel";
    };

    const apiCall = async (path, method = "GET", body = null) => {
        const base = (document.body?.dataset.basePath || "").replace(/\/$/, "");
        const appTier = document.body?.dataset.appTier || "panel";
        const targetTier = resolveManagedTier();
        const sep = path.includes("?") ? "&" : "?";
        const url = appTier === "panel" && targetTier !== "panel"
            ? `${base}/api/v1${path}${sep}tier=${encodeURIComponent(targetTier)}`
            : `${base}/api/v1${path}`;
        const headers = {
            "Accept": "application/json",
            "X-App-Tier": appTier,
            "X-Target-Tier": targetTier,
            "X-Requested-With": "XMLHttpRequest",
        };
        if (method !== "GET") headers["X-CSRF-Token"] = csrfToken();
        const opts = { method, headers, credentials: "same-origin" };
        if (body !== null) {
            headers["Content-Type"] = "application/json";
            opts.body = JSON.stringify(body);
        }
        const res = await fetch(url, opts);
        const json = await res.json().catch(() => ({ success: false }));
        return { ok: res.ok && json.success !== false, json };
    };

    const parseNumericRecordId = () => {
        const parts = (globalThis.location ? globalThis.location.pathname : "").split("/").filter(Boolean);
        for (let i = parts.length - 1; i >= 0; i--) {
            if (/^\d+$/.test(parts[i])) return Number.parseInt(parts[i], 10);
        }
        return 0;
    };

    function mountIntegrationsAiToolbar() {
        const path = globalThis.location ? globalThis.location.pathname : "";
        if (!path.includes("integrations")) return;
        const recordId = parseNumericRecordId();
        if (recordId <= 0) return;

        const catField = document.querySelector('[name="category"], [data-field-name="category"]');
        const catText = catField ? (catField.value || catField.textContent || "") : document.body.textContent || "";
        if (!String(catText).toLowerCase().includes("ai_llm") && !String(catText).includes("AI / LLM")) {
            return;
        }

        const host = document.querySelector(
            ".engine-detail-header-actions, .card-header .btn-list, main .container-fluid"
        );
        if (!host || document.getElementById("ai-integration-admin-bar")) return;

        const bar = el("div", "d-flex flex-wrap align-items-center gap-2 my-2");
        bar.id = "ai-integration-admin-bar";
        const statusOut = el("span", "small text-body-secondary ms-2", "");

        const btnTest = el("button", "btn btn-sm btn-outline-info", tr("btn_test_ai_connection", "Test AI & Models"));
        btnTest.type = "button";
        btnTest.addEventListener("click", async () => {
            btnTest.disabled = true;
            statusOut.textContent = "...";
            const res = await apiCall(`/integrations/${recordId}/ai-test`, "POST", {});
            btnTest.disabled = false;
            const d = res.json?.data || {};
            statusOut.textContent = res.ok
                ? `OK (${d.latency_ms || 0} ms)`
                : String(res.json?.message || res.json?.error || "Connection failed");
        });

        const btnUser = el(
            "button",
            "btn btn-sm btn-outline-primary",
            tr("btn_provision_ai_user", "Add / Update AI User")
        );
        btnUser.type = "button";
        btnUser.addEventListener("click", () => openProvisionUserPanel(recordId, bar, statusOut));

        const btnSchema = el(
            "button",
            "btn btn-sm btn-outline-warning",
            tr("btn_edit_ai_schema", "AI Schema & Guardrails")
        );
        btnSchema.type = "button";
        btnSchema.addEventListener("click", () => openSchemaEditorPanel(recordId, bar, statusOut));

        bar.append(btnTest, btnUser, btnSchema, statusOut);
        host.prepend(bar);
    }

    function openProvisionUserPanel(integrationId, anchor, statusOut) {
        let panel = document.getElementById("ai-provision-user-panel");
        if (panel) {
            panel.remove();
            return;
        }
        panel = el("div", "card card-body p-3 my-2 border-primary");
        panel.id = "ai-provision-user-panel";
        const row = el("div", "row g-2 align-items-end");

        const mkInput = (label, type, val) => {
            const col = el("div", "col-md-3");
            col.appendChild(el("label", "form-label small mb-1", label));
            const inp = el("input", "form-control form-control-sm");
            inp.type = type;
            inp.value = String(val);
            col.appendChild(inp);
            return { col, inp };
        };

        const nameF = mkInput("AI Username", "text", "ai_copilot");
        const profF = mkInput("Profile ID", "number", "1");
        const accF = mkInput("Access ID", "number", "1");

        const visCol = el("div", "col-md-3");
        visCol.appendChild(el("label", "form-label small mb-1", "Visibility"));
        const visSel = el("select", "form-select form-select-sm");
        [
            ["follow_acl", "Follow User Visibility ACL"],
            ["tier_authenticated", "All Authenticated Tier Users"],
        ].forEach(([v, lbl]) => {
            const o = el("option", "", lbl);
            o.value = v;
            visSel.appendChild(o);
        });
        visCol.appendChild(visSel);

        const saveBtn = el("button", "btn btn-sm btn-primary mt-2", "Save AI User");
        saveBtn.type = "button";
        saveBtn.addEventListener("click", async () => {
            saveBtn.disabled = true;
            const res = await apiCall(`/integrations/${integrationId}/ai-user`, "POST", {
                username: nameF.inp.value.trim(),
                first_name: "AI",
                last_name: "Copilot",
                profile_id: Number.parseInt(profF.inp.value || "1", 10),
                access_id: Number.parseInt(accF.inp.value || "1", 10),
                visibility_scope: visSel.value,
                enable_chat_on_profile: true,
            });
            saveBtn.disabled = false;
            statusOut.textContent = res.ok
                ? `AI User #${res.json?.data?.ai_user_id || ""} linked.`
                : String(res.json?.message || res.json?.error || "Failed");
            if (res.ok) panel.remove();
        });

        row.append(nameF.col, profF.col, accF.col, visCol);
        panel.append(row, saveBtn);
        anchor.after(panel);
    }

    async function openSchemaEditorPanel(integrationId, anchor, statusOut) {
        let panel = document.getElementById("ai-schema-editor-panel");
        if (panel) {
            panel.remove();
            return;
        }
        const res = await apiCall(`/integrations/${integrationId}/ai-schema`, "GET");
        if (!res.ok) {
            statusOut.textContent = String(res.json?.message || res.json?.error || "Access denied");
            return;
        }
        const data = res.json?.data || {};
        panel = el("div", "card card-body p-3 my-2 border-warning");
        panel.id = "ai-schema-editor-panel";
        const schemaArea = el("textarea", "form-control ai-copilot-schema-editor mb-2");
        schemaArea.value = JSON.stringify(data.effective_schema || {}, null, 2);
        const policyArea = el("textarea", "form-control ai-copilot-schema-editor mb-2");
        policyArea.style.minHeight = "120px";
        policyArea.value = JSON.stringify(data.hard_policy || {}, null, 2);

        const btnRow = el("div", "d-flex gap-2");
        const btnSave = el("button", "btn btn-sm btn-warning", "Save Schema & Guardrails");
        btnSave.type = "button";
        btnSave.addEventListener("click", async () => {
            const upd = await apiCall(`/integrations/${integrationId}/ai-schema`, "PUT", {
                schema_json: schemaArea.value,
                hard_policy_json: policyArea.value,
                reset_to_default: false,
            });
            statusOut.textContent = upd.ok
                ? "AI Schema saved."
                : String(upd.json?.message || upd.json?.error || "Save failed");
            if (upd.ok) panel.remove();
        });

        const btnReset = el("button", "btn btn-sm btn-outline-secondary", "Reset to Default");
        btnReset.type = "button";
        btnReset.addEventListener("click", async () => {
            const upd = await apiCall(`/integrations/${integrationId}/ai-schema`, "PUT", { reset_to_default: true });
            statusOut.textContent = upd.ok ? "Reset to default schema." : "Reset failed";
            if (upd.ok) panel.remove();
        });

        btnRow.append(btnSave, btnReset);
        panel.append(
            el("label", "form-label small fw-bold", "Effective AI Schema JSON"),
            schemaArea,
            el("label", "form-label small fw-bold", "Hard Guardrails Policy JSON (allow_delete, denied_modules, ...)"),
            policyArea,
            btnRow
        );
        anchor.after(panel);
    }

    function mountLogsPayloadViewer() {
        const path = globalThis.location ? globalThis.location.pathname : "";
        if (!path.includes("logs-ai-chat") && !path.includes("logs_ai_chat")) return;
        const recordId = parseNumericRecordId();
        if (recordId <= 0) return;
        const host = document.querySelector("main .container-fluid, main");
        if (!host || document.getElementById("btn-ai-log-payload")) return;

        const btn = el("button", "btn btn-sm btn-outline-primary my-2",
            tr("btn_view_log_payload", "Inspect Conversation Payload")
        );
        btn.id = "btn-ai-log-payload";
        btn.type = "button";
        const pre = el("pre", "p-3 rounded border bg-body-tertiary small overflow-auto");
        pre.hidden = true;
        btn.addEventListener("click", async () => {
            const res = await apiCall(`/logs/ai-chat/${recordId}/payload`, "GET");
            pre.textContent = JSON.stringify(res.json?.data || res.json, null, 2);
            pre.hidden = false;
        });
        host.prepend(pre);
        host.prepend(btn);
    }

    document.addEventListener("DOMContentLoaded", () => {
        mountIntegrationsAiToolbar();
        mountLogsPayloadViewer();
    });
})();
