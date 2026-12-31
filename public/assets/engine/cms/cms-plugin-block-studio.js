/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/** @file public/assets/engine/cms/cms-plugin-block-studio.js */
(function () {
    const t = (k, fb) => {
        const out = globalThis.AmmonlyUtils?.t?.(k, fb);
        return typeof out === "string" && out !== "" ? out : fb;
    };
    const mkEl = (tag, props = {}) => Object.assign(document.createElement(tag), props);
    const mkNode = (tag, className, textContent = "") => mkEl(tag, { className, textContent });
    const toDefs = (rows) => rows.map(([key, label, type = "text"]) => ({ key, label, type }));
    const SCHEMA_DEFS = {
        hero_banner: toDefs([
            ["badge_lead", "Top Badge Lead"], ["badge_tag", "Top Badge Tag"], ["title_lead", "Headline Main"],
            ["title_accent", "Headline Accent"], ["subtitle", "Subtitle", "textarea"],
            ["primary_cta_label", "Primary Button Label"], ["primary_cta_url", "Primary Button URL"],
            ["secondary_cta_label", "Secondary Button Label"], ["secondary_cta_url", "Secondary Button URL"],
        ]),
        promo_banner: toDefs([
            ["badge", "Badge Label"], ["title", "Banner Headline"], ["subtitle", "Banner Description", "textarea"],
            ["cta_label", "Button Label"], ["cta_url", "Button URL"],
        ]),
        announcement_bar: toDefs([
            ["pill_text", "Highlight Pill"], ["message", "Announcement Message"],
            ["cta_label", "Action Link Label"], ["cta_url", "Action Link URL"],
        ]),
        feature_pillars: toDefs([["columns", "Columns (2-4)", "number"]]),
        pricing_comparison: toDefs([
            ["title", "Section Headline"], ["subtitle", "Section Subtitle", "textarea"],
            ["billing_period", "Billing Period Label"], ["tax_rate", "Tax Rate % (for Net/Gross calc)", "number"],
        ]),
    };
    const DYNAMIC_PARAM_TUPLES = {
        menu_location: ["Menu Location", "text", "cms_header / cms_footer"],
        limit: ["Items Limit", "number", "4"], columns: ["Grid Columns", "number", "4"],
        mode: ["Display Mode (shop / blog / knowledge_base)", "text", "knowledge_base"],
        root_category_id: ["Start From Category (ID, slug, or active_menu)", "text", "active_menu"],
        max_depth: ["Max Subcategory Depth (0 = All)", "number", "0"],
        show_articles_in_tree: ["Show Articles Under Categories (0 / 1)", "number", "1"],
        show_counts: ["Show Item/Article Counts (0 / 1)", "number", "1"],
        show_empty_categories: ["Show Empty Categories (0 / 1)", "number", "1"],
        expand_mode: ["Tree Expand Mode (active_branch / all / collapsed)", "text", "all"],
        campaign_names: ["Campaign Public Names (comma / semicolon separated)", "text", "Store News"],
        form_fields: ["Form Fields (key:Label:1; ... or JSON)", "text", "email:Email:1"],
        category_code: ["Newsletter Category Code", "text", "Store News"],
        tag_id: ["Google Tag / Container ID", "text", "GTM-XXXXXXX or G-XXXXXXXXXX"],
        loader_mode: ["Tag Loader Mode (auto / gtm / gtag)", "text", "auto"],
        consent_mode: ["Google Consent Mode v2 (1 = GDPR Denied Default, 0 = Off)", "number", "1"],
        render_noscript: ["Render GTM <noscript> in <body> (0 / 1)", "number", "1"],
        data_layer_name: ["Custom dataLayer Name (optional)", "text", "dataLayer"],
        integration_id: ["Override Integration ID (#80 Integrations)", "number", "21"],
        default_mode: ["TOC Default Mode (scroll / sections)", "text", "scroll"],
        min_headings: ["Minimum Headings Count", "number", "2"],
        show_progress: ["Show Reading Progress (0 / 1)", "number", "1"],
        collapsible_subheadings: ["Collapsible H3 Subsections (0 / 1)", "number", "1"],
    };
    const TEXTAREA_CODES = new Set([
        "1002", "1010", "1019", "8002", "text_area", "textarea", "editor_fullscreen", "json_display",
    ]);
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();
    const parseJsonObj = (raw) => {
        try {
            const p = JSON.parse(String(raw || "{}"));
            return p && typeof p === "object" && !Array.isArray(p) ? p : {};
        } catch { return {}; }
    };
    const normalizeOptionsList = (raw) => {
        if (Array.isArray(raw)) return raw.map((v) => [String(v), String(v)]);
        return (raw && typeof raw === "object") ? Object.entries(raw).map(([k, v]) => [String(k), String(v)]) : [];
    };

    function mapUiTypeToControlType(uitype, options) {
        if (options.length > 0) return "select";
        const code = String(uitype ?? "1001").toLowerCase();
        if (["5001", "boolean_toggle", "boolean", "toggle", "checkbox"].includes(code)) return "boolean";
        if (["6001", "single_select", "select", "picklist"].includes(code)) return "select";
        if (["2001", "2003", "9001", "integer_number", "integer", "int", "star_rating"].includes(code)) return "int";
        if (["2002", "3001", "decimal_number", "decimal", "currency_amount", "currency"].includes(code)) return "float";
        if (TEXTAREA_CODES.has(code)) return "textarea";
        if (["1007", "url_input", "url"].includes(code)) return "url";
        return ["6005", "color_picker", "color"].includes(code) ? "color" : "text";
    }

    function parseSchemaDefsFromManifest(rawSchema) {
        return Object.entries(parseJsonObj(rawSchema))
            .filter(([k, spec]) => k !== "pillars" && spec && typeof spec === "object")
            .map(([key, spec]) => {
                const options = normalizeOptionsList(spec.options);
                const fb = DYNAMIC_PARAM_TUPLES[key];
                const uCode = String(spec.uitype ?? "");
                return {
                    key, label: String(spec.label || (fb ? fb[0] : key)),
                    type: key === "consents" ? "consents_repeater" : mapUiTypeToControlType(spec.uitype, options),
                    options, min: spec.min, max: spec.max, maxLength: spec.max_length,
                    placeholder: String(spec.placeholder ?? (fb ? fb[2] : "")),
                    defaultVal: spec.default, isIntBool: typeof spec.default === "number",
                    isJson: uCode === "8002" || uCode === "json_display",
                };
            });
    }

    function buildRepeaterColControl(state, specKey, idx, item, colDef, canEdit, onChange) {
        const [colKey, ph, colCls, isBool] = colDef;
        const col = mkEl("div", { className: colCls });
        if (isBool) {
            const lbl = mkEl("label", { className: "form-check mb-0 extra-small" });
            const chk = mkEl("input", {
                type: "checkbox", className: "form-check-input", checked: Boolean(item?.[colKey]), disabled: !canEdit,
            });
            chk.addEventListener("change", () => { state[specKey][idx][colKey] = chk.checked; onChange(); });
            lbl.append(chk, mkNode("span", "form-check-label", t(ph, ph)));
            col.appendChild(lbl);
            return col;
        }
        const inp = mkEl("input", {
            type: "text", className: "form-control form-control-sm",
            placeholder: t(ph, ph), value: String(item?.[colKey] || ""), disabled: !canEdit,
        });
        inp.addEventListener("input", () => { state[specKey][idx][colKey] = inp.value; onChange(); });
        col.appendChild(inp);
        return col;
    }

    function renderRepeaterListEditor(parent, state, spec, canEdit, onChange) {
        const header = mkNode("div", "d-flex align-items-center justify-content-between mt-2 mb-2");
        header.appendChild(mkNode("strong", "small", t(spec.title, spec.title)));
        const listWrap = mkNode("div", "d-flex flex-column gap-2");
        const rebuild = () => {
            listWrap.replaceChildren();
            if (!Array.isArray(state[spec.key])) state[spec.key] = [];
            state[spec.key].forEach((item, idx) => {
                const row = mkEl("div", { className: "border rounded p-2 bg-body-tertiary" });
                const g = mkEl("div", { className: "row g-2 align-items-center" });
                spec.cols.forEach((c) => g.appendChild(
                    buildRepeaterColControl(state, spec.key, idx, item, c, canEdit, onChange)
                ));
                row.appendChild(g);
                if (canEdit) {
                    const rm = mkEl("button", {
                        type: "button", className: "btn btn-xs btn-ghost-danger mt-1",
                        textContent: t(spec.rmText, spec.rmText),
                    });
                    rm.addEventListener("click", () => { state[spec.key].splice(idx, 1); rebuild(); onChange(); });
                    row.appendChild(rm);
                }
                listWrap.appendChild(row);
            });
        };
        if (canEdit) {
            const addBtn = mkEl("button", {
                type: "button", className: "btn btn-xs btn-outline-primary",
                textContent: `+ ${t(spec.addText, spec.addText)}`,
            });
            addBtn.addEventListener("click", () => {
                if (!Array.isArray(state[spec.key])) state[spec.key] = [];
                state[spec.key].push({ ...spec.defaultRow }); rebuild(); onChange();
            });
            header.appendChild(addBtn);
        }
        parent.append(header, listWrap); rebuild();
    }

    function buildParamFieldNode(def, state, canEdit, colClass, onChange) {
        if (state[def.key] === undefined && def.defaultVal !== undefined) {
            state[def.key] = Array.isArray(def.defaultVal) ? [...def.defaultVal] : def.defaultVal;
        }
        if (def.type === "consents_repeater") {
            const col = mkEl("div", { className: "col-12" });
            renderRepeaterListEditor(col, state, {
                key: "consents", title: def.label, addText: "Add consent", rmText: "Remove consent",
                cols: [
                    ["campaign", "Campaign Public Name", "col-12 col-md-3", false],
                    ["purpose", "Processing Purpose", "col-12 col-md-3", false],
                    ["consent_text", "GDPR Consent Clause Text", "col-12 col-md-4", false],
                    ["required", "Required", "col-12 col-md-2", true],
                ],
                defaultRow: { campaign: "Store News", purpose: "", consent_text: "", required: false },
            }, canEdit, onChange);
            return col;
        }
        const col = mkEl("div", { className: def.type === "textarea" ? "col-12" : colClass });
        if (def.type === "boolean") {
            col.className = `${colClass} d-flex align-items-end pb-1`;
            const wrap = mkEl("label", { className: "form-check form-switch mb-0" });
            const chk = mkEl("input", {
                type: "checkbox", className: "form-check-input js-plugin-param-control",
                checked: [true, 1, "1", "true"].includes(state[def.key]), disabled: !canEdit,
            });
            chk.dataset.paramKey = def.key;
            chk.addEventListener("change", () => {
                let nextVal = chk.checked;
                if (def.isIntBool) nextVal = chk.checked ? 1 : 0;
                state[def.key] = nextVal; onChange();
            });
            wrap.append(chk, mkNode("span", "form-check-label small fw-semibold", t(def.label, def.label)));
            col.appendChild(wrap);
            return col;
        }
        const control = createTypedInputControl(def, state, canEdit, onChange);
        control.dataset.paramKey = def.key;
        col.append(mkNode("label", "form-label extra-small fw-semibold mb-1", t(def.label, def.label)), control);
        return col;
    }

    function createTypedInputControl(def, state, canEdit, onChange) {
        if (def.type === "select") {
            const sel = mkEl("select", {
                className: "form-select form-select-sm js-plugin-param-control", disabled: !canEdit,
            });
            const cur = String(state[def.key] ?? def.defaultVal ?? "");
            def.options.forEach(([v, txt]) => sel.appendChild(mkEl("option", { value: v, textContent: t(txt, txt) })));
            sel.value = cur;
            sel.addEventListener("change", () => { state[def.key] = sel.value; onChange(); });
            return sel;
        }
        const isArea = def.type === "textarea";
        const isNum = ["int", "float", "number"].includes(def.type);
        const el = mkEl(isArea ? "textarea" : "input", {
            className: "form-control form-control-sm js-plugin-param-control", disabled: !canEdit,
        });
        if (isArea) el.rows = 2; else el.type = isNum ? "number" : def.type;
        if (def.placeholder) el.placeholder = def.placeholder;
        if (def.min !== undefined) el.setAttribute("min", String(def.min));
        if (def.max !== undefined) el.setAttribute("max", String(def.max));
        if (def.maxLength !== undefined) el.setAttribute("maxlength", String(def.maxLength));
        const rawVal = state[def.key];
        el.value = (def.isJson && rawVal && typeof rawVal === "object") ? JSON.stringify(rawVal) : String(rawVal ?? "");
        el.addEventListener("input", () => {
            if (def.type === "int" || def.type === "number") state[def.key] = Number.parseInt(el.value || "0", 10);
            else if (def.type === "float") state[def.key] = Number.parseFloat(el.value || "0");
            else state[def.key] = el.value;
            onChange();
        });
        return el;
    }

    async function putRecord(root, payload) {
        const mod = root.dataset.module || "layout_widgets";
        const id = Number.parseInt(root.dataset.recordId || "0", 10);
        const rawPath = `/api/v1/engine/${encodeURIComponent(mod)}/${id}`;
        let b = String(root.dataset.basePath || "");
        while (b.endsWith("/")) b = b.slice(0, -1);
        let url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
        if (b) url = rawPath.startsWith(`${b}/`) ? rawPath : `${b}${rawPath}`;
        const tier = (root.dataset.tier || "").trim();
        const resp = await globalThis.AmmonlyApiClient.raw(url, {
            method: "PUT",
            headers: {
                "Content-Type": "application/json", "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(), ...(tier ? { "X-Admin-Tier": tier } : {}),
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
        const field = document.getElementById("record-form")?.querySelector('#field-params_json, [name="params_json"]');
        if (field && "value" in field) {
            field.value = jsonStr; field.dispatchEvent(new Event("change", { bubbles: true }));
        }
    }

    function renderStructuredPreview(container, kind, state) {
        container.replaceChildren();
        const box = mkNode("div", "cms-block-preview-card p-3 rounded border bg-body");
        if (kind === "feature_pillars") {
            const grid = mkNode("div", "row g-2");
            (Array.isArray(state.pillars) ? state.pillars : []).forEach((p) => {
                const tile = mkNode("div", "p-2 border rounded bg-body-tertiary h-100");
                tile.append(
                    mkNode("div", "small fw-semibold", String(p?.title || "Pillar")),
                    mkNode("div", "extra-small text-secondary", String(p?.description || ""))
                );
                const col = mkNode("div", "col-6"); col.appendChild(tile); grid.appendChild(col);
            });
            box.appendChild(grid);
        } else {
            const badge = state.badge_tag || state.badge || state.pill_text || "";
            if (badge) box.appendChild(mkNode("span", "badge bg-primary-lt text-primary mb-2", String(badge)));
            const head = state.title_lead || state.title || state.message || "Preview";
            box.appendChild(mkNode("h4", "h5 fw-bold mb-1", `${head} ${state.title_accent || ""}`.trim()));
            if (state.subtitle) box.appendChild(mkNode("p", "small text-secondary mb-2", String(state.subtitle)));
            const cta = state.primary_cta_label || state.cta_label || "";
            if (cta) box.appendChild(mkNode("span", "btn btn-sm btn-primary disabled", String(cta)));
        }
        container.appendChild(box);
    }

    function bindSaveAction(btn, canEdit, statusEl, busyKey, doneKey, runSave) {
        btn?.addEventListener("click", async () => {
            if (!canEdit) return;
            btn.disabled = true; if (statusEl) statusEl.textContent = t(busyKey, busyKey);
            try {
                await runSave(); if (statusEl) statusEl.textContent = t(doneKey, doneKey);
                globalThis.AmmonlyUtils?.showToast?.("success", t(doneKey, doneKey));
            } catch (err) { if (statusEl) statusEl.textContent = `${t("Save failed", "Save failed")}: ${err.message}`; }
            finally { btn.disabled = false; }
        });
    }

    function resolveQuickCardDefs(manifestDefs, rawConfigFields) {
        if (manifestDefs.length > 0) return manifestDefs;
        let fields = [];
        try { fields = JSON.parse(rawConfigFields || "[]"); } catch { fields = []; }
        return Array.isArray(fields)
            ? fields.map((k) => ({
                key: k, label: DYNAMIC_PARAM_TUPLES[k]?.[0] || k,
                type: DYNAMIC_PARAM_TUPLES[k]?.[1] || "text", placeholder: DYNAMIC_PARAM_TUPLES[k]?.[2] || "",
            }))
            : [];
    }

    function initStructuredBlockStudio(root) {
        if (!root || root.dataset.blockStudioBound === "1") return;
        root.dataset.blockStudioBound = "1";
        const kind = root.dataset.schemaKind || "promo_banner";
        const canEdit = root.dataset.canEdit === "1";
        const fieldsWrap = root.querySelector(".js-block-studio-fields");
        const previewWrap = root.querySelector(".js-block-studio-preview");
        if (!fieldsWrap || !previewWrap) return;

        const state = parseJsonObj(root.dataset.initialParams);
        const manifestDefs = parseSchemaDefsFromManifest(root.dataset.parameterSchema);
        const defs = manifestDefs.length > 0 ? manifestDefs : (SCHEMA_DEFS[kind] || SCHEMA_DEFS.promo_banner);
        const row = mkEl("div", { className: "row g-2.5" });
        const onChg = () => {
            renderStructuredPreview(previewWrap, kind, state);
            syncFormParams(JSON.stringify(state));
        };
        defs.forEach((def) => row.appendChild(buildParamFieldNode(def, state, canEdit, "col-12 col-md-6", onChg)));
        fieldsWrap.appendChild(row);
        if (kind === "feature_pillars") {
            renderRepeaterListEditor(fieldsWrap, state, {
                key: "pillars", title: "Feature Pillar Cards", addText: "Add card", rmText: "Remove card",
                cols: [
                    ["icon", "Icon (bi bi-...)", "col-4", false], ["title", "Title", "col-4", false],
                    ["description", "Description", "col-4", false],
                ],
                defaultRow: { icon: "bi bi-check2-circle", title: "New Feature", description: "" },
            }, canEdit, onChg);
        }
        onChg();
        bindSaveAction(
            root.querySelector(".js-block-studio-save"), canEdit, root.querySelector(".js-block-studio-status"),
            "Saving block...", "Block saved.", () => putRecord(root, { params_json: JSON.stringify(state) })
        );
    }

    function initQuickSettingsCard(root) {
        if (!root || root.dataset.quickCardBound === "1") return;
        root.dataset.quickCardBound = "1";
        const canEdit = root.dataset.canEdit === "1";
        const dynWrap = root.querySelector(".js-plugin-dynamic-params");
        const params = parseJsonObj(root.dataset.initialParams);
        const defs = resolveQuickCardDefs(
            parseSchemaDefsFromManifest(root.dataset.parameterSchema), root.dataset.configFields
        );
        if (dynWrap && defs.length > 0) {
            const onChg = () => syncFormParams(JSON.stringify(params));
            defs.forEach((d) => dynWrap.appendChild(buildParamFieldNode(d, params, canEdit, "col-12 col-md-4", onChg)));
        }
        bindSaveAction(
            root.querySelector(".js-plugin-quick-save"), canEdit, root.querySelector(".js-plugin-quick-status"),
            "Saving settings...", "Plugin settings saved.", () => {
                const payload = {};
                root.querySelectorAll(".js-pq-field").forEach((el) => {
                    const k = el.dataset.pqKey;
                    if (!k) return;
                    if (el instanceof HTMLInputElement && el.type === "checkbox") payload[k] = el.checked ? 1 : 0;
                    else if (el instanceof HTMLInputElement && el.type === "number") {
                        payload[k] = Number.parseInt(el.value || "1", 10);
                    } else if ("value" in el) payload[k] = el.value;
                });
                if (defs.length > 0) payload.params_json = JSON.stringify(params);
                return putRecord(root, payload);
            }
        );
    }

    function initAll(scope) {
        const c = scope instanceof Element || scope instanceof Document ? scope : document;
        c.querySelectorAll(".js-cms-block-studio").forEach(initStructuredBlockStudio);
        c.querySelectorAll(".js-cms-plugin-quick-card").forEach(initQuickSettingsCard);
    }
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
    else initAll(document);
    document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));
    globalThis.AmmonlyCmsPluginBlockStudio = {
        initAll, initStructuredBlockStudio, initQuickSettingsCard, parseSchemaDefsFromManifest,
    };
})();
