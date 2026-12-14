/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/workflows/workflow-command-picker.js
 * @description Scalable server-searchable Workflow Command Picker (200ms debounce, mode filter pills,
 *              infinite scroll pagination, and direct ID hydration for 1000+ workflows).
 * @module Modules/Workflows/CommandPicker
 */

(function () {
    const PAGE_LIMIT = 25;
    const DEBOUNCE_MS = 200;

    const byId = (id) => document.getElementById(id);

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

    function normalizeMode(record) {
        const raw = String(record?.execution_mode || "").toLowerCase();
        if (raw === "disabled" || raw === "manual" || raw === "automatic") {
            return raw;
        }
        const inactive = record?.status === "inactive"
            || record?.is_active === false || Number(record?.is_active) === 0;
        return inactive ? "disabled" : "automatic";
    }

    function createPickerController(options) {
        const onSelect = typeof options?.onSelect === "function" ? options.onSelect : () => {};
        const state = {
            items: [],
            selectedId: 0,
            selectedRecord: null,
            search: "",
            modeFilter: "",
            page: 1,
            totalPages: 1,
            total: 0,
            loading: false,
            debounceTimer: null,
        };

        function buildQueryUrl(page) {
            const params = new URLSearchParams();
            params.set("page", String(page));
            params.set("limit", String(PAGE_LIMIT));
            params.set("sort", "id");
            params.set("dir", "ASC");

            const trimmed = state.search.trim();
            if (trimmed !== "") {
                const numericMatch = /^#?(\d+)$/.exec(trimmed);
                if (numericMatch) {
                    params.set("filter[id]", numericMatch[1]);
                } else {
                    params.set("filter[name]", trimmed);
                }
            }
            if (state.modeFilter !== "") {
                params.set("filter[execution_mode]", state.modeFilter);
            }
            return prefixApiUrl(`/api/v1/engine/workflows?${params.toString()}`);
        }

        function updateTriggerDisplay(record) {
            const dot = byId("wf-cmd-picker-dot");
            const label = byId("wf-cmd-picker-label");
            const meta = byId("wf-cmd-picker-meta");
            if (!label) {
                return;
            }
            if (!record || !record.id) {
                label.textContent = "Select workflow...";
                meta?.classList.add("d-none");
                if (dot) { dot.className = "wf-mode-dot wf-mode-dot--disabled"; }
                return;
            }

            const mode = normalizeMode(record);
            if (dot) {
                dot.className = `wf-mode-dot wf-mode-dot--${mode}`;
            }
            label.textContent = `#${record.id} ${record.name || "Workflow"}`;
            if (meta) {
                const modText = [record.target_module, record.trigger_type].filter(Boolean).join(" · ");
                meta.textContent = modText;
                meta.classList.toggle("d-none", modText === "");
            }
        }

        function createOptionButton(wf) {
            const id = Number(wf.id || 0);
            const mode = normalizeMode(wf);
            const isSelected = id === state.selectedId;
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = `list-group-item list-group-item-action py-1 px-2 d-flex align-items-center `
                + `justify-content-between gap-2 ${isSelected ? "active" : ""}`;
            btn.setAttribute("role", "option");
            btn.setAttribute("aria-selected", isSelected ? "true" : "false");
            btn.dataset.workflowId = String(id);

            const left = document.createElement("span");
            left.className = "d-inline-flex align-items-center gap-2 min-w-0 text-truncate";
            const dot = document.createElement("span");
            dot.className = `wf-mode-dot wf-mode-dot--${mode} flex-shrink-0`;
            dot.setAttribute("aria-hidden", "true");
            const title = document.createElement("span");
            title.className = "small fw-medium text-truncate";
            title.textContent = `#${id} ${wf.name || "Workflow"}`;
            left.append(dot, title);

            const right = document.createElement("span");
            right.className = "badge bg-secondary-lt text-secondary flex-shrink-0";
            right.textContent = [wf.target_module, wf.trigger_type].filter(Boolean).join(" · ") || mode;

            btn.append(left, right);
            btn.addEventListener("click", () => {
                state.selectedId = id;
                state.selectedRecord = wf;
                updateTriggerDisplay(wf);
                renderList();
                closeDropdown();
                onSelect(id, wf);
            });
            return btn;
        }

        function closeDropdown() {
            const toggle = byId("btn-wf-cmd-picker-toggle");
            if (toggle && globalThis.bootstrap?.Dropdown) {
                globalThis.bootstrap.Dropdown.getInstance(toggle)?.hide();
            }
        }

        function renderList() {
            const listEl = byId("wf-cmd-picker-list");
            const countEl = byId("wf-cmd-picker-count");
            if (!listEl) {
                return;
            }
            listEl.replaceChildren();
            if (state.items.length === 0) {
                const empty = document.createElement("div");
                empty.className = "text-secondary small text-center py-3";
                empty.textContent = state.loading ? "Searching workflows..." : "No matching workflows";
                listEl.appendChild(empty);
            } else {
                for (const wf of state.items) {
                    listEl.appendChild(createOptionButton(wf));
                }
            }
            if (countEl) {
                const total = Math.max(state.total, state.items.length);
                countEl.textContent = `${state.items.length} / ${total} workflows`;
            }
        }

        function extractRecordsArray(data) {
            if (Array.isArray(data?.records)) {
                return data.records;
            }
            return Array.isArray(data) ? data : [];
        }

        async function fetchPage(page, append = false) {
            if (state.loading) {
                return;
            }
            state.loading = true;
            byId("wf-cmd-picker-loading")?.classList.remove("d-none");
            try {
                const res = await globalThis.AmmonlyApiClient.raw(buildQueryUrl(page), {
                    headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" },
                });
                const json = await res.json();
                const data = json?.data || {};
                const records = extractRecordsArray(data);
                state.page = page;
                state.total = Number(data.total ?? records.length);
                state.totalPages = Math.max(1, Number(data.total_pages ?? 1));
                state.items = append ? state.items.concat(records) : records;
                renderList();
            } catch (err) {
                globalThis.console?.warn?.("Workflow picker fetch error:", err);
                renderList();
            } finally {
                state.loading = false;
                byId("wf-cmd-picker-loading")?.classList.add("d-none");
            }
        }

        async function loadInitial(preferredId = 0) {
            await fetchPage(1, false);
            if (preferredId > 0) {
                const existing = state.items.find((w) => Number(w.id) === preferredId);
                state.selectedId = preferredId;
                state.selectedRecord = existing || { id: preferredId, name: `Workflow #${preferredId}` };
                updateTriggerDisplay(state.selectedRecord);
                renderList();
                return preferredId;
            }
            if (state.items.length > 0) {
                const first = state.items[0];
                state.selectedId = Number(first.id);
                state.selectedRecord = first;
                updateTriggerDisplay(first);
                renderList();
                return state.selectedId;
            }
            updateTriggerDisplay(null);
            return 0;
        }

        function syncRecordMetadata(summaryData) {
            if (!summaryData || !summaryData.workflow_id) {
                return;
            }
            const id = Number(summaryData.workflow_id);
            const enriched = {
                id,
                name: summaryData.name || `Workflow #${id}`,
                target_module: summaryData.target_module || "",
                trigger_type: summaryData.schedule?.trigger_type || "",
                execution_mode: summaryData.execution_mode || "automatic",
                is_active: summaryData.is_active ? 1 : 0,
            };
            const idx = state.items.findIndex((item) => Number(item.id) === id);
            if (idx >= 0) {
                state.items[idx] = { ...state.items[idx], ...enriched };
            }
            if (state.selectedId === id) {
                state.selectedRecord = enriched;
                updateTriggerDisplay(enriched);
                renderList();
            }
        }

        function bindEvents() {
            const searchInput = byId("wf-cmd-picker-search");
            searchInput?.addEventListener("input", () => {
                state.search = searchInput.value || "";
                if (state.debounceTimer) {
                    clearTimeout(state.debounceTimer);
                }
                state.debounceTimer = setTimeout(() => { fetchPage(1, false); }, DEBOUNCE_MS);
            });

            document.querySelectorAll(".js-wf-picker-mode-pill").forEach((pill) => {
                pill.addEventListener("click", () => {
                    state.modeFilter = pill.dataset.mode || "";
                    document.querySelectorAll(".js-wf-picker-mode-pill").forEach((b) => {
                        const active = (b.dataset.mode || "") === state.modeFilter;
                        b.classList.toggle("btn-primary", active);
                        b.classList.toggle("btn-ghost-secondary", !active);
                    });
                    fetchPage(1, false);
                });
            });

            const listEl = byId("wf-cmd-picker-list");
            listEl?.addEventListener("scroll", () => {
                const nearBottom = listEl.scrollTop + listEl.clientHeight >= listEl.scrollHeight - 28;
                if (nearBottom && !state.loading && state.page < state.totalPages) {
                    fetchPage(state.page + 1, true);
                }
            });

            byId("btn-wf-cmd-picker-toggle")?.addEventListener("shown.bs.dropdown", () => {
                searchInput?.focus();
            });
        }

        return {
            bindEvents,
            loadInitial,
            syncRecordMetadata,
            getItemsCount: () => state.total || state.items.length,
            getSelectedId: () => state.selectedId,
        };
    }

    globalThis.AmmonlyWorkflowCommandPicker = {
        createPickerController,
        normalizeMode,
    };
})();
