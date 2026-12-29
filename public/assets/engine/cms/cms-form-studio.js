/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/engine/cms/cms-form-studio.js
 * @description Declarative CMS Form Studio controller (`cms_form` view on `cms_pages`).
 */
(function () {
    const UI = globalThis.AmmonlyUiTypes?.ID || {};
    const uid = (key, fb) => UI[key] || fb;
    const [ID_STR, ID_TXT, ID_EML, ID_TEL, ID_URL] = [
        uid("STRING_INPUT", 1001), uid("TEXT_AREA", 1002), uid("EMAIL_INPUT", 1003),
        uid("PHONE_INPUT", 1006), uid("URL_INPUT", 1007),
    ];
    const [ID_INT, ID_DEC, ID_DATE, ID_BOOL, ID_SEL, ID_MUL] = [
        uid("INTEGER_NUMBER", 2001), uid("DECIMAL_NUMBER", 2002), uid("DATE_PICKER", 4001),
        uid("BOOLEAN_TOGGLE", 5001), uid("SINGLE_SELECT", 6001), uid("MULTI_SELECT", 6015),
    ];
    const UITYPES = [
        [ID_STR, `Text (${ID_STR})`], [ID_TXT, `Textarea (${ID_TXT})`], [ID_EML, `Email (${ID_EML})`],
        [ID_TEL, `Phone (${ID_TEL})`], [ID_URL, `URL (${ID_URL})`], [ID_INT, `Integer (${ID_INT})`],
        [ID_DEC, `Decimal (${ID_DEC})`], [ID_DATE, `Date (${ID_DATE})`], [ID_BOOL, `Checkbox (${ID_BOOL})`],
        [ID_SEL, `Select (${ID_SEL})`], [ID_MUL, `Multi-Select (${ID_MUL})`],
    ];
    const fDef = (field_key, uitype_id, en, required, width_columns = 12, options = []) => ({
        field_key, uitype_id, labels: { en }, required, width_columns, options,
    });
    const optDef = (value, en) => ({ value, labels: { en } });
    const PRESETS = {
        lead: () => ({ form_type: "lead", fields: [
            fDef("company_name", ID_STR, "Company Name", true, 6), fDef("tax_id", ID_STR, "Tax ID", false, 6),
            fDef("full_name", ID_STR, "Full Name", true, 12), fDef("email", ID_EML, "Work Email", true, 6),
            fDef("phone", ID_TEL, "Phone", true, 6), fDef("message", ID_TXT, "Project Scope", false, 12),
        ] }),
        contact: () => ({ form_type: "contact", fields: [
            fDef("full_name", ID_STR, "Full Name", true, 12), fDef("email", ID_EML, "Email", true, 6),
            fDef("phone", ID_TEL, "Phone", false, 6), fDef("message", ID_TXT, "Message", true, 12),
        ] }),
        ticket: () => ({ form_type: "ticket", fields: [
            fDef("full_name", ID_STR, "Your Name", true, 6), fDef("email", ID_EML, "Email", true, 6),
            fDef("subject", ID_STR, "Issue Subject", true, 12),
            fDef("category", ID_SEL, "Category", true, 6, [
                optDef("technical", "Technical Support"), optDef("billing", "Billing & Licensing"),
            ]),
            fDef("priority", ID_SEL, "Priority", true, 6, [
                optDef("normal", "Normal"), optDef("high", "High"), optDef("urgent", "Urgent"),
            ]),
            fDef("description", ID_TXT, "Issue Description", true, 12),
        ] }),
        newsletter: () => ({ form_type: "newsletter",
            fields: [
                fDef("email", ID_EML, "Email Address", true, 6),
                fDef("first_name", ID_STR, "First Name", false, 6),
            ],
            consents: [{
                clause_key: "newsletter_opt_in", required: true, require_double_opt_in: true,
                wordings: { en: "I agree to receive email newsletters and confirm via Double Opt-In." },
            }],
        }),
    };
    const t = (k, fb) => { const o = globalThis.AmmonlyUtils?.t?.(k, fb); return typeof o === "string" && o ? o : fb; };
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";
    const prefixScopedPath = (rawPath, el) => {
        let b = String(el?.dataset?.basePath || "");
        while (b.endsWith("/")) b = b.slice(0, -1);
        if (b) return rawPath.startsWith(`${b}/`) ? rawPath : `${b}${rawPath}`;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    };

    function defaultSchema(fallbackKey) {
        const gdpr = "I acknowledge the Privacy Policy and consent to processing my data to handle this request.";
        return {
            form_key: fallbackKey || "contact_form", form_type: "lead", is_active: true,
            campaign_public_name: "", redirect_url: "", require_pow: false,
            block_disposable_emails: true, rate_limit_per_window: 15,
            submit_button_labels: { en: "Send Inquiry", pl: "" },
            thank_you_messages: { en: "Thank you! Your submission has been received.", pl: "" },
            inactive_messages: { en: "This form is currently closed and not accepting new submissions.", pl: "" },
            fixed_context: {},
            allowed_url_params: ["utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content"],
            fields: PRESETS.contact().fields,
            consents: [{ clause_key: "privacy_accepted", wordings: { en: gdpr }, required: true }],
        };
    }

    function parseInitialSchema(rawJson, fallbackKey) {
        const base = defaultSchema(fallbackKey);
        if (typeof rawJson !== "string" || rawJson.trim() === "") return base;
        try {
            const p = JSON.parse(rawJson);
            if (!p || typeof p !== "object") return base;
            return {
                ...base, ...p,
                fields: Array.isArray(p.fields) && p.fields.length > 0 ? p.fields : base.fields,
                consents: Array.isArray(p.consents) && p.consents.length > 0 ? p.consents : base.consents,
            };
        } catch { return base; }
    }

    const formatFixedContext = (map) => (!map || typeof map !== "object")
        ? "" : Object.entries(map).map(([k, v]) => `${k}=${v}`).join("\n");
    function parseFixedContextText(text) {
        const out = {};
        String(text || "").split(/\r?\n/).forEach((line) => {
            const idx = line.indexOf("=");
            if (idx <= 0) return;
            const k = line.slice(0, idx).trim().toLowerCase().replaceAll(/[^\w]/g, "_");
            const v = line.slice(idx + 1).trim();
            if (k && v) out[k] = v;
        });
        return out;
    }
    const parseSelectOptionsText = (text) => String(text || "").split(",").map((s) => s.trim()).filter(Boolean)
        .map((val) => ({ value: val.toLowerCase().replaceAll(/[^\w\-]/g, "_"), labels: { en: val } }));
    const mkEl = (tag, props = {}) => Object.assign(document.createElement(tag), props);
    const mkInput = (cls, val, ph, disabled) => mkEl("input", {
        type: "text", className: `form-control form-control-sm ${cls}`,
        value: String(val ?? ""), placeholder: ph, disabled,
    });
    function createRemoveBtn(disabled, label, onClick) {
        const btn = mkEl("button", {
            type: "button", className: "btn btn-sm btn-ghost-danger", disabled, title: label,
        });
        btn.setAttribute("aria-label", label);
        const icon = mkEl("i", { className: "bi bi-trash" });
        icon.setAttribute("aria-hidden", "true");
        btn.appendChild(icon);
        btn.addEventListener("click", onClick);
        return btn;
    }

    function createFieldRow(fld, disabled, onChange, onRemove) {
        const row = mkEl("div", {
            className: "row g-2 align-items-center p-2 rounded border bg-body-tertiary js-fs-field-row",
        });
        const sel = mkEl("select", { className: "form-select form-select-sm js-f-uitype", disabled });
        UITYPES.forEach(([id, lbl]) => {
            const opt = mkEl("option", { value: String(id), textContent: lbl });
            if (Number(fld.uitype_id || ID_STR) === id) opt.selected = true;
            sel.appendChild(opt);
        });
        const widthSel = mkEl("select", { className: "form-select form-select-sm js-f-width", disabled });
        [[12, "12 col"], [6, "6 col"]].forEach(([w, tLbl]) => {
            const opt = mkEl("option", { value: String(w), textContent: tLbl });
            if (Number(fld.width_columns || 12) === w) opt.selected = true;
            widthSel.appendChild(opt);
        });
        const rawOpts = Array.isArray(fld.options) ? fld.options : [];
        const optStr = rawOpts.map((o) => o?.value || "").filter(Boolean).join(", ");
        [
            ["col-6 col-md-2", mkInput("font-monospace js-f-key", fld.field_key || "", "field_key", disabled)],
            ["col-6 col-md-2", sel],
            ["col-6 col-md-2", mkInput("js-f-lbl-en", fld.labels?.en || "", "Label (EN)", disabled)],
            ["col-6 col-md-2", mkInput("js-f-lbl-pl", fld.labels?.pl || "", "Label (PL)", disabled)],
            ["col-6 col-md-2", mkInput("js-f-opts", optStr, "Options (a, b)", disabled)],
            ["col-3 col-md-1", widthSel],
        ].forEach(([c, el]) => { const d = mkEl("div", { className: c }); d.appendChild(el); row.appendChild(d); });

        const reqWrap = mkEl("div", { className: "form-check mb-0" });
        reqWrap.append(
            mkEl("input", {
                type: "checkbox", className: "form-check-input js-f-req", checked: Boolean(fld.required), disabled,
            }),
            mkEl("span", { className: "form-check-label extra-small", textContent: "Req" })
        );
        const actCol = mkEl("div", {
            className: "col-3 col-md-1 d-flex align-items-center justify-content-end gap-1",
        });
        actCol.append(reqWrap, createRemoveBtn(disabled, t("Remove field", "Remove field"), onRemove));
        row.appendChild(actCol);
        row.addEventListener("input", onChange);
        row.addEventListener("change", onChange);
        return row;
    }

    function createConsentRow(cns, disabled, onChange, onRemove) {
        const row = mkEl("div", {
            className: "row g-2 align-items-center p-2 rounded border bg-body-tertiary js-fs-consent-row",
        });
        [
            ["col-12 col-md-2", mkInput("font-monospace js-c-key", cns.clause_key || "", "clause_key", disabled)],
            ["col-12 col-md-4", mkInput("js-c-en", cns.wordings?.en || "", "Exact GDPR wording (EN)", disabled)],
            ["col-12 col-md-3", mkInput("js-c-pl", cns.wordings?.pl || "", "Exact GDPR wording (PL)", disabled)],
        ].forEach(([c, el]) => { const d = mkEl("div", { className: c }); d.appendChild(el); row.appendChild(d); });

        const mkChk = (cls, checked, txt) => {
            const w = mkEl("label", { className: "form-check mb-0 extra-small" });
            w.append(
                mkEl("input", { type: "checkbox", className: `form-check-input ${cls}`, checked, disabled }),
                mkEl("span", { className: "form-check-label", textContent: txt })
            );
            return w;
        };
        const flagsCol = mkEl("div", {
            className: "col-12 col-md-3 d-flex align-items-center justify-content-end gap-2",
        });
        flagsCol.append(
            mkChk("js-c-req", cns.required !== false, t("Required", "Required")),
            mkChk("js-c-doi", Boolean(cns.require_double_opt_in), "DOI"),
            createRemoveBtn(disabled, t("Remove consent", "Remove consent"), onRemove)
        );
        row.appendChild(flagsCol);
        row.addEventListener("input", onChange);
        row.addEventListener("change", onChange);
        return row;
    }
    function collectSchemaFromDom(root) {
        const val = (sel) => String(root.querySelector(sel)?.value || "").trim();
        const chk = (sel) => Boolean(root.querySelector(sel)?.checked);
        const fields = Array.from(root.querySelectorAll(".js-fs-field-row")).map((r) => {
            const uitype = Number.parseInt(r.querySelector(".js-f-uitype")?.value || String(ID_STR), 10) || ID_STR;
            const en = String(r.querySelector(".js-f-lbl-en")?.value || "").trim();
            const pl = String(r.querySelector(".js-f-lbl-pl")?.value || "").trim();
            return {
                field_key: String(r.querySelector(".js-f-key")?.value || "").trim(), uitype_id: uitype,
                labels: { ...(en ? { en } : {}), ...(pl ? { pl } : {}) },
                required: Boolean(r.querySelector(".js-f-req")?.checked),
                width_columns: Number.parseInt(r.querySelector(".js-f-width")?.value || "12", 10) === 6 ? 6 : 12,
                options: [ID_SEL, ID_MUL].includes(uitype)
                    ? parseSelectOptionsText(r.querySelector(".js-f-opts")?.value || "") : [],
            };
        }).filter((f) => f.field_key !== "");

        const consents = Array.from(root.querySelectorAll(".js-fs-consent-row")).map((r) => {
            const en = String(r.querySelector(".js-c-en")?.value || "").trim();
            const pl = String(r.querySelector(".js-c-pl")?.value || "").trim();
            return {
                clause_key: String(r.querySelector(".js-c-key")?.value || "").trim(),
                wordings: { ...(en ? { en } : {}), ...(pl ? { pl } : {}) },
                required: Boolean(r.querySelector(".js-c-req")?.checked),
                require_double_opt_in: Boolean(r.querySelector(".js-c-doi")?.checked),
            };
        }).filter((c) => c.clause_key !== "");
        const subPl = val('[data-fs-map="submit_button_labels"][data-lang="pl"]');
        const thxPl = val('[data-fs-map="thank_you_messages"][data-lang="pl"]');
        return {
            form_key: val('[data-fs-key="form_key"]') || root.dataset.pageSlug || "cms_form",
            form_type: val('[data-fs-key="form_type"]') || "lead", is_active: chk('[data-fs-key="is_active"]'),
            campaign_public_name: val('[data-fs-key="campaign_public_name"]') || null,
            redirect_url: val('[data-fs-key="redirect_url"]') || null,
            require_pow: chk('[data-fs-key="require_pow"]'),
            block_disposable_emails: chk('[data-fs-key="block_disposable_emails"]'),
            submit_button_labels: {
                en: val('[data-fs-map="submit_button_labels"][data-lang="en"]') || "Send Inquiry",
                ...(subPl ? { pl: subPl } : {}),
            },
            thank_you_messages: {
                en: val('[data-fs-map="thank_you_messages"][data-lang="en"]')
                    || "Thank you! Your submission has been received.",
                ...(thxPl ? { pl: thxPl } : {}),
            },
            allowed_url_params: val(".js-fs-utms").split(",").map((s) => s.trim()).filter(Boolean),
            fixed_context: parseFixedContextText(val(".js-fs-fixed-ctx")), fields, consents,
        };
    }

    function syncHiddenEngineInput(root) {
        const json = JSON.stringify(collectSchemaFromDom(root));
        document.querySelectorAll('[name="form_schema_json"], [data-field-name="form_schema_json"]').forEach((el) => {
            if ("value" in el) el.value = json;
        });
        return json;
    }
    async function loadFormStats(root) {
        const id = Number.parseInt(root.dataset.recordId || "0", 10);
        if (id <= 0 || !globalThis.AmmonlyApiClient?.raw) return;
        const mod = encodeURIComponent(root.dataset.module || "cms_pages"), tier = (root.dataset.tier || "").trim();
        const url = prefixScopedPath(`/api/v1/engine/${mod}/${id}/form-stats`, root);
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { "Accept": "application/json", ...(tier ? { "X-Admin-Tier": tier } : {}) },
            });
            if (!resp.ok) return;
            const st = (await resp.json())?.data?.stats || {};
            ["views", "accepted", "materialized", "rejected_spam", "rejected_validation"].forEach((k) => {
                const el = root.querySelector(`[data-form-stat="${k}"]`); if (el) el.textContent = String(st[k] ?? 0);
            });
            const rateEl = root.querySelector('[data-form-stat="conversion_rate"]');
            if (rateEl) rateEl.textContent = `${Number(st.conversion_rate ?? 0).toFixed(1)}%`;
        } catch (err) { globalThis.console?.debug?.("Form stats unavailable", err); }
    }
    async function saveFormSchema(root, saveBtn, statusEl) {
        const id = Number.parseInt(root.dataset.recordId || "0", 10);
        if (id <= 0 || !globalThis.AmmonlyApiClient?.raw) return;
        const json = syncHiddenEngineInput(root);
        const mod = encodeURIComponent(root.dataset.module || "cms_pages"), tier = (root.dataset.tier || "").trim();
        const url = prefixScopedPath(`/api/v1/engine/${mod}/${id}`, root);
        saveBtn.disabled = true;
        if (statusEl) statusEl.textContent = t("Saving form schema...", "Saving form schema...");
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": getCsrfToken(),
                    ...(tier ? { "X-Admin-Tier": tier } : {}),
                },
                body: JSON.stringify({ form_schema_json: json }),
            });
            if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
            if (statusEl) statusEl.textContent = t("Form schema saved.", "Form schema saved.");
            globalThis.AmmonlyUtils?.showToast?.("success", t("Form schema saved.", "Form schema saved."));
            loadFormStats(root);
        } catch (err) {
            if (statusEl) statusEl.textContent = `${t("Save failed", "Save failed")}: ${err.message}`;
        } finally { saveBtn.disabled = false; }
    }
    function initFormStudio(root) {
        if (!root || root.dataset.formStudioBound === "1") return;
        root.dataset.formStudioBound = "1";
        const disabled = root.dataset.canEdit !== "1";
        const fieldsBox = root.querySelector(".js-fs-fields-list");
        const consentsBox = root.querySelector(".js-fs-consents-list");
        const statusEl = root.querySelector(".js-form-studio-status");
        let state = parseInitialSchema(root.dataset.initialSchema || "", root.dataset.pageSlug || "contact_form");

        const renderState = () => {
            const setV = (s, v) => {
                const e = root.querySelector(s); if (e && "value" in e) e.value = String(v ?? "");
            };
            const setC = (s, v) => {
                const e = root.querySelector(s); if (e && "checked" in e) e.checked = Boolean(v);
            };
            setV('[data-fs-key="form_key"]', state.form_key);
            setV('[data-fs-key="form_type"]', state.form_type);
            setV('[data-fs-key="campaign_public_name"]', state.campaign_public_name || "");
            setV('[data-fs-key="redirect_url"]', state.redirect_url || "");
            setV('[data-fs-map="submit_button_labels"][data-lang="en"]', state.submit_button_labels?.en || "");
            setV('[data-fs-map="submit_button_labels"][data-lang="pl"]', state.submit_button_labels?.pl || "");
            setV('[data-fs-map="thank_you_messages"][data-lang="en"]', state.thank_you_messages?.en || "");
            setV('[data-fs-map="thank_you_messages"][data-lang="pl"]', state.thank_you_messages?.pl || "");
            setV(".js-fs-utms", (state.allowed_url_params || []).join(", "));
            setV(".js-fs-fixed-ctx", formatFixedContext(state.fixed_context));
            setC('[data-fs-key="is_active"]', state.is_active !== false);
            setC('[data-fs-key="require_pow"]', Boolean(state.require_pow));
            setC('[data-fs-key="block_disposable_emails"]', state.block_disposable_emails !== false);

            const onSync = () => syncHiddenEngineInput(root);
            const fNodes = (state.fields || []).map((f, i) => createFieldRow(f, disabled, onSync, () => {
                state = collectSchemaFromDom(root); state.fields.splice(i, 1); renderState();
            }));
            const cNodes = (state.consents || []).map((c, i) => createConsentRow(c, disabled, onSync, () => {
                state = collectSchemaFromDom(root); state.consents.splice(i, 1); renderState();
            }));
            fieldsBox?.replaceChildren(...fNodes);
            consentsBox?.replaceChildren(...cNodes);
            syncHiddenEngineInput(root);
        };

        root.addEventListener("input", () => syncHiddenEngineInput(root));
        root.addEventListener("change", () => syncHiddenEngineInput(root));
        root.querySelector(".js-fs-add-field")?.addEventListener("click", () => {
            state = collectSchemaFromDom(root);
            state.fields.push(fDef(`field_${state.fields.length + 1}`, ID_STR, "New Field", false, 12));
            renderState();
        });
        root.querySelector(".js-fs-add-consent")?.addEventListener("click", () => {
            state = collectSchemaFromDom(root);
            const cKey = `consent_${state.consents.length + 1}`;
            state.consents.push({ clause_key: cKey, wordings: { en: "I agree to..." } });
            renderState();
        });
        root.querySelectorAll(".js-form-studio-preset").forEach((btn) => btn.addEventListener("click", () => {
            const fn = PRESETS[btn.dataset.preset || ""];
            if (fn) { state = { ...collectSchemaFromDom(root), ...fn() }; renderState(); }
        }));
        root.querySelector(".js-form-studio-refresh-stats")?.addEventListener("click", () => loadFormStats(root));
        root.querySelector(".js-form-studio-save")?.addEventListener("click", (ev) => {
            if (!disabled) saveFormSchema(root, ev.currentTarget, statusEl);
        });
        renderState();
        loadFormStats(root);
    }

    function initAll(scope) {
        (scope instanceof Element || scope instanceof Document ? scope : document)
            .querySelectorAll?.(".js-cms-form-studio")?.forEach(initFormStudio);
    }
    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => initAll(document));
        else initAll(document);
        document.addEventListener("htmx:afterSwap", (evt) => initAll(evt.target || document));
    }
    globalThis.AmmonlyCmsFormStudio = {
        initAll, initFormStudio, parseInitialSchema, collectSchemaFromDom, parseFixedContextText,
    };
})();
