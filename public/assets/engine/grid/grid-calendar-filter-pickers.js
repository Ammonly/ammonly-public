/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Calendar Filter Pickers (1000+ Users Async TomSelect, Regarding Lookup, Type Chips).
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const COLOR_HEX_MAP = Object.freeze({
        primary: "#206bc4",
        info: "#4299e1",
        azure: "#4299e1",
        warning: "#f59f00",
        yellow: "#f59f00",
        success: "#2fb344",
        green: "#2fb344",
        danger: "#d63939",
        red: "#d63939",
        indigo: "#4263eb",
        purple: "#ae3ec9",
        secondary: "#64748b",
    });

    function prefixUrl(rawPath) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    }

    async function fetchUsersDirectoryPage(moduleName, state, queryStr = "", page = 1) {
        const utils = root.AmmonlyCalendarUtils;
        const ec = root.AmmonlyCalendar?.getInstance?.(moduleName);
        const view = ec?.getView?.();
        const q = new URLSearchParams({
            page: String(page),
            limit: "25",
        });
        if (queryStr) q.set("q", queryStr);
        const filterId = utils?.getActiveFilterId?.(moduleName) || "";
        if (filterId) q.set("filter_id", filterId);
        if (view?.activeStart && view?.activeEnd && utils?.formatToSql) {
            q.set("start", utils.formatToSql(view.activeStart));
            q.set("end", utils.formatToSql(view.activeEnd));
        }
        if (page === 1 && state.selectedUserIds.length > 0) {
            q.set("include_ids", state.selectedUserIds.slice(0, 50).join(","));
        }

        const url = prefixUrl(`/api/v1/engine/${encodeURIComponent(moduleName)}/calendar-users?${q.toString()}`);
        const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { Accept: "application/json" } });
        if (!res.ok) return null;
        const json = await res.json();
        return json?.success && json.data ? json.data : null;
    }

    function renderActivityTypeChips(moduleName, state, eventTypes, onChanged) {
        const container = document.getElementById(`calendar-plugin-types-${moduleName}`);
        if (!container || state.facetsRendered || !Array.isArray(eventTypes)) return;
        state.facetsRendered = true;
        clearDomNode(container);

        eventTypes.forEach((item) => {
            const code = String(item.value || "").trim();
            if (!code) return;
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "engine-calendar-type-chip";
            btn.dataset.eventType = code;
            btn.setAttribute("aria-pressed", "false");

            const dot = document.createElement("span");
            dot.className = "engine-calendar-type-dot";
            dot.style.backgroundColor = COLOR_HEX_MAP[item.color] || COLOR_HEX_MAP.primary;
            const label = document.createElement("span");
            label.textContent = __t(item.label || code);

            btn.appendChild(dot);
            btn.appendChild(label);
            btn.addEventListener("click", () => {
                if (state.eventTypes.has(code)) {
                    state.eventTypes.delete(code);
                    btn.classList.remove("active");
                    btn.setAttribute("aria-pressed", "false");
                } else {
                    state.eventTypes.add(code);
                    btn.classList.add("active");
                    btn.setAttribute("aria-pressed", "true");
                }
                onChanged();
            });
            container.appendChild(btn);
        });
    }

    function updateLoadMoreButton(moduleName, hasMore) {
        const btn = document.getElementById(`btn-calendar-load-more-users-${moduleName}`);
        if (btn) {
            btn.classList.toggle("d-none", !hasMore);
        }
    }

    function initUsersTomSelect(pluginEl, moduleName, state, hooks) {
        const selectEl = document.getElementById(`calendar-plugin-users-${moduleName}`);
        if (!selectEl || typeof root.TomSelect === "undefined") return;
        const activeLabel = selectEl.dataset.labelActive || __t("Active");
        const inactiveLabel = selectEl.dataset.labelInactive || __t("Inactive / System");

        state.userTomSelect = new root.TomSelect(selectEl, {
            plugins: ["remove_button"],
            maxItems: 50,
            valueField: "id",
            labelField: "label",
            searchField: ["full_name", "username", "email"],
            optgroupField: "optgroup",
            optgroups: [
                { value: "active", label: activeLabel },
                { value: "inactive", label: inactiveLabel },
            ],
            loadThrottle: 250,
            shouldLoad: () => true,
            load: async (query, callback) => {
                try {
                    state.lastUserQuery = query || "";
                    state.usersPage = 1;
                    const data = await fetchUsersDirectoryPage(moduleName, state, state.lastUserQuery, 1);
                    if (!data) return callback();
                    state.currentUserId = data.current_user_id || state.currentUserId;
                    state.usersHasMore = Boolean(data.pagination?.has_more);
                    updateLoadMoreButton(moduleName, state.usersHasMore);
                    if (data.facets?.event_types) {
                        renderActivityTypeChips(moduleName, state, data.facets.event_types, hooks.onFilterChange);
                    }
                    callback(Array.isArray(data.users) ? data.users : []);
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                    callback();
                }
            },
            render: {
                option: (data, escape) => {
                    const countBadge = data.events_count !== undefined
                        ? `<span class="badge bg-secondary-subtle text-secondary ms-auto font-monospace">`
                            + `${escape(String(data.events_count))}</span>`
                        : "";
                    const sub = data.email
                        ? `<div class="text-secondary small text-truncate">${escape(data.email)}</div>`
                        : "";
                    return `<div class="d-flex align-items-center gap-2 py-1 px-1">`
                        + `<div class="min-w-0 flex-fill"><div class="fw-medium text-truncate">`
                        + `${escape(data.label || data.username)}</div>${sub}</div>${countBadge}</div>`;
                },
                item: (data, escape) => `<div>${escape(data.full_name || data.username || String(data.id))}</div>`,
            },
            onChange: (values) => {
                let raw = [];
                if (Array.isArray(values)) {
                    raw = values;
                } else if (values) {
                    raw = [values];
                }
                state.selectedUserIds = raw
                    .map((v) => Number.parseInt(String(v), 10))
                    .filter((n) => Number.isInteger(n) && n > 0);
                if (state.selectedUserIds.length > 0) {
                    state.userScope = "selected";
                    hooks.syncScopePills(pluginEl, "");
                } else if (state.userScope === "selected") {
                    state.userScope = "me";
                    hooks.syncScopePills(pluginEl, "me");
                }
                hooks.onFilterChange();
            },
        });
    }

    function initRegardingPicker(moduleName, state, onChanged) {
        const modSelect = document.getElementById(`calendar-plugin-regarding-mod-${moduleName}`);
        const recSelect = document.getElementById(`calendar-plugin-regarding-record-${moduleName}`);
        if (!modSelect || !recSelect || typeof root.TomSelect === "undefined") return;

        if (state.regardingRef.includes(":")) {
            const [initMod] = state.regardingRef.split(":");
            if (Array.from(modSelect.options).some((o) => o.value === initMod)) {
                modSelect.value = initMod;
            }
        }

        const ts = new root.TomSelect(recSelect, {
            maxItems: 1,
            valueField: "ref",
            labelField: "label",
            searchField: ["label"],
            allowEmptyOption: true,
            loadThrottle: 250,
            load: async (query, callback) => {
                const targetMod = modSelect.value || "companies";
                try {
                    const q = new URLSearchParams({ limit: "15" });
                    if (query) q.set("search", query);
                    const url = prefixUrl(`/api/v1/engine/${encodeURIComponent(targetMod)}/list?${q.toString()}`);
                    const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { Accept: "application/json" } });
                    if (!res.ok) return callback();
                    const json = await res.json();
                    const rows = json?.data?.records || [];
                    const opts = rows.map((r) => {
                        const title = r.name || r.subject || r.title || r.full_name
                            || [r.first_name, r.last_name].filter(Boolean).join(" ")
                            || `#${r.id}`;
                        return { ref: `${targetMod}:${r.id}`, label: `${title} (#${r.id})` };
                    });
                    callback(opts);
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                    callback();
                }
            },
            onChange: (val) => {
                state.regardingRef = val ? String(val).trim() : "";
                onChanged();
            },
        });
        state.regardingTomSelect = ts;
        if (state.regardingRef) {
            ts.addOption({ ref: state.regardingRef, label: state.regardingRef });
            ts.setValue(state.regardingRef, true);
        }
        modSelect.addEventListener("change", () => {
            ts.clear(true);
            ts.clearOptions();
            if (state.regardingRef !== "") {
                state.regardingRef = "";
                onChanged();
            }
        });
    }

    root.AmmonlyCalendarFilterPickers = Object.freeze({
        fetchUsersDirectoryPage,
        renderActivityTypeChips,
        updateLoadMoreButton,
        initUsersTomSelect,
        initRegardingPicker,
    });
})(globalThis);
