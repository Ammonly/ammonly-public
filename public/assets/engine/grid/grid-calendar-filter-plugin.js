/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Unified Left Calendar Filter Plugin Coordinator.
 *
 * Coordinates user scopes (`me`, `team`, `all`, `selected`), activity types, statuses,
 * `regarding_ref` deep-links, 5/7 working days toggle, and collapsible left rail state.
 *
 * @package Ammonly\Engine\Assets
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const COLLAPSE_KEY_PREFIX = "ammonly_cal_plugin_collapsed_";
    const stateByModule = new Map();

    function createInitialState(moduleName) {
        let regardingRef = "";
        try {
            const urlParams = new URLSearchParams(globalThis.location?.search || "");
            const rawReg = (urlParams.get("regarding") || urlParams.get("regarding_ref") || "").trim();
            if (/^[a-z0-9_]{2,48}:[1-9]\d{0,9}$/i.test(rawReg)) {
                regardingRef = rawReg.toLowerCase();
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return {
            moduleName,
            userScope: "me",
            selectedUserIds: [],
            currentUserId: null,
            usersPage: 1,
            usersHasMore: false,
            lastUserQuery: "",
            eventTypes: new Set(),
            statusFilter: "",
            regardingRef,
            userTomSelect: null,
            regardingTomSelect: null,
            facetsRendered: false,
        };
    }

    function getOrInitState(moduleName) {
        if (!stateByModule.has(moduleName)) {
            stateByModule.set(moduleName, createInitialState(moduleName));
        }
        return stateByModule.get(moduleName);
    }

    function getActiveFilterCount(moduleName) {
        const st = stateByModule.get(moduleName);
        if (!st) return 0;
        let count = 0;
        if (st.userScope !== "me") count += 1;
        if (st.eventTypes.size > 0) count += st.eventTypes.size;
        if (st.statusFilter !== "") count += 1;
        if (st.regardingRef !== "") count += 1;
        return count;
    }

    function buildEventQueryParams(moduleName, baseParams) {
        const q = baseParams instanceof URLSearchParams ? baseParams : new URLSearchParams();
        const st = stateByModule.get(moduleName);
        if (!st) {
            const legacyIds = root.AmmonlyCalendarOffcanvas?.getSelectedUserIds?.(moduleName);
            if (Array.isArray(legacyIds) && legacyIds.length > 0) {
                q.set("user_ids", legacyIds.join(","));
            }
            return q;
        }
        q.set("user_scope", st.userScope);
        if (st.userScope === "selected" && st.selectedUserIds.length > 0) {
            q.set("user_ids", st.selectedUserIds.slice(0, 50).join(","));
        }
        if (st.eventTypes.size > 0) {
            q.set("event_types", Array.from(st.eventTypes).join(","));
        }
        if (st.statusFilter !== "") {
            q.set("statuses", st.statusFilter);
        }
        if (st.regardingRef !== "") {
            q.set("regarding_ref", st.regardingRef);
        }
        return q;
    }

    function syncBadgesAndToolbar(moduleName) {
        const st = getOrInitState(moduleName);
        const activeCount = getActiveFilterCount(moduleName);
        [
            `calendar-plugin-active-badge-${moduleName}`,
            `calendar-rail-filter-badge-${moduleName}`,
            `calendar-toolbar-filter-badge-${moduleName}`,
        ].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.textContent = String(activeCount);
                el.classList.toggle("d-none", activeCount === 0);
            }
        });
        document.getElementById(`btn-calendar-clear-all-${moduleName}`)
            ?.classList.toggle("d-none", activeCount === 0);

        const usersBadge = document.getElementById(`calendar-plugin-users-badge-${moduleName}`);
        if (usersBadge) {
            const labels = { all: __t("All"), team: __t("Team"), me: "1" };
            usersBadge.textContent = st.userScope === "selected"
                ? String(st.selectedUserIds.length)
                : (labels[st.userScope] || "1");
        }
    }

    function syncScopeButtonsUI(pluginEl, activeScope) {
        pluginEl?.querySelectorAll(".engine-calendar-scope-btn").forEach((btn) => {
            const isMatch = btn.dataset.userScope === activeScope;
            btn.classList.toggle("active", isMatch);
            btn.setAttribute("aria-pressed", isMatch ? "true" : "false");
        });
    }

    function notifyFilterChanged(moduleName) {
        syncBadgesAndToolbar(moduleName);
        root.AmmonlyCalendar?.refetchEvents?.(moduleName);
    }

    function syncWorkspaceRailState(colEl, collapsed) {
        const shellAside = colEl?.closest?.(".ammonly-sidebar-right, .ammonly-workspace-left");
        if (!shellAside) return;
        shellAside.classList.remove("is-mobile-aside-open");
        const gridEl = shellAside.closest?.(".ammonly-workspace-grid");
        const isLeft = shellAside.classList.contains("ammonly-workspace-left");
        gridEl?.classList.toggle(isLeft ? "is-left-aside-rail" : "is-right-aside-rail", collapsed);
    }

    function setCollapsedState(moduleName, collapsed) {
        const row = document.getElementById(`calendar-layout-row-${moduleName}`);
        const colEl = document.getElementById(`calendar-filter-col-${moduleName}`);
        const rail = document.getElementById(`calendar-plugin-rail-${moduleName}`);
        if (!row && !colEl) return;
        row?.classList.toggle("is-plugin-collapsed", collapsed);
        colEl?.classList.toggle("is-plugin-collapsed", collapsed);
        rail?.classList.toggle("d-none", !collapsed);
        syncWorkspaceRailState(colEl, collapsed);
        try {
            globalThis.localStorage?.setItem(`${COLLAPSE_KEY_PREFIX}${moduleName}`, collapsed ? "1" : "0");
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        const ec = root.AmmonlyCalendar?.getInstance?.(moduleName);
        if (ec?.updateSize) setTimeout(() => ec.updateSize(), 60);
    }

    function togglePlugin(moduleName) {
        const row = document.getElementById(`calendar-layout-row-${moduleName}`);
        const colEl = document.getElementById(`calendar-filter-col-${moduleName}`);
        if (!row && !colEl) return;
        const shellAside = colEl?.closest?.(".ammonly-sidebar-right, .ammonly-workspace-left");
        if ((globalThis.innerWidth || 1280) < 1200) {
            if (shellAside) {
                shellAside.classList.toggle("is-mobile-aside-open");
            } else {
                row?.classList.toggle("is-mobile-plugin-open");
            }
            return;
        }
        const currentlyCollapsed = colEl
            ? colEl.classList.contains("is-plugin-collapsed")
            : Boolean(row?.classList.contains("is-plugin-collapsed"));
        setCollapsedState(moduleName, !currentlyCollapsed);
    }

    function injectToolbarToggleButton(workspace, moduleName) {
        const pluginEl = document.getElementById(`calendar-filter-plugin-${moduleName}`);
        const isLeft = pluginEl?.dataset?.pluginSide === "left";
        const groupSel = isLeft ? ".ec-toolbar > div:first-child" : ".ec-toolbar > div:last-child";
        const targetGroup = workspace?.querySelector?.(groupSel);
        if (!targetGroup || targetGroup.querySelector(".btn-calendar-toggle-plugin")) return;
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = isLeft
            ? "ec-button btn-calendar-toggle-plugin me-1"
            : "ec-button btn-calendar-toggle-plugin ms-1";
        btn.title = __t("Calendar Filters");
        btn.setAttribute("aria-label", __t("Calendar Filters"));
        const iconCls = isLeft ? "bi-layout-sidebar-inset" : "bi-layout-sidebar-inset-reverse";
        const dom = globalThis.AmmonlyDom;
        dom.setChildren(btn, [
            dom.icon(`bi ${iconCls} me-1`),
            dom.el("span", {
                className: "badge bg-primary text-white rounded-pill ms-1 d-none",
                id: `calendar-toolbar-filter-badge-${moduleName}`,
            }, ["0"]),
        ]);
        btn.addEventListener("click", () => togglePlugin(moduleName));
        if (!isLeft && typeof targetGroup.appendChild === "function") {
            targetGroup.appendChild(btn);
        } else {
            targetGroup.prepend?.(btn);
        }
    }

    function resetAllFilters(moduleName) {
        const pluginEl = document.getElementById(`calendar-filter-plugin-${moduleName}`);
        const st = getOrInitState(moduleName);
        st.userScope = "me";
        st.selectedUserIds = [];
        st.eventTypes.clear();
        st.statusFilter = "";
        st.regardingRef = "";
        st.userTomSelect?.clear?.(true);
        st.regardingTomSelect?.clear?.(true);
        if (pluginEl) {
            syncScopeButtonsUI(pluginEl, "me");
            pluginEl.querySelectorAll(".engine-calendar-type-chip").forEach((c) => {
                c.classList.remove("active");
                c.setAttribute("aria-pressed", "false");
            });
            pluginEl.querySelectorAll(".engine-calendar-status-btn").forEach((b) => {
                const isAll = (b.dataset.statusFilter || "") === "";
                b.classList.toggle("active", isAll);
                b.setAttribute("aria-pressed", isAll ? "true" : "false");
            });
        }
        notifyFilterChanged(moduleName);
    }

    function bindPluginControls(pluginEl, moduleName) {
        const st = getOrInitState(moduleName);
        const utils = root.AmmonlyCalendarUtils;
        const pickers = root.AmmonlyCalendarFilterPickers;

        pluginEl.querySelectorAll(".engine-calendar-scope-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                st.userScope = btn.dataset.userScope || "me";
                st.selectedUserIds = [];
                st.userTomSelect?.clear?.(true);
                syncScopeButtonsUI(pluginEl, st.userScope);
                notifyFilterChanged(moduleName);
            });
        });

        pluginEl.querySelectorAll(".engine-calendar-status-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                st.statusFilter = btn.dataset.statusFilter || "";
                pluginEl.querySelectorAll(".engine-calendar-status-btn").forEach((b) => {
                    const active = b === btn;
                    b.classList.toggle("active", active);
                    b.setAttribute("aria-pressed", active ? "true" : "false");
                });
                notifyFilterChanged(moduleName);
            });
        });

        const savedDays = utils?.getSavedDaysMode?.(moduleName) || "7";
        pluginEl.querySelectorAll(".engine-calendar-days-btn").forEach((btn) => {
            const isInitial = btn.dataset.daysMode === savedDays;
            btn.classList.toggle("active", isInitial);
            btn.setAttribute("aria-pressed", isInitial ? "true" : "false");
            btn.addEventListener("click", () => {
                const mode = btn.dataset.daysMode || "7";
                utils?.saveDaysMode?.(moduleName, mode);
                pluginEl.querySelectorAll(".engine-calendar-days-btn").forEach((b) => {
                    const match = b.dataset.daysMode === mode;
                    b.classList.toggle("active", match);
                    b.setAttribute("aria-pressed", match ? "true" : "false");
                });
                const ec = root.AmmonlyCalendar?.getInstance?.(moduleName);
                const hiddenDays = utils?.getHiddenDaysForMode?.(mode) || [];
                if (utils?.applyCalendarOptions) {
                    utils.applyCalendarOptions(ec, { hiddenDays });
                } else {
                    ec?.setOption?.("hiddenDays", hiddenDays);
                }
            });
        });

        document.getElementById(`btn-calendar-collapse-plugin-${moduleName}`)?.addEventListener("click", () => {
            const row = document.getElementById(`calendar-layout-row-${moduleName}`);
            const colEl = document.getElementById(`calendar-filter-col-${moduleName}`);
            const shellAside = colEl?.closest?.(".ammonly-sidebar-right, .ammonly-workspace-left");
            if (shellAside?.classList.contains("is-mobile-aside-open")) {
                shellAside.classList.remove("is-mobile-aside-open");
            } else if (row?.classList.contains("is-mobile-plugin-open")) {
                row.classList.remove("is-mobile-plugin-open");
            } else {
                setCollapsedState(moduleName, true);
            }
        });
        document.getElementById(`btn-calendar-expand-plugin-${moduleName}`)
            ?.addEventListener("click", () => setCollapsedState(moduleName, false));
        document.getElementById(`btn-calendar-clear-all-${moduleName}`)
            ?.addEventListener("click", () => resetAllFilters(moduleName));
        document.getElementById(`btn-calendar-load-more-users-${moduleName}`)
            ?.addEventListener("click", async () => {
                const nextPage = st.usersPage + 1;
                const data = await pickers?.fetchUsersDirectoryPage?.(moduleName, st, st.lastUserQuery, nextPage);
                if (data && Array.isArray(data.users)) {
                    st.usersPage = nextPage;
                    st.usersHasMore = Boolean(data.pagination?.has_more);
                    data.users.forEach((u) => st.userTomSelect?.addOption?.(u));
                    st.userTomSelect?.refreshOptions?.(false);
                    pickers?.updateLoadMoreButton?.(moduleName, st.usersHasMore);
                }
            });
    }

    async function initPlugin(moduleName, workspace) {
        const pluginEl = document.getElementById(`calendar-filter-plugin-${moduleName}`);
        if (!pluginEl) return;
        injectToolbarToggleButton(workspace, moduleName);
        if (pluginEl.dataset.initialized === "true") {
            syncBadgesAndToolbar(moduleName);
            return;
        }
        pluginEl.dataset.initialized = "true";
        const st = getOrInitState(moduleName);
        const pickers = root.AmmonlyCalendarFilterPickers;

        try {
            if (globalThis.localStorage?.getItem(`${COLLAPSE_KEY_PREFIX}${moduleName}`) === "1") {
                setCollapsedState(moduleName, true);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        bindPluginControls(pluginEl, moduleName);
        pickers?.initUsersTomSelect?.(pluginEl, moduleName, st, {
            syncScopePills: syncScopeButtonsUI,
            onFilterChange: () => notifyFilterChanged(moduleName),
        });
        pickers?.initRegardingPicker?.(moduleName, st, () => notifyFilterChanged(moduleName));
        syncBadgesAndToolbar(moduleName);

        try {
            const data = await pickers?.fetchUsersDirectoryPage?.(moduleName, st, "", 1);
            if (data) {
                st.currentUserId = data.current_user_id || null;
                st.usersHasMore = Boolean(data.pagination?.has_more);
                if (Array.isArray(data.users) && st.userTomSelect) {
                    data.users.forEach((u) => st.userTomSelect.addOption(u));
                }
                if (data.facets?.event_types) {
                    pickers?.renderActivityTypeChips?.(
                        moduleName,
                        st,
                        data.facets.event_types,
                        () => notifyFilterChanged(moduleName)
                    );
                }
                pickers?.updateLoadMoreButton?.(moduleName, st.usersHasMore);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    root.AmmonlyCalendarFilterPlugin = Object.freeze({
        initPlugin,
        buildEventQueryParams,
        getActiveFilterCount,
        togglePlugin,
        resetAllFilters,
        getState: (moduleName) => getOrInitState(moduleName),
        hasPlugin: (moduleName) => Boolean(document.getElementById(`calendar-filter-plugin-${moduleName}`)),
    });
})(globalThis);
