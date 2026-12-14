/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-address-book.js
 * @description Address book modal dialog and selection controller for Ammonly Email Composer.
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
    /**
     * Resolves table helper sub-module safely.
     */
    function tableHelper() {
        return root.AmmonlyEmailComposerAddressBookTable;
    }

    function updateSelectionCounter(ctx) {
        const checked = ctx.listBody ? ctx.listBody.querySelectorAll(".js-ab-row-checkbox:checked") : [];
        const count = checked.length;
        if (ctx.counterEl) {
            ctx.counterEl.textContent = (__t("Selected:") + " ") + count;
        }
        if (ctx.insertSelectedBtn) {
            ctx.insertSelectedBtn.disabled = count === 0;
        }
        if (ctx.selectAllCheckbox && ctx.listBody) {
            const allCheckboxes = ctx.listBody.querySelectorAll(".js-ab-row-checkbox");
            ctx.selectAllCheckbox.checked = allCheckboxes.length > 0 && count === allCheckboxes.length;
            ctx.selectAllCheckbox.indeterminate = count > 0 && count < allCheckboxes.length;
        }
    }

    function closeAddressBookModal(modalEl) {
        if (root.bootstrap?.Modal) {
            const inst = root.bootstrap.Modal.getInstance(modalEl)
                || root.bootstrap.Modal.getOrCreateInstance(modalEl);
            inst?.hide();
            return;
        }
        modalEl.classList.remove("show");
        modalEl.style.display = "none";
        document.body.classList.remove("modal-open");
        document.querySelector(".modal-backdrop")?.remove();
    }

    function resetAddressBookState(ctx) {
        ctx.loadingEl?.classList.remove("d-none");
        ctx.emptyEl?.classList.add("d-none");
        ctx.errorEl?.classList.add("d-none");
        if (ctx.listBody) {
            clearDomNode(ctx.listBody);
        }
        if (ctx.selectAllCheckbox) {
            ctx.selectAllCheckbox.checked = false;
            ctx.selectAllCheckbox.indeterminate = false;
        }
        updateSelectionCounter(ctx);
    }

    function displayAddressBookError(ctx, status) {
        if (!ctx.errorEl) {
            return;
        }
        if (ctx.errorMsgEl) {
            ctx.errorMsgEl.textContent = (status === 401 || status === 403)
                ? __t("Your session has expired or you lack permissions. Please refresh the page.")
                : (__t("Server error (HTTP code") + " ") + status + "). "
                    + __t("Please try again or contact the administrator.");
        }
        ctx.errorEl.classList.remove("d-none");
    }

    async function loadAddressBook(ctx, query, type) {
        resetAddressBookState(ctx);
        try {
            const helper = tableHelper();
            const res = await helper?.fetchAddressBookData(query, type);
            ctx.loadingEl?.classList.add("d-none");
            if (!res?.ok) {
                displayAddressBookError(ctx, res ? res.status : 500);
                return;
            }
            const json = await res.json();
            const list = json?.data?.recipients || [];
            if (!list.length) {
                ctx.emptyEl?.classList.remove("d-none");
                return;
            }
            if (ctx.listBody && helper) {
                helper.renderAddressBookRows(ctx.listBody, list, ctx.onInsertSingle);
            }
            updateSelectionCounter(ctx);
        } catch (err) {
            console.error("Address book load error:", err);
            ctx.loadingEl?.classList.add("d-none");
            if (ctx.errorMsgEl) {
                ctx.errorMsgEl.textContent = __t("A network connection problem occurred. Please try again.");
            }
            ctx.errorEl?.classList.remove("d-none");
        }
    }

    function showAddressBookModal(ctx, initialQuery) {
        if (ctx.searchInput) {
            ctx.searchInput.value = initialQuery;
        }
        ctx.activeType = "all";
        ctx.typeTabs.forEach((t) => t.classList.toggle("active", t.dataset.type === "all"));

        if (root.bootstrap?.Modal) {
            root.bootstrap.Modal.getOrCreateInstance(ctx.modalEl).show();
        } else {
            ctx.modalEl.classList.add("show");
            ctx.modalEl.style.display = "block";
            document.body.classList.add("modal-open");
        }
        loadAddressBook(ctx, initialQuery, "all");
    }

    function bindAddressBookSearchAndTabs(container, ctx) {
        ctx.retryBtn?.addEventListener("click", function () {
            loadAddressBook(ctx, ctx.searchInput ? ctx.searchInput.value.trim() : "", ctx.activeType);
        });

        container.querySelectorAll(".js-compose-address-book-btn").forEach(function (btn) {
            btn.addEventListener("click", function (e) {
                e.preventDefault();
                e.stopPropagation();
                ctx.targetInputId = btn.dataset.targetInput || "compose-to";
                const initialQuery = tableHelper()?.extractInitialSearchQuery(ctx.targetInputId) || "";
                showAddressBookModal(ctx, initialQuery);
            });
        });

        ctx.searchInput?.addEventListener("input", function () {
            if (ctx.searchDebounce) {
                clearTimeout(ctx.searchDebounce);
            }
            ctx.searchDebounce = setTimeout(function () {
                loadAddressBook(ctx, ctx.searchInput.value.trim(), ctx.activeType);
            }, 250);
        });

        ctx.clearSearchBtn?.addEventListener("click", function () {
            if (ctx.searchInput) {
                ctx.searchInput.value = "";
                loadAddressBook(ctx, "", ctx.activeType);
            }
        });

        ctx.typeTabs.forEach(function (tab) {
            tab.addEventListener("click", function () {
                ctx.typeTabs.forEach((t) => t.classList.remove("active"));
                tab.classList.add("active");
                ctx.activeType = tab.dataset.type || "all";
                loadAddressBook(ctx, ctx.searchInput ? ctx.searchInput.value.trim() : "", ctx.activeType);
            });
        });
    }

    function bindAddressBookSelectionEvents(ctx) {
        if (ctx.selectAllCheckbox && ctx.listBody) {
            ctx.selectAllCheckbox.addEventListener("change", function () {
                ctx.listBody.querySelectorAll(".js-ab-row-checkbox").forEach(function (cb) {
                    cb.checked = ctx.selectAllCheckbox.checked;
                    cb.closest("tr")?.classList.toggle("is-selected", cb.checked);
                });
                updateSelectionCounter(ctx);
            });
        }

        ctx.listBody?.addEventListener("change", function (e) {
            if (e.target.classList.contains("js-ab-row-checkbox")) {
                e.target.closest("tr")?.classList.toggle("is-selected", e.target.checked);
                updateSelectionCounter(ctx);
            }
        });

        if (ctx.insertSelectedBtn && ctx.listBody) {
            ctx.insertSelectedBtn.addEventListener("click", function () {
                const formattedList = [];
                ctx.listBody.querySelectorAll(".js-ab-row-checkbox:checked").forEach(function (cb) {
                    if (cb.dataset.formatted) {
                        formattedList.push(cb.dataset.formatted);
                    }
                });
                if (formattedList.length > 0 && root.AmmonlyEmailComposerRecipients) {
                    root.AmmonlyEmailComposerRecipients.appendMultipleRecipientsToInput(
                        ctx.targetInputId, formattedList
                    );
                    closeAddressBookModal(ctx.modalEl);
                }
            });
        }
    }

    /**
     * Initializes the Address Book modal, tabs, search, and recipient selection.
     *
     * @param {HTMLElement} container Drawer wrapper container.
     */
    function initAddressBookModal(container) {
        const modalEl = container.querySelector("#webmail-address-book-modal");
        if (!modalEl || modalEl.dataset.abBound === "1") {
            return;
        }
        modalEl.dataset.abBound = "1";

        const ctx = {
            modalEl,
            targetInputId: "compose-to",
            activeType: "all",
            searchDebounce: null,
            searchInput: modalEl.querySelector("#webmail-ab-search"),
            clearSearchBtn: modalEl.querySelector("#webmail-ab-clear-search"),
            listBody: modalEl.querySelector("#webmail-ab-list"),
            loadingEl: modalEl.querySelector("#webmail-ab-loading"),
            emptyEl: modalEl.querySelector("#webmail-ab-empty"),
            errorEl: modalEl.querySelector("#webmail-ab-error"),
            errorMsgEl: modalEl.querySelector("#webmail-ab-error-msg"),
            retryBtn: modalEl.querySelector("#webmail-ab-retry-btn"),
            selectAllCheckbox: modalEl.querySelector("#webmail-ab-select-all"),
            counterEl: modalEl.querySelector("#webmail-ab-counter"),
            insertSelectedBtn: modalEl.querySelector("#webmail-ab-insert-selected-btn"),
            typeTabs: modalEl.querySelectorAll(".js-ab-type-tab"),
            onInsertSingle(formatted) {
                root.AmmonlyEmailComposerRecipients?.appendMultipleRecipientsToInput(ctx.targetInputId, [formatted]);
                closeAddressBookModal(modalEl);
            },
        };

        bindAddressBookSearchAndTabs(container, ctx);
        bindAddressBookSelectionEvents(ctx);
    }

    root.AmmonlyEmailComposerAddressBook = {
        initAddressBookModal,
    };
})(globalThis);
