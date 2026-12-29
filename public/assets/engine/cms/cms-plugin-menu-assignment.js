/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-plugin-menu-assignment.js
 * @description 8/12 Menu Assignment interactive tree controller for Plugins (`layout_widgets`).
 */
(function () {
    const VALID_MODES = new Set(["all", "none", "selected", "except"]);
    const VALID_SHOW_ON = new Set(["both", "listing", "detail"]);
    const t = (k, fb) => { const o = globalThis.AmmonlyUtils?.t?.(k, fb); return typeof o === "string" && o ? o : fb; };
    const prefixScopedPath = (rawPath, scopedBase) => {
        let b = String(scopedBase || "");
        while (b.endsWith("/")) b = b.slice(0, -1);
        if (b) return rawPath.startsWith(`${b}/`) ? rawPath : `${b}${rawPath}`;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    };
    const el = (tag, cls, txt) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (txt !== undefined && txt !== null) n.textContent = String(txt);
        return n;
    };
    const iconEl = (cls) => { const i = el("i", cls); i.setAttribute("aria-hidden", "true"); return i; };
    const parseMenuIds = (raw) => {
        const out = new Set();
        (Array.isArray(raw) ? raw.map(String) : (String(raw || "").match(/\d+/g) || []))
            .forEach((tok) => { const n = Number.parseInt(tok, 10); if (n > 0) out.add(n); });
        return out;
    };
    const serializeMenuIds = (mode, idSet) => {
        if (mode !== "selected" && mode !== "except") return "";
        const s = Array.from(idSet).filter((n) => Number.isInteger(n) && n > 0).sort((a, b) => a - b);
        return s.length > 0 ? JSON.stringify(s) : "";
    };
    const normalizeMenuNode = (item, id) => ({
        id, parentId: item.parent_id ? Number.parseInt(String(item.parent_id), 10) : null,
        label: String(item.label || item.name || `#${id}`), type: String(item.type || "view"),
        location: String(item.menu_location || "sidebar_main"), routeUrl: String(item.route_url || ""),
        iconClass: String(item.icon_class || ""), isHome: Boolean(Number(item.is_home || 0)),
        isActive: (item.special_access ?? item.is_active) === undefined
            ? true : Number(item.special_access ?? item.is_active) === 1,
        language: String(item.language_code || "*"), sortOrder: Number(item.sort_order || 0), children: [],
    });
    const collectTreeNodes = (items, nodeMap) => {
        if (!Array.isArray(items)) return;
        items.forEach((item) => {
            const id = item && typeof item === "object" ? Number.parseInt(String(item.id || 0), 10) : 0;
            if (id <= 0 || nodeMap.has(id)) return;
            nodeMap.set(id, normalizeMenuNode(item, id)); collectTreeNodes(item.items, nodeMap);
        });
    };
    const sortTreeNodes = (list) => {
        list.sort((a, b) => (a.sortOrder - b.sortOrder) || (a.id - b.id));
        list.forEach((n) => sortTreeNodes(n.children));
    };
    function buildLocationTrees(payload) {
        const data = payload?.data || payload || {};
        const nodeMap = new Map();
        collectTreeNodes(data.sections, nodeMap);
        collectTreeNodes(data.orphans, nodeMap);
        const roots = [];
        nodeMap.forEach((node) => {
            if (node.parentId && nodeMap.has(node.parentId) && node.parentId !== node.id) {
                nodeMap.get(node.parentId).children.push(node);
            } else roots.push(node);
        });
        sortTreeNodes(roots);
        const locLabels = new Map();
        (Array.isArray(data.menu_locations) ? data.menu_locations : []).forEach((loc) => {
            const val = String(loc.value ?? loc.item_value ?? "");
            if (val !== "") locLabels.set(val, String(loc.label ?? loc.item_label ?? val));
        });
        const groups = new Map();
        roots.forEach((r) => {
            const loc = r.location || "sidebar_main";
            if (!groups.has(loc)) groups.set(loc, { code: loc, label: locLabels.get(loc) || loc, roots: [] });
            groups.get(loc).roots.push(r);
        });
        return { groups: Array.from(groups.values()), allNodes: Array.from(nodeMap.values()) };
    }
    const collectSubtreeIds = (node, acc) => {
        acc.push(node.id); node.children.forEach((c) => collectSubtreeIds(c, acc)); return acc;
    };
    function mergeMenuAssignmentParams(rawJson, includeChildren, showOn) {
        let obj = {};
        try {
            const p = JSON.parse(String(rawJson || "{}"));
            if (p && typeof p === "object" && !Array.isArray(p)) obj = p;
        } catch { obj = {}; }
        obj.include_child_items = Boolean(includeChildren);
        const normShow = String(showOn || "both").toLowerCase();
        if (normShow === "listing" || normShow === "detail") obj.show_on = normShow; else delete obj.show_on;
        return JSON.stringify(obj);
    }
    function syncRecordFormInputs(state) {
        if (state.viewMode !== "create" && state.viewMode !== "edit") return;
        const form = document.getElementById("record-form");
        const modeIn = form?.querySelector('[name="menu_assignment"]');
        const idsIn = form?.querySelector('[name="assigned_menu_ids"]');
        const paramsIn = form?.querySelector('[name="params_json"]');
        if (modeIn && modeIn.value !== state.mode) {
            modeIn.value = state.mode; modeIn.dispatchEvent(new Event("change", { bubbles: true }));
        }
        const serialized = serializeMenuIds(state.mode, state.selectedIds);
        if (idsIn && idsIn.value !== serialized) {
            idsIn.value = serialized; idsIn.dispatchEvent(new Event("input", { bubbles: true }));
        }
        if (paramsIn && "value" in paramsIn) {
            paramsIn.value = mergeMenuAssignmentParams(
                paramsIn.value || state.paramsJson, state.includeChildren, state.showOn
            );
        }
    }
    function updateSummaryAndForm(root, state) {
        const isPicker = state.mode === "selected" || state.mode === "except";
        root.querySelectorAll(".js-ma-mode-btn").forEach((btn) => {
            const act = btn.dataset.mode === state.mode;
            btn.setAttribute("aria-checked", act ? "true" : "false");
            btn.classList.toggle("is-active", act); btn.classList.toggle("border-primary", act);
            btn.classList.toggle("bg-primary-lt", act); btn.classList.toggle("bg-body", !act);
        });
        root.querySelector(".js-ma-static-notice")?.classList.toggle("d-none", isPicker);
        root.querySelector(".js-ma-tree-card")?.classList.toggle("cms-ma-tree-muted", !isPicker);
        const selCount = state.selectedIds.size, countEl = root.querySelector(".js-ma-count");
        if (countEl) countEl.textContent = `${selCount} / ${state.allIds.length}`;
        const badge = root.querySelector(".js-ma-summary-badge");
        if (badge) {
            const map = {
                all: t("On all pages", "On all pages"), none: t("No pages", "No pages"),
                selected: `${t("Only selected", "Only selected")} (${selCount})`,
                except: `${t("All except", "All except")} (${selCount})`,
            };
            badge.textContent = map[state.mode] || map.all;
        }
        syncRecordFormInputs(state);
    }
    function syncCheckboxStates(root, state) {
        const disabled = !state.canEdit || (state.mode !== "selected" && state.mode !== "except");
        root.querySelectorAll(".js-ma-item-cb").forEach((cb) => {
            cb.checked = state.selectedIds.has(Number.parseInt(cb.dataset.menuId || "0", 10));
            cb.disabled = disabled;
        });
        root.querySelectorAll(".js-ma-branch-cb").forEach((cb) => {
            const ids = (cb.dataset.descIds || "").split(",").map(Number).filter((n) => n > 0);
            const hit = ids.filter((id) => state.selectedIds.has(id)).length;
            cb.checked = ids.length > 0 && hit === ids.length;
            cb.indeterminate = hit > 0 && hit < ids.length; cb.disabled = disabled;
        });
    }
    function createBranchToggle(li) {
        const toggle = el("button", "btn btn-xs btn-ghost-secondary p-0 cms-ma-chevron js-ma-toggle-branch");
        toggle.type = "button"; toggle.setAttribute("aria-expanded", "true");
        toggle.setAttribute("aria-label", t("Toggle branch", "Toggle branch"));
        toggle.appendChild(iconEl("bi bi-chevron-down"));
        toggle.addEventListener("click", () => {
            const exp = toggle.getAttribute("aria-expanded") === "true";
            toggle.setAttribute("aria-expanded", exp ? "false" : "true");
            li.querySelector(":scope > ul.cms-ma-tree-children")?.classList.toggle("d-none", exp);
            const ico = toggle.querySelector("i");
            if (ico) ico.className = exp ? "bi bi-chevron-right" : "bi bi-chevron-down";
        });
        return toggle;
    }
    function createNodeCheckbox(node, state, isBranchGroup, onChange) {
        const cb = el("input", "form-check-input m-0 flex-shrink-0");
        cb.type = "checkbox"; cb.id = `cms-ma-cb-${state.instanceId}-${node.id}`;
        if (isBranchGroup) {
            const descIds = collectSubtreeIds(node, []).filter((id) => id !== node.id);
            cb.classList.add("js-ma-branch-cb"); cb.dataset.descIds = descIds.join(",");
            cb.addEventListener("change", () => {
                descIds.forEach((id) => (cb.checked ? state.selectedIds.add(id) : state.selectedIds.delete(id)));
                onChange();
            });
            return cb;
        }
        cb.classList.add("js-ma-item-cb"); cb.dataset.menuId = String(node.id);
        cb.addEventListener("change", () => {
            if (cb.checked) state.selectedIds.add(node.id); else state.selectedIds.delete(node.id);
            onChange();
        });
        return cb;
    }
    function createNodeLabel(node, cbId, isContainer) {
        const lbl = el("label", "d-flex align-items-center gap-1 flex-grow-1 min-w-0 mb-0 small cursor-pointer");
        lbl.setAttribute("for", cbId);
        if (node.isHome) lbl.appendChild(iconEl("bi bi-house-fill text-warning flex-shrink-0"));
        else if (node.iconClass) lbl.appendChild(iconEl(`${node.iconClass} text-secondary flex-shrink-0`));
        lbl.appendChild(el("span", isContainer ? "fw-semibold text-truncate" : "text-truncate", node.label));
        if (node.routeUrl) lbl.appendChild(el("span", "extra-small text-secondary font-monospace ms-1", node.routeUrl));
        return lbl;
    }
    function renderTreeNode(node, state, onChange) {
        const li = el("li", "cms-ma-tree-item");
        li.dataset.searchText = `${node.label} ${node.routeUrl} ${node.id}`.toLowerCase();
        const row = el("div", "d-flex align-items-center gap-2 py-1 px-2 rounded cms-ma-tree-row");
        const isContainer = node.type === "header" || node.type === "group", hasChildren = node.children.length > 0;
        const cb = createNodeCheckbox(node, state, isContainer && hasChildren, onChange);
        row.append(hasChildren ? createBranchToggle(li) : el("span", "cms-ma-chevron-spacer"),
            cb, createNodeLabel(node, cb.id, isContainer));
        if (node.language && node.language !== "*") {
            row.appendChild(el("span", "badge bg-info-lt text-info extra-small text-uppercase", node.language));
        }
        if (!node.isActive) row.appendChild(el("span", "badge bg-secondary-lt text-secondary extra-small",
            t("Disabled", "Disabled")));
        li.appendChild(row);
        if (hasChildren) {
            const ul = el("ul", "list-unstyled cms-ma-tree-children ms-3 ps-2 border-start");
            node.children.forEach((child) => ul.appendChild(renderTreeNode(child, state, onChange)));
            li.appendChild(ul);
        }
        return li;
    }
    function createGroupActions(group, state, onChange) {
        const groupIds = []; group.roots.forEach((r) => collectSubtreeIds(r, groupIds));
        const selectable = groupIds.filter((id) => state.selectableSet.has(id)), btns = el("div", "d-flex gap-1");
        [[t("All", "All"), "primary", true], [t("Clear", "Clear"), "secondary", false]].forEach(([lbl, tone, add]) => {
            const b = Object.assign(el("button", `btn btn-xs btn-ghost-${tone} py-0 px-1`, lbl), { type: "button" });
            b.addEventListener("click", () => {
                if (state.mode !== "selected" && state.mode !== "except") return;
                selectable.forEach((id) => (add ? state.selectedIds.add(id) : state.selectedIds.delete(id)));
                onChange();
            });
            btns.appendChild(b);
        });
        return btns;
    }
    function renderLocationGroups(root, state, onChange) {
        const body = root.querySelector(".js-ma-tree-body");
        if (!body) return;
        body.replaceChildren();
        if (state.groups.length === 0) {
            const emptyTxt = t("No menu items found for this tier.", "No menu items found for this tier.");
            body.appendChild(el("div", "text-center text-secondary py-4 small", emptyTxt));
            return;
        }
        state.groups.forEach((group) => {
            const wrapper = el("div", "mb-3 js-ma-loc-group");
            const head = el("div", "d-flex align-items-center justify-content-between mb-1 pb-1 border-bottom");
            head.appendChild(el("span", "extra-small fw-bold text-uppercase text-secondary", group.label));
            if (state.canEdit) head.appendChild(createGroupActions(group, state, onChange));
            const ul = el("ul", "list-unstyled mb-0 cms-ma-tree");
            group.roots.forEach((r) => ul.appendChild(renderTreeNode(r, state, onChange)));
            wrapper.append(head, ul); body.appendChild(wrapper);
        });
    }
    function applySearchFilter(root, query) {
        const needle = String(query || "").trim().toLowerCase();
        root.querySelectorAll(".js-ma-loc-group").forEach((grp) => {
            let hits = 0;
            grp.querySelectorAll("li.cms-ma-tree-item").forEach((li) => {
                const sub = Array.from(li.querySelectorAll("li.cms-ma-tree-item"))
                    .some((c) => (c.dataset.searchText || "").includes(needle));
                const show = needle === "" || (li.dataset.searchText || "").includes(needle) || sub;
                li.classList.toggle("d-none", !show); if (show) hits++;
            });
            grp.classList.toggle("d-none", needle !== "" && hits === 0);
        });
    }
    function setAllBranchesExpanded(root, expanded) {
        const cls = expanded ? "bi bi-chevron-down" : "bi bi-chevron-right";
        root.querySelectorAll(".js-ma-toggle-branch").forEach((btn) => {
            btn.setAttribute("aria-expanded", expanded ? "true" : "false");
            btn.closest("li")?.querySelector(":scope > ul.cms-ma-tree-children")?.classList.toggle("d-none", !expanded);
            const ico = btn.querySelector("i"); if (ico) ico.className = cls;
        });
    }
    function syncDetailQuickEditRows(mode, serialized) {
        const sync = globalThis.AmmonlyDetailQuickEdit?.syncRowDisplayValue;
        const rMode = document.querySelector('.engine-detail-editable[data-field-key="menu_assignment"]');
        const rIds = document.querySelector('.engine-detail-editable[data-field-key="assigned_menu_ids"]');
        if (rMode && sync) sync(rMode, "menu_assignment", mode);
        if (rIds && sync) sync(rIds, "assigned_menu_ids", serialized);
    }
    async function saveAssignment(root, state) {
        const statusEl = root.querySelector(".js-ma-status"), saveBtn = root.querySelector(".js-ma-save-btn");
        if (!state.canEdit || state.recordId <= 0) return;
        const serialized = serializeMenuIds(state.mode, state.selectedIds);
        const rawUrl = `/api/v1/engine/${encodeURIComponent(state.module)}/${state.recordId}`;
        const url = prefixScopedPath(rawUrl, state.basePath);
        if (saveBtn) saveBtn.disabled = true;
        if (statusEl) statusEl.textContent = t("Saving menu assignment...", "Saving menu assignment...");
        try {
            const payload = { menu_assignment: state.mode, assigned_menu_ids: serialized };
            if (state.hasParamsControl) {
                state.paramsJson = mergeMenuAssignmentParams(state.paramsJson, state.includeChildren, state.showOn);
                payload.params_json = state.paramsJson;
            }
            const headers = {
                "Content-Type": "application/json", "Accept": "application/json",
                ...(state.tier ? { "X-Admin-Tier": state.tier } : {}),
            };
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: "PUT", headers, body: JSON.stringify(payload),
            });
            if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
            const msg = t("Menu assignment saved.", "Menu assignment saved.");
            if (statusEl) statusEl.textContent = msg;
            globalThis.AmmonlyUtils?.showToast?.("success", msg);
            syncDetailQuickEditRows(state.mode, serialized);
        } catch (err) {
            if (statusEl) statusEl.textContent = `${t("Save failed", "Save failed")}: ${err.message}`;
        } finally { if (saveBtn) saveBtn.disabled = false; }
    }
    function bindToolbar(root, state, refreshUi) {
        const ensurePicker = () => {
            if (state.mode !== "selected" && state.mode !== "except") state.mode = "selected";
        };
        const bind = (sel, ev, fn) => root.querySelector(sel)?.addEventListener(ev, fn);
        root.querySelectorAll(".js-ma-mode-btn").forEach((btn) => btn.addEventListener("click", () => {
            if (state.canEdit && VALID_MODES.has(btn.dataset.mode)) { state.mode = btn.dataset.mode; refreshUi(); }
        }));
        bind(".js-ma-select-all", "click", () => {
            if (state.canEdit) { ensurePicker(); state.allIds.forEach((id) => state.selectedIds.add(id)); refreshUi(); }
        });
        bind(".js-ma-select-none", "click", () => { if (state.canEdit) { state.selectedIds.clear(); refreshUi(); } });
        bind(".js-ma-invert", "click", () => {
            if (!state.canEdit) return;
            ensurePicker();
            const sel = state.selectedIds;
            state.allIds.forEach((id) => (sel.has(id) ? sel.delete(id) : sel.add(id)));
            refreshUi();
        });
        bind(".js-ma-expand-all", "click", () => setAllBranchesExpanded(root, true));
        bind(".js-ma-collapse-all", "click", () => setAllBranchesExpanded(root, false));
        bind(".js-ma-search", "input", (e) => applySearchFilter(root, e.target.value));
        bind(".js-ma-include-children", "change", (e) => {
            if (state.canEdit) { state.includeChildren = Boolean(e.target.checked); refreshUi(); }
        });
        bind(".js-ma-show-on", "change", (e) => {
            const val = String(e.target.value || "both").toLowerCase();
            if (state.canEdit && VALID_SHOW_ON.has(val)) { state.showOn = val; refreshUi(); }
        });
        bind(".js-ma-save-btn", "click", () => saveAssignment(root, state));
        const fm = (state.viewMode === "create" || state.viewMode === "edit")
            ? document.querySelector('#record-form [name="menu_assignment"]') : null;
        fm?.addEventListener("change", () => {
            const next = String(fm.value || "").toLowerCase();
            if (VALID_MODES.has(next) && next !== state.mode) { state.mode = next; refreshUi(); }
        });
    }
    let instanceSeq = 0;
    async function loadMenuTreeIntoPanel(root, state, refreshUi) {
        try {
            const url = prefixScopedPath(
                `/api/v1/menu/manage-tree?tier_id=${encodeURIComponent(String(state.tierId))}`,
                state.basePath
            );
            const resp = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
            if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
            const tree = buildLocationTrees(await resp.json());
            state.groups = tree.groups;
            state.allIds = tree.allNodes
                .filter((n) => !(n.children.length > 0 && (n.type === "header" || n.type === "group")))
                .map((n) => n.id);
            state.selectableSet = new Set(state.allIds);
            renderLocationGroups(root, state, refreshUi); refreshUi();
        } catch (err) {
            const body = root.querySelector(".js-ma-tree-body");
            if (!body) return;
            body.replaceChildren(el("div", "alert alert-warning mb-0 small",
                `${t("Failed to load menu tree", "Failed to load menu tree")}: ${err.message}`));
        }
    }
    function createInitialState(root) {
        const d = root.dataset, mode = String(d.initialMode || "all").toLowerCase();
        const show = String(d.showOn || "both").toLowerCase();
        const hasCtrl = d.initialParams !== undefined
            || Boolean(root.querySelector(".js-ma-include-children, .js-ma-show-on"));
        return {
            instanceId: ++instanceSeq, module: d.module || "layout_widgets",
            recordId: Number.parseInt(d.recordId || "0", 10), viewMode: d.viewMode || "detail",
            tier: (d.tier || "panel").trim(), tierId: Number.parseInt(d.tierId || "1", 10) || 1,
            basePath: d.basePath || "", canEdit: d.canEdit === "1",
            mode: VALID_MODES.has(mode) ? mode : "all", includeChildren: d.includeChildren !== "0",
            showOn: VALID_SHOW_ON.has(show) ? show : "both", paramsJson: d.initialParams || "{}",
            hasParamsControl: hasCtrl, selectedIds: parseMenuIds(d.initialIds || ""),
            groups: [], allIds: [], selectableSet: new Set(),
        };
    }
    async function initPanel(root) {
        if (!root || root.dataset.maBound === "1") return;
        root.dataset.maBound = "1";
        const state = createInitialState(root);
        const refreshUi = () => { updateSummaryAndForm(root, state); syncCheckboxStates(root, state); };
        bindToolbar(root, state, refreshUi); refreshUi(); await loadMenuTreeIntoPanel(root, state, refreshUi);
    }
    const initAll = (scope) => (scope instanceof Element || scope instanceof Document ? scope : document)
        .querySelectorAll(".js-cms-plugin-menu-assignment").forEach(initPanel);
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
    else initAll(document);
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));
    globalThis.AmmonlyCmsPluginMenuAssignment = {
        initAll, initPanel, parseMenuIds, serializeMenuIds, buildLocationTrees,
    };
})();
