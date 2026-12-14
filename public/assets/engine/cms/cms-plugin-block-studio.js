/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-plugin-block-studio.js
 * @description 8/12 Visual Block Studio for structured JSON plugins (`hero_banner`, `feature_pillars`,
 *   `promo_banner`, `announcement_bar`) and Quick Placement/Display controls for built-in system
 *   and dynamic module plugins (`layout_widgets`).
 */
(function () {
    const t = (key, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(key, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };

    const SCHEMA_DEFS = {
        hero_banner: [
            { key: "badge_lead", label: "Top Badge Lead", type: "text" },
            { key: "badge_tag", label: "Top Badge Tag", type: "text" },
            { key: "title_lead", label: "Headline Main", type: "text" },
            { key: "title_accent", label: "Headline Accent", type: "text" },
            { key: "subtitle", label: "Subtitle", type: "textarea" },
            { key: "primary_cta_label", label: "Primary Button Label", type: "text" },
            { key: "primary_cta_url", label: "Primary Button URL", type: "text" },
            { key: "secondary_cta_label", label: "Secondary Button Label", type: "text" },
            { key: "secondary_cta_url", label: "Secondary Button URL", type: "text" },
        ],
        promo_banner: [
            { key: "badge", label: "Badge Label", type: "text" },
            { key: "title", label: "Banner Headline", type: "text" },
            { key: "subtitle", label: "Banner Description", type: "textarea" },
            { key: "cta_label", label: "Button Label", type: "text" },
            { key: "cta_url", label: "Button URL", type: "text" },
        ],
        announcement_bar: [
            { key: "pill_text", label: "Highlight Pill", type: "text" },
            { key: "message", label: "Announcement Message", type: "text" },
            { key: "cta_label", label: "Action Link Label", type: "text" },
            { key: "cta_url", label: "Action Link URL", type: "text" },
        ],
        feature_pillars: [
            { key: "columns", label: "Columns (2-4)", type: "number" },
        ],
        pricing_comparison: [
            { key: "title", label: "Section Headline", type: "text" },
            { key: "subtitle", label: "Section Subtitle", type: "textarea" },
            { key: "billing_period", label: "Billing Period Label", type: "text" },
            { key: "tax_rate", label: "Tax Rate % (for Net/Gross calc)", type: "number" },
        ],
    };

    const DYNAMIC_PARAM_LABELS = {
        menu_location: { label: "Menu Location", type: "text", placeholder: "storefront_header / storefront_footer" },
        limit: { label: "Items Limit", type: "number", placeholder: "4" },
        columns: { label: "Grid Columns", type: "number", placeholder: "4" },
        mode: { label: "Display Mode (shop / blog / knowledge_base)", type: "text", placeholder: "knowledge_base" },
        root_category_id: {
            label: "Start From Category (ID, slug, or active_menu)", type: "text", placeholder: "active_menu",
        },
        max_depth: { label: "Max Subcategory Depth (0 = All)", type: "number", placeholder: "0" },
        show_articles_in_tree: { label: "Show Articles Under Categories (0 / 1)", type: "number", placeholder: "1" },
        show_counts: { label: "Show Item/Article Counts (0 / 1)", type: "number", placeholder: "1" },
        show_empty_categories: { label: "Show Empty Categories (0 / 1)", type: "number", placeholder: "1" },
        expand_mode: { label: "Tree Expand Mode (active_branch / all / collapsed)", type: "text", placeholder: "all" },
        category_code: { label: "Newsletter Category Code", type: "text", placeholder: "shop_news" },
        tag_id: { label: "Google Tag / Container ID", type: "text", placeholder: "GTM-XXXXXXX or G-XXXXXXXXXX" },
        loader_mode: { label: "Tag Loader Mode (auto / gtm / gtag)", type: "text", placeholder: "auto" },
        consent_mode: {
            label: "Google Consent Mode v2 (1 = GDPR Denied Default, 0 = Off)", type: "number", placeholder: "1",
        },
        render_noscript: { label: "Render GTM <noscript> in <body> (0 / 1)", type: "number", placeholder: "1" },
        data_layer_name: { label: "Custom dataLayer Name (optional)", type: "text", placeholder: "dataLayer" },
        integration_id: { label: "Override Integration ID (#80 Integrations)", type: "number", placeholder: "21" },
        default_mode: { label: "TOC Default Mode (scroll / sections)", type: "text", placeholder: "scroll" },
        min_headings: { label: "Minimum Headings Count", type: "number", placeholder: "2" },
        show_progress: { label: "Show Reading Progress (0 / 1)", type: "number", placeholder: "1" },
        collapsible_subheadings: { label: "Collapsible H3 Subsections (0 / 1)", type: "number", placeholder: "1" },
    };

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function parseJsonObj(raw) {
        try {
            const parsed = JSON.parse(String(raw || "{}"));
            return parsed && typeof parsed === "object" && !Array.isArray(parsed) ? parsed : {};
        } catch { return {}; }
    }

    function buildApiUrl(root) {
        const mod = root.dataset.module || "layout_widgets";
        const id = Number.parseInt(root.dataset.recordId || "0", 10);
        const basePath = root.dataset.basePath || "";
        return `${basePath}/api/v1/engine/${encodeURIComponent(mod)}/${id}`;
    }

    async function putRecord(root, payload) {
        const tier = (root.dataset.tier || "").trim();
        const resp = await globalThis.AmmonlyApiClient.raw(buildApiUrl(root), {
            method: "PUT",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
                "X-Requested-With": "XMLHttpRequest",
                ...(tier ? { "X-Admin-Tier": tier } : {}),
            },
            body: JSON.stringify(payload),
        });
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}));
            throw new Error(err.error || err.message || `HTTP ${resp.status}`);
        }
        return resp.json().catch(() => ({}));
    }

    function syncFormParams(jsonStr) {
        const form = document.getElementById("record-form");
        const field = form?.querySelector('#field-params_json, [name="params_json"]');
        if (field && "value" in field) {
            field.value = jsonStr;
            field.dispatchEvent(new Event("change", { bubbles: true }));
        }
    }

    function renderStructuredPreview(container, kind, state) {
        container.replaceChildren();
        const box = document.createElement("div");
        box.className = "cms-block-preview-card p-3 rounded border bg-body";

        if (kind === "feature_pillars") {
            const pillars = Array.isArray(state.pillars) ? state.pillars : [];
            const grid = document.createElement("div");
            grid.className = "row g-2";
            pillars.forEach((p) => {
                const col = document.createElement("div");
                col.className = "col-6";
                const tile = document.createElement("div");
                tile.className = "p-2 border rounded bg-body-tertiary h-100";
                const ttl = document.createElement("div");
                ttl.className = "small fw-semibold";
                ttl.textContent = String(p?.title || "Pillar");
                const desc = document.createElement("div");
                desc.className = "extra-small text-secondary";
                desc.textContent = String(p?.description || "");
                tile.append(ttl, desc);
                col.appendChild(tile);
                grid.appendChild(col);
            });
            box.appendChild(grid);
        } else {
            const badgeText = state.badge_tag || state.badge || state.pill_text || "";
            if (badgeText) {
                const badge = document.createElement("span");
                badge.className = "badge bg-primary-lt text-primary mb-2";
                badge.textContent = String(badgeText);
                box.appendChild(badge);
            }
            const h = document.createElement("h4");
            h.className = "h5 fw-bold mb-1";
            const headMain = state.title_lead || state.title || state.message || "Preview";
            h.textContent = `${headMain} ${state.title_accent || ""}`.trim();
            box.appendChild(h);
            if (state.subtitle) {
                const p = document.createElement("p");
                p.className = "small text-secondary mb-2";
                p.textContent = String(state.subtitle);
                box.appendChild(p);
            }
            const ctaLbl = state.primary_cta_label || state.cta_label || "";
            if (ctaLbl) {
                const btn = document.createElement("span");
                btn.className = "btn btn-sm btn-primary disabled";
                btn.textContent = String(ctaLbl);
                box.appendChild(btn);
            }
        }
        container.appendChild(box);
    }

    function renderPillarsEditor(parent, state, canEdit, onChange) {
        const header = document.createElement("div");
        header.className = "d-flex align-items-center justify-content-between mt-3 mb-2";
        const lbl = document.createElement("strong");
        lbl.className = "small";
        lbl.textContent = t("Feature Pillar Cards", "Feature Pillar Cards");
        header.appendChild(lbl);

        const listWrap = document.createElement("div");
        listWrap.className = "d-flex flex-column gap-2";

        const rebuild = () => {
            listWrap.replaceChildren();
            if (!Array.isArray(state.pillars)) state.pillars = [];
            state.pillars.forEach((pillar, idx) => {
                const row = document.createElement("div");
                row.className = "border rounded p-2 bg-body-tertiary";
                const g = document.createElement("div");
                g.className = "row g-2 align-items-center";

                const cols = [
                    ["icon", "Icon (bi bi-...)", "col-4"],
                    ["title", "Title", "col-4"],
                    ["description", "Description", "col-4"],
                ];
                cols.forEach(([k, ph, cls]) => {
                        const col = document.createElement("div");
                        col.className = cls;
                        const inp = document.createElement("input");
                        inp.type = "text";
                        inp.className = "form-control form-control-sm";
                        inp.placeholder = ph;
                        inp.value = String(pillar?.[k] || "");
                        inp.disabled = !canEdit;
                        inp.addEventListener("input", () => {
                            state.pillars[idx][k] = inp.value;
                            onChange();
                        });
                        col.appendChild(inp);
                        g.appendChild(col);
                    });

                row.appendChild(g);
                if (canEdit) {
                    const rm = document.createElement("button");
                    rm.type = "button";
                    rm.className = "btn btn-xs btn-ghost-danger mt-1";
                    rm.textContent = t("Remove card", "Remove card");
                    rm.addEventListener("click", () => {
                        state.pillars.splice(idx, 1);
                        rebuild();
                        onChange();
                    });
                    row.appendChild(rm);
                }
                listWrap.appendChild(row);
            });
        };

        if (canEdit) {
            const addBtn = document.createElement("button");
            addBtn.type = "button";
            addBtn.className = "btn btn-xs btn-outline-primary";
            addBtn.textContent = `+ ${t("Add card", "Add card")}`;
            addBtn.addEventListener("click", () => {
                if (!Array.isArray(state.pillars)) state.pillars = [];
                state.pillars.push({ icon: "bi bi-check2-circle", title: "New Feature", description: "" });
                rebuild();
                onChange();
            });
            header.appendChild(addBtn);
        }
        parent.append(header, listWrap);
        rebuild();
    }

    function initStructuredBlockStudio(root) {
        if (!root || root.dataset.blockStudioBound === "1") return;
        root.dataset.blockStudioBound = "1";
        const kind = root.dataset.schemaKind || "promo_banner";
        const canEdit = root.dataset.canEdit === "1";
        const fieldsWrap = root.querySelector(".js-block-studio-fields");
        const previewWrap = root.querySelector(".js-block-studio-preview");
        const saveBtn = root.querySelector(".js-block-studio-save");
        const statusEl = root.querySelector(".js-block-studio-status");
        if (!fieldsWrap || !previewWrap) return;

        const state = parseJsonObj(root.dataset.initialParams);
        const defs = SCHEMA_DEFS[kind] || SCHEMA_DEFS.promo_banner;
        const row = document.createElement("div");
        row.className = "row g-2.5";

        const onStateChange = () => {
            renderStructuredPreview(previewWrap, kind, state);
            syncFormParams(JSON.stringify(state));
        };

        defs.forEach((def) => {
            const col = document.createElement("div");
            col.className = def.type === "textarea" ? "col-12" : "col-12 col-md-6";
            const lbl = document.createElement("label");
            lbl.className = "form-label extra-small fw-semibold mb-1";
            lbl.textContent = t(def.label, def.label);
            const input = document.createElement(def.type === "textarea" ? "textarea" : "input");
            if (def.type !== "textarea") input.type = def.type;
            else input.rows = 2;
            input.className = "form-control form-control-sm";
            input.value = String(state[def.key] ?? "");
            input.disabled = !canEdit;
            input.addEventListener("input", () => {
                state[def.key] = def.type === "number" ? Number.parseInt(input.value || "0", 10) : input.value;
                onStateChange();
            });
            col.append(lbl, input);
            row.appendChild(col);
        });
        fieldsWrap.appendChild(row);
        if (kind === "feature_pillars") renderPillarsEditor(fieldsWrap, state, canEdit, onStateChange);
        onStateChange();

        saveBtn?.addEventListener("click", async () => {
            if (!canEdit) return;
            saveBtn.disabled = true;
            if (statusEl) statusEl.textContent = t("Saving block...", "Saving block...");
            try {
                await putRecord(root, { params_json: JSON.stringify(state) });
                if (statusEl) statusEl.textContent = t("Block saved.", "Block saved.");
                globalThis.AmmonlyUtils?.showToast?.("success", t("Plugin block saved.", "Plugin block saved."));
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Save failed", "Save failed")}: ${err.message}`;
            } finally {
                saveBtn.disabled = false;
            }
        });
    }

    function initQuickSettingsCard(root) {
        if (!root || root.dataset.quickCardBound === "1") return;
        root.dataset.quickCardBound = "1";
        const canEdit = root.dataset.canEdit === "1";
        const saveBtn = root.querySelector(".js-plugin-quick-save");
        const statusEl = root.querySelector(".js-plugin-quick-status");
        const dynWrap = root.querySelector(".js-plugin-dynamic-params");
        const params = parseJsonObj(root.dataset.initialParams);

        let configFields = [];
        try { configFields = JSON.parse(root.dataset.configFields || "[]"); } catch { configFields = []; }

        if (dynWrap && Array.isArray(configFields)) {
            configFields.forEach((key) => {
                const meta = DYNAMIC_PARAM_LABELS[key] || { label: key, type: "text", placeholder: "" };
                const col = document.createElement("div");
                col.className = "col-12 col-md-4";
                const lbl = document.createElement("label");
                lbl.className = "form-label extra-small fw-semibold mb-1";
                lbl.textContent = t(meta.label, meta.label);
                const inp = document.createElement("input");
                inp.type = meta.type;
                inp.className = "form-control form-control-sm";
                inp.placeholder = meta.placeholder;
                inp.value = String(params[key] ?? "");
                inp.disabled = !canEdit;
                inp.addEventListener("input", () => {
                    params[key] = meta.type === "number" ? Number.parseInt(inp.value || "0", 10) : inp.value;
                    syncFormParams(JSON.stringify(params));
                });
                col.append(lbl, inp);
                dynWrap.appendChild(col);
            });
        }

        saveBtn?.addEventListener("click", async () => {
            if (!canEdit) return;
            const payload = {};
            root.querySelectorAll(".js-pq-field").forEach((el) => {
                const key = el.dataset.pqKey;
                if (!key) return;
                if (el instanceof HTMLInputElement && el.type === "checkbox") {
                    payload[key] = el.checked ? 1 : 0;
                } else if (el instanceof HTMLInputElement && el.type === "number") {
                    payload[key] = Number.parseInt(el.value || "1", 10);
                } else if ("value" in el) {
                    payload[key] = el.value;
                }
            });
            if (Array.isArray(configFields) && configFields.length > 0) {
                payload.params_json = JSON.stringify(params);
            }
            saveBtn.disabled = true;
            if (statusEl) statusEl.textContent = t("Saving settings...", "Saving settings...");
            try {
                await putRecord(root, payload);
                if (statusEl) statusEl.textContent = t("Plugin settings saved.", "Plugin settings saved.");
                globalThis.AmmonlyUtils?.showToast?.("success", t("Plugin settings saved.", "Plugin settings saved."));
            } catch (err) {
                if (statusEl) statusEl.textContent = `${t("Save failed", "Save failed")}: ${err.message}`;
            } finally {
                saveBtn.disabled = false;
            }
        });
    }

    function initAll(scope) {
        const container = scope instanceof Element || scope instanceof Document ? scope : document;
        container.querySelectorAll(".js-cms-block-studio").forEach(initStructuredBlockStudio);
        container.querySelectorAll(".js-cms-plugin-quick-card").forEach(initQuickSettingsCard);
    }

    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
    else initAll(document);
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));

    globalThis.AmmonlyCmsPluginBlockStudio = { initAll, initStructuredBlockStudio, initQuickSettingsCard };
})();
