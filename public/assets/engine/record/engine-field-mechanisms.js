/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-field-mechanisms.js
 * @description 3-Axis client runtime: 450 ms idle evaluation, Axis-2 widgets, and live duplicate collision banner.
 * @module Engine/Record/FieldMechanisms
 */
(function () {
    const IDLE_DELAY_MS = 450;
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document === "undefined"
            ? "" : (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content") || ""));
    const prefixUrl = (p) => typeof globalThis.AmmonlyUtils?.prefixPath === "function"
        ? globalThis.AmmonlyUtils.prefixPath(p) : p;
    const customWidgets = new Map();
    const core = () => globalThis.AmmonlyFieldPatternCore;
    const mkEl = (tag, cls = "", txt = "") => {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (txt) el.textContent = txt;
        return el;
    };
    const mkIcon = (cls) => { const ic = mkEl("i", cls); ic.setAttribute("aria-hidden", "true"); return ic; };

    const REASON_LABELS = {
        same_identifier: "Same identifier", same_phone: "Same phone number",
        same_email: "Same email address", same_domain: "Same website domain",
        normalized_legal_form: "Similar name (legal form)", typo_1_2_chars: "Similar name (typo)",
    };
    const MODE_HEADINGS = {
        block: "Saving blocked: duplicate record exists in module",
        require_reason: "Reason required to save duplicate record",
    };

    function collectFormContext(formEl) {
        const ctx = {};
        formEl?.querySelectorAll?.("input[name], select[name], textarea[name]")?.forEach((el) => {
            if (el.name && !el.name.endsWith("[]")) ctx[el.name] = el.value;
        });
        return ctx;
    }

    function setFieldValidationState(formEl, fieldKey, rowEl, result) {
        if (!formEl || !fieldKey) return;
        if (!result.valid) {
            rowEl?.querySelector?.(".js-am-checksum-badge")?.classList.add("d-none");
            const hl = globalThis.AmmonlyRecordFormValidation?.highlightInvalidField;
            if (hl) hl(formEl, fieldKey, result.error); else rowEl?.classList.add("is-invalid");
            return;
        }
        globalThis.AmmonlyFormValidationCore?.clearFieldError?.(formEl, fieldKey);
        rowEl?.classList.remove("is-invalid");
        rowEl?.querySelector?.(".js-am-checksum-badge")?.classList.toggle("d-none", !result.verifiedChecksum);
    }

    function resolveSafeRecordUrl(item, routeUrl) {
        const rawUrl = item.url || (routeUrl && item.id ? `${routeUrl}/${item.id}` : "");
        return (item.can_open && typeof rawUrl === "string" && rawUrl.startsWith("/") && !rawUrl.startsWith("//"))
            ? rawUrl : "";
    }

    function appendDuplicateLinkIfAllowed(banner, first, routeUrl) {
        const safeUrl = resolveSafeRecordUrl(first, routeUrl);
        if (!safeUrl) return;
        banner.appendChild(document.createTextNode(" "));
        const link = mkEl("a", "fw-semibold text-decoration-underline ms-1",
            String(first.title || __t("Open existing record")));
        Object.assign(link, { href: safeUrl, target: "_blank", rel: "noopener noreferrer" });
        banner.appendChild(link);
    }

    function mkDupBtn(cls, label, onClick) {
        const btn = mkEl("button", `btn btn-sm py-0 px-2 ${cls}`, __t(label));
        btn.type = "button";
        btn.addEventListener("click", onClick);
        return btn;
    }

    function handleUseRecordClick(first, safeUrl, ctx) {
        const ev = typeof CustomEvent === "function" ? new CustomEvent("amm:duplicateRecordSelected", {
            bubbles: true, cancelable: true, detail: { module: ctx.mod, record: first },
        }) : null;
        const allowNav = ev && ctx.formEl?.dispatchEvent ? ctx.formEl.dispatchEvent(ev) : true;
        if (allowNav && safeUrl) globalThis.AmmonlySafeRedirector?.safeRedirect?.(safeUrl, safeUrl);
    }

    function appendReasonOverrideInput(banner, ctx) {
        const inp = Object.assign(mkEl("input", "form-control form-control-sm mt-1 js-am-dup-reason-input"), {
            type: "text", name: "_duplicate_override_reason",
            placeholder: __t("Enter reason for creating a duplicate (min. 3 chars)..."),
        });
        inp.addEventListener("input", () => {
            const ok = String(inp.value || "").trim().length >= 3;
            setFieldValidationState(ctx.formEl, ctx.fieldKey, ctx.rowEl, {
                valid: ok, error: ok ? "" : __t("Reason required to save duplicate record"),
            });
        });
        banner.appendChild(inp);
    }

    function appendCollisionActions(banner, first, mode, ctx) {
        const bar = mkEl("div", "d-flex flex-wrap align-items-center gap-1 mt-1 js-am-dup-actions");
        const rKey = first.match_reason && REASON_LABELS[first.match_reason];
        const taxTxt = first.tax_identifier ? `ID: ${first.tax_identifier}` : "";
        const metaTxt = [rKey ? __t(rKey) : "", first.city, taxTxt, first.updated_at].filter(Boolean).join(" · ");
        if (metaTxt) bar.appendChild(mkEl("span", "small opacity-75 me-1 js-am-dup-meta", metaTxt));
        const safeUrl = resolveSafeRecordUrl(first, ctx.routeUrl);
        if (first.can_open && first.id) {
            bar.appendChild(mkDupBtn("btn-outline-primary js-am-dup-use", "Use this record", () =>
                handleUseRecordClick(first, safeUrl, ctx)));
        }
        const curId = Number(ctx.formEl?.dataset?.id || 0);
        if (first.can_merge && first.id && curId > 0) {
            bar.appendChild(mkDupBtn("btn-outline-secondary js-am-dup-merge", "Merge", () =>
                globalThis.AmmonlyBulkMerge?.openMergeModal?.(ctx.mod, [curId, Number(first.id)])));
        }
        if (mode === "warn") {
            bar.appendChild(mkDupBtn("btn-ghost-secondary js-am-dup-ignore", "Ignore", () => banner.remove?.()));
        }
        const count = bar._children ? bar._children.length : (bar.childNodes?.length || 0);
        if (count > 0) banner.appendChild(bar);
        if (mode === "require_reason") appendReasonOverrideInput(banner, ctx);
    }

    function renderDuplicateBannerDom(banner, matches, mode, ctx) {
        const first = matches[0];
        const isBlock = mode === "block";
        banner.textContent = "";
        const addText = (txt) => banner.appendChild(document.createTextNode(String(txt)));
        const addStrong = (txt) => banner.appendChild(mkEl("strong", "", String(txt)));
        banner.appendChild(mkIcon(`bi ${isBlock ? "bi-octagon-fill" : "bi-exclamation-triangle-fill"} me-1`));

        const headTxt = __t(MODE_HEADINGS[mode] || "Matching record exists in module");
        addText(`${headTxt} `);
        addStrong(first.module_label || ctx.mod);
        const fLabel = first.matched_field_label || first.field_label || ctx.fieldKey;
        const countSuffix = matches.length > 1 ? ` · ${matches.length}` : "";
        addText(` (${__t("Matched field")}: ${fLabel}${countSuffix})`);
        if (first.owner_name) { addText(` · ${__t("Owner")}: `); addStrong(first.owner_name); }
        appendDuplicateLinkIfAllowed(banner, first, ctx.routeUrl);
        appendCollisionActions(banner, first, mode, ctx);
        return headTxt;
    }

    async function fetchDuplicatePreview(mod, formEl, fieldKey, value) {
        const fetcher = globalThis.AmmonlyApiClient?.raw || globalThis.fetch?.bind(globalThis);
        if (!mod || !fetcher) return null;
        const headers = {
            "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": getCsrfToken(),
        };
        const res = await fetcher(prefixUrl(`/api/v1/engine/${encodeURIComponent(mod)}/duplicates-preview`), {
            method: "POST", headers,
            body: JSON.stringify({
                field_key: fieldKey, value,
                exclude_record_id: formEl.dataset?.id ? Number(formEl.dataset.id) : null,
                context: collectFormContext(formEl),
            }),
        }).catch(() => null);
        return res ? res.json().catch(() => ({})) : {};
    }

    async function checkLiveDuplicate(formEl, rowEl, fieldKey, value, spec) {
        const mod = formEl?.dataset?.module || "";
        if (!mod || !spec?.dupMode || spec.dupMode === "none") return null;
        let banner = rowEl.nextElementSibling?.classList?.contains("js-am-dup-banner")
            ? rowEl.nextElementSibling : null;
        if (!value) { banner?.remove?.(); return null; }

        const json = await fetchDuplicatePreview(mod, formEl, fieldKey, value);
        const matches = Array.isArray(json?.data?.matches) ? json.data.matches : [];
        if (matches.length === 0) { banner?.remove?.(); return null; }
        if (!banner) {
            banner = mkEl("div");
            banner.setAttribute("role", "status");
            rowEl.after(banner);
        }
        const mode = String(json?.data?.duplicate_mode || json?.data?.mode || spec.dupMode || "warn");
        const isBlock = mode === "block";
        const tone = isBlock
            ? "bg-danger-subtle text-danger-emphasis border-danger-subtle"
            : "bg-warning-subtle text-warning-emphasis border-warning-subtle";
        banner.className = `js-am-dup-banner engine-dup-live-banner px-2 py-1 mt-1 mb-2 border ${tone}`;
        const ctx = { mod, fieldKey, routeUrl: formEl.dataset?.routeUrl, formEl, rowEl };
        const headTxt = renderDuplicateBannerDom(banner, matches, mode, ctx);
        const curReason = String(formEl?.querySelector?.('[name="_duplicate_override_reason"]')?.value || "").trim();
        if (isBlock || (mode === "require_reason" && curReason.length < 3)) {
            setFieldValidationState(formEl, fieldKey, rowEl, { valid: false, error: headTxt });
        }
        return matches;
    }

    function mountStepperButtons(rowEl, inputEl, spec) {
        if (rowEl.querySelector(".js-am-stepper-inc")) return;
        const step = Number(spec?.bounds?.step || inputEl.step || 1) || 1;
        const mkStep = (delta, cls, icon, label) => {
            const btn = mkEl("button", `btn btn-sm btn-outline-secondary engine-num-stepper-btn ${cls}`);
            btn.type = "button";
            btn.setAttribute("aria-label", __t(label));
            btn.appendChild(mkIcon(`bi ${icon}`));
            btn.addEventListener("click", () => {
                let next = (Number.parseFloat(inputEl.value) || 0) + delta;
                if (spec?.bounds?.allow_negative === false || Number(spec?.bounds?.min) >= 0) {
                    next = Math.max(Number(spec?.bounds?.min ?? 0), next);
                }
                inputEl.value = String(Math.round(next * 10000) / 10000);
                inputEl.dispatchEvent(new Event("change", { bubbles: true }));
            });
            return btn;
        };
        inputEl.after(
            mkStep(-step, "js-am-stepper-dec", "bi-dash", "Decrease value"),
            mkStep(step, "js-am-stepper-inc", "bi-plus", "Increase value")
        );
    }

    function mountSegmentedPills(inputEl) {
        if (inputEl.tagName !== "SELECT" || (inputEl.options?.length ?? 99) > 7) return;
        const grp = mkEl("div", "btn-group btn-group-sm engine-seg-pills flex-wrap");
        Array.from(inputEl.options).filter((o) => o.value !== "").forEach((opt) => {
            const b = mkEl("button", `btn ${opt.selected ? "btn-primary" : "btn-outline-secondary"}`, opt.textContent);
            b.type = "button";
            b.addEventListener("click", () => {
                inputEl.value = opt.value;
                grp.querySelectorAll(".btn").forEach((x) => {
                    x.className = `btn ${x === b ? "btn-primary" : "btn-outline-secondary"}`;
                });
                inputEl.dispatchEvent(new Event("change", { bubbles: true }));
            });
            grp.appendChild(b);
        });
        inputEl.classList.add("d-none");
        inputEl.after(grp);
    }

    function mountMaskedBadge(rowEl, inputEl) {
        if (rowEl.querySelector(".js-am-checksum-badge")) return;
        const b = mkEl("span", "input-group-text text-success d-none js-am-checksum-badge");
        b.title = __t("Checksum verified");
        b.appendChild(mkIcon("bi bi-patch-check-fill"));
        inputEl.after(b);
    }

    function mountNumericInputEnhancements(inputEl, isCalc) {
        if (isCalc && inputEl.type === "number") {
            inputEl.type = "text";
            inputEl.setAttribute("inputmode", "decimal");
        }
        inputEl.addEventListener("wheel", (e) => { if (document.activeElement === inputEl) e.preventDefault(); },
            { passive: false });
    }

    function mountAutogrowTextarea(inputEl) {
        if (inputEl.tagName !== "TEXTAREA") return;
        const resize = () => {
            inputEl.style.height = "auto";
            inputEl.style.height = `${Math.max(72, inputEl.scrollHeight)}px`;
        };
        inputEl.addEventListener("input", resize);
        resize();
    }

    function mountPhoneCountryPill(rowEl, inputEl) {
        if (rowEl.querySelector?.(".js-am-phone-dial-pill")) return;
        const pill = mkEl("span", "input-group-text font-monospace small js-am-phone-dial-pill");
        const formEl = rowEl.closest?.("form") || null;
        const syncDial = () => {
            const dial = core()?.extractPhoneDialPrefix?.(inputEl.value, collectFormContext(formEl)) || "";
            pill.textContent = dial ? `+${dial}` : "E.164";
        };
        inputEl.addEventListener("input", syncDial);
        syncDial();
        inputEl.after?.(pill);
    }

    const WIDGET_MOUNTERS = {
        masked_smart_input: (rowEl, inputEl) => mountMaskedBadge(rowEl, inputEl),
        phone_country_input: (rowEl, inputEl) => mountPhoneCountryPill(rowEl, inputEl),
        smart_numeric_input: (_rowEl, inputEl) => mountNumericInputEnhancements(inputEl, false),
        inline_calculator_input: (_rowEl, inputEl) => mountNumericInputEnhancements(inputEl, true),
        touch_stepper_input: (rowEl, inputEl, spec) => mountStepperButtons(rowEl, inputEl, spec),
        segmented_pills: (_rowEl, inputEl) => mountSegmentedPills(inputEl),
        autogrow_counter_input: (_rowEl, inputEl) => mountAutogrowTextarea(inputEl),
    };

    function preprocessIdleInputValue(inputEl, spec) {
        const val = String(inputEl.value ?? "");
        if (spec.widget === "inline_calculator_input" && val.trim().startsWith("=")) {
            const calc = core()?.evaluateSafeFormula(val) ?? null;
            if (calc !== null) { inputEl.value = String(calc); return inputEl.value; }
        }
        if (spec.widget === "smart_numeric_input" && val.trim() !== "" && inputEl.type !== "number") {
            const cleaned = val.replace(/[^\d,.-]/g, "").replace(",", ".");
            if (cleaned && !Number.isNaN(Number(cleaned))) { inputEl.value = cleaned; return cleaned; }
        }
        if ((inputEl.type === "date" || inputEl.type === "datetime-local")
            && globalThis.AmmonlyDateTimePicker?.parseShortcutDate) {
            const parsed = globalThis.AmmonlyDateTimePicker.parseShortcutDate(val, inputEl.type === "datetime-local");
            if (parsed) { inputEl.value = parsed; return parsed; }
        }
        return val;
    }

    function bindRowMechanism(formEl, rowEl) {
        if (!rowEl || rowEl.dataset?.amBound === "1") return;
        let spec = null;
        try { spec = JSON.parse(rowEl.dataset?.amMechanism || "null"); } catch { spec = null; }
        const inputEl = spec ? rowEl.querySelector("input:not([type='hidden']), select, textarea") : null;
        if (!spec || !inputEl) return;
        if (rowEl.dataset) rowEl.dataset.amBound = "1";
        const fieldKey = rowEl.dataset?.fieldKey || "";
        if (spec.widget && !inputEl.disabled && !inputEl.readOnly) {
            (customWidgets.get(spec.widget) || WIDGET_MOUNTERS[spec.widget])?.(rowEl, inputEl, spec);
        }
        let timer = null;
        const runIdlePipeline = (commitMask = true) => {
            if (timer) { clearTimeout(timer); timer = null; }
            const val = preprocessIdleInputValue(inputEl, spec);
            const res = core()?.evaluatePatternAndBounds(val, spec, collectFormContext(formEl))
                || { valid: true, formatted: val, storage: val };
            const canAutoFormat = spec.widget === "masked_smart_input" || spec.widget === "phone_country_input";
            if (commitMask && res.valid && res.formatted && canAutoFormat && res.formatted !== inputEl.value) {
                inputEl.value = res.formatted;
            }
            setFieldValidationState(formEl, fieldKey, rowEl, res);
            if (res.valid && spec.dupMode && spec.dupMode !== "none") {
                checkLiveDuplicate(formEl, rowEl, fieldKey, res.storage || val, spec);
            }
            return res;
        };
        inputEl.addEventListener("input", () => {
            if (timer) clearTimeout(timer);
            timer = setTimeout(() => runIdlePipeline(true), IDLE_DELAY_MS);
        });
        inputEl.addEventListener("blur", () => runIdlePipeline(true));
        (spec.patternRule?.options?.refFields || []).forEach((refKey) => {
            formEl?.querySelector?.(`[name="${refKey}"]`)?.addEventListener("change", () => runIdlePipeline(true));
        });
    }

    function mountSystemFieldsAdminAssistant(formEl) {
        if (!formEl || !formEl.dataset?.mechanismCatalog || formEl.dataset?.amCatalogBound === "1") return;
        let catalog = null;
        try { catalog = JSON.parse(formEl.dataset?.mechanismCatalog || "null"); } catch { catalog = null; }
        if (!catalog) return;
        formEl.dataset.amCatalogBound = "1";
        const patInput = formEl.querySelector('[name="input_pattern"]');
        if (!patInput || formEl.querySelector(".js-am-pattern-chips")) return;
        const bar = mkEl("div", "d-flex flex-wrap gap-1 mt-1 mb-2 js-am-pattern-chips");
        Object.keys(catalog.pattern_functions || {}).forEach((fnKey) => {
            const tok = fnKey === "iban" ? "<:iban(country_code):>" : `<:${fnKey}:>`;
            const btn = mkEl("button", "btn btn-sm btn-ghost-secondary py-0 px-1 font-monospace small", tok);
            btn.type = "button";
            btn.title = `${__t("Insert validation token")}: ${tok}`;
            btn.addEventListener("click", () => {
                patInput.value = patInput.value ? `${patInput.value}${tok}` : `^${tok}$`;
                patInput.dispatchEvent(new Event("input", { bubbles: true }));
            });
            bar.appendChild(btn);
        });
        patInput.closest(".js-engine-field-row")?.after(bar);
    }

    function init(root = document) {
        const scope = root || document;
        const forms = scope?.tagName === "FORM" ? [scope] : Array.from(scope?.querySelectorAll?.("form") || []);
        if (forms.length === 0 && scope?.querySelectorAll) {
            scope.querySelectorAll("[data-am-mechanism]").forEach((row) => bindRowMechanism(row.closest("form"), row));
        }
        forms.forEach((f) => {
            f.querySelectorAll?.("[data-am-mechanism]")?.forEach((row) => bindRowMechanism(f, row));
            mountSystemFieldsAdminAssistant(f);
        });
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener?.("htmx:afterSwap", (e) => init(e?.detail?.target || document));
        document.addEventListener?.("amm:surfaceSwapped", () => init(document));
    }

    globalThis.AmmonlyFieldMechanisms = {
        IDLE_DELAY_MS, init, checkLiveDuplicate,
        registerFunction: (name, handler) => core()?.registerFunction(name, handler),
        registerWidget: (name, mountFn) => customWidgets.set(String(name), mountFn),
        evaluateSafeFormula: (expr) => core()?.evaluateSafeFormula(expr) ?? null,
        evaluatePatternAndBounds: (v, s, c) => core()?.evaluatePatternAndBounds(v, s, c),
    };
})();
