/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/languages/languages-manager.js
 * @description Full-width Configuration (`tree`) controller for module `system_languages` (`#17`).
 *              Orchestrates language switching, deep-linking (`?record_id=`), inline translation editing,
 *              filtering, pagination, and new translation creation.
 * @module Modules/Languages/Manager
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const byId = (id) => document.getElementById(id);

    let cachedLanguages = [];
    let isInitialized = false;
    const state = {
        languageId: 0,
        languageCode: "",
        languageName: "",
        page: 1,
        perPage: 25,
        sortBy: "name",
        sortOrder: "ASC",
        search: "",
        category: "",
        status: "",
        total: 0,
        totalPages: 1,
        isLoading: false,
        debounceTimer: null,
        hasCustomPerPage: false,
    };

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function collectElements() {
        return {
            container: byId("view-tree-container-system_languages"),
            langSelect: byId("languages-manager-select"),
            openRecordBtn: byId("btn-languages-open-record"),
            table: byId("trans-table"),
            searchInput: byId("trans-search-input"),
            clearSearchBtn: byId("btn-clear-trans-search"),
            categorySelect: byId("trans-category-select"),
            statusSelect: byId("trans-status-select"),
            refreshBtn: byId("btn-refresh-translations"),
            loadingOverlay: byId("trans-loading-overlay"),
            tbody: byId("trans-tbody"),
            paginationInfo: byId("trans-pagination-info"),
            perPageSelect: byId("trans-per-page-select"),
            paginationList: byId("trans-pagination-list"),
            statsBadge: byId("trans-stats-badge"),
            progressBar: byId("trans-progress-bar"),
            progressContainer: byId("trans-progress-container"),
            addForm: byId("form-add-translation"),
            addModalEl: byId("modal-add-translation"),
            addError: byId("modal-add-trans-error"),
            addSubmitBtn: byId("btn-save-new-trans"),
        };
    }

    function resolveInitialLanguageId() {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const id = Number.parseInt(params.get("record_id") || params.get("language_id") || "0", 10);
        return Number.isNaN(id) || id <= 0 ? 0 : id;
    }

    function extractRecords(json) {
        if (Array.isArray(json?.data?.records)) {
            return json.data.records;
        }
        return Array.isArray(json?.data) ? json.data : [];
    }

    function syncActiveLanguageBadges(record, elements) {
        const codeUpper = String(record?.code || "LANG").toUpperCase();
        const langName = String(record?.name || __t("Translation"));
        const colCode = byId("languages-active-code-badge");
        const colName = byId("languages-active-name-label");
        const modalCode = byId("modal-trans-lang-code");
        const modalName = byId("modal-trans-lang-name");
        if (colCode) { colCode.textContent = codeUpper; }
        if (colName) { colName.textContent = langName; }
        if (modalCode) { modalCode.textContent = codeUpper; }
        if (modalName) { modalName.textContent = langName; }

        if (elements.openRecordBtn && elements.container) {
            const routeUrl = elements.container.dataset.routeUrl || "/system/languages";
            const hasId = Boolean(record?.id);
            if (hasId) {
                elements.openRecordBtn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(record.id))}`);
            }
            elements.openRecordBtn.classList.toggle("d-none", !hasId);
            elements.openRecordBtn.classList.toggle("d-inline-flex", hasId);
        }
    }

    function syncUrlRecordId() {
        try {
            const url = new URL(globalThis.location.href);
            if (state.languageId > 0) {
                url.searchParams.set("record_id", String(state.languageId));
            }
            globalThis.history?.replaceState?.(null, "", url.toString());
        } catch (err) {
            globalThis.console?.debug?.("Languages URL sync skipped:", err);
        }
    }

    async function refreshStatsOnly(_, elements) {
        if (state.languageId <= 0) {
            return;
        }
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/engine/system_languages/${state.languageId}/translations?per_page=1`,
                { headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } }
            );
            if (resp.ok) {
                const data = await resp.json();
                globalThis.AmmonlyLanguageTranslationsRenderers?.renderStats(data.stats || {}, elements);
            }
        } catch (err) {
            globalThis.console?.debug?.("Stats refresh skipped:", err);
        }
    }

    async function loadTranslations(elements) {
        if (state.isLoading || state.languageId <= 0) {
            return;
        }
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
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/engine/system_languages/${state.languageId}/translations?${params.toString()}`,
                {
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-CSRF-Token": getCsrfToken(),
                    },
                }
            );
            if (!resp.ok) {
                throw new Error(`HTTP ${resp.status}`);
            }
            const data = await resp.json();
            const rend = globalThis.AmmonlyLanguageTranslationsRenderers;
            if (rend) {
                rend.renderCategories(data.categories || [], elements);
                rend.renderStats(data.stats || {}, elements);
                rend.renderTable(data.items || [], state, elements, getCsrfToken, refreshStatsOnly);
                rend.renderPagination(data.pagination || {}, state, elements);
            }
        } catch (err) {
            if (elements.tbody) {
                const safeErr = String(err?.message || "").replaceAll(/[&<>"']/g, "");
                elements.tbody.innerHTML = `<tr><td colspan="3" class="text-center py-4 text-danger">`
                    + `${__t("Loading error:")} ${safeErr}</td></tr>`;
            }
        } finally {
            state.isLoading = false;
            elements.loadingOverlay?.classList.add("d-none");
        }
    }

    async function selectLanguage(languageId, elements) {
        const id = Number.parseInt(String(languageId || "0"), 10);
        if (Number.isNaN(id) || id <= 0) {
            return;
        }
        state.languageId = id;
        state.page = 1;
        if (elements.langSelect && elements.langSelect.value !== String(id)) {
            elements.langSelect.value = String(id);
        }
        const matched = cachedLanguages.find((item) => Number(item.id) === id) || { id };
        state.languageCode = matched.code || "";
        state.languageName = matched.name || "";
        syncActiveLanguageBadges(matched, elements);
        syncUrlRecordId();
        await loadTranslations(elements);
    }

    async function loadLanguagesCatalog(preferredId, elements) {
        if (!elements.langSelect) {
            return;
        }
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/engine/system_languages?limit=100", {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            });
            const json = await res.json();
            cachedLanguages = extractRecords(json);
            elements.langSelect.replaceChildren();
            if (cachedLanguages.length === 0) {
                const emptyOpt = document.createElement("option");
                emptyOpt.value = "";
                emptyOpt.textContent = __t("No languages available");
                elements.langSelect.appendChild(emptyOpt);
                return;
            }
            cachedLanguages.forEach((lang) => {
                const opt = document.createElement("option");
                opt.value = String(lang.id);
                const code = lang.code ? String(lang.code).toUpperCase() : `ID:${lang.id}`;
                opt.textContent = `${lang.name || code} (${code})`;
                elements.langSelect.appendChild(opt);
            });
            const hasPref = preferredId > 0 && cachedLanguages.some((l) => Number(l.id) === preferredId);
            const chosenId = hasPref ? preferredId : Number(cachedLanguages[0].id);
            await selectLanguage(chosenId, elements);
        } catch (err) {
            globalThis.console?.warn?.("[LanguagesManager] Failed to load catalog:", err);
        }
    }

    async function handleAddTranslationSubmit(elements) {
        const getVal = (id) => String(byId(id)?.value || "").trim();
        const category = getVal("modal-trans-category");
        const messageKey = getVal("modal-trans-key");
        const defaultMessage = getVal("modal-trans-default-en");
        if (!category || !messageKey || !defaultMessage) {
            if (elements.addError) {
                elements.addError.textContent = __t("Fill in all required fields (category, key, EN text).");
                elements.addError.classList.remove("d-none");
            }
            return;
        }
        elements.addError?.classList.add("d-none");
        if (elements.addSubmitBtn) { elements.addSubmitBtn.disabled = true; }
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                `/api/v1/engine/system_languages/${state.languageId}/translations`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    category,
                    message_key: messageKey,
                    default_message: defaultMessage,
                    translation: getVal("modal-trans-current-val"),
                    description: getVal("modal-trans-description"),
                }),
            });
            const data = await resp.json().catch(() => ({}));
            if (!resp.ok) {
                throw new Error(data.error || __t("An error occurred while adding translation."));
            }
            if (elements.addModalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getInstance(elements.addModalEl)?.hide();
            }
            elements.addForm?.reset();
            state.page = 1;
            await loadTranslations(elements);
        } catch (err) {
            if (elements.addError) {
                elements.addError.textContent = err.message;
                elements.addError.classList.remove("d-none");
            }
        } finally {
            if (elements.addSubmitBtn) { elements.addSubmitBtn.disabled = false; }
        }
    }

    function bindFilterAndPaginationListeners(elements) {
        elements.searchInput?.addEventListener("input", () => {
            const val = elements.searchInput.value.trim();
            elements.clearSearchBtn?.classList.toggle("d-none", val === "");
            clearTimeout(state.debounceTimer);
            state.debounceTimer = setTimeout(() => {
                state.search = val;
                state.page = 1;
                loadTranslations(elements);
            }, 250);
        });
        elements.clearSearchBtn?.addEventListener("click", () => {
            if (elements.searchInput) { elements.searchInput.value = ""; }
            elements.clearSearchBtn.classList.add("d-none");
            state.search = "";
            state.page = 1;
            loadTranslations(elements);
        });
        elements.categorySelect?.addEventListener("change", () => {
            state.category = elements.categorySelect.value;
            state.page = 1;
            loadTranslations(elements);
        });
        elements.statusSelect?.addEventListener("change", () => {
            state.status = elements.statusSelect.value;
            state.page = 1;
            loadTranslations(elements);
        });
        elements.perPageSelect?.addEventListener("change", () => {
            state.perPage = Number.parseInt(elements.perPageSelect.value, 10) || 25;
            state.page = 1;
            loadTranslations(elements);
        });
        elements.paginationList?.addEventListener("click", (e) => {
            const link = e.target.closest("[data-page]");
            if (!link || link.closest(".disabled") || link.closest(".active")) { return; }
            e.preventDefault();
            const targetPage = Number.parseInt(link.dataset.page, 10);
            if (!Number.isNaN(targetPage) && targetPage >= 1 && targetPage !== state.page) {
                state.page = targetPage;
                loadTranslations(elements);
            }
        });
    }

    function bindEvents(elements) {
        elements.langSelect?.addEventListener("change", () => {
            selectLanguage(elements.langSelect.value, elements);
        });
        elements.refreshBtn?.addEventListener("click", () => loadTranslations(elements));
        elements.table?.addEventListener("click", (e) => {
            const th = e.target.closest("th.engine-sort-header");
            const fieldKey = th?.dataset.field;
            if (!fieldKey) { return; }
            state.sortOrder = state.sortBy === fieldKey && state.sortOrder === "ASC" ? "DESC" : "ASC";
            state.sortBy = fieldKey;
            state.page = 1;
            loadTranslations(elements);
        });
        elements.addForm?.addEventListener("submit", (e) => {
            e.preventDefault();
            handleAddTranslationSubmit(elements);
        });
        bindFilterAndPaginationListeners(elements);
    }

    async function init() {
        const elements = collectElements();
        if (!elements.container) {
            return;
        }
        if (elements.perPageSelect) {
            elements.perPageSelect.value = String(state.perPage);
        }
        const preferredId = resolveInitialLanguageId();
        if (!isInitialized) {
            isInitialized = true;
            bindEvents(elements);
            await loadLanguagesCatalog(preferredId, elements);
            return;
        }
        if (preferredId > 0 && preferredId !== state.languageId) {
            await selectLanguage(preferredId, elements);
        }
    }

    globalThis.AmmonlyLanguagesManager = { init, selectLanguage };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            const c = byId("view-tree-container-system_languages");
            if (c && !c.classList.contains("d-none")) { init(); }
        });
    } else {
        const c = byId("view-tree-container-system_languages");
        if (c && !c.classList.contains("d-none")) { init(); }
    }
})();
