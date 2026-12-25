/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file menu-manager-renderers.js
 * @description Compact single-line DOM rendering helpers and card generators for menu management tree.
 * @module Modules/Menu/ManagerRenderers
 */

(() => {
    const tr = (key, params = null) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(key, params) ?? key;

    const escapeHtml = (str) => {
        if (typeof globalThis.AmmonlyUtils?.escapeHtml === "function") {
            return globalThis.AmmonlyUtils.escapeHtml(str);
        }
        if (str === null || str === undefined) return "";
        return String(str)
            .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;").replaceAll("'", "&#039;");
    };

    const sanitizeIconClass = (raw, fallback = "bi bi-app") => {
        const val = String(raw || "").trim();
        return val !== "" && /^[a-zA-Z0-9\s_-]+$/.test(val) ? val : fallback;
    };

    const TYPE_LABELS = { view: "View", link: "Link", group: "Group", header: "Section", divider: "Divider" };
    const SECTION_TYPE_LABELS = { header: "Category", group: "Group" };
    const TIER_NAMES = { 1: "Platform", 2: "Helpdesk", 3: "CRM", 4: "Shop" };
    const dynamicTemplateLabels = {};

    function populatePicklistSelect(selectId, items) {
        const select = document.getElementById(selectId);
        if (!select || !Array.isArray(items) || items.length === 0) return;
        const prevVal = select.value;
        select.replaceChildren();
        items.forEach((row) => {
            const opt = document.createElement("option");
            opt.value = String(row.value ?? "");
            opt.textContent = tr(String(row.label ?? row.value ?? ""));
            select.appendChild(opt);
        });
        if (prevVal) select.value = prevVal;
    }

    function populateCatalogSelects(catalogData = {}) {
        populatePicklistSelect("item-editor-target-type", catalogData.target_types);
        populatePicklistSelect("item-editor-sort-mode", catalogData.sort_modes);
        populatePicklistSelect("item-editor-view-access", catalogData.view_access_levels);
        populatePicklistSelect("item-editor-menu-location", catalogData.menu_locations);

        const langSelect = document.getElementById("item-editor-language-code");
        if (langSelect && Array.isArray(catalogData.languages) && catalogData.languages.length > 0) {
            const prevLang = langSelect.value || "*";
            const defaultOpt = Object.assign(document.createElement("option"), {
                value: "*", textContent: `* (${tr("All Languages")})`,
            });
            langSelect.replaceChildren(defaultOpt);
            catalogData.languages.forEach((lang) => {
                const opt = document.createElement("option");
                opt.value = String(lang.code || "");
                opt.textContent = `${lang.native_name || lang.name || ""} (${lang.code || ""})`;
                langSelect.appendChild(opt);
            });
            langSelect.value = prevLang;
        }

        const modSelect = document.getElementById("item-editor-module-name");
        if (modSelect && Array.isArray(catalogData.modules) && catalogData.modules.length > 0) {
            const prevMod = modSelect.value || "";
            const emptyOpt = Object.assign(document.createElement("option"), {
                value: "", textContent: tr("(Select CRUD / System Module)"),
            });
            modSelect.replaceChildren(emptyOpt);
            catalogData.modules.forEach((mod) => {
                const opt = document.createElement("option");
                opt.value = String(mod.name || "");
                opt.dataset.routeUrl = String(mod.route_url || "");
                opt.dataset.iconClass = sanitizeIconClass(mod.icon_class, "bi bi-app");
                opt.dataset.label = String(mod.label || mod.name || "");
                opt.textContent = `${tr(String(mod.label || mod.name))} (${mod.route_url || mod.name})`;
                modSelect.appendChild(opt);
            });
            if (prevMod) modSelect.value = prevMod;
        }
    }

    function updateStats(stats, tierId = 1) {
        if (!stats) return;
        const totalEl = document.getElementById("menu-manager-total-count");
        const secEl = document.getElementById("menu-manager-sections-count");
        if (totalEl) totalEl.textContent = String(stats.total_items ?? 0);
        if (secEl) secEl.textContent = String(stats.sections_count ?? 0);

        const badgeEl = document.getElementById("current-tier-indicator-badge");
        const textEl = document.getElementById("current-tier-indicator-text");
        const summaryEl = document.getElementById("current-tier-stats-summary");

        const rawTierName = TIER_NAMES[tierId];
        const tierName = rawTierName ? tr(rawTierName) : `${tr("Tier")} ${tierId}`;
        if (badgeEl) badgeEl.textContent = tierName;
        if (textEl) textEl.textContent = tr("Active menu: {tier} (Tier {id})", { tier: tierName, id: tierId });
        if (summaryEl) {
            summaryEl.textContent = tr("Total: {items} items in {sections} sections", {
                items: stats.total_items ?? 0, sections: stats.sections_count ?? 0,
            });
        }
    }

    function populateParentSelect(sections) {
        const select = document.getElementById("item-editor-parent-id");
        if (!select) return;
        const prevVal = select.value;
        const rootOpt = Object.assign(document.createElement("option"), {
            value: "0", textContent: tr("(Root level - No section)"),
        });
        select.replaceChildren(rootOpt);
        sections.forEach((sec) => {
            const opt = document.createElement("option");
            opt.value = String(sec.id);
            opt.textContent = `${tr(String(sec.label || ""))} (${tr(SECTION_TYPE_LABELS[sec.type] || "Group")})`;
            select.appendChild(opt);
        });
        if (prevVal) select.value = prevVal;
    }

    function populateTemplateSelect(templates) {
        if (Array.isArray(templates)) {
            templates.forEach((tpl) => {
                dynamicTemplateLabels[Number(tpl.id)] = `${tr("Template")}: ${tr(String(tpl.name || ""))}`;
            });
        }
        const select = document.getElementById("item-editor-template-id");
        if (!select || !Array.isArray(templates) || templates.length === 0) return;
        const prevVal = select.value;
        select.replaceChildren(Object.assign(document.createElement("option"), {
            value: "0", textContent: tr("(No template assigned)"),
        }));
        templates.forEach((tpl) => {
            const opt = document.createElement("option");
            opt.value = String(tpl.id);
            opt.dataset.targetType = String(tpl.target_type || "module_view");
            opt.textContent = `${tr(String(tpl.name || ""))} (${tpl.template_key || ""})`;
            select.appendChild(opt);
        });
        if (prevVal) select.value = prevVal;
    }

    function buildItemRow(item, sectionId) {
        const itemId = Number(item.id) || 0;
        const row = document.createElement("div");
        row.className = `menu-item-row d-flex align-items-center justify-content-between gap-2 ${
            item.is_active ? "" : "is-disabled"
        }`;
        row.dataset.id = String(itemId);
        row.dataset.parentId = String(Number(sectionId || item.parent_id || 0));
        row.dataset.label = String(item.label || "").toLowerCase();
        row.dataset.menuLocation = String(item.menu_location || "");

        const iconClass = sanitizeIconClass(item.icon_class, "bi bi-app");
        const safeRoute = escapeHtml(item.route_url || item.module_name || "-");
        const safeType = escapeHtml(tr(TYPE_LABELS[item.type] || item.type || "View"));
        const typeBadgeClass = item.type === "view" ? "text-bg-primary" : "text-bg-secondary";
        const tplId = Number(item.template_id || 0);
        const tplText = escapeHtml(dynamicTemplateLabels[tplId] || `${tr("Template")} #${tplId}`);
        const tplBadgeHtml = tplId > 0
            ? `<span class="badge bg-info-subtle text-info border border-info-subtle ms-1">${tplText}</span>` : "";
        const safeLabel = escapeHtml(tr(String(item.label || "")));

        row.innerHTML = `
            <div class="d-flex align-items-center gap-2 flex-grow-1 overflow-hidden min-w-0">
                <span class="item-drag-handle" title="${escapeHtml(tr("Drag to reorder"))}" aria-hidden="true">
                    <i class="bi bi-grip-vertical"></i>
                </span>
                <span class="item-icon-box" aria-hidden="true"><i class="${iconClass}"></i></span>
                <span class="item-label text-truncate fw-semibold">${safeLabel}</span>
                <span class="item-route-code text-truncate" title="${safeRoute}"><code>${safeRoute}</code></span>
                <span class="badge ${typeBadgeClass} ms-1 text-uppercase item-type-pill">${safeType}</span>
                ${tplBadgeHtml}
            </div>
            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <div class="form-check form-switch m-0" title="${escapeHtml(tr("Toggle item active state"))}">
                    <input class="form-check-input item-status-switch" type="checkbox" role="switch"
                           data-id="${Number(itemId)}" ${item.is_active ? "checked" : ""}
                           aria-label="${escapeHtml(tr("Toggle active state for"))} ${safeLabel}">
                </div>
                <div class="btn-group btn-group-sm item-actions-btn-group" role="group">
                    <button type="button" class="item-action-btn btn-move-item"
                            data-id="${Number(itemId)}" data-dir="up"
                            title="${escapeHtml(tr("Move up"))}" aria-label="${escapeHtml(tr("Move up"))} ${safeLabel}">
                        <i class="bi bi-arrow-up-short"></i>
                    </button>
                    <button type="button" class="item-action-btn btn-move-item"
                            data-id="${Number(itemId)}" data-dir="down"
                            title="${escapeHtml(tr("Move down"))}"
                            aria-label="${escapeHtml(tr("Move down"))} ${safeLabel}">
                        <i class="bi bi-arrow-down-short"></i>
                    </button>
                    <button type="button" class="item-action-btn btn-edit-item" data-id="${Number(itemId)}"
                            title="${escapeHtml(tr("Edit item"))}" aria-label="${escapeHtml(tr("Edit"))} ${safeLabel}">
                        <i class="bi bi-pencil"></i>
                    </button>
                    <button type="button" class="item-action-btn btn-delete btn-delete-item" data-id="${Number(itemId)}"
                            data-label="${safeLabel}" title="${escapeHtml(tr("Delete item"))}"
                            aria-label="${escapeHtml(tr("Delete"))} ${safeLabel}">
                        <i class="bi bi-trash3"></i>
                    </button>
                </div>
            </div>`;
        return row;
    }

    function buildSectionCard(section) {
        const secId = Number(section.id) || 0;
        const card = document.createElement("article");
        card.className = "card menu-section-card mb-2";
        card.dataset.id = String(secId);
        card.dataset.label = String(section.label || "").toLowerCase();
        card.dataset.menuLocation = String(section.menu_location || "");

        const items = section.items || [];
        const secIconCls = sanitizeIconClass(section.icon_class, "bi bi-folder2");
        const safeCount = escapeHtml(tr("{count} items", { count: items.length }));
        const safeSecType = escapeHtml(tr(SECTION_TYPE_LABELS[section.type] || section.type || "Group"));
        const safeTitle = escapeHtml(tr(String(section.label || "")));

        card.innerHTML = `
            <div class="menu-section-header d-flex align-items-center justify-content-between gap-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="section-drag-handle" title="${escapeHtml(tr("Drag section"))}" aria-hidden="true">
                        <i class="bi bi-grip-vertical"></i>
                    </span>
                    <i class="${secIconCls} text-primary fs-5" aria-hidden="true"></i>
                    <span class="section-title fw-bold">${safeTitle}</span>
                    <span class="badge section-badge-count ms-1">${safeCount}</span>
                    <span class="badge section-type-badge">${safeSecType}</span>
                </div>
                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 btn-add-in-section"
                            data-section-id="${Number(secId)}" title="${escapeHtml(tr("Add item in this section"))}">
                        <i class="bi bi-plus-lg me-1"></i>${escapeHtml(tr("Item"))}
                    </button>
                    <button type="button" class="item-action-btn btn-move-item"
                            data-id="${Number(secId)}" data-dir="up"
                            title="${escapeHtml(tr("Move section up"))}"
                            aria-label="${escapeHtml(tr("Move section up"))}">
                        <i class="bi bi-arrow-up-short"></i>
                    </button>
                    <button type="button" class="item-action-btn btn-move-item"
                            data-id="${Number(secId)}" data-dir="down"
                            title="${escapeHtml(tr("Move section down"))}"
                            aria-label="${escapeHtml(tr("Move section down"))}">
                        <i class="bi bi-arrow-down-short"></i>
                    </button>
                    <button type="button" class="item-action-btn btn-edit-item" data-id="${Number(secId)}"
                            title="${escapeHtml(tr("Edit section"))}" aria-label="${escapeHtml(tr("Edit section"))}">
                        <i class="bi bi-pencil"></i>
                    </button>
                    <button type="button" class="item-action-btn btn-delete btn-delete-item"
                            data-id="${Number(secId)}"
                            data-label="${safeTitle}" title="${escapeHtml(tr("Delete section"))}"
                            aria-label="${escapeHtml(tr("Delete section"))}"><i class="bi bi-trash3"></i></button>
                    <button type="button" class="item-action-btn btn-toggle-section"
                            title="${escapeHtml(tr("Collapse / Expand section"))}"
                            aria-label="${escapeHtml(tr("Collapse / Expand section"))}">
                        <i class="bi bi-chevron-down"></i>
                    </button>
                </div>
            </div>
            <div class="menu-section-body">
                <div class="menu-items-sortable-list d-flex flex-column gap-1"
                     data-section-id="${Number(secId)}"></div>
            </div>`;

        const listEl = card.querySelector(".menu-items-sortable-list");
        items.forEach((item) => listEl.appendChild(buildItemRow(item, secId)));
        return card;
    }

    function notifyToast(type, message) {
        if (typeof globalThis.showToast === "function") return globalThis.showToast(type, message);
        if (typeof globalThis.showToastNotification === "function") {
            return globalThis.showToastNotification(type, message);
        }
        let container = document.getElementById("global-toast-container");
        if (!container) {
            container = document.createElement("div");
            container.id = "global-toast-container";
            container.className = "toast-container position-fixed bottom-0 end-0 p-3";
            container.style.zIndex = "1090";
            document.body.appendChild(container);
        }
        const bgClass = type === "danger" ? "text-bg-danger" : "text-bg-success";
        const iconClass = type === "danger" ? "bi-exclamation-circle" : "bi-check2-circle";
        const toastEl = document.createElement("div");
        toastEl.className = `toast align-items-center ${bgClass} border-0 shadow-lg`;
        toastEl.setAttribute("role", "alert");
        toastEl.setAttribute("aria-live", "assertive");
        toastEl.setAttribute("aria-atomic", "true");
        toastEl.innerHTML = `<div class="d-flex align-items-center">
            <div class="toast-body d-flex align-items-center gap-2">
                <i class="bi ${iconClass} fs-5"></i><span class="js-toast-msg"></span>
            </div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto"
                    data-bs-dismiss="toast" aria-label="${escapeHtml(tr("Close"))}"></button></div>`;
        const msgSpan = toastEl.querySelector(".js-toast-msg");
        if (msgSpan) msgSpan.textContent = String(message ?? "");
        container.appendChild(toastEl);
        if (globalThis.bootstrap?.Toast) {
            const toast = new globalThis.bootstrap.Toast(toastEl, { delay: 3500 });
            toastEl.addEventListener("hidden.bs.toast", () => toastEl.remove());
            toast.show();
        } else {
            toastEl.classList.add("show");
            setTimeout(() => toastEl.remove(), 3500);
        }
    }

    function syncTargetTypeFields(targetType) {
        const isEntityTarget = [
            "single_article", "landing_page", "contact_card", "cms_form", "directory_cards",
            "category_blog", "category_tree_hub", "category_list", "category_faq",
            "shop_category", "shop_product", "menu_alias",
        ].includes(targetType);
        document.getElementById("item-editor-module-wrap")
            ?.classList.toggle("d-none", targetType !== "module_view");
        document.getElementById("item-editor-entity-wrap")?.classList.toggle("d-none", !isEntityTarget);
    }

    function bindTemplateAndModuleSelectors(setFieldVal) {
        const tplSelect = document.getElementById("item-editor-template-id");
        const targetSelect = document.getElementById("item-editor-target-type");
        const modSelect = document.getElementById("item-editor-module-name");

        tplSelect?.addEventListener("change", () => {
            if (!(tplSelect instanceof HTMLSelectElement)) return;
            const rawTarget = tplSelect.selectedOptions[0]?.dataset?.targetType || "module_view";
            const mapped = ["list", "detail", "form", "tree", "dashboard", "module_view"].includes(rawTarget)
                ? "module_view" : rawTarget;
            if (targetSelect instanceof HTMLSelectElement) targetSelect.value = mapped;
            syncTargetTypeFields(mapped);
        });
        targetSelect?.addEventListener("change", () => {
            if (targetSelect instanceof HTMLSelectElement) syncTargetTypeFields(targetSelect.value);
        });
        modSelect?.addEventListener("change", () => {
            if (!(modSelect instanceof HTMLSelectElement)) return;
            const opt = modSelect.selectedOptions[0];
            if (!opt?.value) return;
            if (opt.dataset.routeUrl) setFieldVal("item-editor-route-url", opt.dataset.routeUrl);
            const labelEl = document.getElementById("item-editor-label");
            if (labelEl instanceof HTMLInputElement && labelEl.value.trim() === "" && opt.dataset.label) {
                labelEl.value = opt.dataset.label;
            }
            const iconEl = document.getElementById("item-editor-icon");
            if (iconEl instanceof HTMLInputElement && (!iconEl.value || iconEl.value === "bi bi-app")
                && opt.dataset.iconClass) {
                const safeIcon = sanitizeIconClass(opt.dataset.iconClass, "bi bi-app");
                iconEl.value = safeIcon;
                const preview = document.getElementById("item-editor-icon-preview");
                if (preview) {
                    const iconNode = document.createElement("i");
                    iconNode.className = `${safeIcon} text-primary`;
                    preview.replaceChildren(iconNode);
                }
            }
        });
    }

    globalThis.AmmonlyMenuRenderers = {
        updateStats, populateParentSelect, populateTemplateSelect, populateCatalogSelects,
        syncTargetTypeFields, bindTemplateAndModuleSelectors, buildItemRow, buildSectionCard,
        notifyToast, escapeHtml, sanitizeIconClass,
    };
})();
