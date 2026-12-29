/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/impersonation-config.js
 * @description Search-driven client interactions for user impersonation configuration panel.
 */
(() => {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const debounce = (fn, delay = 250) => {
        if (globalThis.AmmonlyUtils?.debounce) return globalThis.AmmonlyUtils.debounce(fn, delay);
        let timer = null;
        return function (...args) {
            if (timer !== null) clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), delay);
        };
    };

    function createAvatarElement(username) {
        const initial = username ? username.charAt(0).toUpperCase() : "U";
        const avatar = document.createElement("span");
        avatar.className = "avatar avatar-sm rounded-circle bg-primary-subtle text-primary fw-bold flex-shrink-0";
        avatar.textContent = initial;
        return avatar;
    }

    function initSourceUserAutocomplete(container, activeContext) {
        const input = document.getElementById("sourceUserSearchInput");
        const spinner = document.getElementById("sourceUserSearchSpinner");
        const resultsBox = document.getElementById("sourceUserSearchResults");

        if (!input || !resultsBox) {
            return;
        }

        const hideResults = () => {
            resultsBox.classList.add("d-none");
            clearDomNode(resultsBox);
        };

        const executeSearch = async (term) => {
            if (spinner) {
                spinner.classList.remove("d-none");
            }

            try {
                const activeTier = container.dataset.activeTier || "panel";
                const params = new URLSearchParams({
                    q: term,
                    limit: "15",
                    context: activeContext,
                    tier: activeTier,
                });
                const rawPath = `/system/impersonation/search-users?${params.toString()}`;
                const searchUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawPath) || rawPath;
                const response = await globalThis.AmmonlyApiClient.raw(searchUrl, {
                    headers: { Accept: "application/json" },
                });

                if (!response.ok) {
                    throw new Error("HTTP error " + response.status);
                }

                const data = await response.json();
                const users = Array.isArray(data.users) ? data.users : [];
                renderResults(users, term === "");
            } catch (err) {
                console.error("Failed to search source users:", err);
                hideResults();
            } finally {
                if (spinner) {
                    spinner.classList.add("d-none");
                }
            }
        };

        const buildSourceUserButton = (u) => {
            const button = document.createElement("button");
            button.type = "button";
            button.className = "list-group-item list-group-item-action p-2 d-flex align-items-center " +
                "justify-content-between gap-2";
            button.setAttribute("role", "option");

            const leftCol = document.createElement("div");
            leftCol.className = "d-flex align-items-center gap-2 min-w-0 flex-grow-1";
            leftCol.appendChild(createAvatarElement(u.username));

            const infoCol = document.createElement("div");
            infoCol.className = "min-w-0";
            const nameDiv = document.createElement("div");
            nameDiv.className = "fw-semibold text-truncate small text-body";
            nameDiv.textContent = u.username;
            const emailDiv = document.createElement("small");
            emailDiv.className = "text-secondary d-block text-truncate";
            emailDiv.textContent = u.email;
            infoCol.appendChild(nameDiv);
            infoCol.appendChild(emailDiv);
            leftCol.appendChild(infoCol);
            button.appendChild(leftCol);

            const badgeText = u.badge_label || "";
            if (badgeText) {
                const badge = document.createElement("span");
                badge.className = "badge bg-purple-lt text-purple px-1.5 py-0.5 flex-shrink-0";
                badge.textContent = badgeText;
                button.appendChild(badge);
            }

            button.addEventListener("click", () => {
                const impBase = globalThis.AmmonlyUtils?.prefixPath?.("/system/impersonation")
                    || "/system/impersonation";
                const queryParts = ["user_id=" + encodeURIComponent(u.id)];
                if (activeContext) {
                    queryParts.push("context=" + encodeURIComponent(activeContext));
                }
                const targetUrl = `${impBase}?` + queryParts.join("&");
                globalThis.AmmonlySafeRedirector.safeRedirect(targetUrl, impBase);
            });

            return button;
        };

        const renderResults = (users, isInitialList = false) => {
            clearDomNode(resultsBox);
            if (users.length === 0) {
                const emptyItem = document.createElement("div");
                emptyItem.className = "p-2.5 text-secondary text-center small";
                emptyItem.textContent = __t("No users found");
                resultsBox.appendChild(emptyItem);
                resultsBox.classList.remove("d-none");
                return;
            }

            if (isInitialList) {
                const headerItem = document.createElement("div");
                headerItem.className = "p-2 text-secondary border-bottom small fw-semibold bg-body-tertiary";
                headerItem.textContent = __t("Available users (click to select):");
                resultsBox.appendChild(headerItem);
            }

            users.forEach((u) => {
                resultsBox.appendChild(buildSourceUserButton(u));
            });

            resultsBox.classList.remove("d-none");
        };

        input.addEventListener("input", debounce(() => {
            executeSearch(input.value.trim());
        }, 250));

        input.addEventListener("focus", () => {
            executeSearch(input.value.trim());
        });

        input.addEventListener("click", () => {
            if (resultsBox.classList.contains("d-none")) {
                executeSearch(input.value.trim());
            }
        });

        document.addEventListener("click", (evt) => {
            if (!input.contains(evt.target) && !resultsBox.contains(evt.target)) {
                hideResults();
            }
        });

        input.addEventListener("keydown", (evt) => {
            if (evt.key === "Escape") {
                hideResults();
            }
        });
    }

    function initTargetUserAutocomplete(container, activeContext, operatorId) {
        if (globalThis.AmmonlyImpersonationTarget) {
            globalThis.AmmonlyImpersonationTarget.initTargetUserAutocomplete(container, activeContext, operatorId);
        }
    }

    function rowMatchesGrantQuery(row, query) {
        if (query === "") {
            return true;
        }
        const operatorName = row.dataset.operatorName || "";
        const operatorEmail = row.dataset.operatorEmail || "";
        const targetsText = row.dataset.targetsText || "";
        return operatorName.includes(query) || operatorEmail.includes(query) || targetsText.includes(query);
    }

    function bindConfiguredGrantsFilter(filterInput, tableBody, countBadge) {
        if (!filterInput || !tableBody) {
            return;
        }
        const rows = Array.from(tableBody.querySelectorAll(".configured-grant-row"));
        filterInput.addEventListener("input", debounce(() => {
            const query = filterInput.value.trim().toLowerCase();
            let visibleCount = 0;
            rows.forEach((row) => {
                const matches = rowMatchesGrantQuery(row, query);
                row.classList.toggle("d-none", !matches);
                if (matches) {
                    visibleCount++;
                }
            });
            if (countBadge) {
                countBadge.textContent = String(visibleCount);
            }
        }, 150));
    }

    function handleClearImpersonationRuleSubmit(evt) {
        const form = evt.target;
        if (!form?.classList?.contains("form-clear-impersonation-rule")) {
            return;
        }
        if (form.dataset.ammonlyConfirmedOnce === "1") {
            return;
        }
        const operatorName = form.dataset.operatorName || __t("user");
        const confirmMsg =
            `${__t("Are you sure you want to remove all impersonation permissions for")} ${operatorName}?`;
        evt.preventDefault();
        askConfirm(confirmMsg).then((ok) => {
            if (!ok) {
                return;
            }
            form.dataset.ammonlyConfirmedOnce = "1";
            try {
                if (typeof form.requestSubmit === "function") {
                    form.requestSubmit();
                } else {
                    form.submit?.();
                }
            } finally {
                delete form.dataset.ammonlyConfirmedOnce;
            }
        });
    }

    function initConfiguredRulesList() {
        bindConfiguredGrantsFilter(
            document.getElementById("configuredGrantsFilterInput"),
            document.getElementById("configuredGrantsTableBody"),
            document.getElementById("configuredRulesCountBadge")
        );
        document.addEventListener("submit", handleClearImpersonationRuleSubmit);
    }

    function initImpersonationConfig() {
        const container = document.getElementById("impersonationContainer");
        if (!container) {
            return;
        }

        const activeContext = container.dataset.activeContext || "local";
        const operatorIdStr = container.dataset.currentOperatorId || "0";
        const operatorId = Number.parseInt(operatorIdStr, 10) || 0;

        initSourceUserAutocomplete(container, activeContext);

        if (operatorId > 0) {
            initTargetUserAutocomplete(container, activeContext, operatorId);
        }

        initConfiguredRulesList();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initImpersonationConfig);
    } else {
        initImpersonationConfig();
    }
})();
