/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 * @file public/assets/engine/workflow_wizard.js
 * @description 7-Step Declarative Workflow Creation, Blueprint Application, and Package Import Wizard Controller.
 */

(function () {
    'use strict';

    const byId = (id) => document.getElementById(id);
    const setTxt = (id, text) => { const el = byId(id); if (el) { el.textContent = text; } };
    const valOf = (id, def = '') => byId(id)?.value || def;
    const onClk = (id, fn) => byId(id)?.addEventListener('click', fn);

    function renderFinalPreview(p) {
        const host = byId('wf-wiz-final-preview');
        if (!host) { return; }
        const mk = (tag, cls, txt) => {
            const el = document.createElement(tag);
            if (cls) { el.className = cls; }
            if (txt !== undefined) { el.textContent = String(txt); }
            return el;
        };
        const titleEl = mk('div', 'fw-bold mb-1', p.name);
        const metaEl = mk('div', 'small text-secondary mb-1');
        metaEl.append(
            document.createTextNode('Tiers: '),
            mk('strong', '', `${p.source_tier.toUpperCase()} <-> ${p.target_tier.toUpperCase()}`),
            document.createTextNode(' | Watermark: '),
            mk('strong', '', p.watermark_mode),
            document.createTextNode(' | Interval: '),
            mk('strong', '', `${p.sync_interval_minutes}m`)
        );
        const scriptsEl = mk('div', 'small');
        scriptsEl.append(document.createTextNode('Scripts: '), mk('code', '', p.scripts.join(', ')));
        host.replaceChildren(titleEl, metaEl, scriptsEl);
    }

    let wizardBound = false;

    const resolveBasePath = () => byId('view-tree-container-workflows')?.dataset.basePath
        || document.body?.dataset?.basePath || '';
    const resolveManagerUrl = (wfId) => `${byId('view-tree-container-workflows')?.dataset.routeUrl
        || `${resolveBasePath()}/automation/workflows`}?view_mode=tree&workflow_id=${encodeURIComponent(String(wfId))}`;

    async function postJson(url, payload) {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const headers = {
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
        };
        return (await globalThis.fetch(url, { method: 'POST', headers, body: JSON.stringify(payload || {}) })).json();
    }

    function collectWizardPayload() {
        const scripts = Array.from(document.querySelectorAll('.js-wf-wiz-script-cb:checked')).map((cb) => cb.value);
        const mechs = {};
        document.querySelectorAll('.js-wf-wiz-mech-cb').forEach((cb) => { mechs[cb.dataset.mechKey] = cb.checked; });
        return {
            name: valOf('wf-wiz-name', 'Cross-Tier Synchronization'),
            source_tier: valOf('wf-wiz-source-tier', 'crm'),
            target_tier: valOf('wf-wiz-target-tier', 'helpdesk'),
            direction: valOf('wf-wiz-direction', 'bidirectional'),
            conflict_resolution: valOf('wf-wiz-conflict', 'crm_wins'),
            scripts, special_mechanisms: mechs,
            filter_conditions: { logic: 'AND', rules: [{
                field: valOf('wf-wiz-cond-field', 'special_access'),
                operator: valOf('wf-wiz-cond-op', 'equals'),
                value: valOf('wf-wiz-cond-val', '1'),
            }] },
            watermark_mode: valOf('wf-wiz-watermark-mode', 'new_only'),
            watermark_value: valOf('wf-wiz-watermark-val', ''),
            trigger_type: valOf('wf-wiz-trigger', 'after_create'),
            execution_frequency: valOf('wf-wiz-frequency', 'always'),
            sync_interval_minutes: Number(valOf('wf-wiz-interval', '5')),
            on_error: valOf('wf-wiz-on-error', 'stop'),
            retry_count: Number(valOf('wf-wiz-retry-count', '0')),
            error_workflow_id: Number(valOf('wf-wiz-error-workflow-id', '0')),
        };
    }

    function bindWizardActionButtons() {
        const safeRun = async (label, fn) => {
            try { await fn(); } catch (err) { globalThis.console.warn(label, err); }
        };
        const navigateCreated = (res) => {
            const wfId = res?.data?.workflow_id;
            const target = wfId ? resolveManagerUrl(wfId) : res?.data?.redirect;
            if (target) { globalThis.AmmonlySafeRedirector?.safeRedirect(target); }
        };
        onClk('btn-wf-wiz-save', () => safeRun('Wizard save error:', async () => {
            navigateCreated(await postJson('/api/v1/workflows/wizard-save', collectWizardPayload()));
        }));
        onClk('btn-wf-wiz-apply-blueprint', () => safeRun('Blueprint apply error:', async () => {
            const blueprintKey = valOf('wf-wiz-blueprint-select', '');
            if (blueprintKey) {
                navigateCreated(await postJson('/api/v1/workflows/blueprints/apply', { blueprint_key: blueprintKey }));
            }
        }));
        onClk('btn-wf-wiz-import-now', () => safeRun('Wizard file import error:', async () => {
            const file = byId('wf-wiz-import-file')?.files?.[0];
            if (file) { navigateCreated(await postJson('/api/v1/workflows/import', { content: await file.text() })); }
        }));
    }

    function initWizardBoard() {
        if (!byId('wf-wiz-stepper-nav') || wizardBound) { return; }
        wizardBound = true;
        let currentStep = 1;
        const totalSteps = 7;
        const showStep = (step) => {
            currentStep = Math.max(1, Math.min(totalSteps, step));
            document.querySelectorAll('.js-wf-wiz-pane').forEach((pane) => {
                pane.classList.toggle('d-none', Number(pane.dataset.stepPane || 0) !== currentStep);
            });
            document.querySelectorAll('.js-wf-wiz-step-tab').forEach((tab) => {
                const active = Number(tab.dataset.step || 0) === currentStep;
                tab.classList.toggle('btn-primary', active);
                tab.classList.toggle('btn-ghost-secondary', !active);
            });
            setTxt('wf-wiz-step-badge', `Step ${currentStep} of ${totalSteps}`);
            const prevBtn = byId('btn-wf-wiz-prev');
            if (prevBtn) { prevBtn.disabled = currentStep === 1; }
            byId('btn-wf-wiz-next')?.classList.toggle('d-none', currentStep === totalSteps);
            byId('btn-wf-wiz-save')?.classList.toggle('d-none', currentStep !== totalSteps);
            if (currentStep === totalSteps) {
                renderFinalPreview(collectWizardPayload());
            }
        };
        document.querySelectorAll('.js-wf-wiz-step-tab').forEach((tab) => {
            tab.addEventListener('click', () => showStep(Number(tab.dataset.step || 1)));
        });
        onClk('btn-wf-wiz-prev', () => showStep(currentStep - 1));
        onClk('btn-wf-wiz-next', () => showStep(currentStep + 1));
        bindWizardActionButtons();
    }

    globalThis.AmmonlyWorkflowWizard = { initWizardBoard };
})();
