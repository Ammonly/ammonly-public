/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file field-wizard-modal.js
 * @description Centered 4-step Field Builder Wizard modal controller supporting Create and Edit modes.
 * @module EngineModuleFields/WizardModal
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const MAX_STEP = 4;
    const defaultUiId = () => globalThis.AmmonlyUiTypes?.ID?.STRING_INPUT || 1001;

    let currentStep = 1, currentMode = "create", editingFieldId = null;
    let selectedUiTypeId = defaultUiId(), activeCategory = "all";
    let searchQuery = "", isManualKeyEdit = false, isInitialized = false, onSavedCallback = null;

    const dataHelper = () => globalThis.AmmonlyFieldWizardData;

    function showError(msg) {
        const alertEl = document.getElementById("fw-error-alert");
        const textEl = document.getElementById("fw-error-text");
        if (alertEl && textEl) { textEl.textContent = msg; alertEl.classList.remove("d-none"); }
    }
    const clearError = () => document.getElementById("fw-error-alert")?.classList.add("d-none");

    function resolveStep3BadgeLabel(isPicklist, isRelation, isComposite) {
        if (isPicklist) { return __t("Picklist values"); }
        if (isRelation) { return __t("Target module"); }
        return isComposite ? __t("Composite subfields") : __t("Direct SQL storage");
    }

    function applyUiTypeHeaderInfo(item) {
        const hiddenInput = document.getElementById("fw-uitype-id");
        if (hiddenInput) { hiddenInput.value = String(item.id); }
        const step1Badge = document.getElementById("wizard-step1-summary-badge");
        if (step1Badge) { step1Badge.textContent = `${__t(item.title)} (#${item.id})`; }
        const iconEl = document.getElementById("fw-step2-type-icon");
        const titleEl = document.getElementById("fw-step2-type-title");
        const descEl = document.getElementById("fw-step2-type-desc");
        if (iconEl) { iconEl.className = `${item.icon} fs-5`; }
        if (titleEl) { titleEl.textContent = `${__t(item.title)} (${item.name} · #${item.id})`; }
        if (descEl) { descEl.textContent = __t(item.desc); }
    }

    function toggleStep3Panels(catalog, uitypeId) {
        const isPicklist = Boolean(catalog?.isPicklistUiType(uitypeId));
        const isRelation = Boolean(catalog?.isRelationUiType(uitypeId));
        const isComposite = Boolean(catalog?.isCompositeUiType(uitypeId));
        const isScalar = !isPicklist && !isRelation && !isComposite;
        const hasPlaceholder = Boolean(catalog?.supportsPlaceholder(uitypeId));

        document.getElementById("fw-panel-picklist")?.classList.toggle("d-none", !isPicklist);
        document.getElementById("fw-panel-relation")?.classList.toggle("d-none", !isRelation);
        document.getElementById("fw-panel-composite")?.classList.toggle("d-none", !isComposite);
        document.getElementById("fw-panel-scalar-info")?.classList.toggle("d-none", !isScalar);
        document.getElementById("fw-panel-defaults")?.classList.toggle("d-none", isComposite);
        document.getElementById("fw-col-placeholder")?.classList.toggle("d-none", !hasPlaceholder);

        const step3Badge = document.getElementById("wizard-step3-summary-badge");
        if (step3Badge) { step3Badge.textContent = resolveStep3BadgeLabel(isPicklist, isRelation, isComposite); }
        return isPicklist;
    }

    async function selectUiType(uitypeId) {
        const catalog = globalThis.AmmonlyFieldWizardCatalog;
        const item = catalog ? catalog.getUiTypeById(uitypeId) : {
            id: defaultUiId(), name: "string_input", title: "Short text", desc: "", icon: "bi bi-input-cursor-text"
        };
        selectedUiTypeId = item.id;
        applyUiTypeHeaderInfo(item);

        const tilesGrid = document.getElementById("fw-uitype-tiles-grid");
        catalog?.renderTiles(
            tilesGrid, selectedUiTypeId, activeCategory, searchQuery,
            (chosen) => selectUiType(chosen.id), () => goToStep(2)
        );

        const isPicklist = toggleStep3Panels(catalog, selectedUiTypeId);
        if (isPicklist) {
            await dataHelper()?.populatePicklistsSelect(document.getElementById("fw-picklist-id")?.value || "");
        }
        if (globalThis.AmmonlyUiTypes?.is?.(selectedUiTypeId, "user_reference")) {
            const relSelect = document.getElementById("fw-relation-module");
            if (relSelect instanceof HTMLSelectElement && !relSelect.value) { relSelect.value = "users"; }
        }
        dataHelper()?.updateLivePreview(selectedUiTypeId);
    }

    function validateStep2Fields() {
        const label = document.getElementById("fw-label")?.value?.trim() || "";
        const key = document.getElementById("fw-field-key")?.value?.trim() || "";
        if (!label) {
            showError(__t("Field label is required."));
            document.getElementById("fw-label")?.focus();
            return false;
        }
        if (!key || !/^\w{1,64}$/.test(key)) {
            showError(__t("Field key must contain only letters, digits, and underscores (1-64 chars)."));
            document.getElementById("fw-field-key")?.focus();
            return false;
        }
        return true;
    }

    function validateStep3Storage() {
        const catalog = globalThis.AmmonlyFieldWizardCatalog;
        if (catalog?.isPicklistUiType(selectedUiTypeId)) {
            if (document.getElementById("fw-picklist-mode-select")?.checked) {
                if (!document.getElementById("fw-picklist-id")?.value) {
                    showError(__t("Please select an existing picklist from the list."));
                    return false;
                }
                return true;
            }
            if ((globalThis.AmmonlyFieldWizardPicklist?.getStructuredValues() || []).length === 0) {
                showError(__t("Please enter at least one picklist value."));
                return false;
            }
            return true;
        }
        if (catalog?.isRelationUiType(selectedUiTypeId) && !document.getElementById("fw-relation-module")?.value) {
            showError(__t("Please select the target related module."));
            return false;
        }
        return true;
    }

    function validateStep(step) {
        clearError();
        if (step === 1) {
            if (!document.getElementById("fw-module-id")?.value) {
                showError(__t("Please select the target module in Step 1."));
                return false;
            }
            return true;
        }
        if (step === 2) { return validateStep2Fields(); }
        if (step === 3) { return validateStep3Storage(); }
        return true;
    }

    function goToStep(targetStep) {
        if (targetStep > currentStep) {
            for (let s = currentStep; s < targetStep; s++) {
                if (!validateStep(s)) { return; }
            }
        } else {
            clearError();
        }

        currentStep = Math.max(1, Math.min(MAX_STEP, targetStep));
        document.querySelectorAll("[data-wizard-step-pane]").forEach(pane => {
            const s = Number.parseInt(pane.dataset.wizardStepPane || "1", 10);
            pane.classList.toggle("active", s === currentStep);
        });
        document.querySelectorAll("[data-wizard-step-item]").forEach(item => {
            const s = Number.parseInt(item.dataset.wizardStepItem || "1", 10);
            item.classList.toggle("active", s === currentStep);
            item.classList.toggle("completed", s < currentStep);
        });

        document.getElementById("btn-fw-prev-step")?.classList.toggle("d-none", currentStep === 1);
        document.getElementById("btn-fw-next-step")?.classList.toggle("d-none", currentStep === MAX_STEP);
        const submitBtn = document.getElementById("btn-fw-submit");
        if (submitBtn) {
            submitBtn.classList.toggle("d-none", currentStep !== MAX_STEP);
            submitBtn.classList.toggle("d-inline-flex", currentStep === MAX_STEP);
        }
        if (currentStep === MAX_STEP) {
            dataHelper()?.updateLivePreview(selectedUiTypeId);
        }
    }

    function extractWizardSaveError(json) {
        const firstErr = json.errors ? Object.values(json.errors)[0] : null;
        return globalThis.AmmonlyApiClient.extractError(json, firstErr || __t("Failed to save field definition."));
    }

    function finalizeWizardSaveSuccess(savedData) {
        const modalEl = document.getElementById("modal-field-builder-wizard");
        if (modalEl && globalThis.bootstrap?.Modal) { globalThis.bootstrap.Modal.getInstance(modalEl)?.hide(); }
        if (typeof onSavedCallback === "function") { onSavedCallback(savedData); }
        else if (typeof globalThis.AmmonlyGrid?.reload === "function") { globalThis.AmmonlyGrid.reload(); }
        else { globalThis.location.reload(); }
    }

    function validateAllWizardSteps() {
        for (let s = 1; s < MAX_STEP; s++) {
            if (!validateStep(s)) { goToStep(s); return false; }
        }
        return true;
    }

    async function submitWizard() {
        if (!validateAllWizardSteps()) { return; }
        const submitBtn = document.getElementById("btn-fw-submit");
        if (submitBtn) { submitBtn.disabled = true; }
        try {
            const built = dataHelper()?.buildSubmitPayload(selectedUiTypeId);
            if (!built) { return; }
            const { payload, isPicklist, isSelectPicklist, picklistIdVal } = built;
            const token = (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || "";
            const isEdit = Boolean(currentMode === "edit" && editingFieldId);
            const endpoint = isEdit ? `/api/v1/engine/system_fields/${editingFieldId}` : "/api/v1/engine/system_fields";
            const res = await globalThis.AmmonlyApiClient.raw(endpoint, {
                method: isEdit ? "PUT" : "POST",
                headers: {
                    "Content-Type": "application/json", "Accept": "application/json",
                    "X-CSRF-Token": token
                },
                body: JSON.stringify(payload)
            });
            const json = await res.json();
            if (!res.ok || json.success === false) { showError(extractWizardSaveError(json)); return; }
            if (isPicklist && isSelectPicklist && picklistIdVal) {
                await globalThis.AmmonlyFieldWizardPicklist?.syncChangesToExistingPicklist(picklistIdVal);
            }
            finalizeWizardSaveSuccess(json.data || payload);
        } catch (err) {
            console.error("Field wizard save error:", err);
            showError(__t("Network error while saving field."));
        } finally {
            if (submitBtn) { submitBtn.disabled = false; }
        }
    }

    async function openCreate(options = {}) {
        init();
        currentMode = "create"; editingFieldId = null; isManualKeyEdit = false;
        onSavedCallback = options.onSaved || null;
        document.getElementById("form-field-builder-wizard")?.reset();
        const keyInput = document.getElementById("fw-field-key");
        if (keyInput instanceof HTMLInputElement) { keyInput.readOnly = false; }
        document.getElementById("field-wizard-mode-badge").textContent = __t("New field");
        document.getElementById("btn-fw-submit-text").textContent = __t("Create field");
        document.getElementById("fw-picklist-mode-create").checked = true;
        document.getElementById("fw-subpanel-picklist-select")?.classList.add("d-none");
        document.getElementById("fw-subpanel-picklist-create")?.classList.remove("d-none");
        globalThis.AmmonlyFieldWizardPicklist?.resetForNewPicklist();
        const preModuleId = options.moduleId
            || new URLSearchParams(globalThis.location.search).get("filter[module_id]") || "";
        await dataHelper()?.populateModuleSelects(preModuleId, "");
        if (preModuleId) { await dataHelper()?.populateSectionsAndComposite(preModuleId); }
        await selectUiType(defaultUiId());
        goToStep(1);
        const modalEl = document.getElementById("modal-field-builder-wizard");
        if (modalEl && globalThis.bootstrap?.Modal) { globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show(); }
    }

    function parseValidationRules(rawRules) {
        if (typeof rawRules === "string" && rawRules.trim() !== "") {
            try { return JSON.parse(rawRules); } catch (e) { console.warn(e); return {}; }
        }
        return rawRules && typeof rawRules === "object" ? rawRules : {};
    }

    async function hydrateEditPicklistState(picklistId) {
        if (!picklistId) { return; }
        document.getElementById("fw-picklist-mode-select").checked = true;
        document.getElementById("fw-subpanel-picklist-select")?.classList.remove("d-none");
        document.getElementById("fw-subpanel-picklist-create")?.classList.add("d-none");
        await dataHelper()?.populatePicklistsSelect(picklistId);
        await globalThis.AmmonlyFieldWizardPicklist?.loadExistingPicklistValues(picklistId);
    }

    async function openEdit(fieldId, options = {}) {
        init();
        const fid = Number.parseInt(String(fieldId || "0"), 10);
        if (!fid) { return; }
        currentMode = "edit";
        editingFieldId = fid;
        isManualKeyEdit = true;
        onSavedCallback = options.onSaved || null;

        document.getElementById("field-wizard-mode-badge").textContent = `${__t("Edit")} #${fid}`;
        document.getElementById("btn-fw-submit-text").textContent = __t("Save changes");

        try {
            const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/engine/system_fields/${fid}`, {
                headers: { "Accept": "application/json" }
            });
            const json = await res.json();
            const rec = json.data?.record || json.data || json;
            if (!rec?.id) { return; }

            await dataHelper()?.populateModuleSelects(rec.module_id, rec.relation_module || "");
            const rules = parseValidationRules(rec.validation_rules);
            await dataHelper()?.populateSectionsAndComposite(
                rec.module_id, rec.section_id || "", rules.composite_fields || []
            );
            await selectUiType(rec.uitype_id || defaultUiId());
            dataHelper()?.hydrateEditFields(rec, rules);
            await hydrateEditPicklistState(rec.picklist_id);

            goToStep(2);
            const modalEl = document.getElementById("modal-field-builder-wizard");
            if (modalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        } catch (err) {
            console.error("Failed to load field for wizard edit:", err);
        }
    }

    function init() {
        if (isInitialized || !document.getElementById("modal-field-builder-wizard")) { return; }
        isInitialized = true;

        document.querySelectorAll("[data-wizard-step-btn]").forEach(btn => {
            btn.addEventListener("click", () => goToStep(Number.parseInt(btn.dataset.wizardStepBtn || "1", 10)));
        });
        document.getElementById("btn-fw-prev-step")?.addEventListener("click", () => {
            if (currentStep > 1) { goToStep(currentStep - 1); }
        });
        document.getElementById("btn-fw-next-step")?.addEventListener("click", () => {
            if (currentStep < MAX_STEP) { goToStep(currentStep + 1); }
        });
        document.getElementById("btn-fw-submit")?.addEventListener("click", submitWizard);

        document.querySelectorAll("[data-fw-category]").forEach(pill => {
            pill.addEventListener("click", () => {
                document.querySelectorAll("[data-fw-category]").forEach(p => p.classList.remove("active"));
                pill.classList.add("active");
                activeCategory = pill.dataset.fwCategory || "all";
                selectUiType(selectedUiTypeId);
            });
        });

        document.getElementById("fw-uitype-search")?.addEventListener("input", (e) => {
            searchQuery = e.target.value || "";
            selectUiType(selectedUiTypeId);
        });
        document.getElementById("fw-module-id")?.addEventListener("change", (e) => {
            dataHelper()?.populateSectionsAndComposite(e.target.value);
        });

        const labelInput = document.getElementById("fw-label");
        const keyInput = document.getElementById("fw-field-key");
        labelInput?.addEventListener("input", () => {
            if (!isManualKeyEdit && keyInput) { keyInput.value = dataHelper()?.slugify(labelInput.value) || ""; }
            dataHelper()?.updateLivePreview(selectedUiTypeId);
        });
        keyInput?.addEventListener("input", () => {
            isManualKeyEdit = Boolean(keyInput.value.trim() !== "");
            dataHelper()?.updateLivePreview(selectedUiTypeId);
        });

        const pkHelper = () => globalThis.AmmonlyFieldWizardPicklist;
        const togglePicklistMode = () => {
            const isSelect = Boolean(document.getElementById("fw-picklist-mode-select")?.checked);
            document.getElementById("fw-subpanel-picklist-select")?.classList.toggle("d-none", !isSelect);
            document.getElementById("fw-subpanel-picklist-create")?.classList.toggle("d-none", isSelect);
            const pkId = document.getElementById("fw-picklist-id")?.value || "";
            if (isSelect) { pkHelper()?.loadExistingPicklistValues(pkId); }
            else { pkHelper()?.resetForNewPicklist(); }
        };
        document.getElementById("fw-picklist-mode-create")?.addEventListener("change", togglePicklistMode);
        document.getElementById("fw-picklist-mode-select")?.addEventListener("change", togglePicklistMode);
        document.getElementById("fw-picklist-id")?.addEventListener("change", (e) => {
            pkHelper()?.loadExistingPicklistValues(e.target.value);
        });
        document.getElementById("btn-fw-add-picklist-row")?.addEventListener("click", () => pkHelper()?.addRow());
        document.getElementById("btn-fw-toggle-smart-paste")?.addEventListener("click", () => {
            document.getElementById("fw-smart-paste-box")?.classList.toggle("d-none");
        });
        document.getElementById("btn-fw-apply-smart-paste")?.addEventListener("click", () => {
            const ta = document.getElementById("fw-smart-paste-textarea");
            if (!ta) { return; }
            pkHelper()?.applyBulkPaste(ta.value);
            ta.value = "";
            document.getElementById("fw-smart-paste-box")?.classList.add("d-none");
        });
    }

    document.addEventListener("click", (e) => {
        const createBtn = e.target.closest(".btn-trigger-field-wizard");
        if (createBtn) { e.preventDefault(); openCreate({ moduleId: createBtn.dataset.moduleId || "" }); return; }
        const editBtn = e.target.closest(".btn-edit-field-wizard");
        if (editBtn) { e.preventDefault(); openEdit(editBtn.dataset.recordId || editBtn.dataset.fieldId); }
    });

    globalThis.AmmonlyFieldWizardModal = { init, openCreate, openEdit, goToStep, selectUiType };
})();
