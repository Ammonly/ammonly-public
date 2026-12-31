/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-cards-config-modal.js
 * @description Toolbar icon controller (next to `+`), SortableJS card field customizer modal, and quick card toolbar.
 * @module EngineGrid/CardsConfigModal
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SENTINEL_NONE = "none";

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    const prefixPath = (rawPath) => globalThis.AmmonlyUtils.prefixPath(rawPath);

    const showToast = (type, msg = "", title = "") =>
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast
            || globalThis.showToastNotification)?.(type, msg, title);

    const resolveModalApi = () =>
        globalThis.bootstrap?.Modal || globalThis.tabler?.bootstrap?.Modal || globalThis.tabler?.Modal || null;

    function getActiveFilterId(moduleName) {
        const urlParams = new URLSearchParams(globalThis.location.search);
        const fromUrl = urlParams.get("filter") ?? urlParams.get("filter_id");
        if (fromUrl !== null && fromUrl !== "") {
            return Number.parseInt(fromUrl, 10);
        }
        const activeTab = document.querySelector(
            `#filter-tabs-${moduleName} .engine-filter-tab-link.active, ` +
            `#filter-tabs-${moduleName} .engine-filter-tab-link[data-is-active="1"]`
        );
        if (activeTab?.dataset?.filterId !== undefined && activeTab.dataset.filterId !== "") {
            return Number.parseInt(activeTab.dataset.filterId, 10);
        }
        const scriptEl = document.querySelector(
            `script[src*="/assets/engine/grid.js"][data-module="${moduleName}"]`
        );
        return scriptEl?.dataset?.filterId !== undefined && scriptEl.dataset.filterId !== ""
            ? Number.parseInt(scriptEl.dataset.filterId, 10)
            : null;
    }

    function isCardsViewActive(moduleName) {
        const ws = document.getElementById(`grid-cards-workspace-${moduleName}`);
        return Boolean(ws && !ws.classList.contains("d-none"));
    }

    function syncConfigureButtonTooltip(moduleName, activeView) {
        const btn = document.getElementById(`btn-configure-view-fields-${moduleName}`);
        if (!btn) {
            return;
        }
        const isGrid = activeView === "grid";
        btn.classList.toggle("d-none", isGrid);
        const label = activeView === "cards"
            ? (btn.dataset.labelCards || __t("Configure Business Card"))
            : (btn.dataset.labelColumns || __t("Customize columns"));
        btn.setAttribute("title", label);
        btn.setAttribute("aria-label", label);
        const icon = btn.querySelector("i");
        if (icon) {
            icon.className = activeView === "cards" ? "bi bi-sliders" : "bi bi-layout-three-columns";
        }
    }

    function collectDraftCardConfig(modalEl) {
        const title1 = modalEl.querySelector("#card-cfg-title-1")?.value || "";
        const title2 = modalEl.querySelector("#card-cfg-title-2")?.value || SENTINEL_NONE;
        const titleFields = [title1, title2].filter((k) => k && k !== SENTINEL_NONE);
        const uniqueTitles = Array.from(new Set(titleFields));

        const bodyFields = Array.from(
            modalEl.querySelectorAll("#card-fields-sortable-list .card-field-checkbox:checked")
        ).map((cb) => cb.value).filter(Boolean).slice(0, 12);

        return {
            avatar_field: modalEl.querySelector("#card-cfg-avatar-field")?.value || SENTINEL_NONE,
            title_fields: uniqueTitles,
            subtitle_field: modalEl.querySelector("#card-cfg-subtitle-field")?.value || SENTINEL_NONE,
            badge_field: modalEl.querySelector("#card-cfg-badge-field")?.value || SENTINEL_NONE,
            body_fields: bodyFields,
            density: modalEl.querySelector("#card-cfg-density")?.value || "standard",
            show_labels: Boolean(modalEl.querySelector("#card-cfg-show-labels")?.checked),
            hide_empty: Boolean(modalEl.querySelector("#card-cfg-hide-empty")?.checked),
            show_quick_actions: Boolean(modalEl.querySelector("#card-cfg-quick-actions")?.checked),
            letter_field: modalEl.querySelector("#card-cfg-letter-field")?.value || SENTINEL_NONE,
        };
    }

    function refreshLivePreviewAndCounter(modalEl, moduleName) {
        const draft = collectDraftCardConfig(modalEl);
        const counterEl = modalEl.querySelector("#selected-card-fields-counter");
        if (counterEl) {
            counterEl.textContent = `${draft.body_fields.length} / 12`;
        }
        const badgeEl = modalEl.querySelector("#card-preview-density-badge");
        if (badgeEl) {
            badgeEl.textContent = draft.density;
        }
        const stageEl = modalEl.querySelector("#card-config-live-preview");
        const firstRec = globalThis.AmmonlyGridCore?.getCurrentState?.()?.lastRecords?.[0] || null;
        globalThis.AmmonlyGridCardsRender?.renderPreviewCard?.(stageEl, draft, moduleName, firstRec);
    }

    function moveFieldRow(sortableList, btn, isUp, onChanged) {
        const item = btn.closest(".card-field-item");
        if (!item || !sortableList) {
            return;
        }
        const neighbor = isUp ? item.previousElementSibling : item.nextElementSibling;
        if (!neighbor) {
            return;
        }
        sortableList.insertBefore(isUp ? item : neighbor, isUp ? neighbor : item);
        onChanged();
    }

    async function postCardConfig(url, bodyObj, method = "POST") {
        const res = await globalThis.AmmonlyApiClient.raw(prefixPath(url), {
            method,
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: bodyObj ? JSON.stringify(bodyObj) : "{}",
        });
        const json = await res.json().catch(() => null);
        if (!res.ok || json?.success === false) {
            throw new Error(globalThis.AmmonlyApiClient.extractError(json, `HTTP ${res.status}`));
        }
        return json?.data || json || {};
    }

    function applyUpdatedCardState(moduleName, data, prevLetterField, newLetterField) {
        if (data?.card_config) {
            globalThis.AmmonlyGridCardsRender?.setCardConfig?.(moduleName, data.card_config);
        }
        if (prevLetterField !== newLetterField) {
            globalThis.location.reload();
            return;
        }
        if (globalThis.AmmonlyGridCore?.refreshCurrentGrid) {
            globalThis.AmmonlyGridCore.refreshCurrentGrid();
            return;
        }
        globalThis.location.reload();
    }

    function bindModalSaveAndReset(modalEl, moduleName, filterId, modalInstance, initialLetterField) {
        const isModDef = modalEl.dataset?.configScope === "module_default";
        const modTier = modalEl.dataset?.tier || "panel";
        const modDefUrl = `/api/v1/system/modules/${encodeURIComponent(modTier)}/`
            + `${encodeURIComponent(moduleName)}/view-defaults`;

        modalEl.querySelector(".btn-modal-save-cards")?.addEventListener("click", async () => {
            const draft = collectDraftCardConfig(modalEl);
            if (draft.title_fields.length === 0) {
                showToast("warning", __t("Select at least one title field."));
                return;
            }
            try {
                const data = isModDef
                    ? await postCardConfig(modDefUrl, { scope: "cards", preferences: draft }, "PUT")
                    : await postCardConfig(`/api/v1/engine/${moduleName}/filters/${filterId}/cards`, draft);
                modalInstance.hide();
                showToast("success", __t("Business card layout saved."));
                if (isModDef) globalThis.location.reload();
                else applyUpdatedCardState(moduleName, data, initialLetterField, draft.letter_field);
            } catch (err) {
                showToast("danger", err.message || __t("Failed to save card configuration."));
            }
        });

        modalEl.querySelector(".btn-modal-reset-cards")?.addEventListener("click", async () => {
            try {
                const data = isModDef
                    ? await postCardConfig(modDefUrl, { scope: "cards", reset_scope: true }, "PUT")
                    : await postCardConfig(`/api/v1/engine/${moduleName}/filters/${filterId}/cards/reset`, null);
                modalInstance.hide();
                showToast("info", __t("Default card layout restored."));
                if (isModDef) globalThis.location.reload();
                else applyUpdatedCardState(moduleName, data, initialLetterField, initialLetterField);
            } catch (err) {
                showToast("danger", err.message || __t("Failed to reset card configuration."));
            }
        });
    }

    function initCardModalInteractions(modalEl, moduleName, filterId, modalInstance) {
        const sortableList = modalEl.querySelector("#card-fields-sortable-list");
        const searchInput = modalEl.querySelector("#card-fields-search-input");
        const initialLetter = modalEl.querySelector("#card-cfg-letter-field")?.value || SENTINEL_NONE;
        const onChanged = () => refreshLivePreviewAndCounter(modalEl, moduleName);

        if (sortableList && typeof globalThis.Sortable === "function") {
            sortableList._ammonlySortable = new globalThis.Sortable(sortableList, {
                handle: ".card-field-drag-handle",
                animation: 150,
                onEnd: onChanged,
            });
        }

        modalEl.addEventListener("change", (e) => {
            const target = e.target;
            if (target?.classList?.contains("card-field-checkbox")) {
                const checkedCount = sortableList?.querySelectorAll(".card-field-checkbox:checked").length || 0;
                if (target.checked && checkedCount > 12) {
                    target.checked = false;
                    showToast("warning", __t("Maximum 12 detail fields can be shown on a card."));
                    return;
                }
                const item = target.closest(".card-field-item");
                item?.classList.toggle("bg-body", target.checked);
                item?.classList.toggle("bg-body-tertiary", !target.checked);
                item?.classList.toggle("text-muted", !target.checked);
                item?.setAttribute("aria-selected", target.checked ? "true" : "false");
            }
            onChanged();
        });

        modalEl.addEventListener("click", (e) => {
            const upBtn = e.target.closest(".btn-move-card-field-up");
            if (upBtn) {
                moveFieldRow(sortableList, upBtn, true, onChanged);
                return;
            }
            const downBtn = e.target.closest(".btn-move-card-field-down");
            if (downBtn) {
                moveFieldRow(sortableList, downBtn, false, onChanged);
            }
        });

        searchInput?.addEventListener("input", function () {
            const q = this.value.trim().toLowerCase();
            sortableList?.querySelectorAll(".card-field-item").forEach((li) => {
                const lbl = li.dataset.fieldLabel || "";
                const key = (li.dataset.fieldKey || "").toLowerCase();
                li.classList.toggle("d-none", q !== "" && !lbl.includes(q) && !key.includes(q));
            });
        });

        bindModalSaveAndReset(modalEl, moduleName, filterId, modalInstance, initialLetter);
        onChanged();
    }

    async function openCardsConfigModal(moduleName, filterId, opts = {}) {
        if (filterId === null || filterId === undefined || Number.isNaN(filterId) || filterId < 0) {
            return;
        }
        let container = document.getElementById("modal-filter-cards-container");
        if (!container) {
            container = Object.assign(document.createElement("div"), { id: "modal-filter-cards-container" });
            document.body.appendChild(container);
        }
        try {
            const isModDef = opts?.scope === "module_default";
            const qs = isModDef ? "?scope=module_default" : "";
            const headers = { "Accept": "text/html" };
            if (isModDef && opts.tier) headers["X-Ammonly-Tier"] = String(opts.tier);
            const reqOpt = { credentials: "same-origin", headers };
            const res = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/engine/${moduleName}/filters/${filterId}/cards-modal${qs}`), reqOpt
            );
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}`);
            }
            const html = await res.text();
            const ModalApi = resolveModalApi();
            const prevEl = document.getElementById("modal-customize-cards");
            if (prevEl && ModalApi) {
                ModalApi.getInstance(prevEl)?.dispose();
            }
            globalThis.AmmonlyDom.swapServerFragment(container, html, { dispatchAfterSwap: false });
            const modalEl = document.getElementById("modal-customize-cards");
            if (!modalEl || !ModalApi) {
                return;
            }
            const domFilterId = Number.parseInt(modalEl.dataset?.filterId ?? "", 10);
            const effectiveFilterId = !Number.isNaN(domFilterId) && domFilterId > 0 ? domFilterId : filterId;
            const modalInstance = ModalApi.getOrCreateInstance(modalEl);
            initCardModalInteractions(modalEl, moduleName, effectiveFilterId, modalInstance);
            modalInstance.show();
        } catch (err) {
            console.error("Failed to open customize cards modal:", err);
        }
    }

    function handleConfigureViewFieldsClick(cfgBtn) {
        const mod = cfgBtn.dataset.module;
        const filterId = mod ? getActiveFilterId(mod) : null;
        if (!mod || filterId === null || Number.isNaN(filterId) || filterId < 0) return;
        if (cfgBtn.dataset.hasCards === "1" && isCardsViewActive(mod)) {
            openCardsConfigModal(mod, filterId);
            return;
        }
        globalThis.AmmonlyGridFilterColumns?.openCustomizeModal?.(mod, filterId);
    }

    function bindGlobalToolbarEvents() {
        document.addEventListener("click", (e) => {
            const cfgBtn = e.target.closest(".btn-configure-view-fields");
            if (cfgBtn) {
                e.preventDefault();
                handleConfigureViewFieldsClick(cfgBtn);
                return;
            }
            const sortDirBtn = e.target.closest(".js-cards-sort-dir-btn");
            if (sortDirBtn) {
                const nextDir = sortDirBtn.dataset.order === "ASC" ? "DESC" : "ASC";
                sortDirBtn.dataset.order = nextDir;
                const icon = sortDirBtn.querySelector("i");
                if (icon) {
                    icon.className = `bi ${nextDir === "ASC" ? "bi-sort-alpha-down" : "bi-sort-alpha-up-alt"}`;
                }
                globalThis.AmmonlyGridCore?.applyCardsSort?.(sortDirBtn.dataset.module, null, nextDir);
            }
        });

        document.addEventListener("change", (e) => {
            const sortSel = e.target.closest(".js-cards-sort-select");
            if (sortSel) {
                globalThis.AmmonlyGridCore?.applyCardsSort?.(sortSel.dataset.module, sortSel.value, null);
            }
        });
    }

    bindGlobalToolbarEvents();

    globalThis.AmmonlyGridCardsConfigModal = {
        openCardsConfigModal,
        syncConfigureButtonTooltip,
        collectDraftCardConfig,
    };
})();
