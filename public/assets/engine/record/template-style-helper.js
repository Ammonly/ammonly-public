/**
 * @file public/assets/engine/record/template-style-helper.js
 * @description Interactive Template Style Customizer, Variant Selectors & Live `<iframe>` Preview
 *   for the View Templates (`#1080` `view_templates`) create/edit form. Synchronizes typed variant
 *   dropdowns and section toggles two-way with `style_config_json` while keeping raw JSON collapsible.
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    'use strict';

    const TOGGLE_FIELDS = [
        { key: 'show_topbar', i18nKey: 'tpl.show_topbar', label: 'Show Topbar' },
        { key: 'show_header', i18nKey: 'tpl.show_header', label: 'Show Main Header' },
        { key: 'show_breadcrumbs', i18nKey: 'tpl.show_breadcrumbs', label: 'Show Breadcrumbs' },
        { key: 'show_stepper', i18nKey: 'tpl.show_stepper', label: 'Show Checkout Stepper' },
        { key: 'show_free_shipping_bar', i18nKey: 'tpl.show_free_shipping_bar', label: 'Show Free Shipping Bar' },
        { key: 'show_trust_badges', i18nKey: 'tpl.show_trust_badges', label: 'Show SSL Trust Badges' },
        { key: 'show_sidebar', i18nKey: 'tpl.show_sidebar', label: 'Show Sidebar Column' },
        { key: 'show_footer', i18nKey: 'tpl.show_footer', label: 'Show Footer' }
    ];

    const SELECT_FIELDS = [
        { key: 'preset', label: 'Theme Preset', options: [
            ['', 'Inherit / Custom'], ['orbital-pro', 'Orbital Pro'], ['atelier-editorial', 'Atelier Editorial'],
            ['pulse-bento', 'Pulse Bento'], ['wcag-aaa', 'Storefront WCAG 2.2 AAA'],
            ['clean-retail', 'Clean Retail'], ['industrial-b2b', 'Industrial B2B'], ['tech-dark', 'Tech Dark']
        ]},
        { key: 'theme_mode', label: 'Color Mode', options: [['light', 'Light Mode'], ['dark', 'Dark Mode']] },
        { key: 'hero_variant', label: 'Hero Stage Variant', options: [
            ['orbital_3d', 'Orbital 3D Cockpit'], ['editorial_lookbook', 'Editorial 50/50 Lookbook'],
            ['bento_mosaic', 'Bento Mosaic Tiles'], ['wcag_clean', 'WCAG 2.2 AAA Architectural']
        ]},
        { key: 'card_variant', label: 'Product Card Variant', options: [
            ['glass_tech', 'Glass Tech B2B/B2C (4:3)'], ['minimal_gallery', 'Minimal Gallery (3:4)'],
            ['bento_tile', 'Bento Studio Tile (1:1)'], ['wcag_accessible', 'WCAG 2.2 AAA High Contrast']
        ]},
        { key: 'footer_variant', label: 'Footer Variant', options: [
            ['columns_card', 'Columns + Newsletter Card'], ['editorial_minimal', 'Editorial Masthead'],
            ['bento_grid', 'Bento Island Tiles'], ['wcag_structured', 'WCAG 2.2 AAA Structured']
        ]}
    ];

    const resolveCmsBase = () => {
        const b = globalThis.AmmonlyUtils?.resolveTierBasePath?.('cms', '/cms');
        return typeof b === 'string' ? b : '/cms';
    };
    const resolveCmsHome = () => resolveCmsBase() || '/';
    const VIEW_TYPE_PREVIEW_SUFFIXES = {
        'cms_cart': '/cart?tp=1', 'cms_checkout': '/checkout?tp=1',
        'cms_order_confirmation': '/checkout?tp=1', 'cms_product': '/products?tp=1',
        'cms_category': '/categories?tp=1', 'cms_catalog': '/products?tp=1',
        'single_article': '/pages?tp=1', 'category_blog': '/pages?tp=1',
        'category_list': '/pages?tp=1', 'featured_articles': '/featured?tp=1'
    };

    function t(key, fallback) {
        const translated = globalThis.AmmonlyUtils?.t?.(key, fallback);
        return typeof translated === 'string' && translated !== '' ? translated : fallback;
    }

    const EDITABLE_TAGS = new Set(['INPUT', 'SELECT', 'TEXTAREA']);
    const GRID_FILTER_CLS = ['engine-filter-input', 'engine-filter-select', 'engine-tom-select', 'engine-bulk-input'];
    const IGNORED_SCOPE = 'thead, tfoot, table, .engine-grid-card, [id^="grid-table-"], '
        + '#modal-bulk-edit, #modal-customize-columns';

    function isEditableFormField(el) {
        if (!el || !EDITABLE_TAGS.has(String(el.tagName || '').toUpperCase()) || el.disabled) return false;
        if (typeof el.id === 'string' && el.id.startsWith('filter-')) return false;
        const cls = String(el.className || '').split(/\s+/);
        if (GRID_FILTER_CLS.some((c) => cls.includes(c) || el.classList?.contains?.(c))) return false;
        return !(typeof el.closest === 'function' && el.closest(IGNORED_SCOPE));
    }

    function findInput(root, key) {
        const sel = `[name="${key}"], [name="record[${key}]"], #field-${key}, [data-field-key="${key}"]`;
        const list = typeof root.querySelectorAll === 'function'
            ? Array.from(root.querySelectorAll(sel))
            : [root.querySelector?.(sel)];
        return list.find((el) => isEditableFormField(el)) || null;
    }

    function parseStyleJson(raw) {
        const trimmed = String(raw || '').trim();
        if (trimmed === '') return {};
        try {
            const parsed = JSON.parse(trimmed);
            return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
        } catch (err) {
            globalThis.console?.warn?.('[template-style-helper] Invalid style_config_json:', err);
            return {};
        }
    }

    function parseSchemaArray(raw) {
        const trimmed = String(raw || '').trim();
        if (trimmed === '') return [];
        try { const parsed = JSON.parse(trimmed); return Array.isArray(parsed) ? parsed : []; } catch { return []; }
    }
    function buildBooleanSchemaCol(def, cfg, onChange) {
        const col = Object.assign(document.createElement('div'), { className: 'col-sm-6 col-md-4' });
        const label = Object.assign(document.createElement('label'), {
            className: 'form-check form-switch mb-0 small mt-2',
        });
        const cb = Object.assign(document.createElement('input'), {
            type: 'checkbox', className: 'form-check-input',
            checked: cfg[def.name] === undefined ? Boolean(def.default) : Boolean(cfg[def.name]),
        });
        cb.addEventListener('change', onChange);
        const span = Object.assign(document.createElement('span'), {
            className: 'form-check-label', textContent: String(def.label || def.name),
        });
        label.append(cb, span);
        col.appendChild(label);
        return { col, meta: { type: 'boolean', el: cb } };
    }
    function buildSelectInput(options) {
        const sel = Object.assign(document.createElement('select'), { className: 'form-select form-select-sm' });
        for (const optDef of (Array.isArray(options) ? options : [])) {
            const isTuple = Array.isArray(optDef);
            const val = String(isTuple ? optDef[0] : (optDef?.value ?? ''));
            sel.appendChild(Object.assign(document.createElement('option'), {
                value: val, textContent: String(isTuple ? optDef[1] : (optDef?.label ?? val)),
            }));
        }
        return sel;
    }

    function buildValueSchemaCol(def, type, cfg, onChange) {
        const col = document.createElement('div');
        col.className = 'col-sm-6 col-md-4';
        const lbl = document.createElement('label');
        lbl.className = 'form-label extra-small fw-semibold mb-1';
        lbl.textContent = String(def.label || def.name);
        const isSelect = type === 'select' || type === 'list';
        let inputEl = isSelect ? buildSelectInput(def.options) : null;
        if (!inputEl) {
            inputEl = document.createElement('input');
            inputEl.type = type === 'color' ? 'color' : 'text';
            inputEl.className = type === 'color'
                ? 'form-control form-control-sm form-control-color w-100'
                : 'form-control form-control-sm';
        }
        const initVal = cfg[def.name] === undefined ? String(def.default ?? '') : String(cfg[def.name]);
        if (initVal !== '' || type !== 'color') inputEl.value = initVal;
        inputEl.addEventListener('change', onChange);
        inputEl.addEventListener('input', onChange);
        col.append(lbl, inputEl);
        return { col, meta: { type, el: inputEl } };
    }

    function renderDynamicSchemaFields(schemaInput, container, cfg, onChange) {
        const controls = {};
        if (!schemaInput) return controls;
        schemaInput.classList.add('d-none');
        for (const def of parseSchemaArray(schemaInput.value)) {
            if (!def || typeof def.name !== 'string' || def.name === '') continue;
            const type = String(def.type || 'text').toLowerCase();
            const built = (type === 'boolean' || type === 'checkbox')
                ? buildBooleanSchemaCol(def, cfg, onChange)
                : buildValueSchemaCol(def, type, cfg, onChange);
            container.appendChild(built.col);
            controls[def.name] = built.meta;
        }
        return controls;
    }

    function createActionLink(label, tooltip, cls) {
        const link = Object.assign(document.createElement('a'), {
            className: cls, target: '_blank', rel: 'noopener noreferrer', textContent: label,
        });
        link.setAttribute('aria-label', tooltip);
        link.setAttribute('title', tooltip);
        return link;
    }

    function initTemplateStyleCustomizer(root) {
        const [jsonInput, viewTypeInput] = [findInput(root, 'style_config_json'), findInput(root, 'view_type')];
        if (!jsonInput || !viewTypeInput || jsonInput.dataset.tplStyleBound === '1') return;
        jsonInput.dataset.tplStyleBound = '1';

        const wrapper = jsonInput.closest('[data-field-wrapper], .col-md-6, .col-12, .mb-3');
        if (!wrapper) return;

        const panel = document.createElement('div');
        panel.className = 'card card-sm border-primary-subtle bg-body-tertiary p-3 mb-2';

        const headerRow = document.createElement('div');
        headerRow.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-2';
        const title = document.createElement('div');
        title.className = 'fw-bold small text-uppercase text-primary';
        title.textContent = t('tpl.style_switches_heading', 'Visual Template Style Switches & Position Preview');

        const codeInput = findInput(root, 'code');
        const btnGroup = document.createElement('div');
        btnGroup.className = 'd-flex flex-wrap align-items-center gap-2';

        const previewBtn = createActionLink(
            t('tpl.live_position_preview', 'Live Position Preview (?tp=1)'),
            t('tpl.live_position_preview_aria', 'Open Live Position Preview with ?tp=1 in new tab'),
            'btn btn-sm btn-outline-primary'
        );
        const themePreviewLbl = t('tpl.live_storefront_preview', 'Preview Storefront Theme');
        const themePreviewBtn = createActionLink(themePreviewLbl, themePreviewLbl, 'btn btn-sm btn-primary d-none');

        const inlineIframeBtn = Object.assign(document.createElement('button'), {
            type: 'button', className: 'btn btn-sm btn-outline-secondary d-none',
            textContent: t('tpl.toggle_inline_preview', 'Inline Live Preview'),
        });
        const rawJsonBtn = Object.assign(document.createElement('button'), {
            type: 'button', className: 'btn btn-sm btn-ghost-secondary',
            textContent: t('tpl.toggle_raw_json', 'Advanced JSON'),
        });

        btnGroup.append(previewBtn, themePreviewBtn, inlineIframeBtn, rawJsonBtn);
        headerRow.append(title, btnGroup);
        panel.appendChild(headerRow);

        const selectsRow = Object.assign(document.createElement('div'), { className: 'row g-2 mb-2.5' });
        const selects = {};
        for (const sf of SELECT_FIELDS) {
            const col = Object.assign(document.createElement('div'), { className: 'col-sm-6 col-md-4' });
            const lbl = Object.assign(document.createElement('label'), {
                className: 'form-label extra-small fw-semibold mb-1', textContent: sf.label,
            });
            const sel = Object.assign(document.createElement('select'), { className: 'form-select form-select-sm' });
            sel.dataset.styleSelectKey = sf.key;
            for (const [val, text] of sf.options) {
                sel.appendChild(Object.assign(document.createElement('option'), { value: val, textContent: text }));
            }
            col.append(lbl, sel);
            selectsRow.appendChild(col);
            selects[sf.key] = sel;
        }
        panel.appendChild(selectsRow);

        const grid = document.createElement('div');
        grid.className = 'row g-2';
        const checkboxes = {};
        for (const item of TOGGLE_FIELDS) {
            const col = document.createElement('div');
            col.className = 'col-sm-6 col-md-4';
            const label = document.createElement('label');
            label.className = 'form-check form-switch mb-0 small';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.className = 'form-check-input';
            cb.dataset.styleKey = item.key;
            const span = document.createElement('span');
            span.className = 'form-check-label';
            span.textContent = t(item.i18nKey, item.label);
            label.append(cb, span);
            col.appendChild(label);
            grid.appendChild(col);
            checkboxes[item.key] = cb;
        }
        panel.appendChild(grid);

        const schemaInput = findInput(root, 'params_schema_json');
        const schemaRow = document.createElement('div');
        schemaRow.className = 'row g-2 mt-1';
        panel.appendChild(schemaRow);

        const iframeWrap = document.createElement('div');
        iframeWrap.className = 'mt-3 d-none';
        const iframe = document.createElement('iframe');
        iframe.setAttribute('sandbox', 'allow-same-origin');
        iframe.className = 'sf-inline-preview-frame w-100 rounded border bg-body';
        iframe.title = 'Storefront Inline Live Preview';
        iframe.src = 'about:blank';
        iframeWrap.appendChild(iframe);
        panel.appendChild(iframeWrap);

        jsonInput.classList.add('d-none');
        wrapper.insertBefore(panel, jsonInput);

        rawJsonBtn.addEventListener('click', function () {
            jsonInput.classList.toggle('d-none');
            schemaInput?.classList?.toggle('d-none');
        });
        inlineIframeBtn.addEventListener('click', function () {
            iframeWrap.classList.toggle('d-none');
            if (!iframeWrap.classList.contains('d-none')) {
                iframe.src = themePreviewBtn.href || resolveCmsHome();
            }
        });

        const buildStorefrontPreviewQs = function (cleanCode) {
            const tokEl = document.querySelector?.('[data-preview-token]');
            const pvTok = tokEl?.getAttribute?.('data-preview-token') || '';
            const recId = tokEl?.getAttribute?.('data-record-id') || '';
            const idPart = /^\d+$/.test(recId) && Number(recId) > 0
                ? `template_style=${encodeURIComponent(recId)}&`
                : '';
            const tokPart = pvTok ? `&pv_token=${encodeURIComponent(pvTok)}` : '';
            return `${idPart}shop_theme=${encodeURIComponent(cleanCode)}${tokPart}`;
        };

        const updatePreviewUrls = function (viewType, cleanCode, isSfTheme) {
            const isTierShell = viewType === 'tier_shell';
            const isValidCode = /^[a-z0-9_.-]{2,80}$/i.test(cleanCode);
            selectsRow.classList.toggle('d-none', !isSfTheme);
            const cmsBase = resolveCmsBase();
            const cmsHome = resolveCmsHome();
            if (isSfTheme && isValidCode) {
                const qs = buildStorefrontPreviewQs(cleanCode);
                previewBtn.href = `${cmsHome}?${qs}&tp=1`;
                themePreviewBtn.href = `${cmsHome}?${qs}`;
                themePreviewBtn.className = 'btn btn-sm btn-primary';
                inlineIframeBtn.className = 'btn btn-sm btn-outline-secondary';
                if (!iframeWrap.classList.contains('d-none')) iframe.src = `${cmsHome}?${qs}`;
                return;
            }
            if (isTierShell && isValidCode) {
                const dashUrl = globalThis.AmmonlyUtils.prefixPath(
                    `/dashboard?theme=${encodeURIComponent(cleanCode)}`
                );
                previewBtn.href = `${dashUrl}&tp=1`;
                themePreviewBtn.href = dashUrl;
                themePreviewBtn.className = 'btn btn-sm btn-primary';
                inlineIframeBtn.className = 'btn btn-sm btn-outline-secondary';
                return;
            }
            const suffix = VIEW_TYPE_PREVIEW_SUFFIXES[viewType];
            previewBtn.href = suffix ? `${cmsBase}${suffix}` : `${cmsHome}?tp=1`;
            themePreviewBtn.href = cmsHome;
            themePreviewBtn.className = 'btn btn-sm btn-primary d-none';
            inlineIframeBtn.className = 'btn btn-sm btn-outline-secondary d-none';
        };

        let dynamicControls = {};

        const syncToJson = function () {
            const cfg = parseStyleJson(jsonInput.value);
            for (const item of TOGGLE_FIELDS) cfg[item.key] = checkboxes[item.key].checked;
            if ((viewTypeInput.value || '') === 'cms_theme') {
                for (const sf of SELECT_FIELDS) {
                    if (selects[sf.key].value !== '') cfg[sf.key] = selects[sf.key].value;
                }
            }
            for (const [paramKey, meta] of Object.entries(dynamicControls)) {
                cfg[paramKey] = meta.type === 'boolean' ? Boolean(meta.el.checked) : meta.el.value;
            }
            jsonInput.value = JSON.stringify(cfg);
            jsonInput.dispatchEvent(new Event('change', { bubbles: true }));
        };

        dynamicControls = renderDynamicSchemaFields(
            schemaInput, schemaRow, parseStyleJson(jsonInput.value), syncToJson
        );

        const syncFromJson = function () {
            const cfg = parseStyleJson(jsonInput.value);
            for (const item of TOGGLE_FIELDS) {
                checkboxes[item.key].checked = cfg[item.key] === undefined ? true : Boolean(cfg[item.key]);
            }
            for (const sf of SELECT_FIELDS) {
                if (cfg[sf.key] !== undefined) selects[sf.key].value = String(cfg[sf.key]);
            }
            for (const [paramKey, meta] of Object.entries(dynamicControls)) {
                if (cfg[paramKey] === undefined) continue;
                if (meta.type === 'boolean') meta.el.checked = Boolean(cfg[paramKey]);
                else meta.el.value = String(cfg[paramKey]);
            }
            const viewType = viewTypeInput.value || 'single_article';
            updatePreviewUrls(viewType, String(codeInput?.value || '').trim(), viewType === 'cms_theme');
        };

        Object.values(checkboxes).forEach((el) => el.addEventListener('change', syncToJson));
        Object.values(selects).forEach((el) => el.addEventListener('change', syncToJson));
        jsonInput.addEventListener('input', syncFromJson);
        viewTypeInput.addEventListener('change', syncFromJson);
        codeInput?.addEventListener?.('input', syncFromJson);
        syncFromJson();
    }

    const boot = () => initTemplateStyleCustomizer(document);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
    document.addEventListener('htmx:afterSwap', (evt) => initTemplateStyleCustomizer(evt.target || document));

    globalThis.AmmonlyTemplateStyleHelper = { initTemplateStyleCustomizer };
})();
