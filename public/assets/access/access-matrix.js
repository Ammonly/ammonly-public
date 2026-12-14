/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file access-matrix.js
 * @description Interactive client-side controller for Access Management Matrix.
 * @module Access/Matrix
 */

(() => {
    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function resolveInitialTierId() {
        const p = new URLSearchParams(globalThis.location.search);
        const r = (p.get("tier") || p.get("tier_id") || document.body?.dataset?.activeTierId || "").toLowerCase();
        if (globalThis.AmmonlyUtils?.resolveTierId) return globalThis.AmmonlyUtils.resolveTierId(r, "1");
        if (/^\d+$/.test(r) && Number.parseInt(r, 10) >= 1) return r;
        if (r === "shop") return "4";
        if (r === "crm" || r === "user") return "3";
        if (r === "helpdesk" || r === "tenant") return "2";
        return "1";
    }

    let currentTier = resolveInitialTierId();

    /** Initializes the access matrix components when DOM is loaded. */
    function initAccessMatrix() {
        initTierRadioHandlers();
        initColumnBulkSelection();
        initSearchAndFilters();
        initTierTabs();
        initRecompileHandler();
        globalThis.AmmonlyAccessRules?.initDrawerTriggers();
        syncColumnHeaderRadios();
    }

    /** Flashes visual success indicator on a table row. */
    function flashRowSuccess(row) {
        if (!row) {
            return;
        }
        row.classList.add("save-success-flash");
        setTimeout(() => row.classList.remove("save-success-flash"), 1000);
    }

    /** Handles tier radio selection changes. */
    async function handleTierRadioChange(event) {
        const target = event.target;
        const moduleName = target.dataset.module;
        const levelVal = target.value;
        const row = target.closest("tr");
        if (!moduleName || !levelVal) {
            return;
        }
        target.classList.add("saving-pulse");
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/access/module-level", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    module_name: moduleName,
                    access_level: levelVal,
                    scope: getCurrentScope(),
                }),
            });
            const data = await res.json();
            target.classList.remove("saving-pulse");
            if (data.success) {
                flashRowSuccess(row);
                if (row) {
                    updateRulesCell(row, moduleName, levelVal);
                }
                updateKpiCounters();
                syncColumnHeaderRadios();
            } else {
                showToast(data.error || "Error saving access level", "danger");
            }
        } catch (err) {
            console.error("Tier radio save error:", err);
            target.classList.remove("saving-pulse");
            showToast("Server connection error", "danger");
        }
    }

    /** Handles instant auto-save on tier radio selection. */
    function initTierRadioHandlers() {
        document.querySelectorAll(".access-tier-radio").forEach((radio) => {
            radio.addEventListener("change", handleTierRadioChange);
        });
    }

    /** Updates rules column cell when level switches between private and public. */
    function updateRulesCell(row, moduleName, levelVal) {
        const rulesCell = row.querySelector(".rules-cell");
        if (!rulesCell) {
            return;
        }
        rulesCell.replaceChildren();
        if (levelVal === "private") {
            const rulesLabel = document.querySelector(".access-col-rules")?.textContent.trim() || __t("Rules");
            const modLabel = row.querySelector(".fw-semibold")?.textContent.trim() || "";
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn btn-sm btn-outline-primary btn-open-rules";
            btn.dataset.module = moduleName;
            btn.dataset.label = modLabel;
            btn.title = `${rulesLabel} (0)`;
            btn.setAttribute("aria-label", `${rulesLabel} (0)`);
            const icon = document.createElement("i");
            icon.className = "bi bi-sliders me-1";
            icon.setAttribute("aria-hidden", "true");
            const labelSpan = document.createElement("span");
            labelSpan.textContent = rulesLabel;
            const badge = document.createElement("span");
            badge.className = "badge bg-primary text-white ms-1 rounded-pill rules-badge";
            badge.textContent = "0";
            btn.append(icon, labelSpan, badge);
            btn.addEventListener("click", () => {
                globalThis.AmmonlyAccessRules?.openRulesModal(moduleName, modLabel);
            });
            rulesCell.appendChild(btn);
        } else {
            const pubText = document.querySelector(".rules-placeholder")?.textContent.trim() || __t("Public");
            const span = document.createElement("span");
            span.className = "badge bg-secondary-subtle text-secondary rules-placeholder";
            span.textContent = pubText;
            rulesCell.appendChild(span);
        }
    }

    /** Refreshes dashboard KPI indicators. */
    function updateKpiCounters() {
        const elPub = document.getElementById("kpiPublicModules");
        const elPriv = document.getElementById("kpiPrivateModules");
        if (!elPub && !elPriv) {
            return;
        }
        let publicCount = 0;
        let privateCount = 0;
        document.querySelectorAll(".module-row").forEach((row) => {
            const privateRadio = row.querySelector('input[value="private"]');
            if (privateRadio instanceof HTMLInputElement && privateRadio.checked) {
                privateCount++;
            } else {
                publicCount++;
            }
        });
        if (elPub) {
            elPub.textContent = publicCount.toString();
        }
        if (elPriv) {
            elPriv.textContent = privateCount.toString();
        }
    }

    /** Updates tier badge pill counts based on rendered rows. */
    function updateTierCounts() {
        const counts = new Map([["1", 0], ["2", 0], ["3", 0], ["4", 0]]);
        let total = 0;
        document.querySelectorAll(".module-row").forEach((row) => {
            const tid = row instanceof HTMLElement ? String(row.dataset.tierId || "1") : "1";
            counts.set(tid, (counts.get(tid) || 0) + 1);
            total++;
        });
        counts.forEach((val, tid) => {
            const pill = document.getElementById(`access-tier-pill-${tid}`);
            if (pill) { pill.textContent = String(val); }
        });
        const pAll = document.getElementById("access-tier-pill-all");
        if (pAll) { pAll.textContent = String(total); }
    }

    /** Filters module table rows based on tier tab, text search, and module type. */
    function filterRows() {
        const searchInput = document.getElementById("moduleSearchInput");
        const typeFilter = document.getElementById("moduleTypeFilter");
        const query = (searchInput instanceof HTMLInputElement ? searchInput.value : "").toLowerCase().trim();
        const selectedType = typeFilter instanceof HTMLSelectElement ? typeFilter.value : "all";

        document.querySelectorAll(".module-row").forEach((row) => {
            if (!(row instanceof HTMLElement)) {
                return;
            }
            const name = (row.dataset.name || "").toLowerCase();
            const label = (row.dataset.label || "").toLowerCase();
            const type = row.dataset.type || "";
            const rowTier = String(row.dataset.tierId || "1");
            const matchesTier = rowTier === String(currentTier);
            const matchesSearch = query === "" || name.includes(query) || label.includes(query);
            const matchesType = selectedType === "all" || type === selectedType;
            const isVisible = matchesTier && matchesSearch && matchesType;

            row.classList.toggle("d-none", !isVisible);
            row.style.display = isVisible ? "" : "none";
        });
        updateKpiCounters();
    }

    /** Initializes tier tab navigation switcher. */
    function initTierTabs() {
        updateTierCounts();
        const nav = document.querySelector(".access-tier-nav");
        if (nav) {
            nav.addEventListener("click", (e) => {
                const target = e.target instanceof Element ? e.target : null;
                const btn = target?.closest(".access-tier-btn");
                if (!(btn instanceof HTMLElement)) {
                    return;
                }
                e.preventDefault();
                nav.querySelectorAll(".access-tier-btn").forEach((b) => {
                    b.classList.remove("active");
                    b.setAttribute("aria-selected", "false");
                });
                btn.classList.add("active");
                btn.setAttribute("aria-selected", "true");
                currentTier = String(btn.dataset.tierId || "1");
                filterRows();
            });
        }
        filterRows();
    }

    /** Wires live search filter and type dropdown filter. */
    function initSearchAndFilters() {
        const searchInput = document.getElementById("moduleSearchInput");
        const typeFilter = document.getElementById("moduleTypeFilter");
        searchInput?.addEventListener("input", filterRows);
        typeFilter?.addEventListener("change", filterRows);
    }

    /** Synchronizes the column header radio buttons with row radio states. */
    function syncColumnHeaderRadios() {
        const levels = ["public_read", "public_edit", "public_delete", "private"];
        for (const lvl of levels) {
            const headerRadio = document.querySelector(`.column-bulk-select[value="${lvl}"]`);
            if (!(headerRadio instanceof HTMLInputElement)) {
                continue;
            }
            const rowRadios = document.querySelectorAll(`.access-tier-radio[value="${lvl}"]`);
            if (rowRadios.length === 0) {
                headerRadio.checked = false;
                continue;
            }
            let allChecked = true;
            for (const r of rowRadios) {
                if (r instanceof HTMLInputElement && !r.checked) {
                    allChecked = false;
                    break;
                }
            }
            headerRadio.checked = allChecked;
        }
    }

    /** Applies bulk column level selection across all eligible modules and posts to API. */
    async function applyBulkColumnSelection(levelVal) {
        const targetRadios = Array.from(document.querySelectorAll(`.access-tier-radio[value="${levelVal}"]`));
        if (targetRadios.length === 0) {
            return;
        }
        const moduleNames = [];
        for (const radio of targetRadios) {
            if (!(radio instanceof HTMLInputElement)) {
                continue;
            }
            radio.checked = true;
            const row = radio.closest("tr");
            const mod = radio.dataset.module;
            if (mod) {
                moduleNames.push(mod);
                if (row) {
                    flashRowSuccess(row);
                    updateRulesCell(row, mod, levelVal);
                }
            }
        }
        updateKpiCounters();
        syncColumnHeaderRadios();
        try {
            const res = await globalThis.AmmonlyApiClient.raw("/api/v1/access/bulk-module-level", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(),
                },
                body: JSON.stringify({
                    access_level: levelVal,
                    modules: moduleNames,
                    scope: getCurrentScope(),
                }),
            });
            const data = await res.json();
            if (!data.success) {
                showToast(data.error || "Error during bulk save", "danger");
            }
        } catch (err) {
            console.error("Bulk level save error:", err);
            showToast("Server connection error during bulk save", "danger");
        }
    }

    /** Initializes bulk column selection for setting an access tier across all modules vertically. */
    function initColumnBulkSelection() {
        document.querySelectorAll(".column-bulk-select").forEach((radio) => {
            radio.addEventListener("change", async (e) => {
                const target = e.target instanceof HTMLInputElement ? e.target : null;
                if (target) {
                    await applyBulkColumnSelection(target.value);
                }
            });
        });
    }

    /** Wires the full recompile button. */
    function initRecompileHandler() {
        const btn = document.getElementById("btnRecompileAll");
        if (!(btn instanceof HTMLButtonElement)) {
            return;
        }
        btn.addEventListener("click", async () => {
            btn.disabled = true;
            const icon = btn.querySelector("i");
            icon?.classList.add("saving-pulse");
            try {
                const currentScope = getCurrentScope();
                const recompileUrl = `/api/v1/access/recompile?scope=${encodeURIComponent(currentScope)}`;
                const res = await globalThis.AmmonlyApiClient.raw(recompileUrl, {
                    method: "POST",
                    headers: { "Accept": "application/json", "X-CSRF-Token": getCsrfToken() },
                });
                const data = await res.json();
                icon?.classList.remove("saving-pulse");
                btn.disabled = false;
                if (data.success) {
                    showToast(data.message || "Permissions recalculated successfully!", "success");
                } else {
                    showToast(data.error || "Error recalculating permissions.", "danger");
                }
            } catch (err) {
                console.error("Recompile permissions error:", err);
                icon?.classList.remove("saving-pulse");
                btn.disabled = false;
                showToast("Server connection error.", "danger");
            }
        });
    }

    /** Resolves the current access matrix scope (admin or client). */
    function getCurrentScope() {
        const table = document.getElementById("accessMatrixTable");
        return table?.dataset.scope || "admin";
    }

    /** Retrieves CSRF token from DOM meta. */

    /** Toast notification helper. */

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAccessMatrix);
    } else {
        initAccessMatrix();
    }

    globalThis.AmmonlyAccessMatrix = { init: initAccessMatrix, filterRows };
})();
