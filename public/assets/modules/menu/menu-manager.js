/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file menu-manager.js
 * @description Interactive visual tree manager for navigation menu items and sections.
 * @module Modules/Menu/Manager
 */

(() => {
    function resolveInitialTierId() {
        const p = new URLSearchParams(globalThis.location.search);
        const r = (
            p.get("tier") || p.get("tier_id") || p.get("level") || document.body?.dataset?.activeTierId || ""
        ).toLowerCase();
        if (globalThis.AmmonlyUtils?.resolveTierId) {
            return Number.parseInt(globalThis.AmmonlyUtils.resolveTierId(r, "1"), 10) || 1;
        }
        if (/^\d+$/.test(r)) return Number.parseInt(r, 10) || 1;
        if (r === "shop" || r === "s") return 4;
        if (r === "crm" || r === "user" || r === "c") return 3;
        if (r === "helpdesk" || r === "tenant" || r === "h") return 2;
        return 1;
    }

    let currentTierId = resolveInitialTierId();
    let cachedData = null;
    let sortableInstances = [];

    const getCsrfToken = () => globalThis.AmmonlyUtils?.getCsrfToken?.()
        || document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    const tr = (key, params = null) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(key, params) ?? key;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const sanitizeIcon = (raw, fb = "bi bi-app") => {
        const fn = globalThis.AmmonlyMenuRenderers?.sanitizeIconClass;
        if (typeof fn === "function") return fn(raw, fb);
        const val = String(raw || "").trim();
        return val !== "" && /^[a-zA-Z0-9\s_-]+$/.test(val) ? val : fb;
    };

    const setFieldVal = (id, val) => {
        const el = document.getElementById(id);
        if (el instanceof HTMLInputElement || el instanceof HTMLSelectElement) el.value = String(val ?? "");
    };
    const setFieldChecked = (id, checked) => {
        const el = document.getElementById(id);
        if (el instanceof HTMLInputElement) el.checked = Boolean(checked);
    };
    const getFormString = (fd, key, fb = "") => (typeof fd.get(key) === "string" ? fd.get(key) : fb);
    const getFormInt = (fd, key, fb = 0) => {
        const val = fd.get(key);
        const parsed = typeof val === "string" && val.trim() !== "" ? Number.parseInt(val, 10) : Number.NaN;
        return Number.isNaN(parsed) ? fb : parsed;
    };
    const toggleModal = (id, open) => {
        const el = document.getElementById(id);
        const M = globalThis.bootstrap?.Modal;
        if (el && M) (open ? M.getOrCreateInstance(el) : M.getInstance(el))?.[open ? "show" : "hide"]();
    };

    async function apiFetch(url, options = {}) {
        const headers = { "Content-Type": "application/json", "X-CSRF-Token": getCsrfToken(), ...options.headers };
        const res = await globalThis.AmmonlyApiClient.raw(url, { ...options, headers });
        if (!res.ok) {
            const err = await res.json().catch(() => ({}));
            throw new Error(err.error || err.message || `${tr("HTTP error")} ${res.status}`);
        }
        return res.json();
    }

    function initSortables() {
        sortableInstances.forEach((inst) => inst?.destroy?.());
        sortableInstances = [];
        if (typeof globalThis.Sortable !== "function") return;
        const secContainer = document.getElementById("menu-manager-sections-container");
        if (secContainer) {
            sortableInstances.push(new globalThis.Sortable(secContainer, {
                handle: ".section-drag-handle", animation: 150,
                ghostClass: "sortable-ghost", chosenClass: "sortable-chosen",
                onEnd: () => saveSectionReorder(secContainer),
            }));
        }
        document.querySelectorAll(".menu-items-sortable-list").forEach((listEl) => {
            sortableInstances.push(new globalThis.Sortable(listEl, {
                group: "menu-items", handle: ".item-drag-handle", animation: 150,
                ghostClass: "sortable-ghost", chosenClass: "sortable-chosen",
                onEnd: (evt) => handleItemDrop(evt),
            }));
        });
    }

    async function postReorder(items, successMsg, errorMsg) {
        try {
            await apiFetch("/api/v1/menu/reorder", { method: "POST", body: JSON.stringify({ items }) });
            globalThis.AmmonlyMenuRenderers?.notifyToast("success", successMsg);
        } catch (e) {
            console.error("Reorder failed", e);
            globalThis.AmmonlyMenuRenderers?.notifyToast("danger", errorMsg);
        }
    }

    async function handleItemDrop(evt) {
        const toSectionId = evt.to.dataset.sectionId || "0";
        const items = Array.from(evt.to.querySelectorAll(".menu-item-row")).map((row, idx) => {
            row.dataset.parentId = toSectionId;
            const pId = toSectionId === "0" ? null : Number.parseInt(toSectionId, 10);
            return {
                id: Number.parseInt(row.dataset.id, 10), parent_id: pId,
                target_tier_id: currentTierId, sort_order: idx + 1,
            };
        });
        await postReorder(items, tr("Menu item order updated."), tr("Failed to save new item order."));
    }

    async function saveSectionReorder(container) {
        const items = Array.from(container.querySelectorAll(".menu-section-card")).map((card, idx) => ({
            id: Number.parseInt(card.dataset.id, 10),
            parent_id: null, target_tier_id: currentTierId, sort_order: idx + 1,
        }));
        await postReorder(items, tr("Menu section order updated."), tr("Failed to save section order."));
    }

    async function loadTree(tierId) {
        currentTierId = tierId;
        const loader = document.getElementById("menu-manager-loading");
        const secContainer = document.getElementById("menu-manager-sections-container");
        const orphansWrapper = document.getElementById("menu-manager-orphans-wrapper");
        const orphansContainer = document.getElementById("menu-manager-orphans-container");
        const renderers = globalThis.AmmonlyMenuRenderers;
        loader?.classList.remove("d-none");
        secContainer?.replaceChildren();
        orphansContainer?.replaceChildren();

        try {
            const res = await apiFetch(`/api/v1/menu/manage-tree?tier_id=${tierId}`);
            cachedData = res.data || {};
            renderers?.updateStats(cachedData.stats, tierId);
            renderers?.populateParentSelect(cachedData.all_sections || []);
            renderers?.populateTemplateSelect(cachedData.templates || []);
            renderers?.populateCatalogSelects?.(cachedData);
            (cachedData.sections || []).forEach((sec) => renderers && secContainer?.appendChild(
                renderers.buildSectionCard(sec)
            ));
            const orphans = cachedData.orphans || [];
            if (orphans.length > 0 && orphansContainer && orphansWrapper) {
                orphansWrapper.classList.remove("d-none");
                orphans.forEach((item) => renderers && orphansContainer.appendChild(renderers.buildItemRow(item, 0)));
            } else {
                orphansWrapper?.classList.add("d-none");
            }
            initSortables();
            globalThis.AmmonlyMenuTargetPicker?.applyLocationFilter?.();
        } catch (err) {
            console.error("Failed to load menu tree", err);
            if (secContainer) {
                const alertEl = Object.assign(document.createElement("div"), {
                    className: "alert alert-danger py-2", textContent: `${tr("Loading error")}: ${err.message}`,
                });
                secContainer.replaceChildren(alertEl);
            }
        } finally {
            loader?.classList.add("d-none");
        }
    }

    function resolveCoreItemFields(data, safeIcon) {
        return {
            "item-editor-id": data.id || "0", "item-editor-label": data.label || "",
            "item-editor-icon": safeIcon, "item-editor-type": data.type || "view",
            "item-editor-menu-location": data.menu_location || "sidebar_main",
            "item-editor-language-code": data.language_code || "*",
            "item-editor-association-key": data.association_key || "",
            "item-editor-view-access": data.view_access || "guest",
            "item-editor-sort-mode": data.sort_mode || "use_default",
        };
    }

    function resolveTargetItemFields(data, targetType) {
        return {
            "item-editor-target-type": targetType, "item-editor-template-id": data.template_id ?? 1,
            "item-editor-target-entity-id": data.target_entity_id || "",
            "item-editor-route-url": data.route_url || "", "item-editor-module-name": data.module_name || "",
            "item-editor-sidebar-position": data.sidebar_position || "default",
            "item-editor-page-heading": data.page_heading || "",
            "item-editor-parent-id": data.parent_id || 0, "item-editor-tier-id": data.target_tier_id || currentTierId,
        };
    }

    function populateItemForm(data = {}) {
        const targetType = data.target_type || "module_view";
        const safeIcon = sanitizeIcon(data.icon_class, "bi bi-app");
        const fields = { ...resolveCoreItemFields(data, safeIcon), ...resolveTargetItemFields(data, targetType) };
        Object.entries(fields).forEach(([id, val]) => setFieldVal(id, val));
        setFieldChecked("item-editor-is-active", data.is_active ?? true);
        setFieldChecked("item-editor-is-home", Boolean(Number(data.is_home ?? 0)));
        globalThis.AmmonlyMenuRenderers?.syncTargetTypeFields?.(targetType);
        globalThis.AmmonlyMenuTargetPicker?.syncFromItem?.(data);
        const preview = document.getElementById("item-editor-icon-preview");
        preview?.replaceChildren(Object.assign(document.createElement("i"), { className: `${safeIcon} text-primary` }));
    }

    function openEditModal(id) {
        if (!cachedData) return;
        const allItems = [...(cachedData.sections || [])];
        (cachedData.sections || []).forEach((sec) => allItems.push(...(sec.items || [])));
        allItems.push(...(cachedData.orphans || []));
        const item = allItems.find((x) => Number(x.id) === Number(id));
        if (item) {
            populateItemForm(item);
            toggleModal("modal-menu-item-editor", true);
        }
    }

    function bindToolbarAndFilters(workspace) {
        const tierButtons = workspace.querySelectorAll(".menu-manager-tier-btn");
        tierButtons.forEach((btn) => btn.addEventListener("click", () => {
            tierButtons.forEach((b) => { b.classList.remove("active"); b.setAttribute("aria-selected", "false"); });
            btn.classList.add("active");
            btn.setAttribute("aria-selected", "true");
            loadTree(Number.parseInt(btn.dataset.tierId, 10));
        }));

        const searchInput = document.getElementById("menu-manager-search-input");
        searchInput?.addEventListener("input", () => {
            const q = (searchInput instanceof HTMLInputElement ? searchInput.value : "").toLowerCase().trim();
            workspace.querySelectorAll(".menu-section-card").forEach((card) => {
                let matchInItems = false;
                card.querySelectorAll(".menu-item-row").forEach((row) => {
                    const match = (row instanceof HTMLElement ? (row.dataset.label || "") : "").includes(q);
                    row.classList.toggle("d-none", q !== "" && !match);
                    if (match) matchInItems = true;
                });
                const cardLabel = card instanceof HTMLElement ? (card.dataset.label || "") : "";
                card.classList.toggle("d-none", q !== "" && !matchInItems && !cardLabel.includes(q));
            });
        });

        document.getElementById("btn-menu-refresh")?.addEventListener("click", () => loadTree(currentTierId));
        document.getElementById("btn-menu-toggle-all")?.addEventListener("click", () => {
            const bodies = workspace.querySelectorAll(".menu-section-body");
            const anyOpen = Array.from(bodies).some((b) => !b.classList.contains("collapsed"));
            bodies.forEach((b) => b.classList.toggle("collapsed", anyOpen));
        });
        document.getElementById("btn-menu-add-section")?.addEventListener("click", () => {
            setFieldVal("section-tier-id", currentTierId);
            toggleModal("modal-menu-add-section", true);
        });
        document.getElementById("btn-menu-add-item")?.addEventListener("click", () => {
            populateItemForm({ parent_id: 0 });
            toggleModal("modal-menu-item-editor", true);
        });
    }

    function extractItemPayload(fd, currentTier) {
        const pStr = getFormString(fd, "parent_id").trim();
        const pId = (pStr === "" || pStr === "0") ? null : Number.parseInt(pStr, 10);
        const keys = [
            ["label", ""], ["icon_class", ""], ["type", "view"], ["menu_location", "sidebar_main"],
            ["language_code", "*"], ["association_key", ""], ["view_access", "guest"],
            ["sort_mode", "use_default"], ["target_type", "module_view"], ["route_url", ""],
            ["module_name", ""], ["sidebar_position", "default"], ["page_heading", ""],
        ];
        const out = Object.fromEntries(keys.map(([k, fb]) => [k, getFormString(fd, k, fb)]));
        const paramsObj = globalThis.AmmonlyMenuTargetPicker?.collectParamsJson?.(out.target_type) ?? undefined;
        return {
            ...out,
            template_id: getFormInt(fd, "template_id", 0) || null,
            target_entity_id: getFormInt(fd, "target_entity_id", 0) || null,
            parent_id: Number.isNaN(pId) ? null : pId,
            target_tier_id: getFormInt(fd, "target_tier_id", currentTier),
            is_home: fd.has("is_home") ? 1 : 0,
            is_active: fd.has("is_active") ? 1 : 0,
            ...(paramsObj ? { params_json: paramsObj } : {}),
        };
    }

    function bindFormsAndActions(workspace) {
        globalThis.AmmonlyMenuRenderers?.bindTemplateAndModuleSelectors?.(setFieldVal);
        document.getElementById("form-menu-add-section")?.addEventListener("submit", async (e) => {
            e.preventDefault();
            if (!(e.target instanceof HTMLFormElement)) return;
            const fd = new FormData(e.target);
            const data = {
                label: getFormString(fd, "label"), icon_class: getFormString(fd, "icon_class"),
                type: getFormString(fd, "type", "header"),
                target_tier_id: getFormInt(fd, "target_tier_id", currentTierId),
            };
            try {
                await apiFetch("/api/v1/menu/items", { method: "POST", body: JSON.stringify(data) });
                toggleModal("modal-menu-add-section", false);
                loadTree(currentTierId);
                globalThis.AmmonlyMenuRenderers?.notifyToast(
                    "success", tr('Created new section: "{label}".', { label: data.label })
                );
            } catch (err) {
                globalThis.AmmonlyMenuRenderers?.notifyToast("danger", `${tr("Error")}: ${err.message}`);
            }
        });

        document.getElementById("form-menu-item-editor")?.addEventListener("submit", async (e) => {
            e.preventDefault();
            if (!(e.target instanceof HTMLFormElement)) return;
            const fd = new FormData(e.target);
            const id = getFormInt(fd, "id", 0);
            const data = extractItemPayload(fd, currentTierId);
            try {
                const isUpdate = id > 0;
                const endpoint = isUpdate ? `/api/v1/menu/items/${id}` : "/api/v1/menu/items";
                await apiFetch(endpoint, { method: isUpdate ? "PUT" : "POST", body: JSON.stringify(data) });
                const msg = isUpdate
                    ? tr('Saved changes to "{label}".', { label: data.label })
                    : tr('Created item: "{label}".', { label: data.label });
                globalThis.AmmonlyMenuRenderers?.notifyToast("success", msg);
                toggleModal("modal-menu-item-editor", false);
                loadTree(currentTierId);
            } catch (err) {
                globalThis.AmmonlyMenuRenderers?.notifyToast("danger", `${tr("Error")}: ${err.message}`);
            }
        });

        workspace.addEventListener("click", async (e) => {
            const toggleSec = e.target.closest(".btn-toggle-section");
            if (toggleSec) {
                return toggleSec.closest(".menu-section-card")?.querySelector(".menu-section-body")
                    ?.classList.toggle("collapsed");
            }
            const addInSec = e.target.closest(".btn-add-in-section");
            if (addInSec) {
                populateItemForm({ parent_id: Number.parseInt(addInSec.dataset.sectionId, 10) });
                return toggleModal("modal-menu-item-editor", true);
            }
            const editBtn = e.target.closest(".btn-edit-item");
            if (editBtn) return openEditModal(Number.parseInt(editBtn.dataset.id, 10));
            const moveBtn = e.target.closest(".btn-move-item");
            if (moveBtn) {
                try {
                    await apiFetch(`/api/v1/menu/items/${Number.parseInt(moveBtn.dataset.id, 10)}/move`, {
                        method: "POST",
                        body: JSON.stringify({ direction: moveBtn.dataset.dir, target_tier_id: currentTierId }),
                    });
                    loadTree(currentTierId);
                    globalThis.AmmonlyMenuRenderers?.notifyToast("success", tr("Order updated."));
                } catch (err) {
                    console.error("Move failed", err);
                    globalThis.AmmonlyMenuRenderers?.notifyToast("danger", tr("Failed to update order."));
                }
                return;
            }
            const delBtn = e.target.closest(".btn-delete-item");
            if (!delBtn) return;
            const label = delBtn.dataset.label || tr("item");
            if (await askConfirm(tr('Are you sure you want to delete "{label}"?', { label }))) {
                try {
                    const delId = Number.parseInt(delBtn.dataset.id, 10);
                    await apiFetch(`/api/v1/menu/items/${delId}?tier_id=${currentTierId}`, { method: "DELETE" });
                    loadTree(currentTierId);
                    globalThis.AmmonlyMenuRenderers?.notifyToast("success", tr('Deleted: "{label}".', { label }));
                } catch (err) {
                    globalThis.AmmonlyMenuRenderers?.notifyToast("danger", `${tr("Error")}: ${err.message}`);
                }
            }
        });

        workspace.addEventListener("change", async (e) => {
            const sw = e.target.closest(".item-status-switch");
            if (!sw) return;
            const id = Number.parseInt(sw.dataset.id, 10);
            const isActive = sw.checked ? 1 : 0;
            sw.closest(".menu-item-row")?.classList.toggle("is-disabled", !sw.checked);
            try {
                await apiFetch(`/api/v1/menu/items/${id}`, {
                    method: "PUT", body: JSON.stringify({ is_active: isActive, target_tier_id: currentTierId }),
                });
                globalThis.AmmonlyMenuRenderers?.notifyToast(
                    "success", isActive ? tr("Menu item enabled.") : tr("Menu item disabled.")
                );
            } catch (err) {
                sw.checked = !sw.checked;
                globalThis.AmmonlyMenuRenderers?.notifyToast("danger", `${tr("Update error")}: ${err.message}`);
            }
        });
    }

    function init(modName) {
        const sel = `#view-tree-container-${modName}, .engine-view-tree-card`;
        const workspace = document.querySelector(sel);
        if (!workspace) return;
        bindToolbarAndFilters(workspace);
        bindFormsAndActions(workspace);
        loadTree(currentTierId);
    }
    globalThis.AmmonlyMenuManager = { init, loadTree };
})();
