"use strict";

/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 * Safe DOM-API renderers for the System API Studio & Compiled Endpoint Inspector (#295 system_api).
 */
(function (root) {
    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    function planeBadgeClass(plane) {
        if (plane === "system") {
            return "badge bg-danger-lt";
        }
        if (plane === "guest") {
            return "badge bg-secondary-lt";
        }
        return "badge bg-primary-lt";
    }

    function renderAccountRow(acc, routeBase) {
        const tr = el("tr");
        tr.dataset.accountId = String(acc.id || 0);

        const nameTd = el("td");
        const title = el("div", "fw-semibold", acc.name || "-");
        nameTd.appendChild(title);
        if (Number(acc.is_system_account) === 1) {
            nameTd.appendChild(el("span", "badge bg-azure-lt mt-1", "Built-in"));
        }
        if (Number(acc.has_client_secret) === 1 || acc.has_client_secret === true) {
            nameTd.appendChild(el("span", "badge bg-purple-lt mt-1 ms-1", "X-API-Secret"));
        }
        tr.appendChild(nameTd);

        const planeTd = el("td");
        planeTd.appendChild(el("span", planeBadgeClass(acc.api_plane), String(acc.api_plane || "user").toUpperCase()));
        tr.appendChild(planeTd);

        const pfxTd = el("td");
        pfxTd.appendChild(el("code", "small", acc.key_prefix || "-"));
        tr.appendChild(pfxTd);

        const bindText = "User #" + (acc.bound_user_id || "-")
            + " | Profile #" + (acc.profile_id || "-")
            + " | Access #" + (acc.access_id || "-")
            + " (" + (acc.ownership_mode || "user") + ")";
        tr.appendChild(el("td", "small text-secondary", bindText));

        const quotaText = (acc.rate_limit || 0) + "/min | " + (acc.max_records_per_hour || 0) + "/hr";
        tr.appendChild(el("td", "small", quotaText));
        tr.appendChild(el("td", "small text-secondary", acc.last_used_at || "Never"));

        const actTd = el("td", "text-end");
        actTd.appendChild(buildAccountActionGroup(acc, routeBase));
        tr.appendChild(actTd);

        return tr;
    }

    function buildAccountActionGroup(acc, routeBase) {
        const group = el("div", "btn-list justify-content-end flex-nowrap");
        const idStr = String(acc.id);

        const inspectBtn = el("button", "btn btn-sm btn-outline-primary", "Inspect");
        inspectBtn.type = "button";
        inspectBtn.dataset.action = "inspect";
        inspectBtn.dataset.id = idStr;
        group.appendChild(inspectBtn);

        appendRotateButtons(group, idStr, Number(acc.has_client_secret) === 1 || acc.has_client_secret === true);

        const detailLink = el("a", "btn btn-sm btn-outline-secondary", "Record");
        detailLink.href = String(routeBase || "/system/api") + "/" + encodeURIComponent(idStr);
        group.appendChild(detailLink);

        if (Number(acc.is_system_account) !== 1) {
            const delBtn = el("button", "btn btn-sm btn-outline-danger", "Revoke");
            delBtn.type = "button";
            delBtn.dataset.action = "delete";
            delBtn.dataset.id = idStr;
            group.appendChild(delBtn);
        }

        return group;
    }

    function appendRotateButtons(group, idStr, hasClientSecret) {
        const rotateBtn = el("button", "btn btn-sm btn-outline-warning", "Rotate Key");
        rotateBtn.type = "button";
        rotateBtn.dataset.action = "rotate";
        rotateBtn.dataset.secretMode = "keep";
        rotateBtn.dataset.id = idStr;
        group.appendChild(rotateBtn);

        const rotateSecBtn = el("button", "btn btn-sm btn-outline-warning", "Rotate + Secret");
        rotateSecBtn.type = "button";
        rotateSecBtn.dataset.action = "rotate";
        rotateSecBtn.dataset.secretMode = "rotate";
        rotateSecBtn.dataset.id = idStr;
        group.appendChild(rotateSecBtn);

        if (hasClientSecret) {
            const dropSecBtn = el("button", "btn btn-sm btn-outline-secondary", "Drop Secret");
            dropSecBtn.type = "button";
            dropSecBtn.dataset.action = "rotate";
            dropSecBtn.dataset.secretMode = "revoke";
            dropSecBtn.dataset.id = idStr;
            group.appendChild(dropSecBtn);
        }
    }

    function renderInspectorMethods(tbody, methods) {
        tbody.replaceChildren();
        const items = Array.isArray(methods) ? methods : [];
        if (items.length === 0) {
            const tr = el("tr");
            const td = el("td", "text-secondary py-3 text-center", "Zero compiled methods exposed for this actor.");
            td.colSpan = 5;
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }
        items.forEach(function (m) {
            const tr = el("tr");
            const verbTd = el("td");
            verbTd.appendChild(el("span", "badge bg-blue-lt", m.http_method || "GET"));
            tr.appendChild(verbTd);
            const routeTd = el("td");
            routeTd.appendChild(el("code", "small", m.route || ""));
            tr.appendChild(routeTd);
            tr.appendChild(el("td", "small", m.module || "core"));
            const capLabel = (m.capability_type || "") + ":" + (m.capability_key || "");
            tr.appendChild(el("td", "small text-secondary", capLabel));
            const flags = [];
            if (m.requires_idempotency) {
                flags.push("Idempotency-Key");
            }
            if (m.requires_step_up_sudo) {
                flags.push("StepUp-Sudo");
            }
            tr.appendChild(el("td", "small text-warning", flags.join(", ") || "-"));
            tbody.appendChild(tr);
        });
    }

    function renderInspectorFields(container, fieldsRead, fieldsWrite) {
        container.replaceChildren();
        const modules = Object.keys(fieldsRead || {});
        if (modules.length === 0) {
            return;
        }
        modules.slice(0, 12).forEach(function (mod) {
            const row = el("div", "small mb-1");
            row.appendChild(el("strong", "me-2", mod + ":"));
            const rCount = Array.isArray(fieldsRead[mod]) ? fieldsRead[mod].length : 0;
            const wCount = Array.isArray((fieldsWrite || {})[mod]) ? fieldsWrite[mod].length : 0;
            row.appendChild(el("span", "badge bg-green-lt me-1", "read: " + rCount + " fields"));
            row.appendChild(el("span", "badge bg-purple-lt", "write: " + wCount + " fields"));
            container.appendChild(row);
        });
    }

    function renderLogsRows(tbody, logs) {
        tbody.replaceChildren();
        const items = Array.isArray(logs) ? logs : [];
        if (items.length === 0) {
            const tr = el("tr");
            const td = el("td", "text-secondary py-3 text-center", "No API calls recorded yet.");
            td.colSpan = 6;
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }
        items.forEach(function (row) {
            const tr = el("tr");
            tr.appendChild(el("td", "fw-semibold small", row.http_method || ""));
            const uriTd = el("td");
            uriTd.appendChild(el("code", "small", row.request_uri || ""));
            tr.appendChild(uriTd);
            tr.appendChild(el("td", "small", row.status_code || 0));
            tr.appendChild(el("td", "small text-secondary", (row.duration_ms || "0") + " ms"));
            tr.appendChild(el("td", "small text-secondary", row.ip_address || ""));
            tr.appendChild(el("td", "small text-secondary", row.created_at || ""));
            tbody.appendChild(tr);
        });
    }

    function renderVersionRows(tbody, versions) {
        tbody.replaceChildren();
        const items = Array.isArray(versions) ? versions : [];
        if (items.length === 0) {
            const tr = el("tr");
            const td = el("td", "text-secondary py-3 text-center", "No configuration snapshots recorded yet.");
            td.colSpan = 5;
            tr.appendChild(td);
            tbody.appendChild(tr);
            return;
        }
        items.forEach(function (v) {
            const tr = el("tr");
            tr.appendChild(el("td", "fw-semibold", "v" + String(v.version_no || 1)));
            tr.appendChild(el("td", "small", v.change_reason || ""));
            const diffKeys = v.diff && typeof v.diff === "object" ? Object.keys(v.diff) : [];
            const diffSummary = diffKeys.length ? diffKeys.join(", ") : "Initial snapshot";
            tr.appendChild(el("td", "small text-secondary", diffSummary));
            tr.appendChild(el("td", "small text-secondary", v.created_at || ""));
            const btnTd = el("td", "text-end");
            const btn = el("button", "btn btn-sm btn-outline-primary", "Rollback");
            btn.type = "button";
            btn.dataset.action = "rollback-version";
            btn.dataset.versionNo = String(v.version_no || 1);
            btnTd.appendChild(btn);
            tr.appendChild(btnTd);
            tbody.appendChild(tr);
        });
    }

    root.SystemApiManagerRenderers = {
        el: el,
        planeBadgeClass: planeBadgeClass,
        renderAccountRow: renderAccountRow,
        renderInspectorMethods: renderInspectorMethods,
        renderInspectorFields: renderInspectorFields,
        renderLogsRows: renderLogsRows,
        renderVersionRows: renderVersionRows,
    };
})(globalThis);
