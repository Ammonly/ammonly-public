/**
 * Module Builder Clone Module Controller
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function state() {
        return root.AmmonlyModuleBuilderState?.STATE;
    }

    function stateModule() {
        return root.AmmonlyModuleBuilderState;
    }

    function applyBasicInputs(schema, isEdit, newSlug, newLabel, sm) {
        const labelInput = document.getElementById("module-label-input");
        const nameInput = document.getElementById("module-name-input");
        const routeInput = document.getElementById("module-route-input");
        const tableInput = document.getElementById("module-table-input");
        const descInput = document.getElementById("module-desc-input");

        if (nameInput) {
            nameInput.value = newSlug;
            nameInput.readOnly = isEdit;
            nameInput.classList.toggle("bg-body-secondary", isEdit);
            sm?.setNameManuallyEdited(true);
        }
        if (labelInput) {
            labelInput.value = newLabel;
            sm?.setLabelManuallyEdited(true);
        }
        if (routeInput) {
            const explicitRoute = schema.basic.route_url || schema.basic.routeUrl;
            routeInput.value = isEdit && explicitRoute ? explicitRoute : `/${newSlug.replaceAll("_", "-")}`;
        }
        if (tableInput) {
            const explicitTable = schema.basic.table_name || schema.basic.tableName;
            const fallbackPrefix = state()?.basic?.tablePrefix || "p_mod_";
            tableInput.value = isEdit && explicitTable ? explicitTable : `${fallbackPrefix}${newSlug}_records`;
        }
        if (descInput) {
            descInput.value = schema.basic.description || "";
        }
    }

    function mapSchemaSections(sections, isEdit) {
        return sections.map((sec, idx) => ({
            id: isEdit ? (sec.id ?? null) : null,
            name: sec.name,
            label: sec.label,
            columnsCount: sec.columns_count || sec.columnsCount || 2,
            sortOrder: sec.sort_order || (idx + 1) * 10,
            isCollapsible: Boolean(sec.is_collapsible ?? sec.isCollapsible),
            isCollapsedDefault: Boolean(sec.is_collapsed_default ?? sec.isCollapsedDefault),
            isDefault: Boolean(sec.is_default ?? sec.isDefault),
            iconClass: sec.icon_class || sec.iconClass || "bi bi-folder2"
        }));
    }

    function mapSingleField(f, idx, isEdit) {
        const fieldKey = f.field_key || f.fieldKey || f.column_name || f.columnName || f.name || `fld_${idx}`;
        const uitype = f.uitype_name || f.uitypeName || f.uitype || "string_input";
        const secName = f.section_name || f.sectionName || "general_info";
        const isCore = Boolean(f.is_system ?? f.isSystem ?? (fieldKey === "name"));

        return {
            id: isEdit ? (f.id ?? null) : null,
            name: fieldKey,
            label: f.label || fieldKey,
            uitype: uitype,
            columnName: fieldKey,
            sectionName: secName,
            isMandatory: Boolean(f.is_mandatory ?? f.isMandatory),
            isUnique: Boolean(f.is_unique ?? f.isUnique),
            isFilterable: f.is_filterable !== false && f.isFilterable !== false,
            isSortable: f.is_sortable !== false && f.isSortable !== false,
            sortOrder: (idx + 1) * 10,
            isCoreField: isCore
        };
    }

    function mapSchemaRelations(relations, isEdit) {
        return relations.map((r) => ({
            id: isEdit ? (r.id ?? null) : null,
            targetModule: r.target_module || r.targetModule,
            relationType: r.relation_type || r.relationType || "1_M",
            label: r.label || r.target_module || r.targetModule
        }));
    }

    function refreshModuleBuilderViews() {
        root.AmmonlyModuleBuilderBasic?.syncBasicDataFromInputs();
        root.AmmonlyModuleBuilderSections?.renderSectionsTable();
        root.AmmonlyModuleBuilderSections?.populateFieldSectionDropdown();
        root.AmmonlyModuleBuilderFields?.renderFieldsTable();
        root.AmmonlyModuleBuilderRelations?.renderRelationsTable();
        root.AmmonlyModuleBuilderNav?.hideError();
    }

    function resolveModuleId(basic, isEdit) {
        if (!isEdit) {
            return null;
        }
        return basic.id || basic.moduleId || null;
    }

    function applyStateCollections(s, schema, isEdit) {
        if (!s) {
            return;
        }
        if (Array.isArray(schema.sections) && schema.sections.length > 0) {
            s.sections = mapSchemaSections(schema.sections, isEdit);
        }
        if (Array.isArray(schema.fields) && schema.fields.length > 0) {
            s.fields = schema.fields.map((f, idx) => mapSingleField(f, idx, isEdit));
        }
        if (Array.isArray(schema.relations)) {
            s.relations = mapSchemaRelations(schema.relations, isEdit);
        }
    }

    function loadModuleSchema(schema, isEdit = false) {
        const s = state();
        const sm = stateModule();
        const basic = schema.basic;
        const newLabel = isEdit ? basic.label : `${basic.label} (${__t("Copy")})`;
        const newSlug = isEdit ? basic.name : `${basic.name}_copy`;

        if (s) {
            s.mode = isEdit ? "edit" : "new";
            s.moduleId = resolveModuleId(basic, isEdit);
        }

        applyBasicInputs(schema, isEdit, newSlug, newLabel, sm);

        if (basic.icon_class) {
            root.AmmonlyModuleBuilderBasic?.setModuleIcon(basic.icon_class);
        }

        applyStateCollections(s, schema, isEdit);

        const saveBtnText = document.getElementById("save-btn-text");
        if (saveBtnText) {
            saveBtnText.textContent = isEdit ? __t("Save module changes") : __t("Confirm and create module");
        }

        refreshModuleBuilderViews();
    }

    function applyClonedSchema(schema) {
        loadModuleSchema(schema, false);
    }

    function showCloneFeedback(schema) {
        const feedbackAlert = document.getElementById("clone-feedback-alert");
        const feedbackText = document.getElementById("clone-feedback-text");
        const s = state();
        if (feedbackAlert && feedbackText && s) {
            feedbackText.textContent = `${__t("Cloned structure of module \"")}${schema.basic.label}” ` +
                `${__t("(sections:")} ${s.sections.length}${__t(", fields:")} ${s.fields.length}, ` +
                `${__t("relations:")} ${s.relations.length}` +
                `${__t("). Data loaded into wizard working memory.")} ` +
                __t("The database table will be created only after clicking \"Create module\" in Step 6.");
            feedbackAlert.classList.remove("d-none");
        }
    }

    async function handleApplyCloneClick(select, btn) {
        const modId = select.value;
        if (!modId) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "warning",
                __t("Select a module from the list to load its structure.")
            );
            return;
        }

        btn.disabled = true;
        const originalHtml = btn.innerHTML;
        btn.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span> ${__t("Cloning...")}`;

        try {
            const sm = stateModule();
            const res = await sm?.apiRequest(`/api/v1/system/module-builder/schema/${modId}`);
            const schema = res?.data;
            if (!schema?.basic) {
                throw new Error(__t("Missing module schema data in API response."));
            }

            applyClonedSchema(schema);
            showCloneFeedback(schema);
        } catch (err) {
            root.AmmonlyModuleBuilderNav?.showError(err.message || __t("Error while cloning module."));
        } finally {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        }
    }

    function bindCloneModuleEvents() {
        const select = document.getElementById("clone-module-select");
        const btn = document.getElementById("btn-apply-clone");

        if (btn && select) {
            select.addEventListener("change", () => {
                btn.disabled = !select.value;
            });
            btn.addEventListener("click", () => handleApplyCloneClick(select, btn));
        }
    }

    root.AmmonlyModuleBuilderClone = {
        loadModuleSchema,
        applyClonedSchema,
        bindCloneModuleEvents
    };
})(globalThis);
