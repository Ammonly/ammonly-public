/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file calendar-filter-sidebar.js
 * @description Persistent right-sidebar Calendar Filter Plugin controller (`sidebar-right`).
 *              Synchronizes 5/7 days mode, event status chips, and live multi-user selection
 *              with `AmmonlyCalendar` and `AmmonlyCalendarOffcanvas`.
 */
(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ALL_STATUSES = ["planned", "in_progress", "overdue", "completed", "postponed", "cancelled"];
    const selectedStatusesByModule = new Map();

    function getSelectedStatuses(moduleName) {
        if (!selectedStatusesByModule.has(moduleName)) {
            return null;
        }
        const active = selectedStatusesByModule.get(moduleName);
        if (!Array.isArray(active) || active.length === ALL_STATUSES.length) {
            return null;
        }
        return active.length === 0 ? "__none__" : active.join(",");
    }

    function buildUsersUrl(sidebarEl, moduleName) {
        const filterId = root.AmmonlyCalendarUtils?.getActiveFilterId(moduleName) || "";
        const q = new URLSearchParams();
        if (filterId) {
            q.set("filter_id", filterId);
        }
        const suffix = q.toString() ? `?${q.toString()}` : "";
        const rawPath = `/api/v1/engine/${encodeURIComponent(moduleName)}/calendar-users${suffix}`;
        let scoped = String(sidebarEl.dataset.basePath || "");
        while (scoped.endsWith("/")) scoped = scoped.slice(0, -1);
        if (scoped) {
            return rawPath.startsWith(`${scoped}/`) ? rawPath : `${scoped}${rawPath}`;
        }
        if (globalThis.AmmonlyUtils?.prefixPath) {
            return globalThis.AmmonlyUtils.prefixPath(rawPath);
        }
        let fb = String(document.body?.dataset?.basePath || "");
        while (fb.endsWith("/")) fb = fb.slice(0, -1);
        return fb ? `${fb}${rawPath}` : rawPath;
    }

    function extractUsersPayload(json) {
        if (Array.isArray(json?.data?.users)) {
            return {
                users: json.data.users,
                currentUserId: Number(json.data.current_user_id || 0) || null,
            };
        }
        if (Array.isArray(json?.data)) {
            return {
                users: json.data,
                currentUserId: Number(json.current_user_id || 0) || null,
            };
        }
        return { users: [], currentUserId: null };
    }

    function initDaysModeSection(sidebarEl, moduleName) {
        const utils = root.AmmonlyCalendarUtils;
        const badge = sidebarEl.querySelector(".js-cal-sidebar-days-badge");
        const radios = sidebarEl.querySelectorAll(".js-cal-sidebar-days-radio");

        const syncMode = (mode) => {
            if (badge) {
                badge.textContent = mode === "5" ? __t("5 working days") : __t("7 full days");
            }
            radios.forEach((r) => {
                r.checked = r.value === mode;
            });
        };

        syncMode(utils?.getSavedDaysMode(moduleName) || "7");

        radios.forEach((radio) => {
            radio.addEventListener("change", () => {
                const mode = radio.value === "5" ? "5" : "7";
                utils?.saveDaysMode(moduleName, mode);
                syncMode(mode);
                const ec = root.AmmonlyCalendar?.getInstance(moduleName);
                if (ec && typeof ec.setOption === "function") {
                    ec.setOption("hiddenDays", utils?.getHiddenDaysForMode(mode) || []);
                }
            });
        });

        return syncMode;
    }

    function initStatusesSection(sidebarEl, moduleName) {
        const chips = Array.from(sidebarEl.querySelectorAll(".js-cal-status-chip"));
        const allBtn = sidebarEl.querySelector(".js-cal-sidebar-statuses-all");
        selectedStatusesByModule.set(moduleName, [...ALL_STATUSES]);

        const syncStatusChips = () => {
            const current = new Set(selectedStatusesByModule.get(moduleName) || ALL_STATUSES);
            chips.forEach((chip) => {
                const isOn = current.has(chip.dataset.statusCode || "");
                chip.classList.toggle("is-active", isOn);
                chip.classList.toggle("opacity-50", !isOn);
                chip.setAttribute("aria-pressed", isOn ? "true" : "false");
            });
        };

        chips.forEach((chip) => {
            chip.addEventListener("click", () => {
                const code = chip.dataset.statusCode || "";
                if (!code) {
                    return;
                }
                const current = new Set(selectedStatusesByModule.get(moduleName) || ALL_STATUSES);
                if (current.has(code)) {
                    current.delete(code);
                } else {
                    current.add(code);
                }
                selectedStatusesByModule.set(moduleName, Array.from(current));
                syncStatusChips();
                root.AmmonlyCalendar?.refetchEvents(moduleName);
            });
        });

        allBtn?.addEventListener("click", () => {
            selectedStatusesByModule.set(moduleName, [...ALL_STATUSES]);
            syncStatusChips();
            root.AmmonlyCalendar?.refetchEvents(moduleName);
        });

        return () => {
            selectedStatusesByModule.set(moduleName, [...ALL_STATUSES]);
            syncStatusChips();
        };
    }

    function renderUsersChecklist(listEl, countBadge, users, selectedSet, searchTerm, onToggle) {
        if (!listEl) {
            return;
        }
        if (countBadge) {
            countBadge.textContent = String(selectedSet.size);
        }
        const needle = searchTerm.trim().toLowerCase();
        const filtered = users.filter((u) => {
            if (!needle) {
                return true;
            }
            const hay = `${u.username || ""} ${u.email || ""} ${u.label || ""}`.toLowerCase();
            return hay.includes(needle);
        });

        const dom = globalThis.AmmonlyDom;
        if (filtered.length === 0) {
            dom.emptyState(listEl, {
                message: __t("No matching users."),
                className: "text-secondary small py-2 text-center",
            });
            return;
        }

        const rows = filtered.map((u) => {
            const uid = Number(u.id);
            const isChecked = selectedSet.has(uid);
            const initials = String(u.username || "?").slice(0, 2).toUpperCase();
            const name = String(u.username || `#${uid}`);
            const chk = dom.el("input", {
                type: "checkbox",
                className: "form-check-input m-0 js-cal-user-check",
                value: String(uid),
                checked: isChecked,
                onChange: () => {
                    const parsed = Number.parseInt(chk.value, 10);
                    if (!Number.isNaN(parsed)) {
                        onToggle(parsed, chk.checked);
                    }
                },
            });
            const youBadge = u.is_current
                ? dom.el("span", "badge bg-primary-lt text-primary ms-1", [__t("You")])
                : null;
            const countEl = u.events_count !== undefined
                ? dom.el("span", "badge bg-secondary-subtle text-secondary tabular-nums ms-auto", [
                    String(u.events_count),
                ])
                : null;
            return dom.el("label", "ammonly-cal-user-row d-flex align-items-center gap-2 py-1.5 px-2 rounded", [
                chk,
                dom.el("span", "avatar avatar-xs rounded-circle bg-primary-lt text-primary", [initials]),
                dom.el("span", "small fw-medium text-truncate", [name, youBadge]),
                countEl,
            ]);
        });
        dom.setChildren(listEl, rows);
    }

    function initUsersSection(sidebarEl, moduleName) {
        const listEl = sidebarEl.querySelector(".js-cal-sidebar-users-list");
        const searchInput = sidebarEl.querySelector(".js-cal-sidebar-user-search");
        const countBadge = sidebarEl.querySelector(".js-cal-sidebar-users-count");
        const state = { users: [], currentUserId: null, selected: new Set(), search: "" };

        const commitSelection = (refetch = true) => {
            const ids = Array.from(state.selected);
            root.AmmonlyCalendarOffcanvas?.setSelectedUserIds(moduleName, ids);
            renderUsersChecklist(listEl, countBadge, state.users, state.selected, state.search, (uid, on) => {
                if (on) {
                    state.selected.add(uid);
                } else {
                    state.selected.delete(uid);
                }
                commitSelection(true);
            });
            if (refetch) {
                root.AmmonlyCalendar?.refetchEvents(moduleName);
            }
        };

        const loadUsers = async () => {
            try {
                const res = await globalThis.AmmonlyApiClient.raw(buildUsersUrl(sidebarEl, moduleName), {
                    headers: { Accept: "application/json" },
                });
                if (!res.ok) {
                    return;
                }
                const json = await res.json();
                const parsed = extractUsersPayload(json);
                state.users = parsed.users;
                state.currentUserId = parsed.currentUserId
                    || Number(document.body?.dataset?.userId || 0)
                    || (state.users.find((u) => u.is_current)?.id ?? null);

                const existing = root.AmmonlyCalendarOffcanvas?.getSelectedUserIds(moduleName);
                if (Array.isArray(existing) && existing.length > 0) {
                    state.selected = new Set(existing.map(Number));
                } else if (state.currentUserId) {
                    state.selected = new Set([Number(state.currentUserId)]);
                } else {
                    state.selected = new Set(state.users.map((u) => Number(u.id)));
                }
                commitSelection(true);
            } catch (err) {
                console.error("[AmmonlyCalendarFilterSidebar] Failed loading users:", err);
            }
        };

        searchInput?.addEventListener("input", () => {
            state.search = searchInput.value || "";
            commitSelection(false);
        });
        sidebarEl.querySelector(".js-cal-users-mine")?.addEventListener("click", () => {
            if (state.currentUserId) {
                state.selected = new Set([Number(state.currentUserId)]);
                commitSelection(true);
            }
        });
        sidebarEl.querySelector(".js-cal-users-all")?.addEventListener("click", () => {
            state.selected = new Set(state.users.map((u) => Number(u.id)));
            commitSelection(true);
        });
        sidebarEl.querySelector(".js-cal-users-clear")?.addEventListener("click", () => {
            state.selected = new Set();
            commitSelection(true);
        });

        loadUsers();
        return () => {
            state.search = "";
            if (searchInput) {
                searchInput.value = "";
            }
            state.selected = state.currentUserId
                ? new Set([Number(state.currentUserId)])
                : new Set(state.users.map((u) => Number(u.id)));
            commitSelection(false);
        };
    }

    function mountSidebar(sidebarEl) {
        if (!sidebarEl || sidebarEl.dataset.initialized === "1" || sidebarEl.dataset.unifiedPlugin === "1") {
            return;
        }
        sidebarEl.dataset.initialized = "1";
        const moduleName = sidebarEl.dataset.calendarFilterSidebar || "calendar";
        const syncDaysMode = initDaysModeSection(sidebarEl, moduleName);
        const resetStatuses = initStatusesSection(sidebarEl, moduleName);
        const resetUsers = initUsersSection(sidebarEl, moduleName);

        sidebarEl.querySelector(".js-cal-sidebar-reset")?.addEventListener("click", () => {
            root.AmmonlyCalendarUtils?.saveDaysMode(moduleName, "7");
            syncDaysMode("7");
            const ec = root.AmmonlyCalendar?.getInstance(moduleName);
            if (ec && typeof ec.setOption === "function") {
                ec.setOption("hiddenDays", []);
            }
            resetStatuses();
            resetUsers();
            root.AmmonlyCalendar?.refetchEvents(moduleName);
        });
    }

    function initAll() {
        document.querySelectorAll("[data-calendar-filter-sidebar]").forEach(mountSidebar);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAll);
    } else {
        initAll();
    }

    root.AmmonlyCalendarFilterSidebar = Object.freeze({
        initAll,
        mountSidebar,
        getSelectedStatuses,
    });
})(globalThis);
