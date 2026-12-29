/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file field-wizard-data.js
 * @description API catalog loaders, payload builder, and live preview renderer for Field Builder Wizard.
 * @module EngineModuleFields/WizardData
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    let modulesCache = null;
    let picklistsCache = null;
    const sectionsByModuleCache = new Map();

    function slugify(text) {
        if (globalThis.AmmonlyFieldFormManager?.slugifyFieldKey) {
            return globalThis.AmmonlyFieldFormManager.slugifyFieldKey(text);
        }
        return String(text || "")
            .normalize("NFD")
            .replace(/[\u0300-\u036f]/g, "")
            .replace(/\u0142/g, "l")
            .replace(/\u0141/g, "l")
            .toLowerCase()
            .replace(/[^a-z0-9_]/g, "_")
            .replace(/_+/g, "_")
            .replace(/^_|_$/g, "");
    }

    async function fetchModulesCatalog() {
        if (modulesCache !== null) {
            return modulesCache;
        }
        try {
            const url = "/api/v1/engine/system_fields/relation-options?field_key=module_id&limit=250";
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
            const json = await res.json();
            modulesCache = Array.isArray(json.data?.items) ? json.data.items : [];
        } catch (err) {
            console.error("Failed to fetch modules catalog:", err);
            modulesCache = [];
        }
        return modulesCache;
    }

    async function fetchPicklistsCatalog() {
        if (picklistsCache !== null) {
            return picklistsCache;
        }
        try {
            const url = "/api/v1/engine/system_fields/relation-options?field_key=picklist_id&limit=250";
            const res = await globalThis.AmmonlyApiClient.raw(url, { headers: { "Accept": "application/json" } });
            const json = await res.json();
            picklistsCache = Array.isArray(json.data?.items) ? json.data.items : [];
        } catch (err) {
            console.error("Failed to fetch picklists catalog:", err);
            picklistsCache = [];
        }
        return picklistsCache;
    }

    async function fetchModuleSectionsAndFields(moduleId) {
        const mid = Number.parseInt(String(moduleId || "0"), 10);
        if (!mid || mid <= 0) {
            return { sections: [], fields: [] };
        }
        if (sectionsByModuleCache.has(mid)) {
            return sectionsByModuleCache.get(mid);
        }
        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/htmx/engine/system_modules/${mid}/fields`, {
                headers: { "Accept": "application/json" }
            });
            const json = await res.json();
            const entry = {
                sections: Array.isArray(json.sections) ? json.sections : [],
                fields: Array.isArray(json.data) ? json.data : []
            };
            sectionsByModuleCache.set(mid, entry);
            return entry;
        } catch (err) {
            console.error("Failed to fetch module sections:", err);
            return { sections: [], fields: [] };
        }
    }

    async function populateModuleSelects(selectedModuleId = "", selectedRelModule = "") {
        const items = await fetchModulesCatalog();
        const modSelect = document.getElementById("fw-module-id");
        const relSelect = document.getElementById("fw-relation-module");

        if (modSelect instanceof HTMLSelectElement) {
            modSelect.replaceChildren();
            const defOpt = document.createElement("option");
            defOpt.value = "";
            defOpt.textContent = __t("Select target module...");
            modSelect.appendChild(defOpt);
            items.forEach(it => {
                const row = it.row || {};
                const opt = document.createElement("option");
                opt.value = String(it.id);
                opt.textContent = `${row.label || it.label} (${row.name || it.id})`;
                opt.selected = String(it.id) === String(selectedModuleId);
                modSelect.appendChild(opt);
            });
        }

        if (relSelect instanceof HTMLSelectElement) {
            relSelect.replaceChildren();
            const defRel = document.createElement("option");
            defRel.value = "";
            defRel.textContent = __t("Select related module...");
            relSelect.appendChild(defRel);
            items.forEach(it => {
                const row = it.row || {};
                const modName = String(row.name || it.label || "");
                const opt = document.createElement("option");
                opt.value = modName;
                opt.textContent = `${row.label || it.label} (${modName})`;
                opt.selected = modName === String(selectedRelModule);
                relSelect.appendChild(opt);
            });
        }
    }

    function populateCompositeSelect(fields, selectedCompKeys = []) {
        const compSelect = document.getElementById("fw-composite-fields");
        if (!(compSelect instanceof HTMLSelectElement)) return;
        compSelect.replaceChildren();
        const chosenSet = new Set(Array.isArray(selectedCompKeys) ? selectedCompKeys : []);
        for (const f of fields) {
            if (globalThis.AmmonlyUiTypes?.isComposite?.(f.uitype_id ?? f.uitype)) continue;
            const opt = document.createElement("option");
            opt.value = String(f.field_key);
            opt.textContent = `${f.label} (${f.field_key})`;
            opt.selected = chosenSet.has(String(f.field_key));
            compSelect.appendChild(opt);
        }
        if (compSelect.dataset.clickToggleBound) return;
        compSelect.dataset.clickToggleBound = "1";
        compSelect.addEventListener("mousedown", (e) => {
            if (e.target?.tagName === "OPTION") {
                e.preventDefault();
                e.target.selected = !e.target.selected;
            }
        });
    }

    async function populateSectionsAndComposite(moduleId, selectedSectionId = "", selectedCompKeys = []) {
        const { sections, fields } = await fetchModuleSectionsAndFields(moduleId);
        const secSelect = document.getElementById("fw-section-id");
        if (secSelect instanceof HTMLSelectElement) {
            secSelect.replaceChildren();
            const defOpt = document.createElement("option");
            defOpt.value = "";
            defOpt.textContent = `(${__t("Default module section")})`;
            secSelect.appendChild(defOpt);
            sections.forEach(sec => {
                const opt = document.createElement("option");
                opt.value = String(sec.id);
                opt.textContent = sec.label || `Section #${sec.id}`;
                opt.selected = String(sec.id) === String(selectedSectionId);
                secSelect.appendChild(opt);
            });
        }
        populateCompositeSelect(fields, selectedCompKeys);
    }

    async function populatePicklistsSelect(selectedPicklistId = "") {
        const items = await fetchPicklistsCatalog();
        const plSelect = document.getElementById("fw-picklist-id");
        if (!(plSelect instanceof HTMLSelectElement)) {
            return;
        }
        plSelect.replaceChildren();
        const defOpt = document.createElement("option");
        defOpt.value = "";
        defOpt.textContent = __t("Choose existing picklist...");
        plSelect.appendChild(defOpt);
        items.forEach(it => {
            const row = it.row || {};
            const opt = document.createElement("option");
            opt.value = String(it.id);
            opt.textContent = `${row.label || it.label} (${row.name || it.id})`;
            opt.selected = String(it.id) === String(selectedPicklistId);
            plSelect.appendChild(opt);
        });
    }

    function buildPicklistPreviewSelect() {
        const sel = document.createElement("select");
        sel.className = "form-select form-select-sm";
        const vals = globalThis.AmmonlyFieldWizardPicklist?.getStructuredValues() || [];
        if (vals.length === 0) {
            const opt = document.createElement("option");
            opt.textContent = __t("-- Select option --");
            sel.appendChild(opt);
            return sel;
        }
        vals.forEach((v) => {
            const opt = document.createElement("option");
            opt.textContent = v.label;
            opt.selected = Boolean(v.is_default);
            sel.appendChild(opt);
        });
        return sel;
    }

    function renderLivePreviewControl(prevContainer, catalog, selectedUiTypeId, placeholderVal, labelVal, defaultVal) {
        if (!prevContainer) { return; }
        prevContainer.replaceChildren();
        if (catalog?.isPicklistUiType(selectedUiTypeId)) {
            prevContainer.appendChild(buildPicklistPreviewSelect());
            return;
        }
        if (globalThis.AmmonlyUiTypes?.is?.(selectedUiTypeId, "boolean_toggle")) {
            const wrap = document.createElement("div");
            wrap.className = "form-check form-switch";
            const chk = document.createElement("input");
            chk.type = "checkbox";
            chk.className = "form-check-input";
            chk.checked = defaultVal === "1" || defaultVal.toLowerCase() === "true";
            wrap.appendChild(chk);
            prevContainer.appendChild(wrap);
            return;
        }
        const inp = document.createElement("input");
        inp.type = "text";
        inp.className = "form-control form-control-sm";
        inp.placeholder = placeholderVal || labelVal;
        inp.value = defaultVal;
        inp.readOnly = true;
        prevContainer.appendChild(inp);
    }

    function resolveSummaryExtraText(catalog, selectedUiTypeId, isMand) {
        if (catalog?.isPicklistUiType(selectedUiTypeId)) {
            const cnt = (globalThis.AmmonlyFieldWizardPicklist?.getStructuredValues() || []).length;
            return `${cnt} ${__t("picklist options")}`;
        }
        if (catalog?.isRelationUiType(selectedUiTypeId)) {
            const relMod = document.getElementById("fw-relation-module")?.value || "-";
            return `${__t("Relation")} -> ${relMod}`;
        }
        return isMand ? __t("Required") : __t("Optional");
    }

    function updateLivePreview(selectedUiTypeId) {
        const catalog = globalThis.AmmonlyFieldWizardCatalog;
        const item = catalog?.getUiTypeById(selectedUiTypeId);
        const labelVal = document.getElementById("fw-label")?.value?.trim() || __t("Field Label");
        const keyVal = document.getElementById("fw-field-key")?.value?.trim() || "field_key";
        const isMand = Boolean(document.getElementById("fw-is-mandatory")?.checked);
        const placeholderVal = document.getElementById("fw-placeholder")?.value?.trim() || "";
        const defaultVal = document.getElementById("fw-default-value")?.value?.trim() || "";

        const prevIcon = document.getElementById("fw-preview-icon");
        const prevLabel = document.getElementById("fw-preview-label");
        const prevMand = document.getElementById("fw-preview-mandatory");
        const prevContainer = document.getElementById("fw-preview-control-container");

        if (prevIcon && item) { prevIcon.className = `${item.icon} text-primary`; }
        if (prevLabel) { prevLabel.textContent = labelVal; }
        if (prevMand) { prevMand.classList.toggle("d-none", !isMand); }

        renderLivePreviewControl(prevContainer, catalog, selectedUiTypeId, placeholderVal, labelVal, defaultVal);

        const sumKey = document.getElementById("fw-summary-key");
        const sumType = document.getElementById("fw-summary-uitype");
        const sumExtra = document.getElementById("fw-summary-extra");
        if (sumKey) { sumKey.textContent = keyVal; }
        if (sumType && item) { sumType.textContent = `${__t(item.title)} (#${item.id})`; }
        if (sumExtra) { sumExtra.textContent = resolveSummaryExtraText(catalog, selectedUiTypeId, isMand); }
    }

    function readTrimmedOrEmpty(id) {
        return document.getElementById(id)?.value?.trim() || "";
    }

    function readCheckedFlag(id) {
        return document.getElementById(id)?.checked ? 1 : 0;
    }

    function buildPicklistPayloadFields(isPicklist, isSelectPicklist, picklistIdVal) {
        if (!isPicklist) {
            return { picklist_id: null, new_picklist_name: null, new_picklist_values: null };
        }
        if (isSelectPicklist) {
            return {
                picklist_id: picklistIdVal ? Number.parseInt(picklistIdVal, 10) : null,
                new_picklist_name: null,
                new_picklist_values: null
            };
        }
        const structuredVals = globalThis.AmmonlyFieldWizardPicklist?.getStructuredValues() || [];
        return {
            picklist_id: null,
            new_picklist_name: readTrimmedOrEmpty("fw-new-picklist-name") || null,
            new_picklist_values: structuredVals.length > 0 ? structuredVals : null
        };
    }

    function buildSubmitPayload(selectedUiTypeId) {
        const moduleId = Number.parseInt(document.getElementById("fw-module-id")?.value || "0", 10);
        const sectionVal = document.getElementById("fw-section-id")?.value || "";
        const isPicklist = Boolean(globalThis.AmmonlyFieldWizardCatalog?.isPicklistUiType(selectedUiTypeId));
        const isSelectPicklist = Boolean(document.getElementById("fw-picklist-mode-select")?.checked);
        const picklistIdVal = document.getElementById("fw-picklist-id")?.value || "";
        const hiddenViews = Array.from(document.querySelectorAll(".fw-hidden-view-chk:checked"))
            .map((el) => el.value).join(",");
        const compSelect = document.getElementById("fw-composite-fields");
        const compKeys = compSelect instanceof HTMLSelectElement
            ? Array.from(compSelect.selectedOptions).map((o) => o.value) : [];
        const picklistFields = buildPicklistPayloadFields(isPicklist, isSelectPicklist, picklistIdVal);

        const payload = {
            module_id: moduleId,
            section_id: sectionVal ? Number.parseInt(sectionVal, 10) : null,
            uitype_id: selectedUiTypeId,
            label: readTrimmedOrEmpty("fw-label"),
            field_key: readTrimmedOrEmpty("fw-field-key"),
            is_mandatory: readCheckedFlag("fw-is-mandatory"),
            ...picklistFields,
            relation_module: document.getElementById("fw-relation-module")?.value || null,
            composite_fields: globalThis.AmmonlyUiTypes?.isComposite?.(selectedUiTypeId) ? compKeys : null,
            hide_subfields: readCheckedFlag("fw-hide-subfields"),
            placeholder: readTrimmedOrEmpty("fw-placeholder") || null,
            default_value: readTrimmedOrEmpty("fw-default-value") || null,
            is_filterable: readCheckedFlag("fw-is-filterable"),
            is_sortable: readCheckedFlag("fw-is-sortable"),
            is_quick_create: readCheckedFlag("fw-is-quick-create"),
            is_global_search: readCheckedFlag("fw-is-global-search"),
            is_unique: readCheckedFlag("fw-is-unique"),
            is_readonly: readCheckedFlag("fw-is-readonly"),
            is_summary: readCheckedFlag("fw-is-summary"),
            form_display_mode: document.getElementById("fw-form-display-mode")?.value || "icon_label_value",
            hidden_views: hiddenViews || null
        };
        const sortVal = readTrimmedOrEmpty("fw-sort-order");
        if (sortVal !== "") {
            payload.sort_order = Number.parseInt(sortVal, 10);
        }
        return { payload, isPicklist, isSelectPicklist, picklistIdVal };
    }

    function hydrateEditFields(rec, rules) {
        document.getElementById("fw-label").value = rec.label || "";
        const keyInput = document.getElementById("fw-field-key");
        if (keyInput instanceof HTMLInputElement) {
            keyInput.value = rec.field_key || "";
            keyInput.readOnly = true;
            keyInput.title = __t("Database column key cannot be changed after creation.");
        }
        document.getElementById("fw-is-mandatory").checked = Boolean(Number(rec.is_mandatory));
        document.getElementById("fw-placeholder").value = rec.placeholder || "";
        document.getElementById("fw-default-value").value = rec.default_value || "";
        document.getElementById("fw-is-filterable").checked = rec.is_filterable !== 0;
        document.getElementById("fw-is-sortable").checked = rec.is_sortable !== 0;
        document.getElementById("fw-is-quick-create").checked = Boolean(Number(rec.is_quick_create));
        document.getElementById("fw-is-global-search").checked = Boolean(Number(rec.is_global_search));
        document.getElementById("fw-is-unique").checked = Boolean(Number(rec.is_unique));
        document.getElementById("fw-is-readonly").checked = Boolean(Number(rec.is_readonly));
        document.getElementById("fw-is-summary").checked = Boolean(Number(rec.is_summary));
        document.getElementById("fw-sort-order").value = rec.sort_order ?? "";
        document.getElementById("fw-form-display-mode").value = rules.form_display_mode || "icon_label_value";

        const hiddenSet = new Set(String(rec.hidden_views || "").split(",").map(s => s.trim()));
        document.querySelectorAll(".fw-hidden-view-chk").forEach(chk => {
            chk.checked = hiddenSet.has(chk.value);
        });
    }

    globalThis.AmmonlyFieldWizardData = {
        slugify, populateModuleSelects, populateSectionsAndComposite, populatePicklistsSelect,
        updateLivePreview, buildSubmitPayload, hydrateEditFields
    };
})();
