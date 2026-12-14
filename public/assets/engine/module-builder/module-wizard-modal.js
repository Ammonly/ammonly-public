/** For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file public/assets/engine/module-builder/module-wizard-modal.js
 * @description Centered 5-Step Module Builder Wizard modal controller for creating and editing modules.
 */
(function () {
    'use strict';

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const Catalog = globalThis.AmmonlyModuleWizardCatalog;
    const Structure = globalThis.AmmonlyModuleWizardStructure;
    const MAX_STEP = 5;

    let currentStep = 1, wizardMode = 'create', editingModuleId = null, selectedType = 'crud';
    let nameManuallyEdited = false, routeManuallyEdited = false, tableManuallyEdited = false, bsModalInstance = null;

    function getModalInstance() {
        const modalEl = document.getElementById('modal-module-builder-wizard');
        if (!modalEl || !globalThis.bootstrap) { return null; }
        if (!bsModalInstance) { bsModalInstance = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl); }
        return bsModalInstance;
    }

    function showError(msg) {
        const alertEl = document.getElementById('mw-error-alert');
        const textEl = document.getElementById('mw-error-text');
        if (!alertEl || !textEl) { return; }
        textEl.textContent = msg || '';
        alertEl.classList.toggle('d-none', !msg);
    }

    function updateTableAndRouteAuto() {
        const slug = document.getElementById('mw-name')?.value.trim() || '';
        const tier = document.getElementById('mw-tier')?.value || 'crm';
        const prefix = Catalog ? Catalog.resolveTierPrefix(tier) : 'c_';
        const routeEl = document.getElementById('mw-route-url');
        const tableEl = document.getElementById('mw-table-name');

        if (routeEl && !routeManuallyEdited && wizardMode === 'create') {
            routeEl.value = slug ? `/${slug}` : '';
        }
        if (tableEl && !tableManuallyEdited && wizardMode === 'create') {
            tableEl.value = slug ? `${prefix}mod_${slug}_records` : '';
        }
        updateStepBadges();
    }

    function updateStepBadges() {
        const tierEl = document.getElementById('mw-tier');
        const b1 = document.getElementById('mw-step1-summary-badge');
        if (b1) {
            b1.textContent = `${selectedType.toUpperCase()} / ${(tierEl?.value || 'crm').toUpperCase()}`;
        }
        const b3 = document.getElementById('mw-step2-summary-badge');
        const nameVal = document.getElementById('mw-name')?.value.trim();
        if (b3) {
            b3.textContent = nameVal || __t('Name, route & table');
        }
        const b4 = document.getElementById('mw-step4-summary-badge');
        if (b4 && Structure) {
            const sLen = Structure.getSections().length, fLen = Structure.getFields().length;
            b4.textContent = `${sLen} ${__t('sec')} / ${fLen} ${__t('fields')}`;
        }
    }

    function selectType(typeKey) {
        selectedType = typeKey || 'crud';
        const typeInp = document.getElementById('mw-type');
        if (typeInp) {
            typeInp.value = selectedType;
        }
        Structure?.renderTypeTiles(selectedType, selectType, () => goToStep(2));
        const meta = Catalog ? Catalog.findTypeMeta(selectedType) : { hasStructure: true };
        const setTxt = (id, v) => {
            const el = document.getElementById(id);
            if (el && v) { el.textContent = v; }
        };
        setTxt('mw-step2-type-title', meta.title ? `${__t(meta.title)} (${selectedType})` : '');
        setTxt('mw-step2-type-desc', meta.desc ? __t(meta.desc) : '');
        const iconEl = document.getElementById('mw-step2-type-icon');
        if (iconEl && meta.icon) { iconEl.className = `bi ${meta.icon} fs-5`; }
        document.getElementById('mw-panel-structure')?.classList.toggle('d-none', !meta.hasStructure);
        document.getElementById('mw-panel-structure-virtual-info')?.classList.toggle('d-none', meta.hasStructure);
        document.getElementById('mw-col-table-name')?.classList.toggle('d-none', !meta.hasStructure);
        updateStepBadges();
    }

    function setIconClass(iconCls) {
        const clean = (iconCls || 'bi-box-seam').trim();
        const inp = document.getElementById('mw-icon-class');
        const prev = document.getElementById('mw-icon-preview');
        if (inp) inp.value = clean;
        if (prev) prev.className = `bi ${clean} fs-5`;
    }

    function applyPresetNaming(preset) {
        if (wizardMode !== 'create' || !preset.label) {
            return;
        }
        const lbl = document.getElementById('mw-label');
        const nm = document.getElementById('mw-name');
        if (lbl) { lbl.value = __t(preset.label); }
        if (nm) { nm.value = preset.name || (Catalog ? Catalog.slugifyKey(preset.label) : ''); }
        nameManuallyEdited = false;
        routeManuallyEdited = false;
        tableManuallyEdited = false;
        updateTableAndRouteAuto();
    }

    function applyPreset(presetKey, preset) {
        if (!preset) { return; }
        const tplBadge = document.getElementById('mw-step-template-summary-badge');
        if (tplBadge && preset.title) { tplBadge.textContent = __t(preset.title); }
        applyPresetNaming(preset);
        if (preset.iconClass) { setIconClass(preset.iconClass); }
        const secList = (preset.sections || []).map((s) => ({ ...s, name: __t(s.name) }));
        const fldList = (preset.fields || []).map((f) => ({
            ...f, label: __t(f.label), section_name: __t(f.section_name)
        }));
        Structure?.setStructure(secList, fldList);
        goToStep(3);
    }

    async function cloneStructureFromSelectedModule() {
        const sourceId = document.getElementById('mw-clone-module-id')?.value || '';
        if (!sourceId) {
            showError(__t('Please choose a source module to copy structure from.'));
            return;
        }
        showError('');
        try {
            const schemaUrl = `/api/v1/system/module-builder/schema/${encodeURIComponent(sourceId)}`;
            const res = await globalThis.AmmonlyApiClient.raw(schemaUrl, {
                headers: { Accept: 'application/json' }
            });
            const json = await res.json();
            const schema = json.data || {};
            Structure?.setStructure(schema.sections || [], schema.fields || []);
            goToStep(3);
        } catch (err) {
            showError(`${__t('Failed to copy module structure:')} ${err.message || __t('Network error')}`);
        }
    }

    function validateStep(step) {
        showError('');
        if (step === 3) {
            const label = document.getElementById('mw-label')?.value.trim() || '';
            const name = document.getElementById('mw-name')?.value.trim() || '';
            const route = document.getElementById('mw-route-url')?.value.trim() || '';
            if (!label) {
                showError(__t('Module Display Label is required.'));
                return false;
            }
            if (!name || !/^[a-z0-9_]+$/.test(name)) {
                showError(__t('System Key (name) is required and must contain only [a-z0-9_].'));
                return false;
            }
            if (!route || !route.startsWith('/')) {
                showError(__t('Route URL must start with "/" (e.g. /fleet_vehicles).'));
                return false;
            }
        }
        return true;
    }

    function goToStep(step) {
        if (step > currentStep) {
            for (let s = currentStep; s < step; s++) {
                if (!validateStep(s)) {
                    return;
                }
            }
        }
        currentStep = Math.max(1, Math.min(MAX_STEP, step));
        document.querySelectorAll('[data-mw-step-pane]').forEach((pane) => {
            const pStep = Number.parseInt(pane.dataset?.mwStepPane || '1', 10);
            pane.classList.toggle('active', pStep === currentStep);
        });
        document.querySelectorAll('[data-mw-step-item]').forEach((item) => {
            const iStep = Number.parseInt(item.dataset?.mwStepItem || '1', 10);
            item.classList.toggle('active', iStep === currentStep);
            item.classList.toggle('completed', iStep < currentStep);
        });

        document.getElementById('btn-mw-prev-step')?.classList.toggle('d-none', currentStep === 1);
        document.getElementById('btn-mw-next-step')?.classList.toggle('d-none', currentStep === MAX_STEP);
        const subBtn = document.getElementById('btn-mw-submit');
        if (subBtn) {
            subBtn.classList.toggle('d-none', currentStep !== MAX_STEP);
            subBtn.classList.toggle('d-inline-flex', currentStep === MAX_STEP);
        }
        updateStepBadges();
        if (currentStep === MAX_STEP && Catalog) {
            Catalog.refreshLivePreview(
                selectedType,
                Structure ? Structure.getSections() : [],
                Structure ? Structure.getFields() : []
            );
        }
    }

    async function openCreate() {
        wizardMode = 'create';
        editingModuleId = null;
        nameManuallyEdited = false;
        routeManuallyEdited = false;
        tableManuallyEdited = false;
        showError('');

        if (Structure) {
            await Structure.ensureMetadataLoaded();
            const emp = Catalog?.MODULE_PRESETS?.empty;
            Structure.setStructure(
                (emp?.sections || []).map((s) => ({ ...s, name: __t(s.name) })),
                (emp?.fields || []).map((f) => ({ ...f, label: __t(f.label), section_name: __t(f.section_name) }))
            );
        }

        document.getElementById('form-module-builder-wizard')?.reset();
        const nameInp = document.getElementById('mw-name');
        const tableInp = document.getElementById('mw-table-name');
        if (nameInp) { nameInp.readOnly = false; nameInp.title = ''; }
        if (tableInp) { tableInp.readOnly = false; tableInp.title = ''; }
        const modeBadge = document.getElementById('module-wizard-mode-badge');
        const submitTxt = document.getElementById('btn-mw-submit-text');
        if (modeBadge) modeBadge.textContent = __t('New module');
        if (submitTxt) submitTxt.textContent = __t('Create module');
        setIconClass('bi-box-seam');
        selectType('crud');
        goToStep(1);
        getModalInstance()?.show();
    }

    async function openEdit(moduleId) {
        if (!moduleId) return;
        wizardMode = 'edit';
        editingModuleId = moduleId;
        nameManuallyEdited = true;
        routeManuallyEdited = true;
        tableManuallyEdited = true;
        showError('');
        await Structure?.ensureMetadataLoaded();

        try {
            const schemaUrl = `/api/v1/system/module-builder/schema/${encodeURIComponent(moduleId)}`;
            const res = await globalThis.AmmonlyApiClient.raw(schemaUrl, {
                headers: { Accept: 'application/json' }
            });
            const json = await res.json();
            const schema = json.data || {};
            const basic = schema.basic || schema.basic_info || {};

            Catalog?.populateEditFormFields(moduleId, basic);
            const nameInp = document.getElementById('mw-name');
            const tableInp = document.getElementById('mw-table-name');
            const lockHint = __t('Database identifier cannot be changed after module creation.');
            if (nameInp) { nameInp.readOnly = true; nameInp.title = lockHint; }
            if (tableInp) { tableInp.readOnly = true; tableInp.title = lockHint; }
            setIconClass(basic.icon_class || 'bi-box-seam');
            selectType(basic.type || 'crud');
            Structure?.setStructure(schema.sections || [], schema.fields || []);

            const modeBadge = document.getElementById('module-wizard-mode-badge');
            const submitTxt = document.getElementById('btn-mw-submit-text');
            if (modeBadge) modeBadge.textContent = `${__t('Edit')} #${moduleId}`;
            if (submitTxt) submitTxt.textContent = __t('Save module changes');
            goToStep(3);
            getModalInstance()?.show();
        } catch (err) {
            console.error('ModuleWizardModal openEdit error:', err);
        }
    }

    function resolveWizardCsrfToken() {
        return document.querySelector('#form-module-builder-wizard input[name="_csrf"]')?.value
            || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function reloadAfterWizardSave() {
        getModalInstance()?.hide();
        if (typeof globalThis.AmmonlyGrid?.reload === 'function') {
            globalThis.AmmonlyGrid.reload();
        } else {
            globalThis.location.reload();
        }
    }

    async function submitWizard() {
        if (!validateStep(3)) {
            goToStep(3);
            return;
        }
        const submitBtn = document.getElementById('btn-mw-submit');
        if (submitBtn) { submitBtn.disabled = true; }

        const payload = Catalog.buildSubmitPayload(
            selectedType,
            Structure ? Structure.getSections() : [],
            Structure ? Structure.getFields() : []
        );
        const isEdit = Boolean(wizardMode === 'edit' && editingModuleId);
        const url = isEdit
            ? `/api/v1/system/module-builder/update/${encodeURIComponent(editingModuleId)}`
            : '/api/v1/system/module-builder/create';

        try {
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: isEdit ? 'PUT' : 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': resolveWizardCsrfToken()
                },
                body: JSON.stringify(payload)
            });
            const json = await res.json();
            if (!res.ok || json.success === false) {
                showError(json.error || json.message || __t('Failed to save module.'));
                return;
            }
            reloadAfterWizardSave();
        } catch (err) {
            showError(err.message || __t('Network error while saving module.'));
        } finally {
            if (submitBtn) { submitBtn.disabled = false; }
        }
    }

    function initModuleWizardEvents() {
        const modalEl = document.getElementById('modal-module-builder-wizard');
        if (!modalEl || modalEl.dataset.mwBound === '1') {
            return;
        }
        modalEl.dataset.mwBound = '1';

        Structure?.renderTypeTiles(selectedType, selectType, () => goToStep(2));
        Structure?.renderPresetButtons(applyPreset);
        Structure?.renderQuickIcons(setIconClass);
        Structure?.renderPresetSectionPills();

        document.getElementById('btn-mw-prev-step')?.addEventListener('click', () => goToStep(currentStep - 1));
        document.getElementById('btn-mw-next-step')?.addEventListener('click', () => goToStep(currentStep + 1));
        document.getElementById('btn-mw-submit')?.addEventListener('click', submitWizard);
        document.getElementById('btn-mw-apply-clone')?.addEventListener('click', cloneStructureFromSelectedModule);
        document.getElementById('btn-mw-add-section')?.addEventListener('click', () => Structure?.addEmptySection());
        document.getElementById('btn-mw-add-field')?.addEventListener('click', () => Structure?.addEmptyField());

        modalEl.querySelectorAll('[data-mw-step-btn]').forEach((btn) => {
            btn.addEventListener('click', () => {
                goToStep(Number.parseInt(btn.getAttribute('data-mw-step-btn') || '1', 10));
            });
        });

        document.getElementById('mw-label')?.addEventListener('input', (e) => {
            if (!nameManuallyEdited && wizardMode === 'create' && Catalog) {
                const nameInp = document.getElementById('mw-name');
                if (nameInp) { nameInp.value = Catalog.slugifyKey(e.target.value); }
                updateTableAndRouteAuto();
            }
        });
        document.getElementById('mw-name')?.addEventListener('input', () => {
            nameManuallyEdited = true;
            updateTableAndRouteAuto();
        });
        document.getElementById('mw-route-url')?.addEventListener('input', () => { routeManuallyEdited = true; });
        document.getElementById('mw-table-name')?.addEventListener('input', () => { tableManuallyEdited = true; });
        document.getElementById('mw-tier')?.addEventListener('change', updateTableAndRouteAuto);
        document.getElementById('mw-icon-class')?.addEventListener('input', (e) => setIconClass(e.target.value));
    }

    document.addEventListener('click', (e) => {
        const createTrigger = e.target.closest(
            '#btn-module-builder-system_modules, .btn-trigger-module-builder, .btn-trigger-module-wizard'
        );
        if (createTrigger) {
            e.preventDefault();
            e.stopPropagation();
            initModuleWizardEvents();
            openCreate();
            return;
        }
        const editTrigger = e.target.closest('.btn-edit-module-wizard');
        if (editTrigger) {
            e.preventDefault();
            e.stopPropagation();
            initModuleWizardEvents();
            openEdit(editTrigger.getAttribute('data-record-id'));
        }
    });

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', initModuleWizardEvents); }
    else { initModuleWizardEvents(); }

    globalThis.AmmonlyModuleWizardModal = { openCreate, openEdit };
})();
