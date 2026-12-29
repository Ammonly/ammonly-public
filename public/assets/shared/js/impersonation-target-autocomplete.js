/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/impersonation-target-autocomplete.js
 * @description Autocomplete logic for target impersonation candidate user selection.
 */
(() => {
    "use strict";

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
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

    function initTargetUserAutocomplete(container, activeContext, operatorId) {
        const input = document.getElementById("targetUserSearchInput");
        const spinner = document.getElementById("targetUserSearchSpinner");
        const resultsBox = document.getElementById("targetUserSearchResults");
        const targetsContainer = document.getElementById("grantedTargetsContainer");
        const emptyMsg = document.getElementById("emptyTargetsMessage");
        const countBadge = document.getElementById("targetsCountBadge");
        const btnRemoveAll = document.getElementById("btnRemoveAllTargets");

        if (!input || !resultsBox || !targetsContainer) {
            return;
        }

        const updateTargetsState = () => {
            const currentItems = targetsContainer.querySelectorAll(".granted-target-col");
            const count = currentItems.length;
            if (countBadge) {
                countBadge.textContent = __t("Granted targets:") + " " + count;
            }
            if (emptyMsg) {
                emptyMsg.classList.toggle("d-none", count > 0);
            }
            if (btnRemoveAll) {
                btnRemoveAll.classList.toggle("d-none", count === 0);
            }
        };

        const hideResults = () => {
            resultsBox.classList.add("d-none");
            clearDomNode(resultsBox);
        };

        const isAlreadyAdded = (userId) => {
            const el = targetsContainer.querySelector('.granted-target-col[data-target-id="' + userId + '"]');
            return el !== null;
        };

        const addTargetUser = (user) => {
            if (isAlreadyAdded(user.id)) {
                input.value = "";
                hideResults();
                return;
            }

            const col = document.createElement("div");
            col.className = "col-12 col-md-6 granted-target-col";
            col.dataset.targetId = String(user.id);

            const hiddenInput = document.createElement("input");
            hiddenInput.type = "hidden";
            hiddenInput.name = "target_user_ids[]";
            hiddenInput.value = String(user.id);
            col.appendChild(hiddenInput);

            const card = document.createElement("div");
            card.className = "card card-sm border border-secondary-subtle p-2 d-flex flex-row " +
                "align-items-center justify-content-between gap-2";

            const leftDiv = document.createElement("div");
            leftDiv.className = "d-flex align-items-center gap-2 min-w-0 flex-grow-1";
            leftDiv.appendChild(createAvatarElement(user.username));

            const infoDiv = document.createElement("div");
            infoDiv.className = "min-w-0";
            const nameEl = document.createElement("div");
            nameEl.className = "fw-semibold text-truncate small";
            nameEl.textContent = user.username;
            const emailEl = document.createElement("small");
            emailEl.className = "text-secondary d-block text-truncate";
            emailEl.textContent = user.email;
            infoDiv.appendChild(nameEl);
            infoDiv.appendChild(emailEl);
            leftDiv.appendChild(infoDiv);
            card.appendChild(leftDiv);

            const removeBtn = document.createElement("button");
            removeBtn.type = "button";
            removeBtn.className = "btn btn-sm btn-icon btn-ghost-danger remove-target-btn flex-shrink-0";
            removeBtn.dataset.removeId = String(user.id);
            removeBtn.setAttribute("title", __t("Remove permission"));
            removeBtn.setAttribute("aria-label", __t("Remove permission"));
            removeBtn.appendChild(globalThis.AmmonlyDom.icon("bi bi-x-lg"));

            removeBtn.addEventListener("click", () => {
                col.remove();
                updateTargetsState();
            });

            card.appendChild(removeBtn);
            col.appendChild(card);
            targetsContainer.appendChild(col);

            input.value = "";
            hideResults();
            updateTargetsState();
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
                    exclude_id: String(operatorId),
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
                console.error("Failed to search target users:", err);
                hideResults();
            } finally {
                if (spinner) {
                    spinner.classList.add("d-none");
                }
            }
        };

        const buildTargetUserButton = (u, alreadyAdded) => {
            const button = document.createElement("button");
            button.type = "button";
            button.className = "list-group-item list-group-item-action p-2 d-flex align-items-center " +
                "justify-content-between gap-2 " + (alreadyAdded ? "opacity-50" : "");
            button.setAttribute("role", "option");
            if (alreadyAdded) {
                button.setAttribute("disabled", "true");
            }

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

            const rightCol = document.createElement("div");
            rightCol.className = "flex-shrink-0";
            if (alreadyAdded) {
                const badge = document.createElement("span");
                badge.className = "badge bg-secondary-subtle text-secondary px-1.5 py-0.5";
                badge.textContent = __t("Already added");
                rightCol.appendChild(badge);
            } else {
                const addIcon = document.createElement("i");
                addIcon.className = "bi bi-plus-lg text-primary";
                rightCol.appendChild(addIcon);
            }
            button.appendChild(rightCol);

            if (!alreadyAdded) {
                button.addEventListener("click", () => {
                    addTargetUser(u);
                });
            }

            return button;
        };

        const renderResults = (users, isInitialList = false) => {
            clearDomNode(resultsBox);
            if (users.length === 0) {
                const emptyItem = document.createElement("div");
                emptyItem.className = "p-2.5 text-secondary text-center small";
                emptyItem.textContent = __t("No matching users found");
                resultsBox.appendChild(emptyItem);
                resultsBox.classList.remove("d-none");
                return;
            }

            if (isInitialList) {
                const headerItem = document.createElement("div");
                headerItem.className = "p-2 text-secondary border-bottom small fw-semibold bg-body-tertiary";
                headerItem.textContent = __t("Available target accounts (click to add):");
                resultsBox.appendChild(headerItem);
            }

            users.forEach((u) => {
                const alreadyAdded = isAlreadyAdded(u.id);
                resultsBox.appendChild(buildTargetUserButton(u, alreadyAdded));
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

        // Event delegation for static & dynamic remove buttons
        targetsContainer.addEventListener("click", (evt) => {
            const removeBtn = evt.target.closest(".remove-target-btn");
            if (removeBtn) {
                const col = removeBtn.closest(".granted-target-col");
                if (col) {
                    col.remove();
                    updateTargetsState();
                }
            }
        });

        if (btnRemoveAll) {
            btnRemoveAll.addEventListener("click", () => {
                clearDomNode(targetsContainer);
                updateTargetsState();
            });
        }
    }


    globalThis.AmmonlyImpersonationTarget = {
        initTargetUserAutocomplete,
    };
})();
