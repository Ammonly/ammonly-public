/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file global-search-modal.js
 * @description Advanced search modal dialog controller, execution, rendering, and navigation.
 * @module GlobalSearch/Modal
 */

(function () {
    const I18n = () => globalThis.AmmonlySearchI18n;

    function localEscapeHtml(val) {
        if (val === null || val === undefined) {
            return "";
        }
        return String(val)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function escapeHtmlSafe(val) {
        return (globalThis.AmmonlyUtils?.escapeHtml || I18n()?.escapeHtml || localEscapeHtml)(val);
    }

    function sanitizeSearchHref(rawHref) {
        if (typeof globalThis.AmmonlySafeRedirector?.sanitizeUrl === "function") {
            return globalThis.AmmonlySafeRedirector.sanitizeUrl(rawHref, "#");
        }
        return /^\/(?![/\\])[^\u0000-\u001F\u007F\\]*$/.test(rawHref) ? rawHref : "#";
    }

    function open(ctx, initialQuery = "") {
        if (!ctx.bsModal) {
            return;
        }
        ctx.bsModal.show();
        setTimeout(() => {
            if (ctx.input) {
                if (initialQuery !== "") {
                    ctx.input.value = initialQuery;
                    executeSearch(ctx, initialQuery);
                }
                ctx.input.focus();
                ctx.input.select();
            }
        }, 150);
    }

    function bindInputEvents(ctx) {
        if (!ctx.input) {
            return;
        }

        ctx.input.addEventListener("input", () => {
            const val = ctx.input.value.trim();
            ctx.btnClear?.classList.toggle("d-none", val === "");

            clearTimeout(ctx.debounceTimer);
            if (val.length < 2 && !/^\d+$/.test(val)) {
                resetToInitialState(ctx);
                return;
            }
            const debounceDelay = val.length >= 4 ? 150 : 220;
            ctx.debounceTimer = setTimeout(() => executeSearch(ctx, val), debounceDelay);
        });

        ctx.btnClear?.addEventListener("click", () => {
            ctx.input.value = "";
            ctx.btnClear.classList.add("d-none");
            resetToInitialState(ctx);
            ctx.input.focus();
        });

        ctx.input.addEventListener("keydown", (e) => handleKeyNavigation(ctx, e));
    }

    function bindModeButtons(ctx) {
        for (const btn of ctx.modeButtons) {
            btn.addEventListener("click", () => {
                for (const b of ctx.modeButtons) {
                    b.classList.remove("active");
                    b.setAttribute("aria-checked", "false");
                }
                btn.classList.add("active");
                btn.setAttribute("aria-checked", "true");
                ctx.activeMode = btn.dataset.mode || "smart";

                if (globalThis.AmmonlyPreferenceManager) {
                    globalThis.AmmonlyPreferenceManager.set("search_mode", ctx.activeMode);
                } else {
                    globalThis.localStorage?.setItem("ammonly_search_mode", ctx.activeMode);
                }

                const val = ctx.input?.value.trim() || ctx.topbarInput?.value.trim() || "";
                if (val !== "") {
                    executeSearch(ctx, val);
                }
            });
        }
    }

    function handleKeyNavigation(ctx, e) {
        if (ctx.itemsList.length === 0) {
            return;
        }

        if (e.key === "ArrowDown") {
            e.preventDefault();
            ctx.activeIndex = (ctx.activeIndex + 1) % ctx.itemsList.length;
            updateActiveItem(ctx);
        } else if (e.key === "ArrowUp") {
            e.preventDefault();
            ctx.activeIndex = (ctx.activeIndex - 1 + ctx.itemsList.length) % ctx.itemsList.length;
            updateActiveItem(ctx);
        } else if (e.key === "Enter") {
            e.preventDefault();
            if (ctx.activeIndex >= 0 && ctx.activeIndex < ctx.itemsList.length) {
                const link = ctx.itemsList[ctx.activeIndex];
                if (link?.href) {
                    globalThis.AmmonlySafeRedirector?.safeRedirect(link.href, "/");
                }
            }
        }
    }

    function updateActiveItem(ctx) {
        for (let i = 0; i < ctx.itemsList.length; i++) {
            const item = ctx.itemsList[i];
            const isActive = i === ctx.activeIndex;
            item.classList.toggle("is-active", isActive);
            if (isActive) {
                item.scrollIntoView({ block: "nearest" });
            }
        }
    }

    async function executeSearch(ctx, term) {
        if (term === "") {
            resetToInitialState(ctx);
            return;
        }

        if (ctx.currentController) {
            ctx.currentController.abort();
        }
        ctx.currentController = new AbortController();

        ctx.spinner?.classList.remove("d-none");
        if (ctx.metricsBadge) {
            ctx.metricsBadge.textContent = I18n()?.t?.("searching") || "Searching...";
        }

        try {
            const selectedModule = ctx.topbarModuleSelect?.value || "";
            const apiBase = globalThis.AmmonlyUtils?.prefixPath?.("/api/v1/search")
                || `${document.body?.dataset?.basePath || ""}/api/v1/search`;
            let url = `${apiBase}?q=${encodeURIComponent(term)}&mode=${encodeURIComponent(ctx.activeMode)}`;
            if (selectedModule !== "") {
                url += `&modules=${encodeURIComponent(selectedModule)}`;
            }
            const response = await fetch(url, {
                signal: ctx.currentController.signal,
                headers: { Accept: "application/json" }
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const json = await response.json();
            renderResults(ctx, json.data || {}, term);
        } catch (err) {
            if (err.name === "AbortError") {
                return;
            }
            renderError(ctx, err.message);
        } finally {
            ctx.spinner?.classList.add("d-none");
        }
    }

    function renderSecondaryFields(item, term, esc, highlight) {
        const fields = Array.isArray(item.fields) ? item.fields : [];
        const titleNorm = String(item.title || "").trim().toLowerCase();
        const secondary = fields.filter((f) => {
            const valNorm = String(f.value || "").trim().toLowerCase();
            return valNorm !== "" && valNorm !== titleNorm;
        });

        if (secondary.length > 0) {
            const itemsHtml = secondary.map((f) => {
                if (f.uitype === "tags") {
                    const tags = String(f.value || "").split(",").map((s) => s.trim()).filter(Boolean);
                    return tags.map((tag) => (
                        `<span class="badge bg-blue-lt text-blue fw-normal">`
                        + `<i class="bi bi-tag-fill me-1" aria-hidden="true"></i>${highlight(tag, term)}</span>`
                    )).join(" ");
                }
                return `<span class="search-field-meta small text-secondary">`
                    + `<span class="fw-medium text-body-secondary">${esc(f.label)}:</span> `
                    + `${highlight(f.value, term)}</span>`;
            }).join('<span class="text-secondary opacity-50 mx-1">•</span>');

            return `<div class="search-result-fields d-flex flex-wrap align-items-center gap-1 mt-1">`
                + `${itemsHtml}</div>`;
        }

        const snippetNorm = String(item.snippet || "").trim().toLowerCase();
        if (snippetNorm.length > 0 && snippetNorm !== titleNorm) {
            return `<div class="search-result-snippet text-truncate">${highlight(item.snippet, term)}</div>`;
        }
        return "";
    }

    function renderResultItem(item, term) {
        const esc = escapeHtmlSafe;
        const t = I18n()?.t || ((k) => k);
        const highlight = I18n()?.highlightMatch || ((txt) => esc(txt));
        const highlightedTitle = highlight(item.title, term);
        const detailsMarkup = renderSecondaryFields(item, term, esc, highlight);
        const isAccessible = item.is_accessible !== false && Boolean(item.url);

        if (!isAccessible) {
            return `
            <div class="search-result-item is-restricted opacity-75" role="option" aria-disabled="true">
                <div class="overflow-hidden me-2">
                    <div class="search-result-title text-truncate text-secondary">
                        <i class="bi bi-lock-fill me-1 small" aria-hidden="true"></i>${highlightedTitle}
                    </div>
                    ${detailsMarkup}
                </div>
                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                    <span class="badge bg-secondary-subtle text-secondary border small">
                        <i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${esc(t("noAccess"))}
                    </span>
                </div>
            </div>`;
        }

        const base = document.body?.dataset?.basePath || "";
        const rawHref = globalThis.AmmonlyUtils?.prefixPath?.(item.url)
            || (base && String(item.url).startsWith("/") && !String(item.url).startsWith(`${base}/`)
                ? `${base}${item.url}` : String(item.url || ""));
        const itemHref = sanitizeSearchHref(rawHref);

        return `
            <a href="${esc(itemHref)}" class="search-result-item" role="option">
                <div class="overflow-hidden me-2">
                    <div class="search-result-title text-truncate">${highlightedTitle}</div>
                    ${detailsMarkup}
                </div>
                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                    <span class="badge bg-body-tertiary text-secondary border font-monospace small">
                        ${esc(item.matched_field_label || item.matched_field)}
                    </span>
                    <i class="bi bi-chevron-right text-secondary small" aria-hidden="true"></i>
                </div>
            </a>`;
    }

    function renderGroupItems(results, term) {
        if (!Array.isArray(results) || results.length === 0) return "";
        const esc = escapeHtmlSafe;
        const t = I18n()?.t || ((k) => k);
        const assigned = results.filter((r) => Boolean(r.is_assigned));
        const others = results.filter((r) => !r.is_assigned);
        if (assigned.length === 0) {
            return results.map((r) => renderResultItem(r, term)).join("");
        }
        const assignedCls = "search-subgroup-header px-3 py-1 small fw-semibold "
            + "text-primary bg-primary-subtle d-flex align-items-center gap-1";
        let html = `<div class="${assignedCls}"><i class="bi bi-person-check-fill" aria-hidden="true"></i>`
            + `<span>${esc(t("assignedToMe"))}</span>`
            + `<span class="badge bg-primary text-white ms-auto">${assigned.length}</span></div>`
            + assigned.map((r) => renderResultItem(r, term)).join("");
        if (others.length > 0) {
            const otherCls = "search-subgroup-header px-3 py-1 small fw-semibold "
                + "text-secondary bg-body-tertiary d-flex align-items-center gap-1 border-top";
            html += `<div class="${otherCls}"><i class="bi bi-collection" aria-hidden="true"></i>`
                + `<span>${esc(t("otherRecords"))}</span>`
                + `<span class="badge bg-secondary-subtle text-secondary ms-auto">${others.length}</span></div>`
                + others.map((r) => renderResultItem(r, term)).join("");
        }
        return html;
    }

    function renderResults(ctx, data, term) {
        const esc = escapeHtmlSafe;
        const t = I18n()?.t || ((k) => k);
        const getLabel = I18n()?.getModuleLabel || ((m, l) => l || m);
        const groups = data.groups || [];
        const total = data.total_results || 0;
        const time = data.execution_time_ms || 0;
        if (ctx.metricsBadge) ctx.metricsBadge.textContent = t("foundResults", { count: total });
        if (ctx.execTime) ctx.execTime.textContent = `${time} ms`;

        if (groups.length === 0) {
            ctx.results.innerHTML = `<div class="text-center py-5 text-secondary">`
                + `<i class="bi bi-search-heart fs-1 opacity-25 d-block mb-2"></i>`
                + `<div class="fw-medium text-body">${esc(t("noResultsTitle", { term }))}</div>`
                + `<div class="small text-secondary mt-1">${esc(t("noResultsHint"))}</div></div>`;
            ctx.itemsList = [];
            ctx.activeIndex = -1;
            return;
        }

        let html = "";
        for (const group of groups) {
            const label = getLabel(group.module_name, group.module_label);
            const safeGroupIcon = esc(group.icon_class || "bi bi-box");
            html += `<div class="search-module-group">`
                + `<div class="search-group-header d-flex align-items-center justify-content-between">`
                + `<span class="d-flex align-items-center gap-1.5">`
                + `<i class="${safeGroupIcon}" aria-hidden="true"></i>${esc(label)}</span>`
                + `<span class="badge bg-secondary-subtle text-secondary">${Number(group.count || 0)}</span></div>`
                + `<div class="search-group-items">${renderGroupItems(group.results, term)}</div></div>`;
        }
        ctx.results.innerHTML = html;
        ctx.itemsList = Array.from(ctx.results.querySelectorAll(".search-result-item:not(.is-restricted)"));
        ctx.activeIndex = ctx.itemsList.length > 0 ? 0 : -1;
        updateActiveItem(ctx);
    }

    function resetToInitialState(ctx) {
        if (ctx.results) {
            const t = I18n()?.t || ((k) => k);
            ctx.results.innerHTML = `<div class="text-center py-5 text-secondary global-search-empty-state"`
                + ` id="search-initial-state"><i class="bi bi-search fs-1 opacity-25 d-block mb-2"`
                + ` aria-hidden="true"></i><div class="fw-semibold text-body mb-1">`
                + `${escapeHtmlSafe(t("ready"))}</div></div>`;
        }
        ctx.itemsList = [];
        ctx.activeIndex = -1;
        if (ctx.metricsBadge) ctx.metricsBadge.textContent = I18n()?.t?.("ready") || "Ready to search";
    }

    function renderError(ctx, msg) {
        if (ctx.results) {
            const t = I18n()?.t || ((k) => k);
            ctx.results.innerHTML = `<div class="text-center py-5 text-danger">`
                + `<i class="bi bi-exclamation-triangle fs-1 d-block mb-2"></i>`
                + `<div class="fw-medium">${escapeHtmlSafe(t("searchError", { msg }))}</div></div>`;
        }
    }

    globalThis.AmmonlySearchModal = {
        open,
        bindInputEvents,
        bindModeButtons,
        handleKeyNavigation,
        updateActiveItem,
        executeSearch,
        renderResults,
        renderResultItem,
        renderGroupItems,
        resetToInitialState,
        renderError,
    };
})();
