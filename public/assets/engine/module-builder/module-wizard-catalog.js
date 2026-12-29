/** For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file public/assets/engine/module-builder/module-wizard-catalog.js
 * @description Catalog of module architecture types, starter templates, icons, and preview helpers.
 */
(function () {
    'use strict';

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const MODULE_TYPES = [
        {
            type: 'crud',
            title: 'Standard CRUD Business Module',
            badge: 'Physical SQL Table',
            icon: 'bi-database-fill-gear',
            desc: 'Full operational module with a dedicated SQL table, form sections, fields, filters, and views.',
            hasStructure: true
        },
        {
            type: 'log',
            title: 'Audit / Event Register (Log)',
            badge: 'Read-Heavy Register',
            icon: 'bi-journal-code',
            desc: 'Structured register for operational logs, history, or telemetry with indexed columns.',
            hasStructure: true
        },
        {
            type: 'dynamic',
            title: 'Dynamic / Virtual Workspace',
            badge: 'Virtual Route',
            icon: 'bi-clouds',
            desc: 'Custom dashboard or controller-driven workspace without an auto-generated CRUD record table.',
            hasStructure: false
        }
    ];

    const QUICK_ICONS = [
        'bi-box-seam', 'bi-truck', 'bi-file-earmark-text', 'bi-building', 'bi-tools', 'bi-pc-display',
        'bi-briefcase', 'bi-calendar2-check', 'bi-shield-check', 'bi-clipboard-data', 'bi-people', 'bi-cash-coin'
    ];

    const PRESET_SECTIONS = [
        { name: 'Basic Information', icon: 'bi-info-circle' },
        { name: 'Contact Details', icon: 'bi-telephone' },
        { name: 'Financial Terms', icon: 'bi-cash-stack' },
        { name: 'Dates & Deadlines', icon: 'bi-calendar-event' },
        { name: 'Technical Specs', icon: 'bi-sliders' },
        { name: 'Additional Notes', icon: 'bi-journal-text' }
    ];

    const STARTER_UITYPES = [
        { name: 'string_input', label: 'Short Text (VARCHAR)', sql: 'VARCHAR(255)' },
        { name: 'text_area', label: 'Long Text (TEXT)', sql: 'TEXT' },
        { name: 'integer_number', label: 'Integer Number (INT)', sql: 'INT' },
        { name: 'decimal_number', label: 'Decimal Number (12,4)', sql: 'DECIMAL(12,4)' },
        { name: 'currency_amount', label: 'Currency Amount (15,2)', sql: 'DECIMAL(15,2)' },
        { name: 'date_picker', label: 'Date (DATE)', sql: 'DATE' },
        { name: 'datetime_picker', label: 'Date & Time (DATETIME)', sql: 'DATETIME' },
        { name: 'boolean_toggle', label: 'Yes / No Switch (TINYINT)', sql: 'TINYINT(1)' },
        { name: 'email_input', label: 'Email Address', sql: 'VARCHAR(128)' },
        { name: 'phone_input', label: 'Phone Number', sql: 'VARCHAR(64)' },
        { name: 'url_input', label: 'Website URL', sql: 'VARCHAR(255)' },
        { name: 'single_select', label: 'Single Select (Picklist)', sql: 'VARCHAR(64)' },
        { name: 'multi_select', label: 'Multi-Select Picklist (JSON)', sql: 'JSON' },
        { name: 'entity_reference', label: 'Entity Reference (FK)', sql: 'INT UNSIGNED' },
        { name: 'relation_1m', label: 'Module Relation (1:M)', sql: 'INT UNSIGNED' },
        { name: 'relation_polymorphic', label: 'Polymorphic Relation', sql: 'VARCHAR(128)' }
    ];

    const uitypeSqlMap = new Map(STARTER_UITYPES.map((u) => [u.name, u.sql]));

    function hydrateUiTypes(rows) {
        if (!Array.isArray(rows)) {
            return;
        }
        rows.forEach((u) => {
            if (u?.name) {
                const sql = u.sql_type || u.defaultColumnType || u.db_type || u.database_type
                    || u.sql || 'VARCHAR(255)';
                uitypeSqlMap.set(String(u.name), String(sql));
            }
        });
    }

    function resolveUiTypeSql(uitypeName) {
        return uitypeSqlMap.get(String(uitypeName || 'string_input')) || 'VARCHAR(255)';
    }

    const f = (label, field_key, uitype_name, section_name, is_mandatory) => ({
        label, field_key, uitype_name, section_name, is_mandatory
    });

    const MODULE_PRESETS = {
        empty: {
            title: 'Blank Module',
            icon: 'bi-file-earmark-plus',
            desc: 'Start with a clean section and baseline Name field.',
            label: '',
            name: '',
            iconClass: 'bi-box-seam',
            sections: [{ name: 'Basic Information', icon: 'bi-info-circle', order: 1 }],
            fields: [f('Record Name', 'name', 'string_input', 'Basic Information', true)]
        },
        vehicles: {
            title: 'Fleet & Vehicles',
            icon: 'bi-truck',
            desc: 'Vehicle registry with plate number, VIN, mileage, and inspection date.',
            label: 'Fleet Vehicles',
            name: 'fleet_vehicles',
            iconClass: 'bi-truck',
            sections: [
                { name: 'Basic Information', icon: 'bi-truck', order: 1 },
                { name: 'Technical Specs', icon: 'bi-sliders', order: 2 }
            ],
            fields: [
                f('Vehicle Name / Model', 'name', 'string_input', 'Basic Information', true),
                f('License Plate', 'license_plate', 'string_input', 'Basic Information', true),
                f('VIN Number', 'vin_number', 'string_input', 'Technical Specs', false),
                f('Mileage (km)', 'mileage_km', 'integer_number', 'Technical Specs', false),
                f('Next Inspection Date', 'next_inspection_date', 'date_picker', 'Technical Specs', false)
            ]
        },
        contracts: {
            title: 'Contracts & Agreements',
            icon: 'bi-file-earmark-text',
            desc: 'B2B contracts with number, value, validity dates, and auto-renewal.',
            label: 'Client Contracts',
            name: 'client_contracts',
            iconClass: 'bi-file-earmark-text',
            sections: [
                { name: 'Basic Information', icon: 'bi-file-earmark-text', order: 1 },
                { name: 'Financial Terms', icon: 'bi-cash-stack', order: 2 },
                { name: 'Dates & Deadlines', icon: 'bi-calendar-event', order: 3 }
            ],
            fields: [
                f('Contract Title', 'name', 'string_input', 'Basic Information', true),
                f('Contract Number', 'contract_number', 'string_input', 'Basic Information', true),
                f('Total Value', 'total_value', 'currency_amount', 'Financial Terms', false),
                f('Start Date', 'start_date', 'date_picker', 'Dates & Deadlines', true),
                f('End Date', 'end_date', 'date_picker', 'Dates & Deadlines', false)
            ]
        },
        work_orders: {
            title: 'Service Work Orders',
            icon: 'bi-tools',
            desc: 'Field service orders with scheduled date, cost estimate, and notes.',
            label: 'Work Orders',
            name: 'work_orders',
            iconClass: 'bi-tools',
            sections: [
                { name: 'Basic Information', icon: 'bi-tools', order: 1 },
                { name: 'Additional Notes', icon: 'bi-journal-text', order: 2 }
            ],
            fields: [
                f('Order Subject', 'name', 'string_input', 'Basic Information', true),
                f('Scheduled Date', 'scheduled_at', 'datetime_picker', 'Basic Information', false),
                f('Estimated Cost', 'estimated_cost', 'currency_amount', 'Basic Information', false),
                f('Scope of Work', 'work_scope', 'text_area', 'Additional Notes', false)
            ]
        },
        it_assets: {
            title: 'IT Hardware & Licenses',
            icon: 'bi-pc-display',
            desc: 'Inventory of devices, serial numbers, warranty expiration, and purchase cost.',
            label: 'IT Assets',
            name: 'it_assets',
            iconClass: 'bi-pc-display',
            sections: [
                { name: 'Basic Information', icon: 'bi-pc-display', order: 1 },
                { name: 'Technical Specs', icon: 'bi-sliders', order: 2 }
            ],
            fields: [
                f('Asset Name', 'name', 'string_input', 'Basic Information', true),
                f('Serial Number', 'serial_number', 'string_input', 'Technical Specs', true),
                f('Warranty Until', 'warranty_until', 'date_picker', 'Technical Specs', false)
            ]
        }
    };

    function slugifyKey(raw) {
        if (!raw) {
            return '';
        }
        let s = String(raw)
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/\u0142/gi, 'l')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '_');
        while (s.startsWith('_')) s = s.slice(1);
        while (s.endsWith('_')) s = s.slice(0, -1);
        return s.substring(0, 48);
    }

    function resolveDefaultWorkloadTier() {
        const mwSelect = typeof document !== 'undefined' ? document.getElementById('mw-tier') : null;
        if (mwSelect?.value) return String(mwSelect.value).trim().toLowerCase();
        const firstOpt = mwSelect?.options?.[0]?.value;
        if (firstOpt) return String(firstOpt).trim().toLowerCase();
        const catalog = globalThis.AmmonlyUtils?.getTierCatalog?.() || [];
        const nonPanel = catalog.find((t) => !t.capabilities?.includes('control_plane'));
        return nonPanel?.slug || catalog[0]?.slug || 'workspace';
    }

    function resolveTierPrefix(tier) {
        const slug = String(tier || resolveDefaultWorkloadTier()).trim().toLowerCase();
        const mwSelect = typeof document !== 'undefined' ? document.getElementById('mw-tier') : null;
        const mwOpt = Array.from(mwSelect?.options || []).find((o) => String(o.value).toLowerCase() === slug);
        if (mwOpt?.dataset?.prefix) return mwOpt.dataset.prefix;
        if (globalThis.AmmonlyUtils?.resolveTierPrefix) {
            const resolved = globalThis.AmmonlyUtils.resolveTierPrefix(slug, '');
            if (resolved) return resolved;
        }
        const bodyDs = typeof document !== 'undefined' ? document.body?.dataset : null;
        if (bodyDs?.tierPrefix && (!bodyDs.tier || String(bodyDs.tier).toLowerCase() === slug)) {
            return bodyDs.tierPrefix;
        }
        return '';
    }

    function findTypeMeta(typeKey) {
        return MODULE_TYPES.find((item) => item.type === typeKey) || MODULE_TYPES[0];
    }

    function collectAvailableViews() {
        const keys = ['list', 'grid', 'kanban', 'calendar', 'gantt', 'tree'];
        const views = keys.filter((key) => document.getElementById(`mw-view-${key}`)?.checked);
        return views.length > 0 ? views : ['list'];
    }

    function refreshLivePreview(selectedType, sections, fields) {
        const label = document.getElementById('mw-label')?.value.trim() || __t('New Module');
        const name = document.getElementById('mw-name')?.value.trim() || 'new_module';
        const route = document.getElementById('mw-route-url')?.value.trim() || `/${name}`;
        const tier = document.getElementById('mw-tier')?.value || resolveDefaultWorkloadTier();
        const icon = document.getElementById('mw-icon-class')?.value.trim() || 'bi-box-seam';
        const table = document.getElementById('mw-table-name')?.value.trim()
            || `${resolveTierPrefix(tier)}mod_${name}_records`;
        const views = collectAvailableViews();

        const setTxt = (id, val) => {
            const el = document.getElementById(id);
            if (el) { el.textContent = val; }
        };
        setTxt('mw-preview-label', label);
        setTxt('mw-preview-route', route);
        setTxt('mw-preview-tier-badge', tier.toUpperCase());
        setTxt('mw-preview-type-badge', selectedType);
        setTxt('mw-summary-table', selectedType === 'dynamic' ? __t('(Virtual / None)') : table);
        setTxt(
            'mw-summary-structure',
            `${sections.length} ${__t('sections')} / ${fields.length} ${__t('custom fields')}`
        );
        setTxt('mw-summary-views', views.join(', ') || 'list');

        const prevIcon = document.getElementById('mw-preview-icon');
        if (prevIcon) {
            prevIcon.className = `bi ${icon} fs-5`;
        }

        const ddlEl = document.getElementById('mw-ddl-preview');
        if (!ddlEl) {
            return;
        }
        if (selectedType === 'dynamic') {
            ddlEl.textContent = `-- Dynamic module (${name})\n-- Route: ${route} (No physical CRUD table)`;
            return;
        }
        const colLines = [
            '  `id` INT AUTO_INCREMENT PRIMARY KEY,',
            '  `uuid` CHAR(36) NULL,',
            '  `name` VARCHAR(255) NOT NULL,'
        ];
        fields.forEach((fld) => {
            if (fld.field_key !== 'name') {
                const colType = fld.sql_type || resolveUiTypeSql(fld.uitype_name);
                colLines.push(`  \`${fld.field_key}\` ${colType} ${fld.is_mandatory ? 'NOT NULL' : 'NULL'},`);
            }
        });
        colLines.push('  `special_access` TINYINT(1) NOT NULL DEFAULT 1,');
        colLines.push('  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
        ddlEl.textContent = `CREATE TABLE IF NOT EXISTS \`${table}\` (\n${colLines.join('\n')}\n);`;
    }

    function populateEditFormFields(moduleId, basic) {
        const setVal = (id, val) => {
            const el = document.getElementById(id);
            if (el) {
                el.value = val ?? '';
            }
        };
        [
            ['mw-module-id', String(moduleId)],
            ['mw-label', basic.label || basic.name || ''],
            ['mw-name', basic.name || ''],
            ['mw-route-url', basic.route_url || `/${basic.name || ''}`],
            ['mw-table-name', basic.table_name || ''],
            ['mw-tier', basic.tier || resolveDefaultWorkloadTier()],
            ['mw-version', basic.version || '1.0.0'],
            ['mw-description', basic.description || ''],
            ['mw-default-view', basic.default_view || 'list'],
            ['mw-presentation-mode', basic.create_presentation_mode || 'page'],
            ['mw-special-access', String(basic.special_access ?? 1)]
        ].forEach(([id, val]) => setVal(id, val));

        const views = Array.isArray(basic.available_views) ? basic.available_views : ['list', 'grid'];
        ['list', 'grid', 'kanban', 'calendar', 'gantt', 'tree'].forEach((key) => {
            const chk = document.getElementById(`mw-view-${key}`);
            if (chk) {
                chk.checked = views.includes(key);
            }
        });
    }

    function buildSubmitPayload(selectedType, sections, fields) {
        const name = document.getElementById('mw-name')?.value.trim() || '';
        const tier = document.getElementById('mw-tier')?.value || resolveDefaultWorkloadTier();
        const prefix = resolveTierPrefix(tier);
        const table = selectedType === 'dynamic'
            ? ''
            : (document.getElementById('mw-table-name')?.value.trim() || `${prefix}mod_${name}_records`);

        return {
            basic: {
                name,
                label: document.getElementById('mw-label')?.value.trim() || name,
                description: document.getElementById('mw-description')?.value.trim() || '',
                icon_class: document.getElementById('mw-icon-class')?.value.trim() || 'bi-box-seam',
                route_url: document.getElementById('mw-route-url')?.value.trim() || `/${name}`,
                table_name: table,
                type: selectedType,
                tier,
                version: document.getElementById('mw-version')?.value.trim() || '1.0.0',
                special_access: Number.parseInt(document.getElementById('mw-special-access')?.value || '1', 10),
                default_view: document.getElementById('mw-default-view')?.value || 'list',
                create_presentation_mode: document.getElementById('mw-presentation-mode')?.value || 'page',
                available_views: collectAvailableViews()
            },
            sections: selectedType === 'dynamic' ? [] : sections,
            fields: selectedType === 'dynamic' ? [] : fields
        };
    }

    globalThis.AmmonlyModuleWizardCatalog = {
        MODULE_TYPES,
        QUICK_ICONS,
        PRESET_SECTIONS,
        STARTER_UITYPES,
        MODULE_PRESETS,
        hydrateUiTypes,
        resolveUiTypeSql,
        slugifyKey,
        resolveTierPrefix,
        findTypeMeta,
        collectAvailableViews,
        refreshLivePreview,
        populateEditFormFields,
        buildSubmitPayload
    };
})();
