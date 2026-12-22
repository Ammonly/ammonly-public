/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-field-mechanisms.js
 * @description 3-Axis client runtime for Module `#10 system_fields` input mechanisms:
 *              450 ms debounced idle evaluation, Axis-2 UI/UX widgets, Axis-3 Layer A live
 *              duplicate collision banner (`/duplicates-preview`), and `#10` token chip helper.
 * @module Engine/Record/FieldMechanisms
 */
(function () {
    const IDLE_DELAY_MS = 450;
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content") || "")
            : "");
    const prefixUrl = (p) => typeof globalThis.AmmonlyUtils?.prefixPath === "function"
        ? globalThis.AmmonlyUtils.prefixPath(p) : p;

    const customWidgets = new Map();
    const core = () => globalThis.AmmonlyFieldPatternCore;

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
            if (globalThis.AmmonlyRecordFormValidation?.highlightInvalidField) {
                globalThis.AmmonlyRecordFormValidation.highlightInvalidField(formEl, fieldKey, result.error);
            } else {
                rowEl?.classList.add("is-invalid");
            }
            return;
        }
        globalThis.AmmonlyFormValidationCore?.clearFieldError?.(formEl, fieldKey);
        rowEl?.classList.remove("is-invalid");
        rowEl?.querySelector?.(".js-am-checksum-badge")?.classList.toggle("d-none", !result.verifiedChecksum);
    }

    function appendDuplicateLinkIfAllowed(banner, first, routeUrl) {
        const fallbackUrl = routeUrl && first.id ? `${routeUrl}/${first.id}` : "";
        const rawUrl = first.url || fallbackUrl;
        const safePath = first.can_open
            && typeof rawUrl === "string"
            && rawUrl.startsWith("/")
            && !rawUrl.startsWith("//");
        if (!safePath) return;
        banner.appendChild(document.createTextNode(" "));
        const link = document.createElement("a");
        link.href = rawUrl;
        link.target = "_blank";
        link.rel = "noopener noreferrer";
        link.className = "fw-semibold text-decoration-underline ms-1";
        link.textContent = String(first.title || __t("Open existing record"));
        banner.appendChild(link);
    }

    function renderDuplicateBannerDom(banner, first, isBlock, mod, fieldKey, routeUrl) {
        banner.textContent = "";
        const addText = (txt) => banner.appendChild(document.createTextNode(String(txt)));
        const addStrong = (txt) => {
            const strong = document.createElement("strong");
            strong.textContent = String(txt);
            banner.appendChild(strong);
        };
        const icon = document.createElement("i");
        icon.className = `bi ${isBlock ? "bi-octagon-fill" : "bi-exclamation-triangle-fill"} me-1`;
        icon.setAttribute("aria-hidden", "true");
        banner.appendChild(icon);

        const headTxt = __t(
            isBlock ? "Saving blocked: duplicate record exists in module" : "Matching record exists in module"
        );
        addText(`${headTxt} `);
        addStrong(first.module_label || mod);
        const fLabel = first.matched_field_label || first.field_label || fieldKey;
        addText(` (${__t("Matched field")}: ${fLabel})`);
        if (first.owner_name) {
            addText(` · ${__t("Owner")}: `);
            addStrong(first.owner_name);
        }
        appendDuplicateLinkIfAllowed(banner, first, routeUrl);
        return headTxt;
    }

    async function fetchDuplicatePreview(mod, formEl, fieldKey, value) {
        const fetcher = globalThis.AmmonlyApiClient?.raw || globalThis.fetch?.bind(globalThis);
        if (!mod || !fetcher) return null;
        const res = await fetcher(prefixUrl(`/api/v1/engine/${encodeURIComponent(mod)}/duplicates-preview`), {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: JSON.stringify({
                field_key: fieldKey,
                value,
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
        if (!value) { banner?.remove(); return null; }

        const json = await fetchDuplicatePreview(mod, formEl, fieldKey, value);
        const matches = Array.isArray(json?.data?.matches) ? json.data.matches : [];
        if (matches.length === 0) { banner?.remove(); return null; }
        if (!banner) {
            banner = document.createElement("div");
            banner.setAttribute("role", "status");
            rowEl.after(banner);
        }
        const isBlock = (json?.data?.duplicate_mode || json?.data?.mode || spec.dupMode) === "block";
        banner.className = `js-am-dup-banner engine-dup-live-banner px-2 py-1 mt-1 mb-2 border ${
            isBlock
                ? "bg-danger-subtle text-danger-emphasis border-danger-subtle"
                : "bg-warning-subtle text-warning-emphasis border-warning-subtle"
        }`;
        const headTxt = renderDuplicateBannerDom(banner, matches[0], isBlock, mod, fieldKey, formEl.dataset?.routeUrl);
        if (isBlock) setFieldValidationState(formEl, fieldKey, rowEl, { valid: false, error: headTxt });
        return matches;
    }

    function mountStepperButtons(rowEl, inputEl, spec) {
        if (rowEl.querySelector(".js-am-stepper-inc")) return;
        const step = Number(spec?.bounds?.step || inputEl.step || 1) || 1;
        const mkBtn = (delta, cls, icon, label) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = `btn btn-sm btn-outline-secondary engine-num-stepper-btn ${cls}`;
            btn.setAttribute("aria-label", __t(label));
            const iconEl = document.createElement("i");
            iconEl.className = `bi ${icon}`;
            iconEl.setAttribute("aria-hidden", "true");
            btn.appendChild(iconEl);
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
            mkBtn(-step, "js-am-stepper-dec", "bi-dash", "Decrease value"),
            mkBtn(step, "js-am-stepper-inc", "bi-plus", "Increase value")
        );
    }

    function mountSegmentedPills(inputEl) {
        if (inputEl.tagName !== "SELECT" || (inputEl.options?.length ?? 99) > 7) return;
        const grp = document.createElement("div");
        grp.className = "btn-group btn-group-sm engine-seg-pills flex-wrap";
        Array.from(inputEl.options).filter((o) => o.value !== "").forEach((opt) => {
            const b = document.createElement("button");
            b.type = "button";
            b.className = `btn ${opt.selected ? "btn-primary" : "btn-outline-secondary"}`;
            b.textContent = opt.textContent;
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
        const b = document.createElement("span");
        b.className = "input-group-text text-success d-none js-am-checksum-badge";
        b.title = __t("Checksum verified");
        const iconEl = document.createElement("i");
        iconEl.className = "bi bi-patch-check-fill";
        iconEl.setAttribute("aria-hidden", "true");
        b.appendChild(iconEl);
        inputEl.after(b);
    }

    function mountNumericInputEnhancements(inputEl, isCalc) {
        if (isCalc && inputEl.type === "number") {
            inputEl.type = "text";
            inputEl.setAttribute("inputmode", "decimal");
        }
        inputEl.addEventListener("wheel", (e) => {
            if (document.activeElement === inputEl) e.preventDefault();
        }, { passive: false });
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

    const WIDGET_MOUNTERS = {
        masked_smart_input: (rowEl, inputEl) => mountMaskedBadge(rowEl, inputEl),
        smart_numeric_input: (_rowEl, inputEl) => mountNumericInputEnhancements(inputEl, false),
        inline_calculator_input: (_rowEl, inputEl) => mountNumericInputEnhancements(inputEl, true),
        touch_stepper_input: (rowEl, inputEl, spec) => mountStepperButtons(rowEl, inputEl, spec),
        segmented_pills: (_rowEl, inputEl) => mountSegmentedPills(inputEl),
        autogrow_counter_input: (_rowEl, inputEl) => mountAutogrowTextarea(inputEl),
    };

    function mountAxis2Widget(rowEl, inputEl, spec) {
        const w = spec?.widget;
        if (!w || inputEl.disabled || inputEl.readOnly) return;
        const handler = customWidgets.get(w) || WIDGET_MOUNTERS[w];
        handler?.(rowEl, inputEl, spec);
    }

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
        mountAxis2Widget(rowEl, inputEl, spec);

        let timer = null;
        const runIdlePipeline = (commitMask = true) => {
            if (timer) { clearTimeout(timer); timer = null; }
            const val = preprocessIdleInputValue(inputEl, spec);
            const res = core()?.evaluatePatternAndBounds(val, spec, collectFormContext(formEl))
                || { valid: true, formatted: val, storage: val };
            if (commitMask && res.valid && res.formatted && spec.widget === "masked_smart_input"
                && res.formatted !== inputEl.value) {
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
        const bar = document.createElement("div");
        bar.className = "d-flex flex-wrap gap-1 mt-1 mb-2 js-am-pattern-chips";
        Object.keys(catalog.pattern_functions || {}).forEach((fnKey) => {
            const tok = fnKey === "iban" ? "<:iban(country_code):>" : `<:${fnKey}:>`;
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn btn-sm btn-ghost-secondary py-0 px-1 font-monospace small";
            btn.title = `${__t("Insert validation token")}: ${tok}`;
            btn.textContent = tok;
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
        IDLE_DELAY_MS,
        init,
        registerFunction: (name, handler) => core()?.registerFunction(name, handler),
        registerWidget: (name, mountFn) => customWidgets.set(String(name), mountFn),
        evaluateSafeFormula: (expr) => core()?.evaluateSafeFormula(expr) ?? null,
        evaluatePatternAndBounds: (v, s, c) => core()?.evaluatePatternAndBounds(v, s, c),
        checkLiveDuplicate,
    };
})();
