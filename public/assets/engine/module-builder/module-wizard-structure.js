/** For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file public/assets/engine/module-builder/module-wizard-structure.js
 * @description Interactive Sections, Starter Fields, Presets, and Clone manager for Module Builder Wizard.
 */
(function () {
    'use strict';

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const Catalog = globalThis.AmmonlyModuleWizardCatalog;
    const PICKLIST_TYPES = new Set([
        'single_select', 'multi_select', 'relation_1m_picklist', 'tree_select', 'badge_status', 'tags', 'picklist'
    ]);
    const RELATION_TYPES = new Set([
        'entity_reference', 'autocomplete', 'relation_1m', 'relation_polymorphic', 'user_reference', 'relation'
    ]);

    let sectionsState = [], fieldsState = [], metadataLoaded = false, activePresetKey = '';
    let availableUiTypes = Catalog ? Catalog.STARTER_UITYPES.slice() : [];

    const escapeHtml = (str) => String(str ?? '')
        .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;').replaceAll("'", '&#39;');

    async function ensureMetadataLoaded() {
        if (metadataLoaded) { return; }
        try {
            const res = await globalThis.AmmonlyApiClient.raw('/api/v1/system/module-builder/metadata-options', {
                headers: { Accept: 'application/json' }
            });
            if (!res.ok) { return; }
            const data = (await res.json()).data || {};
            if (Array.isArray(data.uitypes) && data.uitypes.length > 0) {
                availableUiTypes = data.uitypes.map((u) => ({
                    name: u.name,
                    label: `${u.label || u.description || u.name} (${u.name})`,
                    sql: u.sql_type || u.defaultColumnType || u.db_type || u.database_type || 'VARCHAR(255)'
                }));
                Catalog?.hydrateUiTypes?.(data.uitypes);
            }
            const cloneSelect = document.getElementById('mw-clone-module-id');
            if (cloneSelect && Array.isArray(data.modules)) {
                const firstOpt = cloneSelect.querySelector('option[value=""]');
                clearDomNode(cloneSelect);
                if (firstOpt) { cloneSelect.appendChild(firstOpt); }
                data.modules.forEach((mod) => {
                    const opt = document.createElement('option');
                    opt.value = String(mod.id);
                    opt.textContent = `${mod.label || mod.name} (${mod.name})`;
                    cloneSelect.appendChild(opt);
                });
            }
            metadataLoaded = true;
        } catch (err) {
            console.warn('ModuleWizardStructure metadata fetch warning:', err);
        }
    }

    function renderTypeTiles(selectedType, onSelectType, onDoubleClick) {
        const grid = document.getElementById('mw-type-tiles-grid');
        if (!grid || !Catalog) { return; }
        grid.innerHTML = Catalog.MODULE_TYPES.map((item) => {
            const isActive = item.type === selectedType;
            return `<div class="col-md-4">
                <div class="uitype-tile uitype-tile--vertical h-100 p-3 ${isActive ? 'active' : ''}"
                     role="option" tabindex="0" aria-selected="${isActive ? 'true' : 'false'}"
                     data-mw-type-tile="${escapeHtml(item.type)}">
                    <div class="d-flex align-items-center justify-content-between w-100 mb-2">
                        <span class="uitype-tile-icon-box">
                            <i class="bi ${escapeHtml(item.icon)} fs-5" aria-hidden="true"></i>
                        </span>
                        <span class="badge bg-body-tertiary text-secondary border fs-7">
                            ${escapeHtml(__t(item.badge))}
                        </span>
                    </div>
                    <div class="uitype-tile-title mb-1">${escapeHtml(__t(item.title))}</div>
                    <div class="uitype-tile-desc">${escapeHtml(__t(item.desc))}</div>
                </div>
            </div>`;
        }).join('');

        grid.querySelectorAll('[data-mw-type-tile]').forEach((tile) => {
            const choose = () => onSelectType(tile.getAttribute('data-mw-type-tile') || 'crud');
            tile.addEventListener('click', choose);
            tile.addEventListener('dblclick', () => { choose(); onDoubleClick?.(); });
            tile.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(); }
            });
        });
    }

    function renderPresetButtons(onApplyPreset) {
        const container = document.getElementById('mw-presets-grid');
        if (!container || !Catalog) { return; }
        container.innerHTML = Object.entries(Catalog.MODULE_PRESETS).map(([key, preset]) => {
            const secCount = Array.isArray(preset.sections) ? preset.sections.length : 1;
            const fldCount = Array.isArray(preset.fields) ? preset.fields.length : 0;
            return `<div class="col-md-6">
                <div class="uitype-tile align-items-start h-100 p-3 ${key === activePresetKey ? 'active' : ''}"
                     role="button" tabindex="0" data-mw-preset="${escapeHtml(key)}">
                    <span class="uitype-tile-icon-box">
                        <i class="bi ${escapeHtml(preset.icon)} fs-5" aria-hidden="true"></i>
                    </span>
                    <div class="uitype-tile-body">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                            <span class="uitype-tile-title">${escapeHtml(__t(preset.title))}</span>
                            <span class="badge bg-body-tertiary text-secondary border fs-7 flex-shrink-0">
                                ${secCount} ${escapeHtml(__t('sec'))} / ${fldCount} ${escapeHtml(__t('fields'))}
                            </span>
                        </div>
                        <div class="uitype-tile-desc">${escapeHtml(__t(preset.desc))}</div>
                    </div>
                </div>
            </div>`;
        }).join('');

        container.querySelectorAll('[data-mw-preset]').forEach((btn) => {
            const activate = () => {
                const key = btn.getAttribute('data-mw-preset');
                if (key && Catalog.MODULE_PRESETS[key]) {
                    activePresetKey = key;
                    renderPresetButtons(onApplyPreset);
                    onApplyPreset(key, Catalog.MODULE_PRESETS[key]);
                }
            };
            btn.addEventListener('click', activate);
            btn.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); activate(); }
            });
        });
    }

    function renderQuickIcons(onSelectIcon) {
        const bar = document.getElementById('mw-quick-icons-bar');
        if (!bar || !Catalog) { return; }
        bar.innerHTML = Catalog.QUICK_ICONS.map((icon) => `
            <button type="button" class="btn btn-sm btn-outline-secondary py-0.5 px-1.5"
                    data-mw-quick-icon="${escapeHtml(icon)}"
                    title="${escapeHtml(icon)}" aria-label="${escapeHtml(icon)}">
                <i class="bi ${escapeHtml(icon)}" aria-hidden="true"></i>
            </button>`).join('');
        bar.querySelectorAll('[data-mw-quick-icon]').forEach((btn) => {
            btn.addEventListener('click', () => onSelectIcon(btn.getAttribute('data-mw-quick-icon') || 'bi-box-seam'));
        });
    }

    function renderPresetSectionPills() {
        const bar = document.getElementById('mw-preset-sections-bar');
        if (!bar || !Catalog) { return; }
        bar.innerHTML = Catalog.PRESET_SECTIONS.map((sec) => `
            <button type="button" class="btn btn-sm btn-ghost-secondary py-0.5 px-1.5 fs-7 border"
                    data-mw-add-preset-sec="${escapeHtml(sec.name)}" data-mw-add-preset-icon="${escapeHtml(sec.icon)}">
                <i class="bi ${escapeHtml(sec.icon)} text-primary me-1" aria-hidden="true"></i>
                <span>+ ${escapeHtml(__t(sec.name))}</span>
            </button>`).join('');
        bar.querySelectorAll('[data-mw-add-preset-sec]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const name = __t(btn.getAttribute('data-mw-add-preset-sec') || 'New Section');
                const icon = btn.getAttribute('data-mw-add-preset-icon') || 'bi-info-circle';
                if (!sectionsState.some((s) => s.name.toLowerCase() === name.toLowerCase())) {
                    sectionsState.push({ name, icon, order: sectionsState.length + 1 });
                    renderSectionsTable();
                    renderFieldsTable();
                }
            });
        });
    }

    function renderSectionsTable() {
        const tbody = document.getElementById('mw-sections-tbody');
        const badge = document.getElementById('mw-sections-count');
        if (badge) { badge.textContent = String(sectionsState.length); }
        if (!tbody) { return; }
        tbody.innerHTML = sectionsState.map((sec, idx) => `
            <tr data-sec-idx="${idx}">
                <td><input type="text" class="form-control form-control-sm mw-sec-name-input"
                           value="${escapeHtml(sec.name)}" placeholder="${escapeHtml(__t('Section title'))}"></td>
                <td><input type="text" class="form-control form-control-sm font-monospace mw-sec-icon-input"
                           value="${escapeHtml(sec.icon || 'bi-info-circle')}" placeholder="bi-info-circle"></td>
                <td class="text-center text-secondary small">${idx + 1}</td>
                <td class="text-end">
                    <button type="button" class="btn btn-sm btn-ghost-danger py-0.5 px-1.5 mw-btn-remove-sec"
                            ${sectionsState.length <= 1 ? 'disabled' : ''}
                            title="${escapeHtml(__t('Remove section'))}"
                            aria-label="${escapeHtml(__t('Remove section'))}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </td>
            </tr>`).join('');

        tbody.querySelectorAll('tr[data-sec-idx]').forEach((row) => {
            const idx = Number.parseInt(row.getAttribute('data-sec-idx') || '0', 10);
            const secInp = row.querySelector('.mw-sec-name-input');
            secInp?.addEventListener('change', (e) => {
                const oldName = sectionsState[idx].name;
                const newName = e.target.value.trim() || 'Basic Information';
                sectionsState[idx].name = newName;
                fieldsState.forEach((f) => { if (f.section_name === oldName) { f.section_name = newName; } });
                renderFieldsTable();
            });
            secInp?.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') { e.preventDefault(); addEmptySectionRow(); }
            });
            row.querySelector('.mw-sec-icon-input')?.addEventListener('input', (e) => {
                sectionsState[idx].icon = e.target.value.trim() || 'bi-info-circle';
            });
            row.querySelector('.mw-btn-remove-sec')?.addEventListener('click', () => {
                if (sectionsState.length > 1) {
                    sectionsState.splice(idx, 1);
                    renderSectionsTable();
                    renderFieldsTable();
                }
            });
        });
    }

    function addEmptySectionRow() {
        sectionsState.push({
            name: `${__t('Section')} ${sectionsState.length + 1}`,
            icon: 'bi-layout-text-window-reverse',
            order: sectionsState.length + 1
        });
        renderSectionsTable();
        renderFieldsTable();
    }

    function renderFieldsTable() {
        const tbody = document.getElementById('mw-fields-tbody');
        const badge = document.getElementById('mw-fields-count');
        if (badge) { badge.textContent = String(fieldsState.length); }
        if (!tbody) { return; }
        const secOptions = sectionsState.map((s) => s.name);
        tbody.innerHTML = fieldsState.map((fld, idx) => {
            const uOpts = availableUiTypes.map((u) =>
                `<option value="${escapeHtml(u.name)}" ${u.name === fld.uitype_name ? 'selected' : ''}>`
                + `${escapeHtml(__t(u.label))}</option>`
            ).join('');
            const sOpts = secOptions.map((secName) =>
                `<option value="${escapeHtml(secName)}" ${secName === fld.section_name ? 'selected' : ''}>`
                + `${escapeHtml(secName)}</option>`
            ).join('');
            let extraHtml = '';
            if (PICKLIST_TYPES.has(fld.uitype_name)) {
                const optsVal = escapeHtml((fld.options || []).join(', '));
                extraHtml = `<input type="text" class="form-control form-control-sm mt-1 mw-fld-options"
                    value="${optsVal}" placeholder="${escapeHtml(__t('Options: New, Active, Closed'))}">`;
            } else if (RELATION_TYPES.has(fld.uitype_name)) {
                const relVal = escapeHtml(fld.relation_module || '');
                extraHtml = `<input type="text" class="form-control form-control-sm font-monospace mt-1 mw-fld-rel"
                    value="${relVal}" placeholder="${escapeHtml(__t('Target module (e.g. contacts)'))}">`;
            }
            return `<tr data-fld-idx="${idx}">
                <td><input type="text" class="form-control form-control-sm mw-fld-label"
                           value="${escapeHtml(fld.label)}" placeholder="${escapeHtml(__t('Field label'))}"></td>
                <td><input type="text" class="form-control form-control-sm font-monospace mw-fld-key"
                           value="${escapeHtml(fld.field_key)}" placeholder="field_key"></td>
                <td><select class="form-select form-select-sm mw-fld-uitype">${uOpts}</select>${extraHtml}</td>
                <td><select class="form-select form-select-sm mw-fld-section">${sOpts}</select></td>
                <td class="text-center">
                    <input type="checkbox" class="form-check-input mw-fld-mandatory"
                           ${fld.is_mandatory ? 'checked' : ''}>
                </td>
                <td class="text-end">
                    <button type="button" class="btn btn-sm btn-ghost-danger py-0.5 px-1.5 mw-btn-remove-fld"
                            title="${escapeHtml(__t('Remove field'))}" aria-label="${escapeHtml(__t('Remove field'))}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </td>
            </tr>`;
        }).join('');

        bindFieldRowEvents(tbody);
    }

    function bindFieldRowEvents(tbody) {
        tbody.querySelectorAll('tr[data-fld-idx]').forEach((row) => {
            const idx = Number.parseInt(row.getAttribute('data-fld-idx') || '0', 10);
            const keyInp = row.querySelector('.mw-fld-key');
            const lblInp = row.querySelector('.mw-fld-label');
            lblInp?.addEventListener('input', (e) => {
                fieldsState[idx].label = e.target.value;
                if (!fieldsState[idx].keyTouched && keyInp && Catalog) {
                    const slug = Catalog.slugifyKey(e.target.value);
                    fieldsState[idx].field_key = slug;
                    keyInp.value = slug;
                }
            });
            lblInp?.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    addEmptyFieldRow();
                }
            });
            keyInp?.addEventListener('input', (e) => {
                fieldsState[idx].keyTouched = true;
                fieldsState[idx].field_key = Catalog ? Catalog.slugifyKey(e.target.value) : e.target.value.trim();
            });
            row.querySelector('.mw-fld-uitype')?.addEventListener('change', (e) => {
                fieldsState[idx].uitype_name = e.target.value;
                renderFieldsTable();
            });
            row.querySelector('.mw-fld-options')?.addEventListener('input', (e) => {
                fieldsState[idx].options = String(e.target.value || '')
                    .split(',').map((s) => s.trim()).filter(Boolean);
            });
            row.querySelector('.mw-fld-rel')?.addEventListener('input', (e) => {
                fieldsState[idx].relation_module = e.target.value.trim();
            });
            row.querySelector('.mw-fld-section')?.addEventListener('change', (e) => {
                fieldsState[idx].section_name = e.target.value;
            });
            row.querySelector('.mw-fld-mandatory')?.addEventListener('change', (e) => {
                fieldsState[idx].is_mandatory = Boolean(e.target.checked);
            });
            row.querySelector('.mw-btn-remove-fld')?.addEventListener('click', () => {
                fieldsState.splice(idx, 1);
                renderFieldsTable();
            });
        });
    }

    function addEmptyFieldRow() {
        fieldsState.push({
            label: '', field_key: '', uitype_name: 'string_input',
            section_name: sectionsState[0]?.name || 'Basic Information',
            is_mandatory: false, options: [], relation_module: '', keyTouched: false
        });
        renderFieldsTable();
    }

    function setStructure(sections, fields) {
        sectionsState = Array.isArray(sections) && sections.length > 0
            ? sections.map((s, i) => ({
                name: s.name || s.label || 'Basic Information',
                icon: s.icon || s.icon_class || 'bi-info-circle',
                order: s.order || s.sort_order || i + 1
            }))
            : [{ name: 'Basic Information', icon: 'bi-info-circle', order: 1 }];

        fieldsState = Array.isArray(fields)
            ? fields.map((f) => ({
                label: f.label || f.field_key || '',
                field_key: f.field_key || f.column_name || '',
                uitype_name: f.uitype_name || 'string_input',
                section_name: f.section_name || sectionsState[0].name,
                is_mandatory: Boolean(f.is_mandatory),
                options: Array.isArray(f.options) ? f.options : [],
                relation_module: f.relation_module || '',
                keyTouched: Boolean(f.field_key || f.column_name)
            }))
            : [];

        renderSectionsTable();
        renderFieldsTable();
    }

    globalThis.AmmonlyModuleWizardStructure = {
        ensureMetadataLoaded,
        renderTypeTiles,
        renderPresetButtons,
        renderQuickIcons,
        renderPresetSectionPills,
        setStructure,
        addEmptySection: addEmptySectionRow,
        addEmptyField: addEmptyFieldRow,
        getSections: () => sectionsState.map((s, idx) => ({
            name: s.name.trim() || `Section ${idx + 1}`,
            icon: s.icon || 'bi-info-circle',
            order: idx + 1
        })),
        getFields: () => fieldsState
            .filter((f) => f.label.trim() !== '' && f.field_key.trim() !== '')
            .map((f) => ({
                label: f.label.trim(),
                field_key: f.field_key.trim(),
                column_name: f.field_key.trim(),
                uitype_name: f.uitype_name || 'string_input',
                section_name: f.section_name || (sectionsState[0]?.name ?? 'Basic Information'),
                is_mandatory: Boolean(f.is_mandatory),
                options: Array.isArray(f.options) ? f.options : [],
                relation_module: f.relation_module || null,
                is_filterable: true,
                is_sortable: true
            }))
    };
})();
