/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/menu/menu-target-picker.js
 * @description 1-Step Destination Quick-Picker (CMS Page, Category, Shop View, System Module, Custom Link),
 *   Menu Zone filter tabs, and visual Bootstrap Icons picker for Menu Manager (`system_menu`).
 */
(function () {
    const FALLBACK_ICONS = [
        "bi bi-house", "bi bi-shop", "bi bi-box-seam", "bi bi-diagram-3", "bi bi-file-earmark-richtext",
        "bi bi-journal-text", "bi bi-cart3", "bi bi-envelope", "bi bi-telephone", "bi bi-info-circle",
        "bi bi-shield-check", "bi bi-truck", "bi bi-credit-card", "bi bi-question-circle", "bi bi-star",
        "bi bi-gear", "bi bi-people", "bi bi-building", "bi bi-plug", "bi bi-palette2",
    ];
    let activeLocFilter = "";
    const entityCache = {};

    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    const setVal = (id, val) => {
        const el = document.getElementById(id);
        if (el && "value" in el) {
            el.value = String(val ?? "");
            el.dispatchEvent(new Event("change", { bubbles: true }));
        }
    };

    function resolveBasePath() {
        return document.body?.dataset?.basePath || "";
    }

    function resolveTierSlug() {
        const sel = document.getElementById("item-editor-tier-id");
        const selectedOpt = sel?.selectedOptions?.[0]
            || Array.from(sel?.options || []).find((o) => String(o.value) === String(sel?.value || ""));
        if (selectedOpt?.dataset?.tierSlug) {
            return selectedOpt.dataset.tierSlug;
        }
        const tierId = sel?.value || "1";
        if (globalThis.AmmonlyUtils?.resolveTierSlug) {
            return globalThis.AmmonlyUtils.resolveTierSlug(tierId, "panel");
        }
        return ({ "1": "panel", "2": "helpdesk", "3": "crm", "4": "shop" })[String(tierId)] || "panel";
    }

    function resolveEntityModule(kind, tierSlug) {
        if (kind === "page") return "shop_pages";
        return tierSlug === "shop" ? "shop_categories" : "categories";
    }

    async function loadEntities(kind) {
        const tierSlug = resolveTierSlug();
        const mod = resolveEntityModule(kind, tierSlug);
        const cacheKey = `${mod}:${tierSlug}`;
        if (entityCache[cacheKey]) return entityCache[cacheKey];
        const url = `${resolveBasePath()}/api/v1/engine/${mod}?limit=100&tier=${encodeURIComponent(tierSlug)}`;
        try {
            const resp = await globalThis.fetch(url, { headers: { "Accept": "application/json" } });
            if (!resp.ok) return [];
            const payload = await resp.json();
            const rows = payload?.data?.records || payload?.records || payload?.data || [];
            const list = Array.isArray(rows) ? rows : [];
            entityCache[cacheKey] = list;
            return list;
        } catch {
            return [];
        }
    }

    async function populateEntityPicker(kind, preselectId = "") {
        const select = document.getElementById("item-editor-entity-picker");
        const openBtn = document.getElementById("btn-menu-open-target");
        const createBtn = document.getElementById("btn-menu-create-target");
        if (!select) return;

        const tierSlug = resolveTierSlug();
        const basePath = resolveBasePath() || "/panel";
        const routeBase = kind === "page" ? `${basePath}/shop-pages` : `${basePath}/categories`;
        if (createBtn) createBtn.href = `${routeBase}/create?tier=${encodeURIComponent(tierSlug)}`;

        select.replaceChildren();
        const ph = document.createElement("option");
        ph.value = "";
        ph.textContent = kind === "page"
            ? t("— Select a CMS Page —", "— Select a CMS Page —")
            : t("— Select a Category —", "— Select a Category —");
        select.appendChild(ph);

        const rows = await loadEntities(kind);
        rows.forEach((r) => {
            const opt = document.createElement("option");
            const lbl = String(r.title || r.category_name || r.name || `#${r.id}`);
            const slug = String(r.slug || "");
            opt.value = String(r.id);
            opt.textContent = slug ? `${lbl} (/${slug})` : lbl;
            opt.dataset.label = lbl;
            opt.dataset.url = kind === "page" ? `/shop/${slug}` : `/shop/category/${slug}`;
            opt.dataset.editUrl = `${routeBase}/${r.id}?tier=${encodeURIComponent(tierSlug)}`;
            select.appendChild(opt);
        });
        if (preselectId) select.value = String(preselectId);
        const selOpt = select.selectedOptions?.[0];
        if (openBtn) {
            const editUrl = selOpt?.dataset?.editUrl || "";
            openBtn.classList.toggle("d-none", editUrl === "");
            if (editUrl) openBtn.href = editUrl;
        }
    }

    function setDestMode(mode, preselectEntityId = "") {
        document.querySelectorAll(".js-menu-dest-btn").forEach((b) => {
            b.classList.toggle("active", b.dataset.dest === mode);
        });
        const entityPanel = document.getElementById("menu-dest-entity-panel");
        const shopPresets = document.getElementById("menu-dest-shop-presets");
        const modWrap = document.getElementById("item-editor-module-wrap");
        entityPanel?.classList.toggle("d-none", mode !== "page" && mode !== "category");
        if (shopPresets) {
            shopPresets.classList.toggle("d-none", mode !== "shop_view");
            shopPresets.classList.toggle("d-flex", mode === "shop_view");
        }
        modWrap?.classList.toggle("d-none", mode !== "module");

        if (mode === "page") {
            setVal("item-editor-target-type", "single_article");
            populateEntityPicker("page", preselectEntityId);
        } else if (mode === "category") {
            setVal("item-editor-target-type", "shop_category");
            populateEntityPicker("category", preselectEntityId);
        } else if (mode === "module") {
            setVal("item-editor-target-type", "module_view");
        } else if (mode === "custom") {
            setVal("item-editor-target-type", "custom_url");
        }
    }

    function applyLocationFilter(loc = activeLocFilter) {
        activeLocFilter = loc;
        document.querySelectorAll(".js-menu-loc-filter").forEach((b) => {
            b.classList.toggle("active", (b.dataset.loc || "") === loc);
        });
        document.querySelectorAll(".menu-section-card").forEach((card) => {
            if (loc === "") {
                card.classList.remove("d-none");
                card.querySelectorAll(".menu-item-row").forEach((r) => r.classList.remove("d-none"));
                return;
            }
            const rows = Array.from(card.querySelectorAll(".menu-item-row"));
            let anyMatch = (card.dataset.menuLocation || "") === loc;
            rows.forEach((row) => {
                const rowLoc = row.dataset.menuLocation || card.dataset.menuLocation || "";
                const show = rowLoc === loc;
                row.classList.toggle("d-none", !show);
                if (show) anyMatch = true;
            });
            card.classList.toggle("d-none", !anyMatch);
        });
    }

    function selectPickedIcon(cls, tray) {
        setVal("item-editor-icon", cls);
        const prev = document.getElementById("item-editor-icon-preview");
        if (prev) {
            const iconNode = document.createElement("i");
            iconNode.className = `${cls} text-primary`;
            prev.replaceChildren(iconNode);
        }
        tray.classList.add("d-none");
    }

    function toggleIconTray() {
        const tray = document.getElementById("menu-icon-picker-tray");
        if (!tray) return;
        const willShow = tray.classList.contains("d-none");
        tray.classList.toggle("d-none", !willShow);
        if (!willShow || tray.dataset.populated === "1") return;
        tray.dataset.populated = "1";

        const rawCatalog = globalThis.AmmonlyIconsCatalog?.icons || globalThis.AmmonlyIconsCatalog?.ICONS;
        const icons = Array.isArray(rawCatalog) && rawCatalog.length > 0
            ? rawCatalog.slice(0, 48).map((x) => (typeof x === "string" ? x : x.class || x.icon || "")).filter(Boolean)
            : FALLBACK_ICONS;

        const grid = document.createElement("div");
        grid.className = "d-flex flex-wrap gap-1";
        icons.forEach((cls) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn btn-icon btn-sm btn-ghost-secondary";
            btn.title = cls;
            btn.setAttribute("aria-label", cls);
            const i = document.createElement("i");
            i.className = cls;
            i.setAttribute("aria-hidden", "true");
            btn.appendChild(i);
            btn.addEventListener("click", () => selectPickedIcon(cls, tray));
            grid.appendChild(btn);
        });
        tray.replaceChildren(grid);
    }

    function syncFromItem(item = {}) {
        const tt = String(item.target_type || "module_view");
        if (tt === "single_article") setDestMode("page", item.target_entity_id || "");
        else if (tt === "shop_category" || tt === "category_blog" || tt === "category_list") {
            setDestMode("category", item.target_entity_id || "");
        } else if (tt.startsWith("shop_")) setDestMode("shop_view");
        else if (tt === "module_view") setDestMode("module");
        else setDestMode("custom");
    }

    function applyShopPreset(presetBtn) {
        setVal("item-editor-target-type", presetBtn.dataset.targetType || "shop_catalog");
        setVal("item-editor-route-url", presetBtn.dataset.routeUrl || "/shop/products");
        const lblEl = document.getElementById("item-editor-label");
        if (lblEl && lblEl.value.trim() === "") {
            setVal("item-editor-label", presetBtn.dataset.label || "");
        }
        if (presetBtn.dataset.icon) {
            setVal("item-editor-icon", presetBtn.dataset.icon);
        }
    }

    function handleDelegatedClick(evt) {
        const target = evt.target instanceof Element ? evt.target : null;
        if (!target) return;
        const destBtn = target.closest(".js-menu-dest-btn");
        if (destBtn) {
            setDestMode(destBtn.dataset.dest || "module");
            return;
        }
        const presetBtn = target.closest(".js-menu-shop-preset");
        if (presetBtn) {
            applyShopPreset(presetBtn);
            return;
        }
        const locBtn = target.closest(".js-menu-loc-filter");
        if (locBtn) {
            applyLocationFilter(locBtn.dataset.loc || "");
            return;
        }
        if (target.closest("#btn-menu-pick-icon")) {
            toggleIconTray();
        }
    }

    function bind() {
        if (document.body?.dataset?.menuTargetPickerBound === "1") return;
        if (document.body) document.body.dataset.menuTargetPickerBound = "1";

        document.addEventListener("click", handleDelegatedClick);
        document.addEventListener("change", (evt) => {
            const sel = evt.target instanceof HTMLSelectElement && evt.target.id === "item-editor-entity-picker"
                ? evt.target
                : null;
            if (!sel) return;
            const opt = sel.selectedOptions?.[0];
            if (!opt?.value) return;
            setVal("item-editor-target-entity-id", opt.value);
            if (opt.dataset.url) setVal("item-editor-route-url", opt.dataset.url);
            const lblEl = document.getElementById("item-editor-label");
            if (lblEl && lblEl.value.trim() === "" && opt.dataset.label) setVal("item-editor-label", opt.dataset.label);
            const openBtn = document.getElementById("btn-menu-open-target");
            if (openBtn && opt.dataset.editUrl) {
                openBtn.href = opt.dataset.editUrl;
                openBtn.classList.remove("d-none");
            }
        });
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", bind);
    else bind();

    globalThis.AmmonlyMenuTargetPicker = { setDestMode, syncFromItem, applyLocationFilter, toggleIconTray };
})();
