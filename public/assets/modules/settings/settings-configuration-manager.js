/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file settings-configuration-manager.js
 * @description Controller for the Settings Configuration board (live search, category filtering,
 *              AJAX PUT persistence, strict client+server validation, and bottom-right toast alerts).
 * @module Modules/Settings/Manager
 */

(() => {
    const SECRET_KEY_RE = /(?:secret|password|passwd|token|api_key|private_key|webhook_key|client_secret|smtp_pass)/i;
    const state = {
        initialized: false,
        isLoading: false,
        apiBase: "/api/v1/settings",
        activeTier: "panel",
        activeCategory: "all",
        quickFilter: "all",
        searchQuery: "",
        categories: [],
        items: [],
    };

    function tr(key) {
        const fn = globalThis.AmmonlyUtils?.t || globalThis.t;
        return typeof fn === "function" ? fn(key) : key;
    }

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Emits a bottom-right toast notification inside #global-toast-container.
     */
    function emitBottomRightToast(type, message, title = "") {
        if (globalThis.AmmToast && typeof globalThis.AmmToast.show === "function") {
            globalThis.AmmToast.show(type, message, title);
            return;
        }
        if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification(type, message, title);
            return;
        }
        document.dispatchEvent(new CustomEvent("showToast", { detail: { type, message, title } }));
    }

    function getBoardElement() {
        return document.getElementById("view-tree-container-settings_parameters");
    }

    function triggerCatalogLoad() {
        loadCatalog()?.catch?.((err) => globalThis.AmmonlyDebug?.(err));
    }

    function init() {
        const board = getBoardElement();
        if (!board) { return; }

        state.apiBase = board.dataset.apiBase || "/api/v1/settings";
        if (!state.initialized) {
            state.activeTier = resolveInitialTier(board);
            bindToolbarEvents(board);
            bindKeyboardShortcut();
            state.initialized = true;
        }

        if (state.items.length === 0 && !state.isLoading) {
            triggerCatalogLoad();
        }
    }

    function resolveInitialTier(board) {
        const params = new URLSearchParams(globalThis.location?.search || "");
        const raw = (
            params.get("tier")
            || params.get("level")
            || board.dataset.initialTier
            || document.body?.dataset?.appTier
            || "panel"
        ).trim().toLowerCase();
        if (
            ["panel", "helpdesk", "crm", "shop"].includes(raw)
            || globalThis.AmmonlyUtils?.isValidTierSlug?.(raw)
            || (/^[a-z][a-z0-9_-]{1,31}$/.test(raw) && board.dataset.initialTier?.toLowerCase() === raw)
        ) {
            return raw;
        }
        return "panel";
    }

    function bindToolbarEvents(board) {
        const searchInput = document.getElementById("settings-config-search");
        const clearBtn = document.getElementById("settings-config-search-clear");
        const kbdHint = document.getElementById("settings-config-search-kbd");

        searchInput?.addEventListener("input", () => {
            state.searchQuery = searchInput.value.trim().toLowerCase();
            clearBtn?.classList.toggle("d-none", state.searchQuery === "");
            kbdHint?.classList.toggle("d-none", state.searchQuery !== "");
            renderWorkspace();
        });

        clearBtn?.addEventListener("click", () => {
            if (searchInput) {
                searchInput.value = "";
                searchInput.focus();
            }
            state.searchQuery = "";
            clearBtn.classList.add("d-none");
            kbdHint?.classList.remove("d-none");
            renderWorkspace();
        });

        board.querySelectorAll("[data-quick-filter]").forEach((btn) => {
            btn.addEventListener("click", () => {
                state.quickFilter = btn.dataset.quickFilter || "all";
                board.querySelectorAll("[data-quick-filter]").forEach((b) => {
                    b.classList.toggle("active", b === btn);
                });
                renderWorkspace();
            });
        });

        document.getElementById("settings-config-refresh")?.addEventListener("click", triggerCatalogLoad);
        document.getElementById("settings-config-reset-btn")?.addEventListener("click", resetAllFilters);
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function bindKeyboardShortcut() {
        registerScopedKeydown("settings_configuration_search", (ev) => {
            if (ev.key !== "/" || ev.ctrlKey || ev.metaKey || ev.altKey) { return; }
            const board = getBoardElement();
            if (!board || board.classList.contains("d-none")) { return; }
            const activeTag = document.activeElement?.tagName || "";
            if (["INPUT", "TEXTAREA", "SELECT"].includes(activeTag) || document.activeElement?.isContentEditable) {
                return;
            }
            const searchInput = document.getElementById("settings-config-search");
            if (searchInput) {
                ev.preventDefault();
                searchInput.focus();
            }
        });
    }

    function resetAllFilters() {
        state.searchQuery = "";
        state.activeCategory = "all";
        state.quickFilter = "all";
        const searchInput = document.getElementById("settings-config-search");
        if (searchInput) { searchInput.value = ""; }
        document.getElementById("settings-config-search-clear")?.classList.add("d-none");
        document.getElementById("settings-config-search-kbd")?.classList.remove("d-none");
        document.querySelectorAll("[data-quick-filter]").forEach((b) => {
            b.classList.toggle("active", b.dataset.quickFilter === "all");
        });
        renderWorkspace();
    }

    async function loadCatalog() {
        state.isLoading = true;
        toggleLoadingState(true);
        try {
            const url = `${state.apiBase}/catalog`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: {
                    Accept: "application/json",
                    ...(state.activeTier ? { "X-Admin-Tier": state.activeTier } : {}),
                },
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok || (!json.status && !json.success)) {
                throw new Error(json.message || tr("toast_load_error"));
            }
            state.categories = Array.isArray(json.categories) ? json.categories : [];
            state.items = Array.isArray(json.items) ? json.items : [];
            renderWorkspace();
        } catch (err) {
            emitBottomRightToast("danger", err.message || tr("toast_load_error"), tr("toast_title_error"));
        } finally {
            state.isLoading = false;
            toggleLoadingState(false);
        }
    }

    function toggleLoadingState(loading) {
        document.getElementById("settings-config-loading")?.classList.toggle("d-none", !loading);
        if (loading) {
            document.getElementById("settings-config-sections")?.classList.add("d-none");
            document.getElementById("settings-config-empty")?.classList.add("d-none");
        }
    }

    function matchesSearchAndQuickFilter(item) {
        const ruleType = item.validation?.input_type || item.value_type;
        if (state.quickFilter === "toggles" && ruleType !== "boolean") { return false; }
        if (state.quickFilter === "editable" && (item.is_readonly || !item.can_edit)) { return false; }
        if (state.quickFilter === "readonly" && !item.is_readonly) { return false; }

        if (state.searchQuery === "") { return true; }
        const renderers = globalThis.AmmonlySettingsRenderers;
        const haystack = [
            item.key,
            item.label,
            renderers?.resolveItemLabel(item, tr) || "",
            item.description,
            renderers?.resolveItemDescription(item, tr) || "",
            item.category,
            tr(`cat_${item.category}`),
            item.used_by,
        ].join(" ").toLowerCase();

        return haystack.includes(state.searchQuery);
    }

    function renderWorkspace() {
        const renderers = globalThis.AmmonlySettingsRenderers;
        if (!renderers) { return; }

        const matchedAllCats = state.items.filter(matchesSearchAndQuickFilter);
        const countsByCat = new Map();
        matchedAllCats.forEach((it) => {
            countsByCat.set(it.category, (countsByCat.get(it.category) || 0) + 1);
        });

        if (state.activeCategory !== "all" && !countsByCat.has(state.activeCategory)) {
            state.activeCategory = "all";
        }

        renderers.renderCategoryNav(
            document.getElementById("settings-config-category-nav"),
            state.categories,
            countsByCat,
            state.activeCategory,
            matchedAllCats.length,
            tr,
            (selectedCode) => {
                state.activeCategory = selectedCode;
                renderWorkspace();
            }
        );

        const visibleItems = state.activeCategory === "all"
            ? matchedAllCats
            : matchedAllCats.filter((it) => it.category === state.activeCategory);

        updateCounterBadge(visibleItems.length);
        renderCategorySections(visibleItems, renderers);
    }

    function updateCounterBadge(count) {
        const counter = document.getElementById("settings-config-counter");
        if (counter) {
            counter.textContent = `${count} ${tr("matching_count_label")}`;
        }
    }

    function renderCategorySections(visibleItems, renderers) {
        const sectionsEl = document.getElementById("settings-config-sections");
        const emptyEl = document.getElementById("settings-config-empty");
        if (!sectionsEl || !emptyEl) { return; }

        sectionsEl.replaceChildren();
        if (visibleItems.length === 0) {
            sectionsEl.classList.add("d-none");
            emptyEl.classList.remove("d-none");
            return;
        }

        emptyEl.classList.add("d-none");
        sectionsEl.classList.remove("d-none");

        const grouped = new Map();
        visibleItems.forEach((it) => {
            if (!grouped.has(it.category)) { grouped.set(it.category, []); }
            grouped.get(it.category).push(it);
        });

        const handlers = { onCommitValue: commitParameterUpdate, onCopyKey: copyKeyToClipboard };
        state.categories.forEach((cat) => {
            const catItems = grouped.get(cat.code);
            if (!catItems || catItems.length === 0) { return; }
            sectionsEl.appendChild(renderers.createCategoryCard(cat, catItems, handlers, tr));
        });
    }

    async function commitParameterUpdate(item, candidateRaw, ui) {
        const validator = globalThis.AmmonlySettingsValidator;
        const renderers = globalThis.AmmonlySettingsRenderers;
        const label = renderers?.resolveItemLabel(item, tr) || item.key;

        if (validator) {
            const check = validator.validateSettingValue(item, candidateRaw, tr);
            if (!check.valid) {
                renderers?.setRowState(ui, "error", check.message);
                emitBottomRightToast("danger", `${label}: ${check.message}`, tr("toast_title_error"));
                return false;
            }
            candidateRaw = check.normalized;
        }

        renderers?.setRowState(ui, "saving");
        try {
            const url = `${state.apiBase}/${encodeURIComponent(item.key)}`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({ value: candidateRaw, tier: state.activeTier }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok || (!json.status && !json.success)) {
                const errMsg = json.message || tr("toast_save_error");
                renderers?.setRowState(ui, "error", errMsg);
                emitBottomRightToast("danger", `${label}: ${errMsg}`, tr("toast_title_error"));
                return false;
            }

            item.value = String(json.value ?? (isSecretItem(item) ? "••••••••" : candidateRaw));
            if (typeof json.has_value === "boolean") {
                item.has_value = json.has_value;
            }
            renderers?.setRowState(ui, "saved");
            emitBottomRightToast("success", buildSuccessToastMessage(item, label), tr("toast_title_saved"));
            return true;
        } catch (err) {
            const msg = err.message || tr("toast_save_error");
            renderers?.setRowState(ui, "error", msg);
            emitBottomRightToast("danger", `${label}: ${msg}`, tr("toast_title_error"));
            return false;
        }
    }

    function isSecretItem(item) {
        return Boolean(item?.is_secret) || SECRET_KEY_RE.test(String(item?.key || ""));
    }

    function buildSuccessToastMessage(item, label) {
        if (isSecretItem(item)) {
            return `${tr("toast_updated_msg")} "${label}"`;
        }
        const ruleType = item.validation?.input_type || item.value_type;
        if (ruleType === "boolean") {
            const prefix = item.value === "1" ? tr("toast_enabled_msg") : tr("toast_disabled_msg");
            return `${prefix} ${label}`;
        }
        const shownVal = item.value === "" ? "—" : item.value;
        return `${tr("toast_updated_msg")} "${label}" → ${shownVal}`;
    }

    function copyKeyToClipboard(key) {
        if (globalThis.navigator?.clipboard?.writeText) {
            globalThis.navigator.clipboard.writeText(key).then(() => {
                emitBottomRightToast("info", `${tr("key_copied_toast")}: ${key}`);
            }).catch((err) => globalThis.AmmonlyDebug?.(err));
        }
    }

    document.addEventListener("DOMContentLoaded", () => {
        const board = getBoardElement();
        if (board && !board.classList.contains("d-none")) {
            init();
        }
    });

    globalThis.AmmonlySettingsConfigurationManager = {
        init, reload: loadCatalog, getState: () => ({ ...state }),
    };
})();
