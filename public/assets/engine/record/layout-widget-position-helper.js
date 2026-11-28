/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/record/layout-widget-position-helper.js
 * @description Clean Joomla 6 searchable combobox & datalist enhancer for Plugins (`layout_widgets`).
 *              Upgrades `position_code`, `theme_name`, `display_variant`, `chrome`, `plugin_type`,
 *              and `widget_type` selects into searchable TomSelect pickers (with custom value creation
 *              where templates allow custom slots/themes) and attaches canonical `block_class` hints,
 *              without ever injecting unstyled chip rows into `.input-group` wrappers.
 */
(function () {
    const CANONICAL_POSITIONS = [
        ["customtop", "Top Announcement Banner (customtop)"],
        ["topbar", "Top Utility Bar (topbar)"],
        ["below-top", "Below Top Bar / Alerts (below-top)"],
        ["brand", "Brand Identity & Logo (brand)"],
        ["menu", "Primary Navigation Menu (menu)"],
        ["search", "Global Search Bar (search)"],
        ["header-prefs", "Header Preferences Dock (header-prefs)"],
        ["status", "Header Status & Actions (status)"],
        ["title", "Page Title Region (title)"],
        ["toolbar", "Action Toolbar (toolbar)"],
        ["breadcrumbs", "Breadcrumbs Trail (breadcrumbs)"],
        ["sidebar-left", "Left Sidebar Zone (sidebar-left)"],
        ["workspace-left", "Workspace Left Panel (workspace-left)"],
        ["sidebar-right", "Right Sidebar Zone (sidebar-right)"],
        ["sidebar-bottom", "Sidebar Bottom Dock (sidebar-bottom)"],
        ["banner", "Full-Width Banner / Hero (banner)"],
        ["top-a", "Top Content Grid A (top-a)"],
        ["top-b", "Top Content Grid B (top-b)"],
        ["top", "Top Workspace Region (top)"],
        ["cpanel", "Dashboard Control Panel (cpanel)"],
        ["main-top", "Above Main Content (main-top)"],
        ["content-main", "Main Content Zone (content-main)"],
        ["main-bottom", "Below Main Content (main-bottom)"],
        ["bottom", "Bottom Workspace Region (bottom)"],
        ["bottom-a", "Bottom Content Grid A (bottom-a)"],
        ["bottom-b", "Bottom Content Grid B (bottom-b)"],
        ["announcement-bar", "Shop: Top Announcement Bar (announcement-bar)"],
        ["hero-banner", "Shop: Hero Banner (hero-banner)"],
        ["home-top", "Shop: Homepage Above Catalog (home-top)"],
        ["home-bottom", "Shop: Homepage Below Catalog (home-bottom)"],
        ["footer", "Footer Bar (footer)"],
        ["footer-about", "Shop: Footer About Column (footer-about)"],
        ["footer-col-1", "Shop: Footer Column 1 (footer-col-1)"],
        ["footer-col-2", "Shop: Footer Column 2 (footer-col-2)"],
        ["footer-col-3", "Shop: Footer Column 3 (footer-col-3)"],
        ["footer-col-4", "Shop: Footer Column 4 (footer-col-4)"],
        ["footer-bottom", "Shop: Footer Bottom Bar (footer-bottom)"],
        ["login", "Guest Login Form Zone (login)"],
        ["login-showcase", "Guest Login Showcase Panel (login-showcase)"],
        ["mobile-header", "Mobile Top Header Actions (mobile-header)"],
        ["mobile-nav", "Mobile Bottom Navigation Dock (mobile-nav)"],
        ["debug", "Diagnostics & Companion Modals (debug)"],
    ];

    const CANONICAL_CHROMES = [
        ["inherited", "Inherited from Template Position"],
        ["raw", "Raw Output (No Wrapper)"],
        ["none", "None / Raw Output"],
        ["card", "Card Box"],
        ["sidebar_panel", "Sidebar Panel"],
        ["dock_pill", "Frameless Dock Pill"],
        ["alert_bar", "Full-Width Alert Banner"],
        ["editorial_box", "Shop: Atelier Editorial Box"],
        ["bento_tile", "Shop: Pulse Bento Tile"],
        ["wcag_frame", "WCAG 2.2 AAA Solid 2px Frame"],
        ["noCard", "Joomla Semantic noCard"],
        ["html5", "Joomla Semantic HTML5"],
    ];

    const CANONICAL_VARIANTS = [
        ["default", "Default"],
        ["auto", "Auto (Context-Aware)"],
        ["compact", "Compact"],
        ["compact_icon", "Compact Icon Only"],
        ["icon_only", "Icon Only"],
        ["logo_only", "Logo Only"],
        ["horizontal_bar", "Horizontal Top Bar"],
        ["inline_bar", "Inline Announcement Bar"],
        ["vertical_sidebar", "Vertical Sidebar Accordion"],
        ["horizontal_navbar", "Horizontal Navbar Dropdowns"],
        ["footer_links", "Inline Footer Links"],
        ["card", "Card Grid / Box"],
        ["pill", "Compact Pill"],
        ["shop_pills", "Storefront Action Pills"],
        ["form", "Full Labeled Form Control"],
        ["segmented_icons", "Segmented Icon Pill"],
        ["segmented_labeled", "Segmented Labeled Radio Group"],
        ["avatar_pill", "Avatar + Name Pill"],
        ["labeled", "Icon + Visible Label"],
        ["minimal", "Minimal"],
        ["telemetry_full", "Full System Telemetry"],
        ["wcag", "WCAG 2.2 AAA High Contrast"],
    ];

    const CANONICAL_BLOCK_CLASSES = [
        ["App\\Core\\Layout\\Domain\\Block\\CustomHtmlWidgetBlock", "Custom HTML (Core)"],
        ["App\\Modules\\Shop\\Presentation\\Block\\CustomHtmlWidgetBlock", "Custom HTML (Storefront)"],
        ["App\\Modules\\Shop\\Presentation\\Block\\HeroBannerWidgetBlock", "Storefront Hero Banner"],
        ["App\\Modules\\Shop\\Presentation\\Block\\FeaturePillarsWidgetBlock", "Storefront Trust Pillars"],
        ["App\\Modules\\Shop\\Presentation\\Block\\PromoBannerWidgetBlock", "Storefront Promo Banner"],
        ["App\\Modules\\Shop\\Presentation\\Block\\AnnouncementBarWidgetBlock", "Storefront Announcement Bar"],
        ["App\\Modules\\Menu\\Presentation\\Block\\NavigationMenuBlock", "Navigation Menu"],
        ["App\\Core\\Search\\Presentation\\Block\\GlobalSearchPluginBlock", "Global Search Bar"],
        ["App\\Core\\Translation\\Presentation\\Block\\LanguageSwitcherPluginBlock", "Language Switcher"],
        ["App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\AccessibilityControlsPluginBlock", "A11y Controls"],
        ["App\\Modules\\Shop\\Presentation\\Block\\FeaturedProductsWidgetBlock", "Featured Products"],
        ["App\\Modules\\Shop\\Presentation\\Block\\CategoriesTreeWidgetBlock", "Categories Tree"],
        ["App\\Modules\\Shop\\Presentation\\Block\\LatestArticlesWidgetBlock", "Latest Articles"],
        ["App\\Modules\\Shop\\Presentation\\Block\\NewsletterPluginBlock", "Newsletter Subscription"],
        ["App\\Modules\\Shop\\Presentation\\Block\\ContactFormPluginBlock", "Contact Form"],
        ["App\\Modules\\Calendar\\Presentation\\Block\\CalendarFilterSidebarPluginBlock", "Calendar Filter Sidebar"],
        ["App\\Modules\\Documents\\Presentation\\Block\\DocumentFoldersTreePluginBlock", "Document Folders Tree"],
        ["App\\Modules\\Map\\Presentation\\Block\\MapToolsSidebarPluginBlock", "Maps Tools & Routing Sidebar"],
        [
            "App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\WorkspaceBreadcrumbsPluginBlock",
            "Workspace Breadcrumbs & View Switcher",
        ],
    ];

    const SELECT_FIELDS = [
        { key: "position_code", allowCustom: true },
        { key: "theme_name", allowCustom: true },
        { key: "display_variant", allowCustom: true },
        { key: "chrome", allowCustom: false },
        { key: "plugin_type", allowCustom: false },
        { key: "widget_type", allowCustom: true },
    ];

    const EDITABLE_TAGS = new Set(["INPUT", "SELECT", "TEXTAREA"]);
    const GRID_FILTER_CLASSES = ["engine-filter-input", "engine-filter-select", "engine-bulk-input"];
    const IGNORED_ANCESTORS = [
        "thead", "tfoot", "table", ".engine-grid-card",
        '[id^="grid-table-"]', "#modal-bulk-edit", "#modal-customize-columns",
    ].join(", ");

    function isEditableFormField(el) {
        if (!el || !EDITABLE_TAGS.has(String(el.tagName || "").toUpperCase()) || el.disabled) {
            return false;
        }
        if (typeof el.id === "string" && el.id.startsWith("filter-")) {
            return false;
        }
        const cls = String(el.className || "").split(/\s+/);
        if (GRID_FILTER_CLASSES.some((c) => cls.includes(c) || el.classList?.contains?.(c))) {
            return false;
        }
        return !(typeof el.closest === "function" && el.closest(IGNORED_ANCESTORS));
    }

    function findInput(root, key) {
        const selector = `[name="${key}"], [name="record[${key}]"], #field-${key}`;
        const candidates = typeof root.querySelectorAll === "function"
            ? Array.from(root.querySelectorAll(selector))
            : [root.querySelector?.(selector)];
        return candidates.find((el) => isEditableFormField(el)) || null;
    }

    function attachDatalist(input, listId, entries) {
        if (!input || input.tagName !== "INPUT") return;
        let datalist = document.getElementById(listId);
        if (!datalist) {
            datalist = document.createElement("datalist");
            datalist.id = listId;
            for (const [val, label] of entries) {
                const opt = document.createElement("option");
                opt.value = val;
                opt.label = label;
                datalist.appendChild(opt);
            }
            document.body?.appendChild(datalist);
        }
        input.setAttribute("list", listId);
    }

    function enhanceSelectControl(selectEl, allowCustom) {
        if (!selectEl || selectEl.tagName !== "SELECT") return;
        if (selectEl.tomselect || selectEl.dataset?.tsInitialized === "1") return;
        if (typeof globalThis.TomSelect !== "function") return;
        selectEl.dataset.tsInitialized = "1";
        try {
            const isRequired = Boolean(selectEl.required || selectEl.getAttribute?.("required") !== null);
            selectEl._ammonlyTomSelect = new globalThis.TomSelect(selectEl, {
                maxItems: 1,
                create: allowCustom,
                persist: false,
                allowEmptyOption: !isRequired,
                dropdownParent: "body",
                searchField: ["text", "value"],
            });
        } catch (err) {
            globalThis.console?.warn?.("[layout-widget-position-helper] TomSelect init skipped:", err);
        }
    }

    function isLayoutWidgetsFormContext(root) {
        const form = root.querySelector?.("#record-form, #record-modal-form");
        const modAttr = String(form?.dataset?.module || form?.getAttribute?.("action") || "");
        if (modAttr.includes("layout_widgets") || modAttr.includes("widgets-layout")) return true;
        return Boolean(findInput(root, "position_code") && findInput(root, "block_class"));
    }

    function initLayoutWidgetPositionHelper(root) {
        const scope = root || document;
        if (!isLayoutWidgetsFormContext(scope)) return;

        const posEl = findInput(scope, "position_code");
        const chromeEl = findInput(scope, "chrome");
        const variantEl = findInput(scope, "display_variant");
        const blockEl = findInput(scope, "block_class");

        attachDatalist(posEl, "ammonly-joomla-positions-datalist", CANONICAL_POSITIONS);
        attachDatalist(chromeEl, "ammonly-joomla-chromes-datalist", CANONICAL_CHROMES);
        attachDatalist(variantEl, "ammonly-joomla-variants-datalist", CANONICAL_VARIANTS);
        attachDatalist(blockEl, "ammonly-joomla-blocks-datalist", CANONICAL_BLOCK_CLASSES);

        for (const cfg of SELECT_FIELDS) {
            const sel = findInput(scope, cfg.key);
            if (sel && sel.tagName === "SELECT") {
                enhanceSelectControl(sel, cfg.allowCustom);
            }
        }
        if (posEl) posEl.dataset.joomlaPosBound = "1";
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => initLayoutWidgetPositionHelper(document));
    } else {
        initLayoutWidgetPositionHelper(document);
    }
    document.addEventListener("htmx:afterSwap", (evt) => initLayoutWidgetPositionHelper(evt.target || document));
    document.addEventListener("shown.bs.modal", (evt) => initLayoutWidgetPositionHelper(evt.target || document));

    globalThis.AmmonlyLayoutWidgetPositionHelper = { initLayoutWidgetPositionHelper };
})();
