/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/menu/menu-target-picker.js
 * @description Universal 4-Tier Destination Quick-Picker, template auto-filtering, and params_json serializer.
 */
(function () {
    const FALLBACK_ICONS = [
        "bi bi-house", "bi bi-shop", "bi bi-box-seam", "bi bi-diagram-3", "bi bi-file-earmark-richtext",
        "bi bi-journal-text", "bi bi-cart3", "bi bi-envelope", "bi bi-telephone", "bi bi-info-circle",
        "bi bi-shield-check", "bi bi-truck", "bi bi-credit-card", "bi bi-question-circle", "bi bi-star",
        "bi bi-gear", "bi bi-people", "bi bi-building", "bi bi-plug", "bi bi-palette2",
    ];
    const PAGE_TARGETS = new Set(["single_article", "landing_page", "contact_card", "cms_form"]);
    const CAT_TARGETS = new Set([
        "cms_category", "category_blog", "category_tree_hub", "category_list", "category_faq", "directory_cards",
    ]);
    const BLOG_PARAM_TARGETS = new Set([
        "category_blog", "category_tree_hub", "category_list", "featured_articles", "tagged_items", "directory_cards",
    ]);
    let activeLocFilter = "";
    const entityCache = {};

    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };
    const setVal = (id, val) => {
        const el = document.getElementById(id);
        if (!el || !("value" in el)) return;
        el.value = String(val ?? "");
        el.dispatchEvent(new Event("change", { bubbles: true }));
    };
    const getVal = (id, fb = "") => {
        const el = document.getElementById(id);
        return el && "value" in el ? String(el.value ?? fb) : fb;
    };
    function resolveTierSlug() {
        const sel = document.getElementById("item-editor-tier-id");
        const opts = Array.from(sel?.options || sel?.children || []);
        const selectedOpt = sel?.selectedOptions?.[0] || opts.find((o) => String(o.value) === String(sel?.value || ""));
        if (selectedOpt?.dataset?.tierSlug) return selectedOpt.dataset.tierSlug;
        const tierId = sel?.value || "1";
        if (globalThis.AmmonlyUtils?.resolveTierSlug) return globalThis.AmmonlyUtils.resolveTierSlug(tierId, "");
        const fromLabel = String(selectedOpt?.textContent || "").trim().toLowerCase();
        if (/^[a-z0-9_-]+$/.test(fromLabel)) return fromLabel;
        const activeBase = String(globalThis.AmmonlyUtils?.resolveBasePath?.() || "").trim();
        const safeBase = /^[a-z]\d*_$/i.test(activeBase) ? "" : activeBase;
        return safeBase.split("/").filter(Boolean).join("/")
            || String(document.body?.dataset?.tier || "").toLowerCase();
    }
    const resolveBasePath = () => {
        const s = String(globalThis.AmmonlyUtils?.resolveBasePath?.() || "").trim();
        return /^[a-z]\d*_$/i.test(s) ? "" : s;
    };
    const isCmsCapableTier = (slug) =>
        Boolean(globalThis.AmmonlyUtils?.tierHasCapability?.("cms", slug)) || slug === "cms";
    function resolveCmsContentRoot(tierSlug) {
        const fb = tierSlug ? `/${tierSlug}` : "";
        const resolveFn = globalThis.AmmonlyUtils?.resolveTierBasePath;
        const base = typeof resolveFn === "function" ? resolveFn(tierSlug, fb) : fb;
        return isCmsCapableTier(tierSlug) ? base : `${base}/cms`;
    }

    function buildEntityRouteUrl(targetType, slug, tierSlug) {
        const cleanSlug = encodeURIComponent(String(slug || "").trim());
        const isPublicCms = isCmsCapableTier(tierSlug);
        const root = resolveCmsContentRoot(tierSlug);
        if (targetType === "landing_page") return isPublicCms ? (root || "/") : `${root}/home`;
        if (targetType === "contact_card") return `${root}/contact`;
        if (!cleanSlug) return root || "/";
        return ({
            single_article: isPublicCms ? `${root}/${cleanSlug}` : `${root}/page/${cleanSlug}`,
            cms_form: isPublicCms ? `${root}/${cleanSlug}` : `${root}/page/${cleanSlug}`,
            category_blog: `${root}/blog/${cleanSlug}`, category_tree_hub: `${root}/kb/${cleanSlug}`,
            category_list: `${root}/docs/${cleanSlug}`, category_faq: `${root}/faq/${cleanSlug}`,
            directory_cards: `${root}/directory/${cleanSlug}`, cms_category: `${root}/category/${cleanSlug}`,
        })[targetType] || `${root}/${cleanSlug}`;
    }

    function buildPresetRouteUrl(targetType, rawRouteUrl, tierSlug) {
        const root = resolveCmsContentRoot(tierSlug);
        if (String(targetType).startsWith("cms_") && rawRouteUrl) {
            const clean = String(rawRouteUrl).replace(/^\/(?:cms|shop)(?=\/|$)/, "");
            return `${root}${clean.startsWith("/") ? clean : "/" + clean}`;
        }
        const suffix = String(rawRouteUrl || "/featured").replace(/^\/(?:cms|shop)(?=\/|$)/, "");
        return root + (suffix.startsWith("/") ? suffix : "/" + suffix);
    }

    function filterTemplatesByTargetType(targetType) {
        const sel = document.getElementById("item-editor-template-id");
        if (!sel) return;
        let currentMatches = false;
        let firstMatchVal = "";
        Array.from(sel.options || sel.children || []).forEach((opt) => {
            if (String(opt.value) === "0" || !opt.dataset?.targetType) { opt.classList?.remove("d-none"); return; }
            const matches = opt.dataset.targetType === targetType || (targetType === "module_view"
                && ["list", "detail", "form", "tree", "dashboard", "module_view"].includes(opt.dataset.targetType));
            opt.classList?.toggle("d-none", !matches);
            if ("hidden" in opt) opt.hidden = !matches;
            if (matches && !firstMatchVal) firstMatchVal = String(opt.value);
            if (matches && String(opt.value) === String(sel.value)) currentMatches = true;
        });
        if (!currentMatches && String(sel.value) !== "0") sel.value = firstMatchVal || "0";
    }

    function syncParamsVisibility(targetType) {
        const show = (id, cond) => document.getElementById(id)?.classList.toggle("d-none", !cond);
        show("menu-dest-blog-options", BLOG_PARAM_TARGETS.has(targetType));
        show("menu-dest-contact-options", targetType === "contact_card");
        show("menu-dest-search-options", targetType === "smart_search");
        show("item-editor-module-wrap", targetType === "module_view" || targetType === "directory_cards");
        filterTemplatesByTargetType(targetType);
    }
    async function loadEntities(kind) {
        const tierSlug = resolveTierSlug();
        let mod = "categories";
        if (kind === "page") mod = "cms_pages";
        else if (isCmsCapableTier(tierSlug)) mod = "cms_categories";
        const cacheKey = `${mod}:${tierSlug}`;
        if (entityCache[cacheKey]) return entityCache[cacheKey];
        try {
            const headers = { "Accept": "application/json", ...(tierSlug ? { "X-Admin-Tier": tierSlug } : {}) };
            const endpoint = `${resolveBasePath()}/api/v1/engine/${mod}?limit=100`;
            const resp = await globalThis.AmmonlyApiClient.raw(endpoint, { headers });
            if (!resp.ok) return [];
            const payload = await resp.json();
            const rows = payload?.data?.records || payload?.records || payload?.data || [];
            entityCache[cacheKey] = Array.isArray(rows) ? rows : [];
            return entityCache[cacheKey];
        } catch { return []; }
    }
    async function populateEntityPicker(kind, targetType, preselectId = "") {
        const select = document.getElementById("item-editor-entity-picker");
        const openBtn = document.getElementById("btn-menu-open-target");
        const createBtn = document.getElementById("btn-menu-create-target");
        if (!select) return;
        const tierSlug = resolveTierSlug(), basePath = resolveBasePath();
        const routeBase = kind === "page" ? `${basePath}/cms-pages` : `${basePath}/categories`;
        if (createBtn) createBtn.href = `${routeBase}/create`;
        const phLabel = kind === "page"
            ? t("— Select a CMS Page (Optional for Landing/Contact) —", "— Select a CMS Page —")
            : t("— Select a Category —", "— Select a Category —");
        select.replaceChildren(Object.assign(document.createElement("option"), { value: "", textContent: phLabel }));
        (await loadEntities(kind)).forEach((r) => {
            const lbl = String(r.title || r.category_name || r.name || `#${r.id}`), slug = String(r.slug || "");
            const opt = Object.assign(document.createElement("option"), {
                value: String(r.id), textContent: slug ? `${lbl} (/${slug})` : lbl,
            });
            Object.assign(opt.dataset, {
                label: lbl, slug, url: buildEntityRouteUrl(targetType, slug, tierSlug), editUrl: `${routeBase}/${r.id}`,
            });
            select.appendChild(opt);
        });
        if (preselectId) select.value = String(preselectId);
        syncOpenTargetButton(openBtn, select.selectedOptions?.[0]?.dataset?.editUrl || "");
    }
    function syncOpenTargetButton(openBtn, editUrl) {
        if (!openBtn) return;
        openBtn.classList.toggle("d-none", editUrl === "");
        if (editUrl) openBtn.setAttribute("href", editUrl); else openBtn.removeAttribute("href");
    }

    function applySubtypeTarget(targetType, preselectEntityId = "") {
        setVal("item-editor-target-type", targetType);
        document.querySelectorAll(".js-menu-subtype-btn").forEach((b) => {
            b.classList.toggle("active", b.dataset.targetType === targetType);
        });
        syncParamsVisibility(targetType);
        const tierSlug = resolveTierSlug();
        if (targetType === "landing_page" || targetType === "contact_card") {
            const curUrl = getVal("item-editor-route-url").trim();
            if (!curUrl) setVal("item-editor-route-url", buildEntityRouteUrl(targetType, "", tierSlug));
        }
        if (PAGE_TARGETS.has(targetType)) populateEntityPicker("page", targetType, preselectEntityId);
        else if (CAT_TARGETS.has(targetType)) populateEntityPicker("category", targetType, preselectEntityId);
    }

    function setDestMode(mode, preselectEntityId = "", explicitTargetType = "") {
        document.querySelectorAll(".js-menu-dest-btn").forEach((b) => {
            b.classList.toggle("active", b.dataset.dest === mode);
        });
        const toggleFlex = (id, on) => {
            const el = document.getElementById(id);
            el?.classList.toggle("d-none", !on);
            el?.classList.toggle("d-flex", on);
        };
        const entityModes = new Set(["page", "blog", "kb", "landing", "contact", "category"]);
        document.getElementById("menu-dest-entity-panel")?.classList.toggle("d-none", !entityModes.has(mode));
        toggleFlex("menu-dest-kb-subtypes", mode === "kb");
        toggleFlex("menu-dest-contact-subtypes", mode === "contact");
        toggleFlex("menu-dest-shop-presets", mode === "shop_view");
        document.getElementById("item-editor-module-wrap")?.classList.toggle("d-none", mode !== "module");

        const defaultTargetByMode = {
            page: "single_article", blog: "category_blog", kb: "category_tree_hub",
            landing: "landing_page", contact: "contact_card", category: "cms_category",
            module: "module_view", custom: "custom_url",
        };
        const chosenTarget = explicitTargetType || defaultTargetByMode[mode] || "";
        if (chosenTarget) applySubtypeTarget(chosenTarget, preselectEntityId);
    }

    function populateParamsFields(rawParams) {
        let map = rawParams && typeof rawParams === "object" ? rawParams : {};
        if (typeof rawParams === "string" && rawParams.trim() !== "") {
            try { map = JSON.parse(rawParams) || {}; } catch { map = {}; }
        }
        [
            ["leading-count", map.leading_count ?? 1], ["intro-count", map.intro_count ?? 6],
            ["links-count", map.links_count ?? 4], ["columns", map.columns ?? 2],
            ["subcategory-columns", map.subcategory_columns ?? ""],
            ["card-style", map.card_style || "editorial"], ["search-scope", map.search_scope || "all"],
            ["contact-phone", map.contact_phone || ""], ["contact-email", map.contact_email || ""],
            ["department-role", map.department_role || ""], ["contact-address", map.contact_address || ""],
            ["opening-hours", map.opening_hours || ""], ["company-tax-id", map.company_tax_id || ""],
        ].forEach(([k, v]) => {
            const el = document.getElementById("item-param-" + k);
            if (el && "value" in el) el.value = String(v);
        });
        [
            ["show-author", map.show_author], ["show-reading-time", map.show_reading_time],
            ["show-publish-date", map.show_publish_date], ["show-tags", map.show_tags],
            ["show-excerpt", map.show_excerpt], ["show-subcategories", map.show_subcategories],
            ["show-search-bar", map.show_search_bar],
            ["enable-vcard", map.enable_vcard], ["show-contact-form", map.show_contact_form],
        ].forEach(([k, v]) => {
            const el = document.getElementById("item-param-" + k);
            if (el && "checked" in el) el.checked = v !== false;
        });
    }

    function collectParamsJson(targetType) {
        const pChk = (k) => Boolean(document.getElementById("item-param-" + k)?.checked ?? true);
        if (BLOG_PARAM_TARGETS.has(targetType)) {
            const subRaw = Number.parseInt(getVal("item-param-subcategory-columns", ""), 10);
            const sbEl = document.getElementById("item-param-show-search-bar");
            const out = {
                leading_count: Number.parseInt(getVal("item-param-leading-count", "1"), 10) || 0,
                intro_count: Number.parseInt(getVal("item-param-intro-count", "6"), 10) || 6,
                links_count: Number.parseInt(getVal("item-param-links-count", "4"), 10) || 0,
                columns: Number.parseInt(getVal("item-param-columns", "2"), 10) || 2,
                ...(subRaw >= 1 && subRaw <= 4 ? { subcategory_columns: subRaw } : {}),
                card_style: getVal("item-param-card-style", "editorial"),
                show_author: pChk("show-author"), show_reading_time: pChk("show-reading-time"),
                show_publish_date: pChk("show-publish-date"), show_tags: pChk("show-tags"),
                show_excerpt: pChk("show-excerpt"), show_subcategories: pChk("show-subcategories"),
                ...(sbEl && "checked" in sbEl ? { show_search_bar: Boolean(sbEl.checked) } : {}),
            };
            return out;
        }
        if (targetType === "smart_search") return { search_scope: getVal("item-param-search-scope", "all") };
        if (targetType !== "contact_card") return null;
        return {
            contact_phone: getVal("item-param-contact-phone").trim(),
            contact_email: getVal("item-param-contact-email").trim(),
            department_role: getVal("item-param-department-role").trim(),
            contact_address: getVal("item-param-contact-address").trim(),
            opening_hours: getVal("item-param-opening-hours").trim(),
            company_tax_id: getVal("item-param-company-tax-id").trim(),
            enable_vcard: pChk("enable-vcard"), show_contact_form: pChk("show-contact-form"),
        };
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
            let anyMatch = (card.dataset.menuLocation || "") === loc;
            card.querySelectorAll(".menu-item-row").forEach((row) => {
                const show = (row.dataset.menuLocation || card.dataset.menuLocation || "") === loc;
                row.classList.toggle("d-none", !show);
                if (show) anyMatch = true;
            });
            card.classList.toggle("d-none", !anyMatch);
        });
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
        const grid = Object.assign(document.createElement("div"), { className: "d-flex flex-wrap gap-1" });
        icons.forEach((cls) => {
            const btn = Object.assign(document.createElement("button"), {
                type: "button", className: "btn btn-icon btn-sm btn-ghost-secondary", title: cls,
            });
            btn.setAttribute("aria-label", cls);
            const i = Object.assign(document.createElement("i"), { className: cls });
            i.setAttribute("aria-hidden", "true");
            btn.appendChild(i);
            btn.addEventListener("click", () => {
                setVal("item-editor-icon", cls);
                document.getElementById("item-editor-icon-preview")
                    ?.replaceChildren(Object.assign(document.createElement("i"), { className: `${cls} text-primary` }));
                tray.classList.add("d-none");
            });
            grid.appendChild(btn);
        });
        tray.replaceChildren(grid);
    }

    function syncFromItem(item = {}) {
        const tt = String(item.target_type || "module_view");
        populateParamsFields(item.params_json || null);
        const modeMap = {
            single_article: "page", category_blog: "blog", category_tree_hub: "kb", category_list: "kb",
            category_faq: "kb", landing_page: "landing", contact_card: "contact", directory_cards: "contact",
            cms_form: "contact", cms_category: "category", module_view: "module",
        };
        if (modeMap[tt]) return setDestMode(modeMap[tt], item.target_entity_id || "", tt);
        if (tt.startsWith("shop_") || ["featured_articles", "tagged_items", "archived_articles",
            "smart_search"].includes(tt)) {
            setDestMode("shop_view", "", "");
            return syncParamsVisibility(tt);
        }
        setDestMode("custom", "", tt);
    }

    function applyShopPreset(presetBtn) {
        const targetType = presetBtn.dataset.targetType || "cms_catalog";
        const routeUrl = buildPresetRouteUrl(targetType, presetBtn.dataset.routeUrl || "", resolveTierSlug());
        setVal("item-editor-target-type", targetType);
        setVal("item-editor-route-url", routeUrl);
        syncParamsVisibility(targetType);
        if (getVal("item-editor-label").trim() === "") setVal("item-editor-label", presetBtn.dataset.label || "");
        if (presetBtn.dataset.icon) setVal("item-editor-icon", presetBtn.dataset.icon);
    }

    function bind() {
        if (document.body?.dataset?.menuTargetPickerBound === "1") return;
        if (document.body) document.body.dataset.menuTargetPickerBound = "1";

        document.addEventListener("click", (evt) => {
            const target = evt.target instanceof Element ? evt.target : null;
            if (!target) return;
            const destBtn = target.closest(".js-menu-dest-btn");
            if (destBtn) return setDestMode(destBtn.dataset.dest || "module");
            const subBtn = target.closest(".js-menu-subtype-btn");
            if (subBtn) return applySubtypeTarget(subBtn.dataset.targetType || "category_tree_hub");
            const presetBtn = target.closest(".js-menu-shop-preset");
            if (presetBtn) return applyShopPreset(presetBtn);
            const locBtn = target.closest(".js-menu-loc-filter");
            if (locBtn) return applyLocationFilter(locBtn.dataset.loc || "");
            if (target.closest("#btn-menu-pick-icon")) toggleIconTray();
        });

        document.addEventListener("change", (evt) => {
            const el = evt.target instanceof HTMLSelectElement ? evt.target : null;
            if (!el) return;
            if (el.id === "item-editor-target-type") return syncParamsVisibility(el.value);
            if (el.id !== "item-editor-entity-picker") return;
            const opt = el.selectedOptions?.[0];
            if (!opt?.value) return syncOpenTargetButton(document.getElementById("btn-menu-open-target"), "");
            setVal("item-editor-target-entity-id", opt.value);
            const curTarget = getVal("item-editor-target-type", "single_article");
            const nextUrl = opt.dataset.slug
                ? buildEntityRouteUrl(curTarget, opt.dataset.slug, resolveTierSlug())
                : (opt.dataset.url || "");
            if (nextUrl) setVal("item-editor-route-url", nextUrl);
            if (getVal("item-editor-label").trim() === "" && opt.dataset.label) {
                setVal("item-editor-label", opt.dataset.label);
            }
            syncOpenTargetButton(document.getElementById("btn-menu-open-target"), opt.dataset.editUrl || "");
        });
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", bind);
    else bind();

    globalThis.AmmonlyMenuTargetPicker = {
        setDestMode, syncFromItem, applyLocationFilter, toggleIconTray,
        populateParamsFields, collectParamsJson, buildEntityRouteUrl, buildPresetRouteUrl,
    };
})();
