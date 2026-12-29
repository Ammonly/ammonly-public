/**
 * @file public/assets/modules/templates/cms-theme-studio-controls.js
 * @description Pure controls & serialization helper for Storefront Theme Studio (`#1080`):
 *   color normalization, local favicon validation, accessible Move Up / Move Down homepage
 *   section ordering (WCAG 2.5.7), field hydration, preview URLs, and save payload assembly.
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    "use strict";

    const HEX_RE = /^#[0-9a-fA-F]{3,8}$/;
    const FAVICON_RE = /^\/[\w./-]{1,245}\.(?:ico|png|svg|webp)$/i;
    const SWATCH_HEX = {
        primary: "#206bc4", blue: "#206bc4", success: "#2fb344", green: "#2fb344",
        warning: "#f59f00", orange: "#f59f00", danger: "#d63939", red: "#d63939",
        info: "#4299e1", cyan: "#17a2b8", indigo: "#4263eb", purple: "#ae3ec9",
        pink: "#d6336c", teal: "#0ca678", secondary: "#6c757d", gray: "#6c757d",
    };

    const HOME_SECTION_META = [
        { key: "hero", i18n: "sf_studio_sec_hero", fallback: "Hero Banner" },
        { key: "pillars", i18n: "sf_studio_sec_pillars", fallback: "Value Pillars / USP Bar" },
        { key: "quick_categories", i18n: "sf_studio_sec_quick_categories", fallback: "Quick Categories Strip" },
        { key: "merchandising_tabs", i18n: "sf_studio_sec_merchandising_tabs", fallback: "Merchandising Product Tabs" },
        { key: "categories", i18n: "sf_studio_sec_categories", fallback: "Categories Grid" },
        { key: "services", i18n: "sf_studio_sec_services", fallback: "Services Showcase" },
        { key: "brands", i18n: "sf_studio_sec_brands", fallback: "Brands & Manufacturers" },
        { key: "articles", i18n: "sf_studio_sec_articles", fallback: "Articles & Guides" },
        { key: "newsletter", i18n: "sf_studio_sec_newsletter", fallback: "Newsletter Banner" },
    ];
    const ALLOWED_SECTION_KEYS = new Set(HOME_SECTION_META.map((m) => m.key));
    const LEGACY_CONTAINER_MAP = {
        "container-lg": "standard", "container-xl": "wide", "container-fluid": "full",
    };
    const CONTAINER_TO_COL = {
        standard: "container-lg", wide: "container-xl", full: "container-fluid",
    };

    const t = (key, fallback = key) => {
        const translated = globalThis.AmmonlyUtils?.t?.(key);
        return translated && translated !== key ? translated : fallback;
    };
    const makeEl = (tag, props = {}) => Object.assign(document.createElement(tag), props);

    /**
     * Normalizes hex or Tabler swatch color to `#rrggbb`, returning `fallback` when invalid.
     */
    function toHex(val, fallback) {
        const s = String(val || "").trim().toLowerCase();
        if (SWATCH_HEX[s]) return SWATCH_HEX[s];
        if (/^#[0-9a-f]{3}$/.test(s)) return `#${s[1]}${s[1]}${s[2]}${s[2]}${s[3]}${s[3]}`;
        return HEX_RE.test(s) ? s.slice(0, 7) : fallback;
    }

    /**
     * Normalizes an optional hex color input; returns empty string when unset or invalid.
     */
    function toOptionalHex(val) {
        const raw = String(val || "").trim();
        return raw === "" ? "" : toHex(raw, "");
    }

    /**
     * Safely parses a JSON object string into a plain dictionary.
     */
    function parseJson(raw) {
        try {
            const p = JSON.parse(String(raw || "{}"));
            return p && typeof p === "object" && !Array.isArray(p) ? p : {};
        } catch {
            return {};
        }
    }

    /**
     * Validates a local relative favicon path (rejects external URLs, `//`, `..`, and non-icon files).
     */
    function validateFaviconPath(raw) {
        const clean = String(raw || "").trim();
        if (clean === "") return { valid: true, value: "" };
        if (clean.startsWith("//") || clean.includes("..") || clean.includes("\\") || !FAVICON_RE.test(clean)) {
            return { valid: false, value: clean };
        }
        return { valid: true, value: clean };
    }

    /**
     * Normalizes saved `home_sections_order` into a full ordered list of `{ key, visible }`.
     */
    function normalizeHomeSections(raw) {
        const seen = new Set();
        const result = [];
        if (Array.isArray(raw)) {
            raw.forEach((entry) => {
                const key = typeof entry === "string"
                    ? entry.trim().toLowerCase()
                    : String(entry?.key || "").trim().toLowerCase();
                if (!key || seen.has(key) || !ALLOWED_SECTION_KEYS.has(key)) return;
                seen.add(key);
                const visible = typeof entry === "string" ? true : entry?.visible !== false;
                result.push({ key, visible });
            });
        }
        HOME_SECTION_META.forEach((meta) => {
            if (!seen.has(meta.key)) result.push({ key: meta.key, visible: true });
        });
        return result;
    }

    function getSectionLabel(key) {
        const meta = HOME_SECTION_META.find((m) => m.key === key);
        return meta ? t(meta.i18n, meta.fallback) : key;
    }

    /**
     * Renders accessible Move Up / Move Down + visibility rows (WCAG 2.5.7 drag alternative).
     */
    function renderHomeSectionsList(container, sections, onChange) {
        if (!container) return;
        container.replaceChildren();
        const upBase = t("sf_studio_move_up", "Move up");
        const downBase = t("sf_studio_move_down", "Move down");

        sections.forEach((sec, idx) => {
            const labelTxt = getSectionLabel(sec.key);
            const row = makeEl("div", {
                className: `sf-studio-section-row ${sec.visible ? "" : "is-hidden-section"}`,
                role: "listitem",
            });
            row.setAttribute("data-section-key", sec.key);

            const chkId = `sf-sec-vis-${sec.key}`;
            const label = makeEl("label", { className: "sf-studio-section-check small", htmlFor: chkId });
            const cb = makeEl("input", {
                type: "checkbox", id: chkId, className: "form-check-input m-0", checked: Boolean(sec.visible),
            });
            cb.addEventListener("change", () => {
                sections[idx].visible = Boolean(cb.checked);
                renderHomeSectionsList(container, sections, onChange);
                onChange(sections, false);
            });
            label.append(cb, makeEl("span", { className: "text-truncate", textContent: labelTxt }));

            const actions = makeEl("div", { className: "sf-studio-section-actions" });
            const upBtn = makeEl("button", {
                type: "button", className: "btn btn-sm btn-outline-secondary sf-studio-move-btn",
                disabled: idx === 0, title: `${upBase}: ${labelTxt}`,
            });
            upBtn.setAttribute("aria-label", `${upBase}: ${labelTxt}`);
            upBtn.setAttribute("data-move-dir", "up");
            upBtn.appendChild(makeEl("i", { className: "bi bi-arrow-up" }));
            upBtn.addEventListener("click", () => {
                if (idx <= 0) return;
                const tmp = sections[idx - 1];
                sections[idx - 1] = sections[idx];
                sections[idx] = tmp;
                renderHomeSectionsList(container, sections, onChange);
                onChange(sections, true);
            });

            const downBtn = makeEl("button", {
                type: "button", className: "btn btn-sm btn-outline-secondary sf-studio-move-btn",
                disabled: idx === sections.length - 1, title: `${downBase}: ${labelTxt}`,
            });
            downBtn.setAttribute("aria-label", `${downBase}: ${labelTxt}`);
            downBtn.setAttribute("data-move-dir", "down");
            downBtn.appendChild(makeEl("i", { className: "bi bi-arrow-down" }));
            downBtn.addEventListener("click", () => {
                if (idx >= sections.length - 1) return;
                const tmp = sections[idx + 1];
                sections[idx + 1] = sections[idx];
                sections[idx] = tmp;
                renderHomeSectionsList(container, sections, onChange);
                onChange(sections, true);
            });

            actions.append(upBtn, downBtn);
            row.append(label, actions);
            container.appendChild(row);
        });
    }

    function normalizeMode(raw) {
        return raw === "dark" || raw === "auto" ? raw : "light";
    }

    function normalizeContainer(raw) {
        const s = String(raw || "").trim().toLowerCase();
        if (s === "standard" || s === "wide" || s === "full") return s;
        return LEGACY_CONTAINER_MAP[s] || "wide";
    }

    const readVal = (el, id, fallback = "") => el(id)?.value || fallback;

    function resolveInitialFontBody(cfg, baseFont) {
        if (cfg.font_body) return cfg.font_body;
        return baseFont === "serif" ? "sans" : baseFont;
    }

    function buildColorFieldMap(cur, cfg) {
        const pHex = toHex(cur.color_primary, "#0284c7");
        const aHex = toHex(cur.color_accent, "#38bdf8");
        const pDark = toOptionalHex(cfg.color_primary_dark);
        const canvas = toOptionalHex(cfg.color_canvas);
        const surface = toOptionalHex(cfg.color_surface);
        return {
            "sf-cust-name": cur.name || "",
            "sf-cust-primary": pHex, "sf-cust-primary-picker": pHex,
            "sf-cust-accent": aHex, "sf-cust-accent-picker": aHex,
            "sf-cust-primary-dark": pDark, "sf-cust-primary-dark-picker": pDark || "#38bdf8",
            "sf-cust-canvas": canvas, "sf-cust-canvas-picker": canvas || "#f7f8fa",
            "sf-cust-surface": surface, "sf-cust-surface-picker": surface || "#ffffff",
        };
    }

    function buildLayoutFieldMap(cur, cfg) {
        const baseFont = cur.font_family || cfg.font_family || "sans";
        const heroRaw = String(cfg.hero_variant || "clean_commerce");
        const cardRaw = String(cfg.card_variant || "clean_commerce");
        return {
            "sf-cust-mode": normalizeMode(cfg.theme_mode),
            "sf-cust-font": baseFont,
            "sf-cust-font-heading": cfg.font_heading || baseFont,
            "sf-cust-font-body": resolveInitialFontBody(cfg, baseFont),
            "sf-cust-radius": cfg.radius_scale || "rounded",
            "sf-cust-density": cfg.density || "comfortable",
            "sf-cust-btn-style": cfg.button_style || "solid",
            "sf-cust-container": normalizeContainer(cfg.container_size || cur.container_width),
            "sf-cust-header": cur.header_variant || cfg.header_variant || "sticky",
            "sf-cust-hero": heroRaw === "orbital_3d" ? "clean_commerce" : heroRaw,
            "sf-cust-cards": cardRaw === "glass_tech" ? "clean_commerce" : cardRaw,
            "sf-cust-footer": cfg.footer_variant || "columns_card",
            "sf-cust-chrome": cfg.default_chrome || "inherited",
            "sf-cust-topbar": cfg.show_topbar !== false,
            "sf-cust-footer-vis": cfg.show_footer !== false,
            "sf-cust-favicon": String(cfg.favicon_url || ""),
        };
    }

    /**
     * Hydrates all Style, Layout, and Elements inputs from a normalized theme record.
     */
    function populateAllFields(el, cur) {
        const cfg = parseJson(cur.style_config_json);
        const titleEl = el("sf-studio-active-title");
        const pkgEl = el("sf-studio-active-pkg");
        if (titleEl) titleEl.textContent = cur.name || cur.code;
        if (pkgEl) pkgEl.textContent = cur.package_code || "custom";

        const fields = Object.assign(buildColorFieldMap(cur, cfg), buildLayoutFieldMap(cur, cfg));
        Object.entries(fields).forEach(([id, val]) => {
            const target = el(id);
            if (target) target[typeof val === "boolean" ? "checked" : "value"] = val;
        });

        return normalizeHomeSections(cfg.home_sections_order);
    }

    function appendOptionalColorParams(params, el) {
        [
            ["preview_primary_dark", "sf-cust-primary-dark"],
            ["preview_canvas", "sf-cust-canvas"],
            ["preview_surface", "sf-cust-surface"],
        ].forEach(([qKey, id]) => {
            const hex = toOptionalHex(el(id)?.value);
            if (hex) params.set(qKey, hex);
        });
    }

    function resolveCmsPreviewHome() {
        const b = globalThis.AmmonlyUtils?.resolveTierBasePath?.("cms", "/cms");
        return (typeof b === "string" ? b : "/cms") || "/";
    }

    /**
     * Builds the HMAC-signed storefront preview iframe URL reflecting all active controls.
     */
    function buildPreviewUrl(el, cur, pvToken, includeToken = true) {
        const cmsHome = resolveCmsPreviewHome();
        if (!cur) return cmsHome;
        const bodyFont = readVal(el, "sf-cust-font-body", readVal(el, "sf-cust-font", "sans"));
        const params = new globalThis.URLSearchParams({
            template_style: String(cur.id),
            theme_mode: normalizeMode(readVal(el, "sf-cust-mode", "light")),
            preview_primary: readVal(el, "sf-cust-primary"),
            preview_accent: readVal(el, "sf-cust-accent"),
            preview_font: bodyFont,
            preview_font_heading: readVal(el, "sf-cust-font-heading", bodyFont),
            preview_font_body: bodyFont,
            preview_radius: readVal(el, "sf-cust-radius", "rounded"),
            preview_density: readVal(el, "sf-cust-density", "comfortable"),
            preview_btn_style: readVal(el, "sf-cust-btn-style", "solid"),
            preview_container: readVal(el, "sf-cust-container", "wide"),
            preview_header: readVal(el, "sf-cust-header", "sticky"),
            preview_hero: readVal(el, "sf-cust-hero", "clean_commerce"),
            preview_cards: readVal(el, "sf-cust-cards", "clean_commerce"),
            preview_footer: readVal(el, "sf-cust-footer", "columns_card"),
            preview_chrome: readVal(el, "sf-cust-chrome", "inherited"),
            preview_topbar: el("sf-cust-topbar")?.checked ? "1" : "0",
            preview_show_footer: el("sf-cust-footer-vis")?.checked ? "1" : "0",
        });
        appendOptionalColorParams(params, el);
        if (cur.code) params.set("shop_theme", String(cur.code));
        if (includeToken && pvToken) params.set("pv_token", pvToken);
        return `${cmsHome}?${params.toString()}`;
    }

    function applyOptionalStyleFields(cfg, el) {
        [
            ["color_primary_dark", toOptionalHex(el("sf-cust-primary-dark")?.value)],
            ["color_canvas", toOptionalHex(el("sf-cust-canvas")?.value)],
            ["color_surface", toOptionalHex(el("sf-cust-surface")?.value)],
        ].forEach(([key, val]) => {
            if (val) cfg[key] = val;
            else delete cfg[key];
        });
        const favCheck = validateFaviconPath(el("sf-cust-favicon")?.value);
        if (favCheck.valid && favCheck.value) cfg.favicon_url = favCheck.value;
        else delete cfg.favicon_url;
    }

    /**
     * Assembles the `PUT`/`POST` payload for `view_templates` including all normalized `style_config` keys.
     */
    function buildPersistPayload(el, cur, homeSections) {
        const cfg = parseJson(cur.style_config_json);
        const bodyFont = readVal(el, "sf-cust-font-body", readVal(el, "sf-cust-font", "sans"));
        const containerSize = normalizeContainer(readVal(el, "sf-cust-container", "wide"));
        Object.assign(cfg, {
            theme_mode: normalizeMode(readVal(el, "sf-cust-mode", "light")),
            font_heading: readVal(el, "sf-cust-font-heading", bodyFont),
            font_body: bodyFont,
            radius_scale: readVal(el, "sf-cust-radius", "rounded"),
            density: readVal(el, "sf-cust-density", "comfortable"),
            button_style: readVal(el, "sf-cust-btn-style", "solid"),
            container_size: containerSize,
            header_variant: readVal(el, "sf-cust-header", "sticky"),
            hero_variant: readVal(el, "sf-cust-hero", "clean_commerce"),
            card_variant: readVal(el, "sf-cust-cards", "clean_commerce"),
            footer_variant: readVal(el, "sf-cust-footer", "columns_card"),
            default_chrome: readVal(el, "sf-cust-chrome", "inherited"),
            show_topbar: Boolean(el("sf-cust-topbar")?.checked),
            show_footer: Boolean(el("sf-cust-footer-vis")?.checked),
            home_sections_order: normalizeHomeSections(homeSections),
        });
        applyOptionalStyleFields(cfg, el);

        return {
            name: readVal(el, "sf-cust-name", cur.name),
            color_primary: toHex(readVal(el, "sf-cust-primary"), "#0284c7"),
            color_accent: toHex(readVal(el, "sf-cust-accent"), "#38bdf8"),
            font_family: ["sans", "serif", "display", "mono"].includes(bodyFont) ? bodyFont : "sans",
            header_variant: cfg.header_variant,
            container_width: CONTAINER_TO_COL[containerSize] || "container-xl",
            style_config_json: JSON.stringify(cfg),
        };
    }

    globalThis.AmmonlyStorefrontThemeStudioControls = {
        HEX_RE,
        HOME_SECTION_META,
        toHex,
        toOptionalHex,
        parseJson,
        validateFaviconPath,
        normalizeHomeSections,
        renderHomeSectionsList,
        populateAllFields,
        buildPreviewUrl,
        buildPersistPayload,
    };
})();
