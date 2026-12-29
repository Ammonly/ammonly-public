/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-menu-plugins-assignment.js
 * @description 8/12 "Assigned Plugins" controller on Menu Item (`system_menu`) views.
 *              Lists tier plugins, computes 4-mode visibility (`all`, `none`, `selected`, `except`),
 *              supports "Hide unassigned" & position filters, and provides 1-click Show/Hide toggling.
 */
(function () {
    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    function prefixScopedPath(rawPath, scopedBase) {
        let b = String(scopedBase || "");
        while (b.endsWith("/")) b = b.slice(0, -1);
        if (b) return rawPath.startsWith(`${b}/`) ? rawPath : `${b}${rawPath}`;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    }

    function parseIds(raw) {
        const out = new Set();
        const matches = String(raw || "").match(/\d+/g) || [];
        matches.forEach((tok) => { const n = Number.parseInt(tok, 10); if (n > 0) out.add(n); });
        return out;
    }

    /** Evaluates whether a plugin row displays on `menuId` and returns status metadata. */
    function evaluatePluginVisibility(plugin, menuId) {
        const mode = String(plugin?.menu_assignment || "all").trim().toLowerCase();
        const ids = parseIds(plugin?.assigned_menu_ids);
        if (mode === "none") {
            return { visible: false, mode: "none", tone: "secondary", badge: t("No pages", "No pages") };
        }
        if (mode === "selected") {
            const on = ids.has(menuId);
            return {
                visible: on,
                mode: "selected",
                tone: on ? "primary" : "secondary",
                badge: on ? t("Yes (Selected)", "Yes (Selected)") : t("No (Selected)", "No (Selected)"),
            };
        }
        if (mode === "except") {
            const excluded = ids.has(menuId);
            return {
                visible: !excluded,
                mode: "except",
                tone: excluded ? "warning" : "info",
                badge: excluded ? t("Excluded here", "Excluded here") : t("Yes (Except)", "Yes (Except)"),
            };
        }
        return { visible: true, mode: "all", tone: "success", badge: t("All pages", "All pages") };
    }

    function serializeSortedIds(idSet) {
        const arr = Array.from(idSet).sort((a, b) => a - b);
        return arr.length > 0 ? JSON.stringify(arr) : "";
    }

    function updateSetMode(ids, menuId, addId, activeMode, emptyMode) {
        if (addId) ids.add(menuId);
        else ids.delete(menuId);
        return ids.size === 0
            ? { menu_assignment: emptyMode, assigned_menu_ids: "" }
            : { menu_assignment: activeMode, assigned_menu_ids: serializeSortedIds(ids) };
    }

    /** Computes the next `{ menu_assignment, assigned_menu_ids }` payload when toggling visibility on `menuId`. */
    function computeNextAssignment(plugin, menuId, wantVisible) {
        const mode = String(plugin?.menu_assignment || "all").trim().toLowerCase();
        const ids = parseIds(plugin?.assigned_menu_ids);
        if (mode === "selected") return updateSetMode(ids, menuId, wantVisible, "selected", "none");
        if (mode === "except") return updateSetMode(ids, menuId, !wantVisible, "except", "all");
        if (mode === "none") {
            return wantVisible
                ? { menu_assignment: "selected", assigned_menu_ids: JSON.stringify([menuId]) }
                : { menu_assignment: "none", assigned_menu_ids: "" };
        }
        return wantVisible
            ? { menu_assignment: "all", assigned_menu_ids: "" }
            : { menu_assignment: "except", assigned_menu_ids: JSON.stringify([menuId]) };
    }

    async function fetchAllTierPlugins(basePath, targetTier) {
        const all = [];
        for (let page = 1; page <= 10; page += 1) {
            const url = prefixScopedPath(`/api/v1/engine/layout_widgets?page=${page}&limit=100`, basePath);
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                headers: {
                    "Accept": "application/json",
                    ...(targetTier ? { "X-Admin-Tier": targetTier } : {}),
                },
            });
            if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
            const json = await resp.json();
            const payload = json?.data || json || {};
            const rows = Array.isArray(payload.records) ? payload.records : [];
            all.push(...rows);
            const totalPages = Number(payload.total_pages || 1);
            if (page >= totalPages || rows.length === 0) break;
        }
        return all;
    }

    function populatePositions(selectEl, plugins) {
        if (!selectEl) return;
        const current = selectEl.value;
        const positions = Array.from(new Set(
            plugins.map((p) => String(p.position_code || "").trim()).filter(Boolean)
        )).sort((a, b) => a.localeCompare(b));
        selectEl.replaceChildren();
        const allOpt = document.createElement("option");
        allOpt.value = "";
        allOpt.textContent = t("All positions", "All positions");
        selectEl.appendChild(allOpt);
        positions.forEach((pos) => {
            const opt = document.createElement("option");
            opt.value = pos;
            opt.textContent = pos;
            selectEl.appendChild(opt);
        });
        selectEl.value = positions.includes(current) ? current : "";
    }

    function renderPluginRow(plugin, state, onToggle) {
        const vis = evaluatePluginVisibility(plugin, state.menuId);
        const tr = document.createElement("tr");

        const tdTitle = document.createElement("td");
        tdTitle.className = "py-2 px-3";
        const titleWrap = document.createElement("div");
        titleWrap.className = "d-flex align-items-center gap-2";
        const titleLink = document.createElement("a");
        titleLink.className = "fw-semibold text-reset text-decoration-none";
        titleLink.href = prefixScopedPath(
            `/system/widgets-layout/${encodeURIComponent(String(plugin.id))}`,
            state.basePath
        );
        titleLink.textContent = String(plugin.title || plugin.name || `#${plugin.id}`);
        titleWrap.appendChild(titleLink);
        if (plugin.is_active !== undefined && !Number(plugin.is_active)) {
            const off = document.createElement("span");
            off.className = "badge bg-secondary-lt text-secondary extra-small";
            off.textContent = t("Disabled", "Disabled");
            titleWrap.appendChild(off);
        }
        tdTitle.appendChild(titleWrap);
        if (plugin.widget_key) {
            const keyEl = document.createElement("div");
            keyEl.className = "extra-small text-secondary font-monospace";
            keyEl.textContent = String(plugin.widget_key);
            tdTitle.appendChild(keyEl);
        }

        const tdPos = document.createElement("td");
        tdPos.className = "py-2 px-2";
        const posBadge = document.createElement("span");
        posBadge.className = "badge bg-secondary-lt text-secondary font-monospace";
        posBadge.textContent = String(plugin.position_code || "-");
        tdPos.appendChild(posBadge);

        const tdVis = document.createElement("td");
        tdVis.className = "py-2 px-2";
        const visBadge = document.createElement("span");
        visBadge.className = `badge bg-${vis.tone}-lt text-${vis.tone}`;
        visBadge.textContent = vis.badge;
        tdVis.appendChild(visBadge);

        const tdAct = document.createElement("td");
        tdAct.className = "py-2 px-3 text-end text-nowrap";
        if (state.canEdit) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = vis.visible ? "btn btn-xs btn-outline-warning" : "btn btn-xs btn-outline-success";
            btn.textContent = vis.visible ? t("Hide here", "Hide here") : t("Show here", "Show here");
            btn.addEventListener("click", () => onToggle(plugin, !vis.visible, btn));
            tdAct.appendChild(btn);
        }

        tr.append(tdTitle, tdPos, tdVis, tdAct);
        return tr;
    }

    function renderList(root, state, onToggle) {
        const listEl = root.querySelector(".js-mp-list");
        const summaryEl = root.querySelector(".js-mp-summary");
        if (!listEl) return;

        const needle = String(root.querySelector(".js-mp-search")?.value || "").trim().toLowerCase();
        const posFilter = String(root.querySelector(".js-mp-position")?.value || "").trim();
        const hideUnassigned = Boolean(root.querySelector(".js-mp-hide-unassigned")?.checked);

        let visibleOnMenuCount = 0;
        const filtered = state.plugins.filter((p) => {
            const vis = evaluatePluginVisibility(p, state.menuId);
            if (vis.visible) visibleOnMenuCount += 1;
            if (hideUnassigned && !vis.visible) return false;
            if (posFilter !== "" && String(p.position_code || "") !== posFilter) return false;
            if (needle !== "") {
                const hay = `${p.title || ""} ${p.widget_key || ""} ${p.position_code || ""}`.toLowerCase();
                if (!hay.includes(needle)) return false;
            }
            return true;
        });

        if (summaryEl) summaryEl.textContent = `${visibleOnMenuCount} / ${state.plugins.length}`;
        listEl.replaceChildren();
        if (filtered.length === 0) {
            const empty = document.createElement("div");
            empty.className = "text-center text-secondary py-4 small";
            empty.textContent = t("No plugins match the active filter.", "No plugins match the active filter.");
            listEl.appendChild(empty);
            return;
        }

        const table = document.createElement("table");
        table.className = "table table-sm table-vcenter card-table mb-0";
        const thead = document.createElement("thead");
        const hr = document.createElement("tr");
        [
            t("Plugin", "Plugin"),
            t("Position", "Position"),
            t("Display", "Display"),
            t("Action", "Action"),
        ].forEach((hdr, idx) => {
            const th = document.createElement("th");
            th.textContent = hdr;
            if (idx === 3) th.className = "text-end";
            hr.appendChild(th);
        });
        thead.appendChild(hr);
        const tbody = document.createElement("tbody");
        filtered.forEach((p) => tbody.appendChild(renderPluginRow(p, state, onToggle)));
        table.append(thead, tbody);
        listEl.appendChild(table);
    }

    async function initPanel(root) {
        if (!root || root.dataset.mpBound === "1") return;
        root.dataset.mpBound = "1";

        const state = {
            menuId: Number.parseInt(root.dataset.menuId || "0", 10),
            targetTier: (root.dataset.targetTier || "panel").trim(),
            basePath: root.dataset.basePath || "",
            canEdit: root.dataset.canEdit === "1",
            plugins: [],
        };
        const statusEl = root.querySelector(".js-mp-status");

        const handleToggle = async (plugin, wantVisible, btn) => {
            if (!state.canEdit || state.menuId <= 0) return;
            const next = computeNextAssignment(plugin, state.menuId, wantVisible);
            const url = prefixScopedPath(
                `/api/v1/engine/layout_widgets/${encodeURIComponent(String(plugin.id))}`,
                state.basePath
            );
            btn.disabled = true;
            if (statusEl) statusEl.textContent = t("Updating plugin assignment...", "Updating plugin assignment...");
            try {
                const resp = await globalThis.AmmonlyApiClient.raw(url, {
                    method: "PUT",
                    headers: {
                        "Content-Type": "application/json", "Accept": "application/json",
                        "X-CSRF-Token": getCsrfToken(),
                        ...(state.targetTier ? { "X-Admin-Tier": state.targetTier } : {}),
                    },
                    body: JSON.stringify(next),
                });
                if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
                plugin.menu_assignment = next.menu_assignment;
                plugin.assigned_menu_ids = next.assigned_menu_ids;
                const msg = t("Plugin assignment updated.", "Plugin assignment updated.");
                if (statusEl) statusEl.textContent = msg;
                globalThis.AmmonlyUtils?.showToast?.("success", msg);
                renderList(root, state, handleToggle);
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Update failed", "Update failed")}: ${err.message}`;
                btn.disabled = false;
            }
        };

        const load = async () => {
            if (state.menuId <= 0) return;
            try {
                state.plugins = await fetchAllTierPlugins(state.basePath, state.targetTier);
                populatePositions(root.querySelector(".js-mp-position"), state.plugins);
                renderList(root, state, handleToggle);
            } catch (err) {
                const listEl = root.querySelector(".js-mp-list");
                if (listEl) {
                    listEl.replaceChildren();
                    const box = document.createElement("div");
                    box.className = "alert alert-warning m-3 small";
                    box.textContent = `${t("Failed to load plugins", "Failed to load plugins")}: ${err.message}`;
                    listEl.appendChild(box);
                }
            }
        };

        const rerender = () => renderList(root, state, handleToggle);
        root.querySelector(".js-mp-search")?.addEventListener("input", rerender);
        root.querySelector(".js-mp-position")?.addEventListener("change", rerender);
        root.querySelector(".js-mp-hide-unassigned")?.addEventListener("change", rerender);
        root.querySelector(".js-mp-refresh")?.addEventListener("click", load);
        load();
    }

    function initAll(scope) {
        const container = scope instanceof Element || scope instanceof Document ? scope : document;
        container.querySelectorAll(".js-cms-menu-plugins-panel").forEach(initPanel);
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
    else initAll(document);
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));

    globalThis.AmmonlyCmsMenuPluginsAssignment = {
        initAll, initPanel, evaluatePluginVisibility, computeNextAssignment,
    };
})();
