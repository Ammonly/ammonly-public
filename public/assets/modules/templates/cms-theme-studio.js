/**
 * @file public/assets/modules/templates/cms-theme-studio.js
 * @description Storefront Theme Studio (`#1080` `view_templates`): visual SVG theme thumbnail gallery,
 *   1-click exclusive default switching, expanded Style/Layout/Elements controls, style duplication,
 *   and live HMAC-signed responsive storefront preview.
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    "use strict";

    const VIEWPORT_BADGES = { desktop: "100%", tablet: "768px", mobile: "390px" };
    const COLOR_PAIRS = [
        ["sf-cust-primary-picker", "sf-cust-primary", "#0284c7"],
        ["sf-cust-accent-picker", "sf-cust-accent", "#38bdf8"],
        ["sf-cust-primary-dark-picker", "sf-cust-primary-dark", "#38bdf8"],
        ["sf-cust-canvas-picker", "sf-cust-canvas", "#f7f8fa"],
        ["sf-cust-surface-picker", "sf-cust-surface", "#ffffff"],
    ];
    const LIVE_CHANGE_IDS = [
        "sf-cust-font", "sf-cust-font-heading", "sf-cust-font-body", "sf-cust-mode",
        "sf-cust-radius", "sf-cust-density", "sf-cust-btn-style", "sf-cust-container",
        "sf-cust-header", "sf-cust-hero", "sf-cust-cards", "sf-cust-footer",
        "sf-cust-chrome", "sf-cust-topbar", "sf-cust-footer-vis",
    ];

    const ctrl = () => globalThis.AmmonlyStorefrontThemeStudioControls || {};
    const buildThumb = (theme) => globalThis.AmmonlyStorefrontThemeStudioThumb?.buildThemeThumbnailSvg?.(theme)
        || document.createElement("div");
    const t = (key, fallback = key) => {
        const translated = globalThis.AmmonlyUtils?.t?.(key);
        return translated && translated !== key ? translated : fallback;
    };
    const unwrapVal = (v) => (v && typeof v === "object" && "raw" in v ? v.raw : v);
    const makeEl = (tag, props = {}) => Object.assign(document.createElement(tag), props);
    const normalizeThemeRecord = (raw) => {
        if (!raw || typeof raw !== "object") return {};
        const out = {};
        Object.entries(raw).forEach(([k, v]) => { out[k] = unwrapVal(v); });
        return out;
    };
    const readCsrf = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";

    async function apiJson(url, method = "GET", body = null, tier = "") {
        const opts = {
            method, credentials: "same-origin",
            ...(tier ? { tier } : {}),
            headers: { Accept: "application/json", "X-CSRF-Token": readCsrf() },
        };
        if (body !== null) {
            opts.headers["Content-Type"] = "application/json";
            opts.body = JSON.stringify(body);
        }
        const res = await globalThis.AmmonlyApiClient.raw(url, opts);
        const json = await res.json().catch(() => ({}));
        return { ok: res.ok, status: res.status, data: json?.data ?? json };
    }

    function resolveApiBase(board) {
        const rawPath = "/api/v1/engine/view_templates";
        if (board.dataset.basePath !== undefined) {
            return `${String(board.dataset.basePath).replace(/\/+$/, "")}${rawPath}`;
        }
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(rawPath);
        }
        return `/${board.dataset.apiTier || "panel"}${rawPath}`;
    }

    function extractRecordList(payload) {
        if (Array.isArray(payload?.records)) return payload.records;
        if (Array.isArray(payload?.items)) return payload.items;
        return Array.isArray(payload) ? payload : [];
    }

    function buildGalleryCard(item, activeId, onSelect, onSetDefault) {
        const toHexFn = ctrl().toHex || ((v, fb) => v || fb);
        const isSel = Number(item.id) === activeId;
        const isDef = Number(item.is_default) === 1 || item.is_default === true;
        const col = makeEl("div", { className: "col-12 col-sm-6 col-xl-3", role: "listitem" });
        const card = makeEl("div", {
            className: `card h-100 sf-studio-card overflow-hidden ${isSel ? "is-selected" : ""}`,
        });
        const body = makeEl("div", { className: "card-body p-2.5 d-flex flex-column gap-2" });
        const top = makeEl("div", { className: "d-flex align-items-start justify-content-between gap-2" });
        const badgeCls = isDef ? "badge bg-yellow-lt text-yellow flex-shrink-0" : "badge bg-secondary-lt flex-shrink-0";
        const badgeTxt = isDef ? `★ ${t("Default")}` : (item.font_family || "sans");
        top.append(
            makeEl("div", { className: "fw-bold small text-truncate", textContent: item.name || item.code }),
            makeEl("span", { className: badgeCls, textContent: badgeTxt })
        );
        const swatches = makeEl("div", { className: "d-flex align-items-center gap-1" });
        [toHexFn(item.color_primary, "#0284c7"), toHexFn(item.color_accent, "#38bdf8")].forEach((hex) => {
            const sw = makeEl("span", { className: "sf-studio-swatch" });
            sw.style.backgroundColor = hex;
            swatches.appendChild(sw);
        });
        const actions = makeEl("div", { className: "d-flex gap-1 flex-wrap" });
        if (!isDef) {
            const defBtn = makeEl("button", {
                type: "button", className: "btn btn-sm btn-outline-warning py-0.5 px-2 extra-small",
                textContent: t("Set default"),
            });
            defBtn.addEventListener("click", (ev) => { ev.stopPropagation(); onSetDefault(item.id); });
            actions.appendChild(defBtn);
        }
        const custBtn = makeEl("button", {
            type: "button",
            className: `btn btn-sm ${isSel ? "btn-primary" : "btn-outline-primary"} py-0.5 px-2 extra-small`,
            textContent: isSel ? t("Selected") : t("Customize"),
        });
        custBtn.addEventListener("click", (ev) => { ev.stopPropagation(); onSelect(item.id); });
        actions.appendChild(custBtn);
        const foot = makeEl("div", { className: "d-flex align-items-center justify-content-between gap-2 mt-auto" });
        foot.append(swatches, actions);
        body.append(top, foot);
        card.append(buildThumb(item), body);
        card.addEventListener("click", () => onSelect(item.id));
        col.appendChild(card);
        return col;
    }

    function bindColorControls(board, el, helpers, schedulePreview) {
        const hexRe = helpers.HEX_RE || /^#[0-9a-fA-F]{3,8}$/;
        const toHexFn = helpers.toHex || ((v, fb) => v || fb);
        COLOR_PAIRS.forEach(([pk, tx, fallback]) => {
            el(pk)?.addEventListener("input", () => {
                if (el(tx)) el(tx).value = el(pk).value;
                schedulePreview();
            });
            el(tx)?.addEventListener("input", () => {
                if (hexRe.test(el(tx).value) && el(pk)) el(pk).value = toHexFn(el(tx).value, fallback);
                schedulePreview();
            });
        });
        board.querySelectorAll("[data-color-target]").forEach((btn) => {
            btn.addEventListener("click", () => {
                const targetId = btn.getAttribute("data-color-target") || "";
                const hex = toHexFn(btn.getAttribute("data-color-value"), "#0284c7");
                if (el(targetId)) el(targetId).value = hex;
                if (el(`${targetId}-picker`)) el(`${targetId}-picker`).value = hex;
                schedulePreview();
            });
        });
        board.querySelectorAll("[data-color-reset]").forEach((btn) => {
            btn.addEventListener("click", () => {
                const targetId = btn.getAttribute("data-color-reset") || "";
                if (el(targetId)) el(targetId).value = "";
                schedulePreview();
            });
        });
    }

    function bindViewportControls(board, iframe, el) {
        board.querySelectorAll("[data-studio-viewport]").forEach((btn) => {
            btn.addEventListener("click", () => {
                board.querySelectorAll("[data-studio-viewport]").forEach((b) => b.classList.remove("active"));
                btn.classList.add("active");
                const vp = btn.getAttribute("data-studio-viewport") || "desktop";
                iframe.className = `sf-studio-iframe sf-studio-iframe--${vp} rounded border-0 bg-body`;
                const badge = el("sf-studio-viewport-badge");
                if (badge) badge.textContent = VIEWPORT_BADGES[vp] || "100%";
            });
        });
    }

    /**
     * Initializes an interactive Storefront Theme Studio board inside `#view-tree-container-view_templates`.
     */
    function initStudioBoard(board) {
        if (!(board instanceof HTMLElement) || board.dataset.sfStudioInit === "1") return;
        board.dataset.sfStudioInit = "1";

        const helpers = ctrl();
        const apiBase = resolveApiBase(board);
        const cmsTierMeta = (globalThis.AmmonlyUtils?.getTierCatalog?.() || [])
            .find((item) => item?.capabilities?.includes("cms"));
        const effectiveTier = document.body?.dataset?.managedTier || cmsTierMeta?.slug || "cms";
        const gallery = board.querySelector("#sf-studio-gallery");
        const iframe = board.querySelector("#sf-studio-iframe");
        const form = board.querySelector("#sf-studio-form");
        const statusEl = board.querySelector("#sf-studio-status");
        const openTabBtn = board.querySelector("#sf-studio-open-tab");
        if (!gallery || !iframe || !form) return;

        let themes = [];
        let activeId = 0;
        let previewTimer = null;
        let homeSections = helpers.normalizeHomeSections ? helpers.normalizeHomeSections([]) : [];
        const el = (id) => board.querySelector(`#${id}`);
        const setStatus = (msg) => { if (statusEl) statusEl.textContent = msg; };
        const callStudioApi = (u, method = "GET", body = null) => apiJson(u, method, body, effectiveTier);

        function syncHeaderSwatches() {
            const toHexFn = helpers.toHex || ((v, fb) => v || fb);
            const pDot = el("sf-studio-dot-primary");
            const aDot = el("sf-studio-dot-accent");
            if (pDot) pDot.style.backgroundColor = toHexFn(el("sf-cust-primary")?.value, "#0284c7");
            if (aDot) aDot.style.backgroundColor = toHexFn(el("sf-cust-accent")?.value, "#38bdf8");
        }

        function validateFaviconInput() {
            const favInput = el("sf-cust-favicon");
            const favErr = el("sf-cust-favicon-error");
            if (!favInput || !helpers.validateFaviconPath) return true;
            const check = helpers.validateFaviconPath(favInput.value);
            if (!check.valid) {
                favInput.classList.add("is-invalid");
                if (favErr) favErr.textContent = t("sf_studio_favicon_invalid", "Invalid local favicon path.");
                return false;
            }
            favInput.classList.remove("is-invalid");
            if (favErr) favErr.textContent = "";
            return true;
        }

        function refreshPreview() {
            const cur = themes.find((item) => Number(item.id) === activeId);
            const curToken = String(cur?._preview_token || "");
            const rawBase = globalThis.AmmonlyUtils?.resolveTierBasePath?.(effectiveTier, "/cms");
            const fallbackBase = (typeof rawBase === "string" ? rawBase : "/cms") || "/";
            const url = helpers.buildPreviewUrl ? helpers.buildPreviewUrl(el, cur, curToken, true) : fallbackBase;
            iframe.src = url;
            if (openTabBtn) openTabBtn.href = url;
            const urlPill = el("sf-studio-preview-url");
            if (urlPill && helpers.buildPreviewUrl) {
                urlPill.textContent = helpers.buildPreviewUrl(el, cur, curToken, false);
            }
        }

        function schedulePreview() {
            syncHeaderSwatches();
            if (previewTimer) clearTimeout(previewTimer);
            previewTimer = setTimeout(refreshPreview, 220);
        }

        function renderHomeSections() {
            const container = el("sf-cust-home-sections");
            if (!container || !helpers.renderHomeSectionsList) return;
            helpers.renderHomeSectionsList(container, homeSections, (updated, moved) => {
                homeSections = updated;
                if (moved) setStatus(t("sf_studio_moved_status", "Moved section in homepage order."));
                schedulePreview();
            });
        }

        async function setDefaultTheme(id) {
            setStatus(t("Setting default storefront theme..."));
            await callStudioApi(`${apiBase}/${id}`, "PUT", { is_default: 1 });
            await loadThemes(id);
            setStatus(t("Default storefront theme updated."));
        }

        async function selectTheme(id) {
            const found = themes.find((item) => Number(item.id) === Number(id));
            if (!found) return;
            let cur = found;
            if (cur.style_config_json === undefined) {
                const det = await callStudioApi(`${apiBase}/${cur.id}`);
                if (det.ok && det.data) cur = Object.assign(cur, normalizeThemeRecord(det.data.record ?? det.data));
            }
            activeId = Number(cur.id);
            if (helpers.populateAllFields) homeSections = helpers.populateAllFields(el, cur);
            syncHeaderSwatches();
            validateFaviconInput();
            renderHomeSections();
            renderGallery();
            refreshPreview();
        }

        function renderGallery() {
            gallery.replaceChildren();
            if (themes.length === 0) {
                gallery.appendChild(makeEl("div", {
                    className: "col-12 text-center text-secondary small py-3",
                    textContent: t("No storefront themes found."),
                }));
                return;
            }
            themes.forEach((item) => {
                gallery.appendChild(buildGalleryCard(item, activeId, selectTheme, setDefaultTheme));
            });
        }

        async function loadThemes(preferredId = 0) {
            const listRes = await callStudioApi(`${apiBase}?limit=100&filter_view_type=cms_theme`);
            themes = extractRecordList(listRes.data)
                .filter((r) => unwrapVal(r.view_type) === "cms_theme")
                .map((r) => normalizeThemeRecord(r));
            if (themes.length === 0) { renderGallery(); return; }
            const defRow = themes.find((item) => Number(item.is_default) === 1);
            await selectTheme(preferredId || defRow?.id || themes[0].id);
        }

        bindColorControls(board, el, helpers, schedulePreview);
        bindViewportControls(board, iframe, el);
        LIVE_CHANGE_IDS.forEach((id) => el(id)?.addEventListener("change", schedulePreview));
        el("sf-cust-favicon")?.addEventListener("input", validateFaviconInput);

        form.addEventListener("submit", async (ev) => {
            ev.preventDefault();
            const cur = themes.find((item) => Number(item.id) === activeId);
            if (!cur || !validateFaviconInput()) return;
            setStatus(t("Saving storefront theme..."));
            const payload = helpers.buildPersistPayload ? helpers.buildPersistPayload(el, cur, homeSections) : {};
            const res = await callStudioApi(`${apiBase}/${cur.id}`, "PUT", payload);
            setStatus(res.ok ? t("Saved successfully.") : t("Could not save theme changes."));
            if (res.ok) await loadThemes(cur.id);
        });

        el("sf-studio-dup-btn")?.addEventListener("click", async () => {
            const cur = themes.find((item) => Number(item.id) === activeId);
            if (!cur || !validateFaviconInput()) return;
            const payload = Object.assign(
                helpers.buildPersistPayload ? helpers.buildPersistPayload(el, cur, homeSections) : {},
                {
                    name: `${el("sf-cust-name")?.value || cur.name} (Copy)`,
                    code: `${cur.code || "shop_theme_custom"}_${Math.floor(100 + Math.random() * 900)}`,
                    view_type: "cms_theme", target_scope: effectiveTier,
                    package_code: cur.package_code || "custom", layout_mode: cur.layout_mode || "full_width",
                    twig_template: cur.twig_template || "cms/layout.twig",
                    widgets_enabled: 1, is_default: 0, is_active: 1,
                }
            );
            setStatus(t("Duplicating template style..."));
            const res = await callStudioApi(apiBase, "POST", payload);
            if (res.ok) {
                setStatus(t("Duplicated new template style."));
                await loadThemes(Number(res.data?.record?.id ?? res.data?.id ?? 0));
            }
        });

        el("sf-studio-refresh")?.addEventListener("click", () => loadThemes(activeId));
        const ensureVisible = () => { if (!board.classList.contains("d-none") && themes.length === 0) loadThemes(); };
        board._visibilityObserver?.disconnect();
        const visObserver = new MutationObserver(ensureVisible);
        visObserver.observe(board, { attributes: true, attributeFilter: ["class"] });
        board._visibilityObserver = visObserver;
        ensureVisible();
    }

    document.addEventListener?.("htmx:beforeCleanupElement", (event) => {
        const elt = event?.detail?.elt || event?.target;
        const board = elt?.id === "view-tree-container-view_templates"
            ? elt
            : elt?.querySelector?.("#view-tree-container-view_templates");
        if (board?._visibilityObserver) {
            board._visibilityObserver.disconnect();
            delete board._visibilityObserver;
        }
    });

    function bootAll() {
        const board = document.getElementById("view-tree-container-view_templates");
        if (board) initStudioBoard(board);
    }
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", bootAll);
    else bootAll();
    document.addEventListener("htmx:afterSwap", bootAll);
    globalThis.AmmonlyStorefrontThemeStudio = { initStudioBoard, buildThemeThumbnailSvg: buildThumb };
})();
