/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/categories/categories-tree-manager.js
 * @description Interactive drag-and-drop Category Tree Manager for `categories` (#94) and `shop_categories` (#122).
 */
(function () {
    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function buildTree(rows) {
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
        const sortRec = (list) => {
            list.sort((a, b) => Number(a.sort_order || 0) - Number(b.sort_order || 0) || Number(a.id) - Number(b.id));
            list.forEach((n) => sortRec(n.children));
        };
        sortRec(roots);
        return roots;
    }

    function createNodeCard(node, depth, cfg, onToggleActive) {
        const wrap = document.createElement("div");
        wrap.className = "cms-cat-tree-node";
        wrap.dataset.id = String(node.id);
        wrap.dataset.label = String(node.category_name || node.name || "").toLowerCase();
        wrap.setAttribute("role", "treeitem");

        const row = document.createElement("div");
        row.className = "d-flex align-items-center justify-content-between gap-2 p-2 rounded border bg-body";
        if (depth > 0) row.classList.add("ms-4");

        const left = document.createElement("div");
        left.className = "d-flex align-items-center gap-2 min-w-0";

        const handle = document.createElement("span");
        handle.className = "cms-cat-drag-handle text-secondary cursor-move";
        const gripIcon = document.createElement("i");
        gripIcon.className = "bi bi-grip-vertical";
        gripIcon.setAttribute("aria-hidden", "true");
        handle.appendChild(gripIcon);

        const titleLink = document.createElement("a");
        titleLink.className = "fw-semibold text-body text-decoration-none text-truncate";
        titleLink.href = `${cfg.routeUrl}/${Number(node.id)}`;
        titleLink.textContent = String(node.category_name || node.name || `#${node.id}`);

        const slugBadge = document.createElement("span");
        slugBadge.className = "badge bg-secondary-lt text-secondary font-monospace d-none d-md-inline";
        slugBadge.textContent = `/${String(node.slug || "")}`;

        left.append(handle, titleLink, slugBadge);

        const right = document.createElement("div");
        right.className = "d-flex align-items-center gap-2 flex-shrink-0";

        const swWrap = document.createElement("label");
        swWrap.className = "form-check form-switch mb-0";
        const sw = document.createElement("input");
        sw.type = "checkbox";
        sw.className = "form-check-input";
        sw.checked = Number(node.is_active ?? 1) === 1;
        sw.setAttribute("aria-label", t("Toggle category visibility", "Toggle category visibility"));
        sw.addEventListener("change", () => onToggleActive(Number(node.id), sw.checked ? 1 : 0, sw));
        swWrap.appendChild(sw);

        const studioBtn = document.createElement("a");
        studioBtn.className = "btn btn-xs btn-outline-primary";
        studioBtn.href = `${cfg.routeUrl}/${Number(node.id)}`;
        studioBtn.textContent = t("Edit Studio", "Edit Studio");

        const subBtn = document.createElement("a");
        subBtn.className = "btn btn-xs btn-outline-secondary";
        subBtn.href = `${cfg.routeUrl}/create?parent_id=${Number(node.id)}`;
        subBtn.title = t("Add Subcategory", "Add Subcategory");
        subBtn.textContent = "+";

        right.append(swWrap, studioBtn, subBtn);
        row.append(left, right);
        wrap.appendChild(row);

        if (node.children.length > 0) {
            const kids = document.createElement("div");
            kids.className = "cms-cat-children d-flex flex-column gap-1.5 mt-1.5";
            kids.dataset.parentId = String(node.id);
            node.children.forEach((child) => kids.appendChild(createNodeCard(child, depth + 1, cfg, onToggleActive)));
            wrap.appendChild(kids);
        }
        return wrap;
    }

    async function updateCategory(cfg, id, body) {
        const url = `${cfg.basePath}/api/v1/engine/${encodeURIComponent(cfg.module)}/${id}`;
        const resp = await globalThis.AmmonlyApiClient.raw(url, {
            method: "PUT",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
                "X-Requested-With": "XMLHttpRequest",
                ...(cfg.tier ? { "X-Admin-Tier": cfg.tier } : {}),
            },
            body: JSON.stringify(body),
        });
        if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
    }

    function init(modName) {
        const board = document.getElementById(`view-tree-container-${modName}`)
            || document.querySelector(".js-categories-tree-board");
        if (!board) return;

        const rootEl = board.querySelector(".js-cat-tree-root");
        const countEl = board.querySelector(".js-cat-tree-count");
        const statusEl = board.querySelector(".js-cat-tree-status");
        const searchEl = board.querySelector(".js-cat-tree-search");
        const refreshBtn = board.querySelector(".js-cat-tree-refresh");
        if (!rootEl) return;

        const cfg = {
            module: board.dataset.module || modName || "categories",
            tier: board.dataset.tier || "",
            basePath: board.dataset.basePath || "",
            routeUrl: board.dataset.routeUrl || "/categories",
        };
        let sortables = [];

        const bindSortables = () => {
            sortables.forEach((s) => s?.destroy?.());
            sortables = [];
            if (typeof globalThis.Sortable !== "function") return;
            const lists = [rootEl, ...rootEl.querySelectorAll(".cms-cat-children")];
            lists.forEach((listEl) => {
                sortables.push(new globalThis.Sortable(listEl, {
                    handle: ".cms-cat-drag-handle",
                    animation: 150,
                    onEnd: async () => {
                        const nodes = Array.from(listEl.children).filter((c) => c.dataset?.id);
                        if (statusEl) statusEl.textContent = t("Saving order...", "Saving order...");
                        try {
                            await Promise.all(nodes.map((n, idx) => updateCategory(
                                cfg, Number.parseInt(n.dataset.id, 10), { sort_order: idx + 1 }
                            )));
                            const okMsg = t("Category order updated.", "Category order updated.");
                            if (statusEl) statusEl.textContent = okMsg;
                        } catch (err) {
                            const msg = `${t("Save failed", "Save failed")}: ${err.message}`;
                            if (statusEl) statusEl.textContent = msg;
                        }
                    },
                }));
            });
        };

        const load = async () => {
            const url = `${cfg.basePath}/api/v1/engine/${encodeURIComponent(cfg.module)}?limit=200`;
            try {
                const resp = await globalThis.AmmonlyApiClient.raw(url, {
                    headers: {
                        "Accept": "application/json",
                        ...(cfg.tier ? { "X-Admin-Tier": cfg.tier } : {}),
                    },
                });
                if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
                const payload = await resp.json();
                const rows = payload?.data?.records || payload?.records || payload?.data || [];
                const list = Array.isArray(rows) ? rows : [];
                if (countEl) countEl.textContent = String(list.length);
                rootEl.replaceChildren();
                if (list.length === 0) {
                    const empty = document.createElement("div");
                    empty.className = "text-center text-secondary py-4 small";
                    empty.textContent = t("No categories found.", "No categories found.");
                    rootEl.appendChild(empty);
                    return;
                }
                const tree = buildTree(list);
                const onToggleActive = async (id, val, sw) => {
                    try {
                        await updateCategory(cfg, id, { is_active: val });
                        if (statusEl) statusEl.textContent = t("Category visibility updated.", "Visibility updated.");
                    } catch {
                        sw.checked = !sw.checked;
                    }
                };
                tree.forEach((n) => rootEl.appendChild(createNodeCard(n, 0, cfg, onToggleActive)));
                bindSortables();
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Load error", "Load error")}: ${err.message}`;
            }
        };

        if (board.dataset.catTreeBound !== "1") {
            board.dataset.catTreeBound = "1";
            refreshBtn?.addEventListener("click", load);
            searchEl?.addEventListener("input", () => {
                const q = String(searchEl.value || "").trim().toLowerCase();
                rootEl.querySelectorAll(".cms-cat-tree-node").forEach((n) => {
                    const match = q === "" || String(n.dataset.label || "").includes(q);
                    n.classList.toggle("d-none", !match);
                });
            });
        }
        load();
    }

    globalThis.AmmonlyCategoriesTreeManager = { init, buildTree };
})();
