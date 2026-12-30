/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file language-translations-renderers.js
 * @description DOM renderers for translation items, categories, statistics, and live inline editing.
 * @module Engine/LanguageTranslationsRenderers
 */
(() => {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Populates category dropdown filter options.
     *
     * @param {Array<string>} categories Category names.
     * @param {Object}        elements   DOM elements.
     */
    function renderCategories(categories, elements) {
        if (!elements.categorySelect || elements.categorySelect.options.length > 1) {
            return;
        }
        const currentVal = elements.categorySelect.value;
        categories.forEach((cat) => {
            const opt = document.createElement("option");
            opt.value = cat;
            opt.textContent = cat;
            elements.categorySelect.appendChild(opt);
        });
        elements.categorySelect.value = currentVal;
    }

    /**
     * Renders translation statistics badges and progress bar.
     *
     * @param {Object} stats    Statistics payload.
     * @param {Object} elements DOM elements.
     */
    function renderStats(stats, elements) {
        const total = Number(stats.total_keys) || 0;
        const translated = Number(stats.translated_keys) || 0;
        const percent = Math.max(0, Math.min(100, Number(stats.percentage) || 0));

        const textEl = document.getElementById("trans-stats-text");
        if (textEl) {
            textEl.textContent = `${percent}% (${translated}/${total})`;
        } else if (elements.statsBadge) {
            const dom = globalThis.AmmonlyDom;
            dom.setChildren(elements.statsBadge, [
                dom.icon("bi bi-check-circle-fill me-1"),
                dom.el("span", "", [`${percent}% (${translated}/${total})`]),
            ]);
        }

        if (elements.statsBadge) {
            elements.statsBadge.title = `${translated} ${__t("translated of")} ${total} ${__t("total keys")}`;
        }

        if (elements.progressBar) {
            elements.progressBar.style.width = `${percent}%`;
            if (percent >= 85) {
                elements.progressBar.className = "progress-bar bg-success trans-panel__progress-bar";
            } else if (percent >= 50) {
                elements.progressBar.className = "progress-bar bg-primary trans-panel__progress-bar";
            } else {
                elements.progressBar.className = "progress-bar bg-warning trans-panel__progress-bar";
            }
        }

        if (elements.progressContainer) {
            elements.progressContainer.setAttribute("aria-valuenow", String(percent));
        }
    }

    /**
     * Creates Left Column: Category badge, message key, and description.
     */
    function createKeyCell(item) {
        const td = document.createElement("td");
        td.className = "py-2 px-3 trans-panel__col-key";

        const catBadge = document.createElement("span");
        catBadge.className = "badge bg-secondary-subtle text-secondary me-1 font-monospace";
        catBadge.textContent = item.category;

        const keySpan = document.createElement("span");
        keySpan.className = "trans-panel__key-text fw-semibold text-body";
        keySpan.textContent = item.message_key;

        td.appendChild(catBadge);
        td.appendChild(keySpan);

        if (item.description) {
            const desc = document.createElement("div");
            desc.className = "text-secondary small mt-1 opacity-75 fst-italic";
            desc.textContent = item.description;
            td.appendChild(desc);
        }

        return td;
    }

    /**
     * Creates Center Column: English reference text box.
     */
    function createEnCell(item) {
        const td = document.createElement("td");
        td.className = "py-2 px-3 trans-panel__col-en";

        const enBox = document.createElement("div");
        enBox.className = "trans-panel__en-box";
        enBox.textContent = item.default_message || "";
        enBox.title = __t("Original English text (reference)");

        td.appendChild(enBox);
        return td;
    }

    /**
     * Creates Right Column: Active language editable input with live save feedback.
     */
    function createTargetCell(item, state, elements, getCsrfTokenFn, refreshStatsFn) {
        const td = document.createElement("td");
        td.className = "py-2 px-3 trans-panel__col-target";

        const group = document.createElement("div");
        group.className = "trans-panel__input-group";

        const input = document.createElement("input");
        input.type = "text";
        input.className = "form-control form-control-sm trans-panel__input";
        input.value = item.translation || "";
        input.placeholder = item.default_message || __t("Enter translation...");
        input.dataset.sourceId = String(item.source_id);
        input.dataset.originalVal = item.translation || "";
        input.setAttribute("aria-label", `${__t("Translation for")} ${item.message_key}`);

        const icon = document.createElement("i");
        icon.className = "bi trans-panel__status-icon opacity-0";
        icon.setAttribute("aria-hidden", "true");

        group.appendChild(input);
        group.appendChild(icon);
        td.appendChild(group);

        input.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                input.blur();
            }
        });

        input.addEventListener("blur", () => {
            const currentVal = input.value;
            const originalVal = input.dataset.originalVal || "";
            if (currentVal !== originalVal) {
                saveTranslation(item.source_id, currentVal, {
                    input,
                    icon,
                    state,
                    elements,
                    getCsrfTokenFn,
                    refreshStatsFn,
                });
            }
        });

        return td;
    }

    /**
     * Persists inline translation edit to server via PUT API.
     */
    async function saveTranslation(sourceId, newValue, options) {
        const { input, icon, state, elements, refreshStatsFn } = options;
        input.classList.remove("trans-panel__input--saved", "trans-panel__input--error");
        input.classList.add("trans-panel__input--saving");
        icon.className = "bi spinner-border spinner-border-sm text-primary trans-panel__status-icon opacity-100";

        const url = `/api/v1/engine/system_languages/${state.languageId}/translations/${sourceId}`;

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: "PUT",
                body: { translation: newValue },
            });

            if (!resp.ok) {
                const errData = await resp.json().catch(() => ({}));
                throw new Error(
                    globalThis.AmmonlyApiClient.extractError(errData, `${__t("Server error (")}${resp.status})`)
                );
            }

            input.dataset.originalVal = newValue;
            input.classList.remove("trans-panel__input--saving");
            input.classList.add("trans-panel__input--saved");
            icon.className = "bi bi-check-lg text-success trans-panel__status-icon opacity-100";

            const row = input.closest("tr");
            if (row) {
                row.classList.toggle("trans-panel__row--missing", newValue.trim() === "");
            }

            setTimeout(() => {
                input.classList.remove("trans-panel__input--saved");
                icon.classList.add("opacity-0");
            }, 1800);

            if (typeof refreshStatsFn === "function") {
                refreshStatsFn(state, elements);
            }
        } catch (err) {
            input.classList.remove("trans-panel__input--saving");
            input.classList.add("trans-panel__input--error");
            icon.className = "bi bi-exclamation-circle text-danger trans-panel__status-icon opacity-100";
            input.title = err.message;
        }
    }

    /**
     * Renders table rows for all translation items.
     */
    function renderTable(items, state, elements, getCsrfTokenFn, refreshStatsFn) {
        if (!elements.tbody) {
            return;
        }

        if (items.length === 0) {
            globalThis.AmmonlyDom.emptyState(elements.tbody, {
                colSpan: 3,
                icon: "bi bi-inbox fs-2 opacity-50 d-block mb-1",
                message: __t("No translations found matching the criteria."),
                className: "text-center py-5 text-secondary",
            });
            return;
        }

        clearDomNode(elements.tbody);

        items.forEach((item) => {
            const tr = document.createElement("tr");
            if (!item.has_translation) {
                tr.classList.add("trans-panel__row--missing");
            }

            tr.appendChild(createKeyCell(item));
            tr.appendChild(createEnCell(item));
            tr.appendChild(createTargetCell(item, state, elements, getCsrfTokenFn, refreshStatsFn));

            elements.tbody.appendChild(tr);
        });
    }

    /**
     * Updates table column sort indicators and aria-sort attributes.
     */
    function renderSortHeaders(table, state) {
        if (!table) {
            return;
        }
        const thElements = table.querySelectorAll("thead th.engine-sort-header");
        thElements.forEach((th) => {
            const field = th.dataset.field;
            const icon = th.querySelector("i.bi");
            if (!icon) {
                return;
            }
            if (field === state.sortBy) {
                const isAsc = state.sortOrder === "ASC";
                th.setAttribute("aria-sort", isAsc ? "ascending" : "descending");
                icon.className = isAsc
                    ? "bi bi-chevron-up ms-1 text-primary small"
                    : "bi bi-chevron-down ms-1 text-primary small";
            } else {
                th.setAttribute("aria-sort", "none");
                icon.className = "bi bi-chevron-expand ms-1 text-secondary small";
            }
        });
    }

    /**
     * Renders row count information summary identical to DataGrid.
     */
    function renderInfo(infoEl, state, pagination) {
        if (!infoEl) {
            return;
        }
        const total = pagination.total_items ?? state.total ?? 0;
        if (total === 0) {
            infoEl.textContent = __t("0 records");
            return;
        }
        const limit = state.perPage || 15;
        const page = pagination.current_page || state.page || 1;
        const start = ((page - 1) * limit) + 1;
        const end = Math.min(total, page * limit);
        infoEl.textContent = `${start}–${end} ${__t("of")} ${total.toLocaleString()}`;
    }

    /**
     * Renders pagination controls and indicators matching DataGrid standards.
     */
    function renderPagination(pagination, state, elements) {
        const totalItems = pagination.total_items || 0;
        const totalPages = pagination.total_pages || 1;
        const currentPage = pagination.current_page || state.page || 1;
        state.totalPages = totalPages;
        state.total = totalItems;

        renderInfo(elements.paginationInfo, state, pagination);
        renderSortHeaders(elements.table, state);

        const paginationEl = elements.paginationList;
        if (!paginationEl) {
            return;
        }

        const fragment = document.createDocumentFragment();
        const addPageItem = (iconClass, targetPage, disabled, active, title) => {
            const li = document.createElement("li");
            li.className = `page-item${disabled ? " disabled" : ""}${active ? " active" : ""}`;
            const a = document.createElement("a");
            a.className = "page-link";
            a.href = "#";
            a.setAttribute("aria-label", title);
            a.title = title;
            a.dataset.page = String(targetPage);
            if (active) {
                a.setAttribute("aria-current", "page");
            }
            if (iconClass) {
                const icon = document.createElement("i");
                icon.className = `bi ${iconClass}`;
                icon.setAttribute("aria-hidden", "true");
                a.appendChild(icon);
            } else {
                a.textContent = String(targetPage);
            }
            li.appendChild(a);
            fragment.appendChild(li);
        };

        addPageItem("bi-chevron-double-left", 1, currentPage <= 1, false, __t("First page"));
        addPageItem("bi-chevron-left", currentPage - 1, currentPage <= 1, false, __t("Previous page"));

        const windowSize = 5;
        let start = Math.max(1, currentPage - Math.floor(windowSize / 2));
        let end = Math.min(totalPages, start + windowSize - 1);
        start = Math.max(1, end - windowSize + 1);

        for (let i = start; i <= end; i++) {
            addPageItem("", i, false, i === currentPage, `${__t("Page")} ${i}`);
        }

        addPageItem("bi-chevron-right", currentPage + 1, currentPage >= totalPages, false, __t("Next page"));
        addPageItem("bi-chevron-double-right", totalPages, currentPage >= totalPages, false, __t("Last page"));

        paginationEl.replaceChildren(fragment);
    }

    globalThis.AmmonlyLanguageTranslationsRenderers = {
        renderCategories,
        renderStats,
        renderTable,
        renderSortHeaders,
        renderInfo,
        renderPagination,
    };
})();
