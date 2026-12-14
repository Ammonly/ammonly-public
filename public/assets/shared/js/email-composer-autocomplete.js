/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-autocomplete.js
 * @description Autocomplete dropdown and live search for Ammonly Email Composer.
 */

(function (root) {
    "use strict";

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const activeOpenDropdowns = new Set();
    let globalClickBound = false;

    function localEscapeHtml(value) {
        if (value === null || value === undefined) {
            return "";
        }
        return String(value)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function ensureGlobalOutsideClickBound() {
        if (globalClickBound) {
            return;
        }
        globalClickBound = true;
        document.addEventListener("click", function (e) {
            for (const entry of Array.from(activeOpenDropdowns)) {
                if (entry.input.isConnected === false) {
                    activeOpenDropdowns.delete(entry);
                    continue;
                }
                if (
                    !entry.dropdown.classList?.contains("d-none")
                    && !entry.input.contains?.(e.target)
                    && !entry.dropdown.contains?.(e.target)
                ) {
                    entry.hide();
                }
            }
        });
    }

    /**
     * Renders autocomplete suggestions dropdown items.
     *
     * @param {HTMLElement} dropdown Container dropdown element.
     * @param {Array<Object>} items Recipient items from API.
     * @param {Function} onSelect Callback when recipient is chosen.
     */
    function renderDropdown(dropdown, items, onSelect) {
        clearDomNode(dropdown);
        const recModule = root.AmmonlyEmailComposerRecipients;
        const esc = (val) => (globalThis.AmmonlyUtils?.escapeHtml || recModule?.escapeHtml || localEscapeHtml)(val);

        items.forEach(function (item, idx) {
            const btn = document.createElement("div");
            btn.className = "webmail-autocomplete-item";
            btn.setAttribute("role", "option");
            btn.dataset.index = String(idx);

            const typeMeta = recModule
                ? recModule.resolveItemTypeDisplay(item.type || "contact")
                : { chipClass: "", avatarClass: "", badgeClass: "", typeLabel: __t("Contact") };

            const initials = esc(recModule ? recModule.getInitials(item.name) : "@");
            const nameEsc = esc(item.name || "");
            const emailEsc = esc(item.email || "");
            const subEsc = esc(item.company || item.title || "");
            const avatarCls = esc(typeMeta.avatarClass || "");
            const badgeCls = esc(typeMeta.badgeClass || "");
            const typeLabelEsc = esc(typeMeta.typeLabel || __t("Contact"));

            btn.innerHTML = '<div class="webmail-recipient-avatar ' + avatarCls + '">' + initials + '</div>'
                + '<div class="d-flex flex-column text-truncate me-2">'
                + '  <div class="d-flex align-items-center gap-1 text-truncate">'
                + '    <span class="fw-semibold text-truncate small">' + nameEsc + '</span>'
                + '    <span class="badge ' + badgeCls + ' webmail-recipient-badge">'
                +        typeLabelEsc
                + '    </span>'
                + '  </div>'
                + '  <span class="text-muted small text-truncate">' + emailEsc
                + (subEsc ? ' <span class="text-secondary opacity-75">(' + subEsc + ')</span>' : "")
                + '  </span>'
                + '</div>';

            btn.addEventListener("click", function (e) {
                e.preventDefault();
                e.stopPropagation();
                onSelect(item);
            });

            dropdown.appendChild(btn);
        });
    }

    /**
     * Attaches interactive keyboard and search autocomplete behavior to a recipient input.
     *
     * @param {HTMLInputElement} input Recipient text input.
     * @param {HTMLElement} container Drawer wrapper container.
     */
    function setupAutocompleteForInput(input, container) {
        const dropdownId = "autocomplete-dropdown-" + input.id;
        const dropdown = container.querySelector("#" + dropdownId);
        if (!dropdown || input.dataset.acBound === "1") {
            return;
        }
        input.dataset.acBound = "1";

        let activeIndex = -1;
        let currentResults = [];
        let debounceTimer = null;

        function hideDropdown() {
            dropdown.classList.add("d-none");
            dropdown.classList.remove("show");
            clearDomNode(dropdown);
            activeIndex = -1;
            currentResults = [];
        }

        ensureGlobalOutsideClickBound();

        function highlightActive() {
            const items = dropdown.querySelectorAll(".webmail-autocomplete-item");
            items.forEach(function (el, idx) {
                if (idx === activeIndex) {
                    el.classList.add("is-selected");
                    el.scrollIntoView({ block: "nearest" });
                } else {
                    el.classList.remove("is-selected");
                }
            });
        }

        function selectRecipient(item) {
            if (!item?.formatted) {
                return;
            }
            const wrapperId = input.dataset.targetWrapper;
            const hiddenId = input.dataset.hiddenTarget;
            const wrapper = wrapperId ? container.querySelector("#" + wrapperId) : null;
            const hiddenInput = hiddenId ? container.querySelector("#" + hiddenId) : null;

            if (wrapper && hiddenInput && root.AmmonlyEmailComposerRecipients) {
                root.AmmonlyEmailComposerRecipients.addRecipientChip(wrapper, item, hiddenInput, input);
            } else {
                input.value = item.formatted + ", ";
            }

            hideDropdown();
            input.focus();
        }

        function triggerSearch() {
            const val = input.value.trim();
            if (val.length < 1) {
                hideDropdown();
                return;
            }

            if (debounceTimer) {
                clearTimeout(debounceTimer);
            }

            debounceTimer = setTimeout(async function () {
                try {
                    const rawUrl = "/api/v1/mail/webmail/recipients?limit=15&q=" + encodeURIComponent(val);
                    const url = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
                    const res = await globalThis.AmmonlyApiClient.raw(url, {
                        credentials: "same-origin",
                        headers: {
                            "X-Requested-With": "XMLHttpRequest",
                            "Accept": "application/json",
                        },
                    });
                    if (!res.ok) {
                        hideDropdown();
                        return;
                    }
                    const data = await res.json();
                    const list = data?.data?.recipients || [];
                    if (!list.length) {
                        hideDropdown();
                        return;
                    }

                    currentResults = list;
                    activeIndex = -1;
                    renderDropdown(dropdown, list, selectRecipient);
                    dropdown.classList.remove("d-none");
                    dropdown.classList.add("show");
                } catch (err) {
                    console.error("Recipient autocomplete error:", err);
                    hideDropdown();
                }
            }, 150);
        }

        input.addEventListener("input", triggerSearch);
        input.addEventListener("keyup", function (e) {
            const ignoredKeys = ["ArrowDown", "ArrowUp", "Enter", "Escape", "Tab", "Shift", "Control", "Alt"];
            if (!ignoredKeys.includes(e.key)) {
                triggerSearch();
            }
        });
        input.addEventListener("focus", function () {
            if (input.value.trim().length > 0) {
                triggerSearch();
            }
        });

        input.addEventListener("keydown", function (e) {
            if (dropdown.classList.contains("d-none")) {
                return;
            }

            if (e.key === "ArrowDown") {
                e.preventDefault();
                activeIndex = Math.min(activeIndex + 1, currentResults.length - 1);
                highlightActive();
            } else if (e.key === "ArrowUp") {
                e.preventDefault();
                activeIndex = Math.max(activeIndex - 1, 0);
                highlightActive();
            } else if (e.key === "Enter" || e.key === "Tab") {
                if (activeIndex >= 0 && currentResults[activeIndex]) {
                    e.preventDefault();
                    selectRecipient(currentResults[activeIndex]);
                }
            } else if (e.key === "Escape") {
                hideDropdown();
            }
        });

        activeOpenDropdowns.add({ input, dropdown, hide: hideDropdown });
    }

    /**
     * Initializes recipient autocomplete for all recipient input controls.
     *
     * @param {HTMLElement} container Drawer wrapper container.
     */
    function initRecipientAutocomplete(container) {
        const inputs = container.querySelectorAll(".js-webmail-recipient-input");
        inputs.forEach(function (input) {
            setupAutocompleteForInput(input, container);
        });
    }

    root.AmmonlyEmailComposerAutocomplete = {
        renderDropdown,
        setupAutocompleteForInput,
        initRecipientAutocomplete,
    };
})(globalThis);
