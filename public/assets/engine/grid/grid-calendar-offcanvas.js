/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Calendar Settings Offcanvas & User Filtering.
 *
 * Manages the calendar settings drawer: TomSelect multi-user filtering,
 * user event counters, and working days (5 days) vs full week (7 days) mode toggling.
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
    const selectedUsersByModule = new Map();
    const tomSelectMap = new Map();

    /**
     * Injects custom settings button into the EventCalendar toolbar.
     *
     * @param {HTMLElement} workspace Calendar workspace container.
     * @param {string} moduleName Module name.
     */
    function injectCalendarSettingsButton(workspace, moduleName) {
        if (!workspace) {
            return;
        }
        const endGroup = workspace.querySelector(".ec-toolbar > div:last-child");
        if (!endGroup || endGroup.querySelector(".btn-calendar-open-settings")) {
            return;
        }

        const btn = document.createElement("button");
        btn.type = "button";
        const hasRightPlugin = Boolean(
            document.querySelector(`[data-calendar-filter-sidebar="${moduleName}"]`)
        );
        btn.className = hasRightPlugin
            ? "ec-button btn-calendar-open-settings d-xl-none"
            : "ec-button btn-calendar-open-settings";
        btn.setAttribute("data-bs-toggle", "offcanvas");
        btn.setAttribute("data-bs-target", `#calendar-settings-offcanvas-${moduleName}`);
        btn.title = __t("View settings and user filters");
        btn.setAttribute("aria-label", __t("View settings and user filters"));
        btn.innerHTML = '<i class="bi bi-sliders"></i>';
        endGroup.appendChild(btn);
    }

    /**
     * Initializes the settings offcanvas panel and user TomSelect picker.
     *
     * @param {string} moduleName Module name.
     */
    function initCalendarSettingsOffcanvas(moduleName) {
        const offcanvasEl = document.getElementById(`calendar-settings-offcanvas-${moduleName}`);
        if (!offcanvasEl || offcanvasEl.dataset.initialized === "true") {
            return;
        }
        offcanvasEl.dataset.initialized = "true";

        const elements = {
            selectEl: document.getElementById(`calendar-user-tomselect-${moduleName}`),
            filterNameEl: document.getElementById(`calendar-offcanvas-filter-name-${moduleName}`),
            summaryTextEl: document.getElementById(`calendar-active-summary-text-${moduleName}`),
            activeUserNameEl: document.getElementById(`calendar-active-user-name-${moduleName}`),
            countBadge: document.getElementById(`calendar-users-count-badge-${moduleName}`),
            resetMyBtn: document.getElementById(`btn-calendar-reset-my-events-${moduleName}`),
            selectAllBtn: document.getElementById(`btn-calendar-select-all-users-${moduleName}`),
            clearBtn: document.getElementById(`btn-calendar-clear-users-${moduleName}`),
            daysModeBadge: document.getElementById(`calendar-days-mode-badge-${moduleName}`),
        };

        let availableUsers = [];
        let currentUserId = null;

        function formatSingleUserLabel(user, userId) {
            if (!user) {
                return `#${userId}`;
            }
            const suffix = user.is_current ? ` (${__t("You")})` : "";
            return `${user.username}${suffix}`;
        }

        function setSummaryTexts(summaryText, activeUserText) {
            elements.summaryTextEl.textContent = summaryText;
            if (elements.activeUserNameEl) {
                elements.activeUserNameEl.textContent = activeUserText;
            }
        }

        function updateSummaryDisplay(selectedIds) {
            if (!elements.summaryTextEl) {
                return;
            }
            if (elements.countBadge) {
                elements.countBadge.textContent = String(selectedIds.length);
            }
            if (selectedIds.length === 0) {
                setSummaryTexts(__t("No users selected — calendar is empty."), __t("Nobody"));
                return;
            }
            if (selectedIds.length === 1) {
                const u = availableUsers.find((x) => x.id === selectedIds[0]);
                const name = formatSingleUserLabel(u, selectedIds[0]);
                setSummaryTexts(`${__t("Event view for:")} ${name}`, name);
                return;
            }
            setSummaryTexts(
                `${__t("Selected")} ${selectedIds.length} ${__t("users.")}`,
                `${selectedIds.length} ${__t("users")}`
            );
        }

        async function loadUsersForFilter() {
            const utils = root.AmmonlyCalendarUtils;
            const filterId = utils?.getActiveFilterId(moduleName) || "";
            const activeTab = document.querySelector(`.engine-filter-tab.active[data-module="${moduleName}"]`);
            const filterLabel = activeTab ? activeTab.textContent.trim().replace(/\s*\(\d+\)$/, "") : "";
            if (elements.filterNameEl) {
                elements.filterNameEl.textContent = filterLabel ? `(${filterLabel})` : "";
            }

            try {
                const q = new URLSearchParams();
                if (filterId) {
                    q.set("filter_id", filterId);
                }
                const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/calendar-users?${q.toString()}`;
                const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
                const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { Accept: "application/json" } });
                if (!res.ok) {
                    return;
                }
                const json = await res.json();
                if (!json.success || !Array.isArray(json.data)) {
                    return;
                }

                availableUsers = json.data;
                currentUserId = json.current_user_id || null;
                initTomSelectControl(
                    elements.selectEl,
                    moduleName,
                    availableUsers,
                    currentUserId,
                    updateSummaryDisplay
                );
            } catch (err) {
                console.error("[AmmonlyCalendarOffcanvas] Failed to load users:", err);
            }
        }

        setupDaysModeRadios(offcanvasEl, moduleName, elements.daysModeBadge);
        attachOffcanvasActionButtons(elements, moduleName, () => currentUserId);
        offcanvasEl.addEventListener("show.bs.offcanvas", loadUsersForFilter);
    }

    function initTomSelectControl(selectEl, moduleName, users, currentUserId, updateSummaryDisplay) {
        if (!selectEl) {
            return;
        }
        let ts = tomSelectMap.get(moduleName);
        if (ts) {
            ts.destroy();
            tomSelectMap.delete(moduleName);
        }

        clearDomNode(selectEl);
        users.forEach((u) => {
            const opt = document.createElement("option");
            opt.value = String(u.id);
            opt.textContent = u.username;
            selectEl.appendChild(opt);
        });

        if (typeof root.TomSelect !== "undefined") {
            ts = new root.TomSelect(selectEl, buildTomSelectOptions(users, moduleName, updateSummaryDisplay));
            tomSelectMap.set(moduleName, ts);

            const activeIds = selectedUsersByModule.get(moduleName);
            let def = [];
            if (activeIds && activeIds.length > 0) {
                def = activeIds.map(String);
            } else if (currentUserId) {
                def = [String(currentUserId)];
            }
            ts.setValue(def, true);
            updateSummaryDisplay(def.map(Number));
        }
    }

    function buildTomSelectOptions(users, moduleName, updateSummaryDisplay) {
        return {
            plugins: ["remove_button"],
            maxItems: null,
            valueField: "id",
            labelField: "username",
            searchField: ["username", "email"],
            options: users,
            render: {
                option: (data, escape) => {
                    const initials = escape((data.username || "").slice(0, 2).toUpperCase());
                    const isCur = data.is_current ? ` (${escape(__t("You"))})` : "";
                    const emailHtml = data.email
                        ? `<span class="text-secondary small ms-1">&lt;${escape(data.email)}&gt;</span>` : "";
                    const countStr = data.events_count !== undefined ? escape(String(data.events_count)) : "";
                    const badgeHtml = countStr !== ""
                        ? `<span class="badge bg-secondary-subtle text-secondary small ms-auto">`
                            + `${countStr}</span>`
                        : "";
                    return `
                        <div class="d-flex align-items-center gap-2 py-1 px-2">
                            <span class="avatar avatar-xs rounded-circle bg-primary-lt text-primary">${initials}</span>
                            <span class="fw-medium">${escape(data.username)}${isCur}</span>
                            ${emailHtml}
                            ${badgeHtml}
                        </div>
                    `;
                },
                item: (data, escape) => {
                    const youBadge = data.is_current
                        ? `<span class="badge bg-primary ms-1">${escape(__t("You"))}</span>`
                        : "";
                    return `<div><span>${escape(data.username)}</span>${youBadge}</div>`;
                },
            },
            onChange: (values) => {
                let arr = [];
                if (Array.isArray(values)) {
                    arr = values;
                } else if (values) {
                    arr = [values];
                }
                const numericValues = arr.map((v) => Number.parseInt(v, 10)).filter((n) => !Number.isNaN(n));
                selectedUsersByModule.set(moduleName, numericValues);
                updateSummaryDisplay(numericValues);
                root.AmmonlyCalendar?.refetchEvents(moduleName);
            },
        };
    }

    function setupDaysModeRadios(offcanvasEl, moduleName, daysModeBadge) {
        const utils = root.AmmonlyCalendarUtils;
        const currentDaysMode = utils?.getSavedDaysMode(moduleName) || "7";
        const daysModeRadios = offcanvasEl.querySelectorAll(
            `input[name="calendar_days_mode_${moduleName}"]`
        );

        function updateDaysModeUI(mode) {
            if (daysModeBadge) {
                daysModeBadge.textContent = mode === "5" ? __t("5 days (Mon–Fri)") : __t("7 days (Mon–Sun)");
                daysModeBadge.className = mode === "5"
                    ? "badge bg-info-lt text-info"
                    : "badge bg-secondary-subtle text-secondary";
            }
            daysModeRadios.forEach((r) => {
                const isMatch = (r.value === mode);
                r.checked = isMatch;
                const optionCard = r.closest(".engine-calendar-days-option");
                if (optionCard) {
                    optionCard.classList.toggle("engine-calendar-days-option--active", isMatch);
                }
            });
        }

        updateDaysModeUI(currentDaysMode);

        daysModeRadios.forEach((radio) => {
            radio.addEventListener("change", function () {
                const newMode = this.value;
                utils?.saveDaysMode(moduleName, newMode);
                updateDaysModeUI(newMode);

                const ec = root.AmmonlyCalendar?.getInstance(moduleName);
                const hiddenDays = utils?.getHiddenDaysForMode(newMode) || [];
                if (utils?.applyCalendarOptions) {
                    utils.applyCalendarOptions(ec, { hiddenDays });
                } else if (ec && typeof ec.setOption === "function") {
                    ec.setOption("hiddenDays", hiddenDays);
                }
            });
        });
    }

    function bindTomSelectAction(btn, moduleName, action) {
        if (!btn) {
            return;
        }
        btn.addEventListener("click", () => {
            const ts = tomSelectMap.get(moduleName);
            if (ts) {
                action(ts);
            }
        });
    }

    function attachOffcanvasActionButtons(elements, moduleName, getCurrentUserId) {
        bindTomSelectAction(elements.resetMyBtn, moduleName, (ts) => {
            const uid = typeof getCurrentUserId === "function" ? getCurrentUserId() : getCurrentUserId;
            if (uid) {
                ts.setValue([String(uid)]);
            }
        });
        bindTomSelectAction(elements.selectAllBtn, moduleName, (ts) => {
            ts.setValue(Object.keys(ts.options));
        });
        bindTomSelectAction(elements.clearBtn, moduleName, (ts) => {
            ts.clear();
        });
    }

    root.AmmonlyCalendarOffcanvas = Object.freeze({
        injectCalendarSettingsButton,
        initCalendarSettingsOffcanvas,
        getSelectedUserIds: (moduleName) => selectedUsersByModule.get(moduleName),
        setSelectedUserIds: (moduleName, ids) => selectedUsersByModule.set(moduleName, ids),
    });
})(globalThis);
