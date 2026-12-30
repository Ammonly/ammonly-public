/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-modal-controls.js
 * @description Interactive UI controls, mode switching, swatches, and section tabs for grid modals.
 * @module EngineGrid/ModalControls
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const FormSync = () => globalThis.AmmonlyGridModalFormSync;

    // Scoped section tabs switching for modals and drawers
    document.addEventListener('click', function (e) {
        const btn = e.target.closest(
            '[data-bs-toggle="pill"], [data-bs-toggle="tab"], .engine-section-tab-btn'
        );
        if (!btn) {
            return;
        }
        const targetSelector = btn.dataset.bsTarget
            || btn.dataset.sectionTarget
            || btn.getAttribute('href');
        if (!targetSelector || targetSelector === '#') {
            return;
        }

        const formScope = btn.closest(
            'form, .offcanvas, .modal, .card, .engine-modal-content'
        ) || document;
        const targetPane = formScope.querySelector(targetSelector)
            || document.querySelector(targetSelector);
        if (!targetPane || e.__ammonlySectionTabHandled) {
            return;
        }
        e.__ammonlySectionTabHandled = true;

        const navList = btn.closest('.nav-pills, .nav-tabs, .nav');
        if (navList) {
            navList.querySelectorAll('.nav-link').forEach(link => {
                link.classList.remove('active');
                link.setAttribute('aria-selected', 'false');
            });
            btn.classList.add('active');
            btn.setAttribute('aria-selected', 'true');
        }

        const tabContent = targetPane.closest('.tab-content')
            || formScope.querySelector('.tab-content');
        if (tabContent) {
            tabContent.querySelectorAll('.tab-pane').forEach(pane => {
                pane.classList.remove('show', 'active');
            });
            targetPane.classList.add('show', 'active');
        }
    });

    function resolveSwatchTargetInput(swatch, fieldKey) {
        if (swatch.dataset.targetInput) {
            return document.getElementById(swatch.dataset.targetInput);
        }
        if (!fieldKey) {
            return null;
        }
        return document.getElementById(`field-${fieldKey}`)
            || document.querySelector(`input[name="${fieldKey}"]`);
    }

    // Color Swatch Palette click handler (UiType: color_picker)
    document.addEventListener('click', function (e) {
        const swatch = e.target.closest('.engine-color-swatch-inline, .engine-color-swatch');
        if (!swatch || e.__ammonlyColorSwatchHandled) {
            return;
        }
        e.__ammonlyColorSwatchHandled = true;
        e.preventDefault();
        const colorVal = swatch.dataset.colorValue;
        const colorLabel = swatch.dataset.colorLabel || colorVal;
        const fieldKey = swatch.dataset.fieldKey;
        const targetInput = resolveSwatchTargetInput(swatch, fieldKey);

        if (targetInput) {
            targetInput.value = colorVal;
            targetInput.dispatchEvent(new Event('change', { bubbles: true }));
            targetInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (fieldKey) {
            globalThis.AmmonlyColorPicker?.syncCompanionInputs?.(
                fieldKey,
                swatch.dataset.colorHex || colorVal,
                swatch
            );
        }

        const container = swatch.closest('.engine-color-inline-container')
            || swatch.closest('.engine-color-picker-control')
            || swatch.parentElement;
        if (container) {
            container.querySelectorAll('.engine-color-swatch-inline, .engine-color-swatch').forEach(s => {
                s.classList.remove('active');
                s.setAttribute('aria-pressed', 'false');
                s.querySelector('.engine-swatch-check')?.classList.add('d-none');
            });
            swatch.classList.add('active');
            swatch.setAttribute('aria-pressed', 'true');
            swatch.querySelector('.engine-swatch-check')?.classList.remove('d-none');

            const labelEl = container.querySelector('.engine-color-active-label')
                || (fieldKey ? document.getElementById(`label-${fieldKey}`) : null);
            if (labelEl) {
                labelEl.textContent = colorLabel;
            }
        }
    });

    // Segmented Icon Choice Button Group click handler
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.engine-icon-choice-btn');
        if (!btn || e.__ammonlyIconChoiceHandled) {
            return;
        }
        e.__ammonlyIconChoiceHandled = true;
        e.preventDefault();
        const fieldKey = btn.dataset.fieldKey;
        const value = btn.dataset.value;
        const color = btn.dataset.color || 'primary';
        const group = btn.closest('.engine-icon-group') || btn.parentElement;
        if (!group) {
            return;
        }

        const input = group.querySelector(`input[name="${fieldKey}"], input[name="${fieldKey}[]"]`)
            || document.getElementById(`field-${fieldKey}`);
        if (input) {
            input.value = value;
            input.dispatchEvent(new Event('change', { bubbles: true }));
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }

        group.querySelectorAll('.engine-icon-choice-btn').forEach(b => {
            b.classList.remove('active', 'text-white');
            const btnColor = b.dataset.color || 'primary';
            b.classList.remove(`btn-${btnColor}`, `btn-outline-${btnColor}`);
            b.classList.add('btn-ghost-secondary', 'text-body');
            b.setAttribute('aria-pressed', 'false');
        });

        btn.classList.remove('btn-ghost-secondary', 'text-body', `btn-outline-${color}`);
        btn.classList.add(`btn-${color}`, 'active', 'text-white');
        btn.setAttribute('aria-pressed', 'true');
    });

    // Calendar Status Option Button click handler
    document.addEventListener('click', function (e) {
        const optBtn = e.target.closest('.btn-cal-status-opt');
        if (!optBtn || e.__ammonlyCalStatusHandled) {
            return;
        }
        e.__ammonlyCalStatusHandled = true;
        e.preventDefault();
        const statusKey = optBtn.dataset.statusKey;
        const statusLabel = optBtn.dataset.statusLabel;
        const badgeCls = optBtn.dataset.badgeCls;
        const iconCls = optBtn.dataset.icon;

        const form = optBtn.closest('form') || document;
        const statusInput = form.querySelector('input[name="status"]')
            || document.getElementById('field-status');
        if (statusInput) {
            statusInput.value = statusKey;
            statusInput.dispatchEvent(new Event('change', { bubbles: true }));
            statusInput.dispatchEvent(new Event('input', { bubbles: true }));
        }

        const badge = form.querySelector('#cal-field-status-badge');
        if (badge) {
            const safeBadgeCls = String(badgeCls || '').replace(/[^a-zA-Z0-9_\-\s]/g, '');
            const safeIconCls = String(iconCls || '').replace(/[^a-zA-Z0-9_\-\s]/g, '');
            badge.className = `badge ${safeBadgeCls} border d-inline-flex align-items-center gap-1 fs-6`;
            badge.textContent = '';
            const iconEl = document.createElement('i');
            iconEl.className = safeIconCls;
            iconEl.id = 'cal-field-status-icon';
            iconEl.setAttribute('aria-hidden', 'true');
            const labelEl = document.createElement('span');
            labelEl.id = 'cal-field-status-label';
            labelEl.textContent = statusLabel || '';
            badge.appendChild(iconEl);
            badge.appendChild(labelEl);
        }

        const menu = optBtn.closest('.dropdown-menu');
        if (menu) {
            menu.querySelectorAll('.btn-cal-status-opt').forEach(b => b.classList.remove('active'));
            optBtn.classList.add('active');
        }
    });

    const FIELDS_MODES_ORDER = ['tabs', 'accordion', 'summary'];
    const FIELDS_MODE_META = Object.freeze({
        tabs: { icon: 'bi bi-sliders2 fs-4', label: 'Sections with tab switching' },
        accordion: { icon: 'bi bi-view-stacked fs-4', label: 'Collapsible sections' },
        summary: { icon: 'bi bi-card-checklist fs-4', label: 'Summary fields only' },
    });

    function normalizeFieldsMode(rawMode) {
        if (rawMode === 'accordion' || rawMode === 'summary' || rawMode === 'tabs') {
            return rawMode;
        }
        return rawMode === 'quick' ? 'summary' : 'tabs';
    }

    function applyFieldsDisplayModeFallback(scope, targetMode) {
        const widgets = globalThis.AmmonlyRecordFormWidgets;
        if (widgets && typeof widgets.applyFieldsDisplayMode === 'function') {
            widgets.applyFieldsDisplayMode(scope, targetMode);
            return;
        }
        const rootEl = scope || document;
        const container = rootEl.querySelector('.engine-fields-mode-container');
        if (!container) {
            return;
        }
        const mode = normalizeFieldsMode(targetMode);
        container.dataset.fieldsMode = mode;

        const tabsHeader = container.querySelector('.js-section-tabs-header');
        const panesWrapper = container.querySelector('.js-section-panes-wrapper');
        const panes = Array.from(container.querySelectorAll('.js-section-pane'));
        const allRows = Array.from(container.querySelectorAll('.js-engine-field-row'));
        const hasAnySummary = allRows.some((r) => r.dataset.summaryField === '1');

        if (tabsHeader) {
            tabsHeader.classList.toggle('d-none', mode !== 'tabs' || panes.length <= 1);
        }
        if (panesWrapper) {
            panesWrapper.classList.toggle('d-flex', mode === 'accordion');
            panesWrapper.classList.toggle('flex-column', mode === 'accordion');
            panesWrapper.classList.toggle('gap-2', mode === 'accordion');
            panesWrapper.classList.toggle('w-100', mode === 'accordion');
        }
        allRows.forEach((row) => {
            const hideInSummary = mode === 'summary' && hasAnySummary && row.dataset.summaryField !== '1';
            const hideByRule = row.dataset.prefHidden === '1' || row.dataset.depHidden === '1';
            row.classList.toggle('engine-summary-hidden', hideInSummary);
            row.classList.toggle('d-none', hideInSummary || hideByRule);
        });

        const activeBtn = tabsHeader?.querySelector('.engine-section-tab-btn.active');
        const activeTargetId = activeBtn?.getAttribute('data-bs-target')?.replace(/^#/, '') || '';
        panes.forEach((pane, idx) => {
            const hdr = pane.querySelector('.js-section-collapse-header');
            const body = pane.querySelector('.js-section-collapse-body');
            const inner = pane.querySelector('.js-section-collapse-inner');
            body?.classList.add('show');
            hdr?.classList.remove('collapsed');
            hdr?.setAttribute('aria-expanded', 'true');

            if (mode === 'tabs') {
                hdr?.classList.add('d-none');
                inner?.classList.remove('engine-section-accordion__body');
                pane.classList.remove('d-block', 'opacity-100', 'engine-section-accordion__item', 'mb-1', 'd-none');
                const isActive = activeTargetId ? pane.id === activeTargetId : idx === 0;
                pane.classList.toggle('show', isActive);
                pane.classList.toggle('active', isActive);
            } else if (mode === 'accordion') {
                hdr?.classList.remove('d-none');
                inner?.classList.add('engine-section-accordion__body');
                pane.classList.remove('mb-1', 'd-none');
                pane.classList.add('show', 'active', 'd-block', 'opacity-100', 'engine-section-accordion__item');
            } else {
                hdr?.classList.add('d-none');
                inner?.classList.remove('engine-section-accordion__body');
                pane.classList.remove('engine-section-accordion__item');
                const hasVis = pane.querySelector('.js-engine-field-row:not(.d-none)') !== null;
                pane.classList.toggle('d-none', !hasVis);
                pane.classList.toggle('show', hasVis);
                pane.classList.toggle('active', hasVis);
                pane.classList.toggle('d-block', hasVis);
                pane.classList.toggle('opacity-100', hasVis);
                pane.classList.toggle('mb-1', hasVis);
            }
        });

        const meta = FIELDS_MODE_META[mode] || FIELDS_MODE_META.tabs;
        rootEl.querySelectorAll('.btn-toggle-create-mode').forEach((b) => {
            b.dataset.mode = mode;
            const titleText = __t(meta.label);
            b.title = titleText;
            b.setAttribute('aria-label', titleText);
            const icon = b.querySelector('i');
            if (icon) {
                icon.className = meta.icon;
            }
        });
    }

    // 3-Mode Field Visibility Switcher (Tabs -> Accordion -> Summary -> Tabs)
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-toggle-create-mode');
        if (!btn || e._createModeHandled) {
            return;
        }
        const widgets = globalThis.AmmonlyRecordFormWidgets;
        if (widgets && typeof widgets.cycleFieldsDisplayMode === 'function') {
            widgets.cycleFieldsDisplayMode(btn, e);
            return;
        }
        e._createModeHandled = true;
        e.preventDefault();
        const scope = btn.closest(
            'form, .modal, .offcanvas, .card, .engine-calendar-side-form-container'
        ) || document;
        const container = scope.querySelector('.engine-fields-mode-container');
        const cur = normalizeFieldsMode(container?.dataset.fieldsMode || btn.dataset.mode || 'tabs');
        const next = FIELDS_MODES_ORDER[(FIELDS_MODES_ORDER.indexOf(cur) + 1) % FIELDS_MODES_ORDER.length];
        applyFieldsDisplayModeFallback(scope, next);
        document.dispatchEvent(new CustomEvent('ammonly:create-mode-toggled', {
            detail: { mode: next }
        }));
    });

    function syncToggleButtonsState(scope = document) {
        const rootEl = scope || document;
        rootEl.querySelectorAll('.engine-fields-mode-container').forEach((container) => {
            const cardScope = container.closest(
                'form, .modal, .offcanvas, .card, .engine-calendar-side-form-container'
            ) || container.parentElement || document;
            applyFieldsDisplayModeFallback(cardScope, container.dataset.fieldsMode || 'tabs');
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        FormSync()?.initUnifiedFormContainers?.();
        syncToggleButtonsState();
    });
    document.addEventListener('htmx:afterSwap', (e) => {
        FormSync()?.initUnifiedFormContainers?.(e.target);
        syncToggleButtonsState(e.target);
    });
    document.addEventListener('htmx:afterOnLoad', (e) => {
        FormSync()?.initUnifiedFormContainers?.(e.target);
        syncToggleButtonsState(e.target);
    });
})();
