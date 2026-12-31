/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/warehouses/warehouses-tree-manager.js
 * @description Hierarchical Warehouse Tree controller for `warehouses` (#150).
 */
(() => {
    const __t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    function extractRecords(json) {
        if (Array.isArray(json?.data?.records)) { return json.data.records; }
        if (Array.isArray(json?.records)) { return json.records; }
        return Array.isArray(json?.data) ? json.data : [];
    }

    function buildWarehouseTree(rows) {
        const byId = new Map();
        rows.forEach((r) => byId.set(Number(r.id), { ...r, children: [] }));
        const roots = [];
        byId.forEach((node) => {
            const pid = Number(node.parent_id || 0);
            if (pid > 0 && byId.has(pid) && pid !== Number(node.id)) {
                byId.get(pid).children.push(node);
            } else {
                roots.push(node);
            }
        });
        const sortNodes = (list) => {
            list.sort(
                (a, b) => Number(a.sort_order || 0) - Number(b.sort_order || 0) || Number(a.id) - Number(b.id)
            );
            list.forEach((n) => sortNodes(n.children));
        };
        sortNodes(roots);
        return roots;
    }

    function createBadge(text, tone) {
        const span = document.createElement("span");
        span.className = `badge bg-${tone}-subtle text-${tone}-emphasis border border-${tone}-subtle`;
        span.textContent = text;
        return span;
    }

    function createWarehouseNode(node, depth, cfg) {
        const wrap = document.createElement("div");
        wrap.className = "wh-tree-node";
        const labelText = `${node.warehouse_code || ""} ${node.name || ""} ${node.address_city || ""}`.toLowerCase();
        wrap.dataset.label = labelText.trim();
        wrap.setAttribute("role", "treeitem");

        const row = document.createElement("div");
        row.className = "d-flex align-items-center justify-content-between gap-2 p-2 rounded border bg-body";
        if (depth > 0) { row.classList.add("ms-4"); }

        const left = document.createElement("div");
        left.className = "hstack gap-2 min-w-0 flex-wrap";

        const icon = document.createElement("i");
        icon.className = "bi bi-boxes text-primary";
        icon.setAttribute("aria-hidden", "true");

        const link = document.createElement("a");
        link.className = "fw-semibold text-body text-decoration-none text-truncate";
        link.href = `${cfg.routeUrl}/${Number(node.id)}`;
        link.textContent = String(node.name || `#${node.id}`);

        left.append(icon, link);
        if (node.warehouse_code) {
            const code = createBadge(String(node.warehouse_code), "secondary");
            code.classList.add("font-monospace");
            left.appendChild(code);
        }
        if (node.address_city) {
            const city = document.createElement("span");
            city.className = "small text-body-secondary";
            city.textContent = String(node.address_city);
            left.appendChild(city);
        }

        const right = document.createElement("div");
        right.className = "hstack gap-2 flex-shrink-0";
        const statusVal = String(node.warehouse_status || "active");
        right.appendChild(createBadge(__t(statusVal, statusVal), statusVal === "active" ? "success" : "secondary"));
        if (node.warehouse_type) {
            right.appendChild(createBadge(__t(String(node.warehouse_type), String(node.warehouse_type)), "info"));
        }

        const openBtn = document.createElement("a");
        openBtn.className = "btn btn-xs btn-outline-primary";
        openBtn.href = `${cfg.routeUrl}/${Number(node.id)}`;
        openBtn.textContent = __t("Details", "Details");

        const childBtn = document.createElement("a");
        childBtn.className = "btn btn-xs btn-outline-secondary";
        childBtn.href = `${cfg.routeUrl}/create?parent_id=${Number(node.id)}`;
        childBtn.title = __t("Add sub-warehouse", "Add sub-warehouse");
        childBtn.setAttribute("aria-label", __t("Add sub-warehouse", "Add sub-warehouse"));
        childBtn.textContent = "+";

        right.append(openBtn, childBtn);
        row.append(left, right);
        wrap.appendChild(row);

        if (node.children.length > 0) {
            const kids = document.createElement("div");
            kids.className = "vstack gap-2 mt-2";
            node.children.forEach((child) => kids.appendChild(createWarehouseNode(child, depth + 1, cfg)));
            wrap.appendChild(kids);
        }
        return wrap;
    }

    async function loadTree(board, cfg, rootEl, countEl) {
        try {
            const url = `${cfg.basePath}/api/v1/engine/${encodeURIComponent(cfg.module)}?limit=200`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: {
                    Accept: "application/json",
                    ...(cfg.tier ? { "X-Admin-Tier": cfg.tier } : {}),
                },
            });
            const rows = res.ok ? extractRecords(await res.json()) : [];
            if (countEl) { countEl.textContent = String(rows.length); }
            rootEl.replaceChildren();
            if (rows.length === 0) {
                const empty = document.createElement("div");
                empty.className = "text-center text-body-secondary py-4 small";
                empty.textContent = __t("No warehouses found.", "No warehouses found.");
                rootEl.appendChild(empty);
                return;
            }
            buildWarehouseTree(rows).forEach((root) => rootEl.appendChild(createWarehouseNode(root, 0, cfg)));
        } catch {
            rootEl.replaceChildren();
            const err = document.createElement("div");
            err.className = "text-center text-danger py-4 small";
            err.textContent = __t("Failed to load warehouse hierarchy.", "Failed to load warehouse hierarchy.");
            rootEl.appendChild(err);
        }
    }

    function init(modName = "warehouses") {
        const board = document.getElementById(`view-tree-container-${modName}`)
            || document.querySelector(".js-warehouses-tree-board");
        if (!board) { return; }
        const rootEl = board.querySelector(".js-wh-tree-root");
        const countEl = board.querySelector(".js-wh-tree-count");
        const searchEl = board.querySelector(".js-wh-tree-search");
        const refreshBtn = board.querySelector(".js-wh-tree-refresh");
        if (!rootEl) { return; }

        const cfg = {
            module: board.dataset.module || modName,
            tier: board.dataset.tier || "",
            basePath: board.dataset.basePath || "",
            routeUrl: board.dataset.routeUrl || "/warehouses",
        };

        if (board.dataset.whTreeBound !== "1") {
            board.dataset.whTreeBound = "1";
            refreshBtn?.addEventListener("click", () => loadTree(board, cfg, rootEl, countEl));
            searchEl?.addEventListener("input", () => {
                const q = String(searchEl.value || "").trim().toLowerCase();
                rootEl.querySelectorAll(".wh-tree-node").forEach((el) => {
                    const match = q === "" || String(el.dataset.label || "").includes(q);
                    el.classList.toggle("d-none", !match);
                });
            });
        }
        loadTree(board, cfg, rootEl, countEl);
    }

    globalThis.AmmonlyWarehousesTreeManager = { init };
    document.addEventListener("amm:viewModeChanged", (e) => {
        if (e.detail?.mode === "tree") { init(e.detail?.module || "warehouses"); }
    });
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            const b = document.getElementById("view-tree-container-warehouses");
            if (b && !b.classList.contains("d-none")) { init("warehouses"); }
        });
    } else {
        const b = document.getElementById("view-tree-container-warehouses");
        if (b && !b.classList.contains("d-none")) { init("warehouses"); }
    }
})();
