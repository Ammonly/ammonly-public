/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file global-search-topbar.js
 * @description Topbar inline search, dropdown live results, help popover, and keyboard navigation.
 * @module GlobalSearch/Topbar
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const I18n = () => globalThis.AmmonlySearchI18n;

    function showTopbarHelp(ctx) {
        if (ctx.topbarHelpPopover) {
            ctx.topbarHelpPopover.classList.remove("d-none");
            ctx.btnTopbarHelp?.setAttribute("aria-expanded", "true");
        }
    }

    function hideTopbarHelp(ctx) {
        if (ctx.topbarHelpPopover) {
            ctx.topbarHelpPopover.classList.add("d-none");
            ctx.btnTopbarHelp?.setAttribute("aria-expanded", "false");
        }
    }

    function toggleTopbarHelp(ctx) {
        if (ctx.topbarHelpPopover?.classList.contains("d-none")) {
            showTopbarHelp(ctx);
        } else {
            hideTopbarHelp(ctx);
        }
    }

    function hideTopbarDropdown(ctx) {
        if (ctx.topbarDropdown) {
            ctx.topbarDropdown.classList.add("d-none");
            clearDomNode(ctx.topbarDropdown);
        }
        ctx.topbarItemsList = [];
        ctx.topbarActiveIndex = -1;
    }

    function showTopbarLoading(ctx) {
        if (!ctx.topbarDropdown) {
            return;
        }
        const esc = I18n()?.escapeHtml || ((s) => s);
        const t = I18n()?.t || ((k) => k);
        ctx.topbarDropdown.classList.remove("d-none");
        ctx.topbarDropdown.innerHTML = `
            <div class="p-3 text-center text-secondary small">
                <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                <span>${esc(t("searching"))}</span>
            </div>`;
    }

    async function executeTopbarSearch(ctx, term) {
        if (ctx.topbarController) {
            ctx.topbarController.abort();
        }
        ctx.topbarController = new AbortController();

        try {
            const selectedModule = ctx.topbarModuleSelect?.value || "";
            const apiBase = globalThis.AmmonlyUtils?.prefixPath?.("/api/v1/search")
                || `${document.body?.dataset?.basePath || ""}/api/v1/search`;
            let url = `${apiBase}?q=${encodeURIComponent(term)}&mode=${encodeURIComponent(ctx.activeMode)}`;
            if (selectedModule !== "") {
                url += `&modules=${encodeURIComponent(selectedModule)}`;
            }
            const json = await globalThis.AmmonlyApiClient.get(
                url,
                { Accept: "application/json" },
                { signal: ctx.topbarController.signal }
            );
            renderTopbarResults(ctx, json?.data || {}, term);
        } catch (err) {
            if (err.name === "AbortError") {
                return;
            }
            if (ctx.topbarDropdown) {
                const esc = I18n()?.escapeHtml || ((s) => s);
                const t = I18n()?.t || ((k) => k);
                ctx.topbarDropdown.innerHTML = `
                    <div class="p-3 text-center text-danger small">
                        ${esc(t("searchError", { msg: err.message }))}
                    </div>`;
            }
        }
    }

    function renderTopbarResults(ctx, data, term) {
        if (!ctx.topbarDropdown) {
            return;
        }
        const esc = I18n()?.escapeHtml || ((s) => s);
        const t = I18n()?.t || ((k) => k);
        const getLabel = I18n()?.getModuleLabel || ((m, l) => l || m);
        const groups = data.groups || [];
        const total = data.total_results || 0;
        const time = data.execution_time_ms || 0;

        if (groups.length === 0) {
            ctx.topbarDropdown.innerHTML = `
                <div class="p-4 text-center text-secondary">
                    <i class="bi bi-search fs-2 opacity-25 d-block mb-1"></i>
                    <div class="fw-medium text-body small">
                        ${esc(t("noResultsTitle", { term }))}
                    </div>
                    <div class="small text-secondary mt-1">
                        ${esc(t("noResultsHint"))}
                    </div>
                </div>`;
            ctx.topbarItemsList = [];
            ctx.topbarActiveIndex = -1;
            return;
        }

        let html = "";
        for (const group of groups) {
            const label = getLabel(group.module_name, group.module_label);
            const safeGroupIcon = esc(group.icon_class || "bi bi-box");
            const groupItemsHtml = globalThis.AmmonlySearchModal?.renderGroupItems
                ? globalThis.AmmonlySearchModal.renderGroupItems(group.results, term)
                : group.results.map((r) => ctx.renderResultItem(r, term)).join("");
            html += `
                <div class="search-module-group">
                    <div class="search-group-header d-flex align-items-center justify-content-between">
                        <span class="d-flex align-items-center gap-1.5">
                            <i class="${safeGroupIcon}" aria-hidden="true"></i>
                            ${esc(label)}
                        </span>
                        <span class="badge bg-secondary-subtle text-secondary">${group.count}</span>
                    </div>
                    <div class="search-group-items">
                        ${groupItemsHtml}
                    </div>
                </div>`;
        }

        const safeTime = esc(time);
        const foundText = typeof I18n()?.tp === "function"
            ? I18n().tp("foundResults", total)
            : t("foundResults", { count: total });
        html += `
            <div class="p-2 border-top bg-body-tertiary d-flex align-items-center justify-content-between">
                <span class="small text-secondary">
                    ${esc(foundText)} (${safeTime} ms)
                </span>
                <button type="button"
                        class="btn btn-link btn-sm p-0 text-decoration-none"
                        id="btn-topbar-open-modal">
                    ${esc(t("advancedSearch"))}
                </button>
            </div>`;

        ctx.topbarDropdown.innerHTML = html;
        ctx.topbarItemsList = Array.from(
            ctx.topbarDropdown.querySelectorAll(".search-result-item:not(.is-restricted)")
        );
        ctx.topbarActiveIndex = ctx.topbarItemsList.length > 0 ? 0 : -1;
        updateTopbarActiveItem(ctx);

        document.getElementById("btn-topbar-open-modal")?.addEventListener("click", () => {
            hideTopbarDropdown(ctx);
            ctx.open(term);
        });
    }

    function updateTopbarActiveItem(ctx) {
        for (let i = 0; i < ctx.topbarItemsList.length; i++) {
            const item = ctx.topbarItemsList[i];
            const isActive = i === ctx.topbarActiveIndex;
            item.classList.toggle("is-active", isActive);
            if (isActive) {
                item.scrollIntoView({ block: "nearest" });
            }
        }
    }

    function handleTopbarKeyNavigation(ctx, e) {
        if (ctx.topbarDropdown?.classList.contains("d-none") || ctx.topbarItemsList.length === 0) {
            if (e.key === "Escape") {
                hideTopbarDropdown(ctx);
            }
            return;
        }

        if (e.key === "ArrowDown") {
            e.preventDefault();
            ctx.topbarActiveIndex = (ctx.topbarActiveIndex + 1) % ctx.topbarItemsList.length;
            updateTopbarActiveItem(ctx);
        } else if (e.key === "ArrowUp") {
            e.preventDefault();
            ctx.topbarActiveIndex = (ctx.topbarActiveIndex - 1 + ctx.topbarItemsList.length)
                % ctx.topbarItemsList.length;
            updateTopbarActiveItem(ctx);
        } else if (e.key === "Enter") {
            e.preventDefault();
            if (ctx.topbarActiveIndex >= 0 && ctx.topbarActiveIndex < ctx.topbarItemsList.length) {
                const link = ctx.topbarItemsList[ctx.topbarActiveIndex];
                if (link?.href) {
                    globalThis.AmmonlySafeRedirector?.safeRedirect(link.href, "/");
                }
            }
        } else if (e.key === "Escape") {
            e.preventDefault();
            hideTopbarDropdown(ctx);
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function bindTopbarSearch(ctx) {
        if (!ctx.topbarInput) {
            return;
        }

        ctx.topbarInput.addEventListener("input", () => {
            const val = ctx.topbarInput.value.trim();
            clearTimeout(ctx.topbarDebounceTimer);

            if (val === "") {
                hideTopbarDropdown(ctx);
                return;
            }

            if (val.length < 2 && !/^\d+$/.test(val)) {
                hideTopbarDropdown(ctx);
                return;
            }

            hideTopbarHelp(ctx);
            showTopbarLoading(ctx);
            const debounceDelay = val.length >= 4 ? 140 : 200;
            ctx.topbarDebounceTimer = setTimeout(() => executeTopbarSearch(ctx, val), debounceDelay);
        });

        ctx.topbarInput.addEventListener("focus", () => {
            const val = ctx.topbarInput.value.trim();
            if (val !== "" && ctx.topbarItemsList.length > 0) {
                ctx.topbarDropdown?.classList.remove("d-none");
            }
        });

        ctx.topbarInput.addEventListener("keydown", (e) => handleTopbarKeyNavigation(ctx, e));

        const kbdBtn = document.getElementById("btn-topbar-search-modal-kbd");
        kbdBtn?.addEventListener("click", (e) => {
            e.preventDefault();
            e.stopPropagation();
            hideTopbarDropdown(ctx);
            ctx.open(ctx.topbarInput?.value?.trim() || "");
        });
        kbdBtn?.addEventListener("keydown", (e) => {
            if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                e.stopPropagation();
                hideTopbarDropdown(ctx);
                ctx.open(ctx.topbarInput?.value?.trim() || "");
            }
        });

        ctx.btnTopbarSettings?.addEventListener("click", (e) => {
            e.preventDefault();
            e.stopPropagation();
            hideTopbarDropdown(ctx);
            hideTopbarHelp(ctx);
            globalThis.AmmonlySearchSettings?.loadSettings(ctx);
            ctx.bsSettingsModal?.show();
        });

        ctx.btnTopbarHelp?.addEventListener("click", (e) => {
            e.preventDefault();
            e.stopPropagation();
            hideTopbarDropdown(ctx);
            toggleTopbarHelp(ctx);
        });

        ctx.btnTopbarHelpClose?.addEventListener("click", (e) => {
            e.preventDefault();
            e.stopPropagation();
            hideTopbarHelp(ctx);
        });

        document.addEventListener("click", (e) => {
            if (!e.target.closest("#topbar-search-box")) {
                hideTopbarDropdown(ctx);
                hideTopbarHelp(ctx);
            }
        });

        registerScopedKeydown("global_search_topbar", (e) => {
            if (e.key === "Escape" && ctx.topbarHelpPopover
                && !ctx.topbarHelpPopover.classList.contains("d-none")) {
                hideTopbarHelp(ctx);
                ctx.btnTopbarHelp?.focus();
                return true;
            }
            return false;
        });
    }

    globalThis.AmmonlySearchTopbar = {
        bindTopbarSearch,
        showTopbarHelp,
        hideTopbarHelp,
        toggleTopbarHelp,
        hideTopbarDropdown,
        showTopbarLoading,
        executeTopbarSearch,
        renderTopbarResults,
        handleTopbarKeyNavigation,
        updateTopbarActiveItem,
    };
})();
