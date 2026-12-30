/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/record/layout-widget-position-helper.js
 * @description Searchable combobox & datalist enhancer for Plugins (`layout_widgets`).
 *              Upgrades `position_code`, `theme_name`, `display_variant`, `chrome`, `plugin_type`,
 *              and `widget_type` selects into searchable TomSelect pickers (with custom value creation
 *              where templates allow custom slots/themes) and attaches canonical `block_class` hints,
 *              without ever injecting unstyled chip rows into `.input-group` wrappers.
 */
(function () {
    const CANONICAL_POSITIONS = [
        ["head-scripts", "Document <head> Scripts & Tags (head-scripts)"],
        ["body-start", "Document <body> Start / Noscript (body-start)"],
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
        ["topbar-end", "Shop: Top Utility Bar Right (topbar-end)"],
        ["hero", "Shop: Layout Hero Stage (hero)"],
        ["hero-banner", "Shop: Hero Banner (hero-banner)"],
        ["home-top", "Shop: Homepage Above Catalog (home-top)"],
        ["home-main", "Shop: Homepage Main Zone (home-main)"],
        ["home-bottom", "Shop: Homepage Below Catalog (home-bottom)"],
        ["content-top", "Above Page Content Body (content-top)"],
        ["content-bottom", "Below Page Content Body (content-bottom)"],
        ["category-bottom", "Shop: Category Listing Bottom (category-bottom)"],
        ["categories-bottom", "Shop: All Categories Directory Bottom (categories-bottom)"],
        ["product-below-buybox", "Shop: Below Product Buy-Box (product-below-buybox)"],
        ["product-bottom", "Shop: Product Detail Bottom (product-bottom)"],
        ["services-bottom", "Shop: Services Listing Bottom (services-bottom)"],
        ["cart-top", "Shop: Cart Above Items (cart-top)"],
        ["cart-cross-sell", "Shop: Cart Cross-Sell Zone (cart-cross-sell)"],
        ["cart-sidebar", "Shop: Cart Summary Sidebar (cart-sidebar)"],
        ["checkout-top", "Shop: Checkout Header Zone (checkout-top)"],
        ["checkout-sidebar", "Shop: Checkout Summary Sidebar (checkout-sidebar)"],
        ["checkout-trust-badges", "Shop: Checkout Trust Badges (checkout-trust-badges)"],
        ["order-confirmation-bottom", "Shop: Order Confirmation Bottom (order-confirmation-bottom)"],
        ["footer", "Footer Bar (footer)"],
        ["footer-about", "Shop: Footer About Column (footer-about)"],
        ["footer-col-1", "Shop: Footer Column 1 (footer-col-1)"],
        ["footer-col-2", "Shop: Footer Column 2 (footer-col-2)"],
        ["footer-col-3", "Shop: Footer Column 3 (footer-col-3)"],
        ["footer-col-4", "Shop: Footer Column 4 (footer-col-4)"],
        ["footer-bottom", "Shop: Footer Bottom Bar (footer-bottom)"],
        ["login", "Guest Login Form Zone (login)"],
        ["login-showcase", "Guest Login Showcase Panel (login-showcase)"],
        ["auth-main", "Authentication Main Form Slot (auth-main)"],
        ["mobile-header", "Mobile Top Header Actions (mobile-header)"],
        ["mobile-nav", "Mobile Bottom Navigation Dock (mobile-nav)"],
        ["mobile-bottom", "Shop: Mobile Bottom Slot (mobile-bottom)"],
        ["menu-promo", "Shop: Mega-Menu Promo Card (menu-promo)"],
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
        ["noCard", "Semantic Container (noCard)"],
        ["html5", "Semantic HTML5"],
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
        ["kb_sidebar", "Knowledge Base Category Sidebar"],
        ["docs_sidebar", "Documentation Tree + Articles Sidebar"],
        ["tiles", "Category Visual Tiles"],
        ["cards", "Editorial Cards Grid"],
        ["cards_only", "Pricing Plan Cards Only"],
        ["matrix_only", "Comparison Matrix Table Only"],
        ["clean_commerce", "Hero: Clean Commerce"],
        ["orbital_3d", "Hero: Orbital Pro"],
        ["editorial_lookbook", "Hero: Editorial Lookbook"],
        ["bento_mosaic", "Hero: Bento Mosaic"],
        ["wcag_clean", "Hero: WCAG High Contrast"],
        ["slider", "Interactive Multi-Slide Carousel"],
        ["usp_bar", "Horizontal USP Strip"],
        ["split", "50/50 Split Banner"],
        ["reversed", "Reversed 50/50 Split"],
        ["carousel", "Horizontal Scroll Carousel"],
        ["grid", "Multi-Column Grid"],
        ["banner", "Full-Width Promo Strip"],
        ["footer_form", "Compact Footer Subscription Form"],
        ["inline", "Inline Horizontal Bar"],
        ["announcement_bar", "Top Announcement Bar Variant"],
        ["support_hotline", "Support Hotline Callout"],
        ["trust_badges", "Checkout Trust & Payment Badges"],
        ["compact_ssl", "Compact SSL Security Badge"],
        ["post_order_help", "Post-Order Assistance Box"],
        ["cross_sell", "Complementary Products Cross-Sell"],
    ];

    const CANONICAL_BLOCK_CLASSES = [
        ["App\\Plugins\\Content\\CustomHtml\\Presentation\\Block\\CustomHtmlWidgetBlock", "Custom HTML"],
        ["App\\Plugins\\Content\\HeroBanner\\Presentation\\Block\\HeroBannerWidgetBlock", "Storefront Hero Banner"],
        ["App\\Plugins\\Content\\FeaturePillars\\Presentation\\Block\\FeaturePillarsWidgetBlock", "Trust Pillars"],
        ["App\\Plugins\\Content\\PromoBanner\\Presentation\\Block\\PromoBannerWidgetBlock", "Promo Banner"],
        ["App\\Plugins\\Content\\AnnouncementBar\\Presentation\\Block\\AnnouncementBarWidgetBlock", "Announcement Bar"],
        ["App\\Plugins\\Navigation\\NavigationMenu\\Presentation\\Block\\NavigationMenuBlock", "Navigation Menu"],
        ["App\\Plugins\\Shell\\GlobalSearch\\Presentation\\Block\\GlobalSearchPluginBlock", "Global Search Bar"],
        [
            "App\\Plugins\\Shell\\LanguageSwitcher\\Presentation\\Block\\LanguageSwitcherPluginBlock",
            "Language Switcher",
        ],
        [
            "App\\Plugins\\Shell\\AccessibilityControls\\Presentation\\Block\\AccessibilityControlsPluginBlock",
            "A11y Controls",
        ],
        [
            "App\\Plugins\\Commerce\\FeaturedProducts\\Presentation\\Block\\FeaturedProductsWidgetBlock",
            "Featured Products",
        ],
        [
            "App\\Plugins\\Navigation\\CategoriesTree\\Presentation\\Block\\CategoriesTreeWidgetBlock",
            "Categories Tree",
        ],
        [
            "App\\Plugins\\Commerce\\PricingComparison\\Presentation\\Block\\PricingComparisonWidgetBlock",
            "Pricing & Plan Comparison Matrix",
        ],
        [
            "App\\Plugins\\Content\\LatestArticles\\Presentation\\Block\\LatestArticlesWidgetBlock",
            "Latest Articles",
        ],
        ["App\\Plugins\\Forms\\Newsletter\\Presentation\\Block\\NewsletterPluginBlock", "Newsletter Subscription"],
        ["App\\Plugins\\Forms\\ContactForm\\Presentation\\Block\\ContactFormPluginBlock", "Contact Form"],
        ["App\\Plugins\\Seo\\GoogleTag\\Presentation\\Block\\GoogleTagPluginBlock", "Google Tag / Tag Manager"],
        [
            "App\\Plugins\\Workspace\\CalendarFilterSidebar\\Presentation\\Block\\CalendarFilterSidebarPluginBlock",
            "Calendar Filter Sidebar",
        ],
        [
            "App\\Plugins\\Workspace\\DocumentFoldersTree\\Presentation\\Block\\DocumentFoldersTreePluginBlock",
            "Document Folders Tree",
        ],
        [
            "App\\Plugins\\Workspace\\MapToolsSidebar\\Presentation\\Block\\MapToolsSidebarPluginBlock",
            "Maps Tools & Routing Sidebar",
        ],
        [
            "App\\Plugins\\Navigation\\WorkspaceBreadcrumbs\\Presentation\\Block\\WorkspaceBreadcrumbsPluginBlock",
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

    function setFieldValue(el, val) {
        if (!el) return;
        el.value = val;
        if (el.tomselect?.setValue) {
            el.tomselect.addOption?.({ value: val, text: val });
            el.tomselect.setValue(val, true);
        }
    }

    function bindWidgetTypeAutoPresets(scope) {
        const typeEl = findInput(scope, "widget_type");
        if (!typeEl || typeEl.dataset?.widgetPresetBound === "1") return;
        typeEl.dataset.widgetPresetBound = "1";
        typeEl.addEventListener("change", () => {
            if (String(typeEl.value || "").trim().toLowerCase() !== "google_tag") return;
            setFieldValue(findInput(scope, "position_code"), "head-scripts");
            setFieldValue(findInput(scope, "chrome"), "raw");
            setFieldValue(findInput(scope, "plugin_type"), "seo");
            setFieldValue(findInput(scope, "view_access"), "guest");
            setFieldValue(
                findInput(scope, "block_class"),
                "App\\Plugins\\Seo\\GoogleTag\\Presentation\\Block\\GoogleTagPluginBlock"
            );
            const showTitleEl = findInput(scope, "show_title");
            if (showTitleEl && "checked" in showTitleEl) showTitleEl.checked = false;
        });
    }

    function initLayoutWidgetPositionHelper(root) {
        const scope = root || document;
        if (!isLayoutWidgetsFormContext(scope)) return;

        const posEl = findInput(scope, "position_code");
        const chromeEl = findInput(scope, "chrome");
        const variantEl = findInput(scope, "display_variant");
        const blockEl = findInput(scope, "block_class");

        attachDatalist(posEl, "ammonly-layout-positions-datalist", CANONICAL_POSITIONS);
        attachDatalist(chromeEl, "ammonly-layout-chromes-datalist", CANONICAL_CHROMES);
        attachDatalist(variantEl, "ammonly-layout-variants-datalist", CANONICAL_VARIANTS);
        attachDatalist(blockEl, "ammonly-layout-blocks-datalist", CANONICAL_BLOCK_CLASSES);

        for (const cfg of SELECT_FIELDS) {
            const sel = findInput(scope, cfg.key);
            if (sel && sel.tagName === "SELECT") {
                enhanceSelectControl(sel, cfg.allowCustom);
            }
        }
        bindWidgetTypeAutoPresets(scope);
        if (posEl) posEl.dataset.layoutPosBound = "1";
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
