/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file language-translations.js
 * @description Language Translations Manager interactive client: search, filter, pagination, and modal.
 * @module Engine/LanguageTranslations
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function resolveInitialPerPage(urlParams) {
        const urlLimit = Number.parseInt(urlParams.get("limit") || urlParams.get("per_page") || "0", 10);
        let savedLimit = 0;
        try {
            savedLimit = Number.parseInt(localStorage.getItem("ammonly_trans_per_page") || "0", 10);
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
        let perPage = 15;
        if (urlLimit > 0) perPage = urlLimit;
        else if (savedLimit > 0) perPage = savedLimit;
        return { perPage, hasCustomPerPage: urlLimit > 0 || savedLimit > 0 };
    }

    function createInitialTranslationsState(card, languageId) {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const { perPage, hasCustomPerPage } = resolveInitialPerPage(urlParams);
        return {
            languageId,
            languageCode: card.dataset.languageCode || "",
            languageName: card.dataset.languageName || "",
            page: Math.max(Number.parseInt(urlParams.get("page") || "1", 10), 1),
            perPage,
            sortBy: urlParams.get("sort") || "name",
            sortOrder: (urlParams.get("dir") || "ASC").toUpperCase() === "DESC" ? "DESC" : "ASC",
            search: urlParams.get("search") || "",
            category: urlParams.get("category") || "",
            status: urlParams.get("status") || "all",
            total: 0,
            totalPages: 1,
            isLoading: false,
            debounceTimer: null,
            hasCustomPerPage,
        };
    }

    function collectTranslationElements(card) {
        return {
            card,
            table: document.getElementById("trans-table"),
            searchInput: document.getElementById("trans-search-input"),
            clearSearchBtn: document.getElementById("btn-clear-trans-search"),
            categorySelect: document.getElementById("trans-category-select"),
            statusSelect: document.getElementById("trans-status-select"),
            refreshBtn: document.getElementById("btn-refresh-translations"),
            loadingOverlay: document.getElementById("trans-loading-overlay"),
            tbody: document.getElementById("trans-tbody"),
            paginationInfo: document.getElementById("trans-pagination-info"),
            perPageSelect: document.getElementById("trans-per-page-select"),
            paginationList: document.getElementById("trans-pagination-list"),
            statsBadge: document.getElementById("trans-stats-badge"),
            progressBar: document.getElementById("trans-progress-bar"),
            progressContainer: document.getElementById("trans-progress-container"),
            addForm: document.getElementById("form-add-translation"),
            addModalEl: document.getElementById("modal-add-translation"),
            addError: document.getElementById("modal-add-trans-error"),
            addSubmitBtn: document.getElementById("btn-save-new-trans"),
        };
    }

    /** Initializes the language translations manager component. */
    function initLanguageTranslations() {
        const card = document.getElementById("language-translations-card");
        const languageId = card ? Number.parseInt(card.dataset.languageId || "0", 10) : 0;
        if (languageId <= 0) return;

        const state = createInitialTranslationsState(card, languageId);
        const elements = collectTranslationElements(card);
        if (elements.searchInput && state.search) {
            elements.searchInput.value = state.search;
            elements.clearSearchBtn?.classList.remove("d-none");
        }
        if (elements.statusSelect && state.status) elements.statusSelect.value = state.status;
        if (elements.perPageSelect) elements.perPageSelect.value = String(state.perPage);

        setupEventListeners(state, elements);
        loadTranslations(state, elements);
    }

    /** Synchronizes active state filters, sorting, and pagination with current browser URL. */
    function syncUrlParams(state) {
        const url = new URL(globalThis.location.href);
        url.searchParams.set("page", String(state.page || 1));
        url.searchParams.set("limit", String(state.perPage || 15));
        if (state.sortBy) {
            url.searchParams.set("sort", state.sortBy);
        }
        if (state.sortOrder) {
            url.searchParams.set("dir", state.sortOrder);
        }
        state.search ? url.searchParams.set("search", state.search) : url.searchParams.delete("search");
        state.category ? url.searchParams.set("category", state.category) : url.searchParams.delete("category");
        state.status && state.status !== "all"
            ? url.searchParams.set("status", state.status)
            : url.searchParams.delete("status");
        globalThis.history.replaceState({}, "", url.toString());
    }

    /** Sets up all DOM event listeners for search, filters, pagination, and modals. */
    function setupEventListeners(state, elements) {
        if (elements.searchInput) {
            elements.searchInput.addEventListener("input", () => {
                const val = elements.searchInput.value.trim();
                elements.clearSearchBtn?.classList.toggle("d-none", val === "");
                clearTimeout(state.debounceTimer);
                state.debounceTimer = setTimeout(() => {
                    state.search = val;
                    state.page = 1;
                    syncUrlParams(state);
                    loadTranslations(state, elements);
                }, 280);
            });
        }

        if (elements.clearSearchBtn) {
            elements.clearSearchBtn.addEventListener("click", () => {
                elements.searchInput.value = "";
                elements.clearSearchBtn.classList.add("d-none");
                state.search = "";
                state.page = 1;
                syncUrlParams(state);
                loadTranslations(state, elements);
            });
        }

        elements.categorySelect?.addEventListener("change", () => {
            state.category = elements.categorySelect.value;
            state.page = 1;
            syncUrlParams(state);
            loadTranslations(state, elements);
        });

        elements.statusSelect?.addEventListener("change", () => {
            state.status = elements.statusSelect.value;
            state.page = 1;
            syncUrlParams(state);
            loadTranslations(state, elements);
        });

        elements.perPageSelect?.addEventListener("change", () => {
            state.perPage = Number.parseInt(elements.perPageSelect.value, 10) || 15;
            state.hasCustomPerPage = true;
            try {
                localStorage.setItem("ammonly_trans_per_page", String(state.perPage));
            } catch (err) { globalThis.AmmonlyDebug?.(err); }
            state.page = 1;
            syncUrlParams(state);
            loadTranslations(state, elements);
        });

        elements.table?.addEventListener("click", (e) => {
            const th = e.target.closest("th.engine-sort-header");
            const fieldKey = th?.dataset.field;
            if (!fieldKey) {
                return;
            }
            state.sortOrder = (state.sortBy === fieldKey && state.sortOrder === "ASC") ? "DESC" : "ASC";
            state.sortBy = fieldKey;
            state.page = 1;
            syncUrlParams(state);
            loadTranslations(state, elements);
        });

        elements.paginationList?.addEventListener("click", (e) => {
            const link = e.target.closest("[data-page]");
            if (!link || link.closest(".disabled") || link.closest(".active")) {
                return;
            }
            e.preventDefault();
            const targetPage = Number.parseInt(link.dataset.page, 10);
            if (!Number.isNaN(targetPage) && targetPage >= 1 && targetPage !== state.page) {
                state.page = targetPage;
                syncUrlParams(state);
                loadTranslations(state, elements);
            }
        });

        elements.refreshBtn?.addEventListener("click", () => loadTranslations(state, elements));
        elements.addForm?.addEventListener("submit", (e) => {
            e.preventDefault();
            handleAddTranslationSubmit(state, elements);
        });
    }

    /** Retrieves CSRF token from DOM meta tags or document cookie. */
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta?.content) return meta.content;
        const bodyAttr = document.body.getAttribute("hx-headers");
        if (bodyAttr) {
            try {
                return JSON.parse(bodyAttr)?.["X-CSRF-Token"] || "";
            } catch (err) { globalThis.AmmonlyDebug?.(err); }
        }
        return "";
    }

    function applyTranslationResponse(data, state, elements) {
        if (!state.hasCustomPerPage && data.pagination?.per_page) {
            state.perPage = Number.parseInt(data.pagination.per_page, 10);
        }
        if (elements.perPageSelect && state.perPage > 0) {
            elements.perPageSelect.value = String(state.perPage);
        }
        state.totalPages = data.pagination?.total_pages || 1;
        state.total = data.pagination?.total_items || 0;
        const rend = globalThis.AmmonlyLanguageTranslationsRenderers;
        if (!rend) return;
        rend.renderCategories(data.categories || [], elements);
        rend.renderStats(data.stats || {}, elements);
        rend.renderTable(data.items || [], state, elements, getCsrfToken, refreshStatsOnly);
        rend.renderPagination(data.pagination || {}, state, elements);
    }

    /** Fetches translations list from server and renders table. */
    async function loadTranslations(state, elements) {
        if (state.isLoading) return;
        state.isLoading = true;
        elements.loadingOverlay?.classList.remove("d-none");

        const params = new URLSearchParams({
            page: String(state.page),
            limit: String(state.perPage),
            per_page: String(state.perPage),
            sort: state.sortBy,
            dir: state.sortOrder,
            search: state.search,
            category: state.category,
            status: state.status,
        });
        const url = `/api/v1/engine/system_languages/${state.languageId}/translations?${params.toString()}`;

        try {
            const resp = await fetch(url, {
                method: "GET",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-Token": getCsrfToken(),
                },
            });
            if (!resp.ok) throw new Error(`HTTP error ${resp.status}`);
            applyTranslationResponse(await resp.json(), state, elements);
        } catch (err) {
            if (elements.tbody) {
                const safeErr = String(err.message || "").replace(/[&<>"']/g, "");
                elements.tbody.innerHTML = `<tr><td colspan="3" class="text-center py-4 text-danger">`
                    + `<i class="bi bi-exclamation-triangle me-1"></i>${__t("Loading error:")} ${safeErr}</td></tr>`;
            }
        } finally {
            state.isLoading = false;
            elements.loadingOverlay?.classList.add("d-none");
        }
    }

    /** Silently refreshes statistics counters without resetting table or scroll. */
    async function refreshStatsOnly(state, elements) {
        try {
            const url = `/api/v1/engine/system_languages/${state.languageId}/translations?per_page=1`;
            const resp = await fetch(url, {
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-Token": getCsrfToken(),
                },
            });
            if (resp.ok) {
                const data = await resp.json();
                globalThis.AmmonlyLanguageTranslationsRenderers?.renderStats(data.stats || {}, elements);
            }
        } catch (err) { globalThis.AmmonlyDebug?.(err); }
    }

    /** Extracts values from the add translation modal inputs. */
    function readAddTranslationFormValues() {
        const getVal = (id) => (document.getElementById(id)?.value || "").trim();
        return {
            category: getVal("modal-trans-category"),
            messageKey: getVal("modal-trans-key"),
            defaultMessage: getVal("modal-trans-default-en"),
            translation: getVal("modal-trans-current-val"),
            description: getVal("modal-trans-description"),
        };
    }

    /** Handles modal form submission to create a new translation key. */
    async function handleAddTranslationSubmit(state, elements) {
        if (!elements.addForm) {
            return;
        }

        const values = readAddTranslationFormValues();
        if (!values.category || !values.messageKey || !values.defaultMessage) {
            if (elements.addError) {
                elements.addError.textContent = __t("Fill in all required fields (category, key, EN text).");
                elements.addError.classList.remove("d-none");
            }
            return;
        }

        elements.addError?.classList.add("d-none");
        if (elements.addSubmitBtn) {
            elements.addSubmitBtn.disabled = true;
        }

        const payload = {
            category: values.category,
            message_key: values.messageKey,
            default_message: values.defaultMessage,
            translation: values.translation,
            description: values.description,
        };

        try {
            const url = `/api/v1/engine/system_languages/${state.languageId}/translations`;
            const resp = await fetch(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify(payload),
            });

            const data = await resp.json().catch(() => ({}));
            if (!resp.ok) {
                throw new Error(data.error || __t("An error occurred while adding translation."));
            }

            if (elements.addModalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getInstance(elements.addModalEl)?.hide();
            }
            elements.addForm.reset();
            state.page = 1;
            syncUrlParams(state);
            loadTranslations(state, elements);
        } catch (err) {
            if (elements.addError) {
                elements.addError.textContent = err.message;
                elements.addError.classList.remove("d-none");
            }
        } finally {
            if (elements.addSubmitBtn) {
                elements.addSubmitBtn.disabled = false;
            }
        }
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initLanguageTranslations);
    } else {
        initLanguageTranslations();
    }
})();
