/**
 * @file public/assets/engine/record/cms-form-helper.js
 * @description UX/UI helper for CMS & Menu forms (Pages, Categories, Menu Items):
 *   1. Real-time diacritic-aware URL slug generator from title / category_name.
 *   2. Contextual Menu Target orchestrator (View Template metadata + Target Type -> CRUD Module or CMS Entity picker).
 *   3. Live Search Engine Result Page (SERP) snippet preview and optimal character counters (60 / 160).
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    'use strict';

    const DIACRITICS_MAP = {
        '\u0105': 'a', '\u0107': 'c', '\u0119': 'e', '\u0142': 'l', '\u0144': 'n',
        '\u00f3': 'o', '\u015b': 's', '\u017a': 'z', '\u017c': 'z',
        '\u0104': 'a', '\u0106': 'c', '\u0118': 'e', '\u0141': 'l', '\u0143': 'n',
        '\u00d3': 'o', '\u015a': 's', '\u0179': 'z', '\u017b': 'z',
        '\u00e4': 'ae', '\u00f6': 'oe', '\u00fc': 'ue', '\u00df': 'ss'
    };

    const resolveCmsBase = () => {
        const b = globalThis.AmmonlyUtils?.resolveTierBasePath?.('cms', '/cms');
        return typeof b === 'string' ? b : '/cms';
    };
    const TARGET_TO_MODULE_MAP = {
        'single_article': { module: 'cms_pages', labelKey: 'title', pathSuffix: '/' },
        'category_blog': { module: 'categories', labelKey: 'category_name', pathSuffix: '/blog/' },
        'category_list': { module: 'categories', labelKey: 'category_name', pathSuffix: '/articles/' },
        'cms_category': { module: 'cms_categories', labelKey: 'category_name', pathSuffix: '/category/' },
        'menu_alias': { module: 'system_menu', labelKey: 'label', pathSuffix: '' }
    };

    const TEMPLATE_TOKEN_TO_TARGET = [
        {
            pattern: /\b(module[_\s-]?view|datagrid|crud|kanban|list[_\s-]?view|detail[_\s-]?view)\b/,
            target: 'module_view'
        },
        { pattern: /\b(single[_\s-]?article|article[_\s-]?landing|article|landing)\b/, target: 'single_article' },
        { pattern: /\b(category[_\s-]?list)\b/, target: 'category_list' },
        { pattern: /\b(category[_\s-]?blog|blog)\b/, target: 'category_blog' },
        { pattern: /\b(featured[_\s-]?articles|featured)\b/, target: 'featured_articles' },
        { pattern: /\b(shop[_\s-]?product)\b/, target: 'cms_product' },
        { pattern: /\b(shop[_\s-]?category)\b/, target: 'cms_category' },
        { pattern: /\b(shop[_\s-]?catalog|b2b[_\s-]?table)\b/, target: 'cms_catalog' },
        { pattern: /\b(shop[_\s-]?cart)\b/, target: 'cms_cart' },
        { pattern: /\b(shop[_\s-]?checkout)\b/, target: 'cms_checkout' }
    ];

    function t(key, fallback) {
        const translated = globalThis.AmmonlyUtils?.t?.(key, fallback);
        return typeof translated === 'string' && translated !== '' ? translated : fallback;
    }

    function slugify(value) {
        let out = '';
        for (const ch of String(value || '')) {
            out += DIACRITICS_MAP[ch] !== undefined ? DIACRITICS_MAP[ch] : ch;
        }
        return out.toLowerCase().replaceAll(/[^a-z0-9\s-]/g, '').trim()
            .replaceAll(/\s+/g, '-').replaceAll(/-+/g, '-');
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

    function findField(root, fieldKey) {
        const sel = `[name="${fieldKey}"], [name="record[${fieldKey}]"], #field-${fieldKey}, `
            + `[data-field-key="${fieldKey}"]`;
        const list = typeof root.querySelectorAll === 'function'
            ? Array.from(root.querySelectorAll(sel))
            : [root.querySelector?.(sel)];
        return list.find((el) => isEditableFormField(el)) || null;
    }

    function findFieldWrapper(input) {
        return input ? input.closest('[data-field-wrapper], .col-md-6, .col-12, .mb-3') : null;
    }

    /**
     * Infers `target_type` from `data-view-type`, `data-target-type`, `data-template-code`,
     * or template option slug/label metadata without hardcoded numeric record IDs.
     *
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} templateField
     * @returns {string|null}
     */
    function inferTargetTypeFromTemplateField(templateField) {
        const selectedOpt = templateField instanceof HTMLSelectElement ? templateField.selectedOptions[0] : null;
        const explicitType = (
            selectedOpt?.dataset?.targetType
            || selectedOpt?.dataset?.viewType
            || templateField.dataset.targetType
            || templateField.dataset.viewType
            || ''
        ).trim();
        if (explicitType !== '') {
            return explicitType;
        }

        const metaText = [
            selectedOpt?.dataset?.templateCode || '',
            selectedOpt?.dataset?.slug || '',
            selectedOpt?.textContent || '',
            templateField.dataset.templateCode || ''
        ].join(' ').toLowerCase();

        for (const rule of TEMPLATE_TOKEN_TO_TARGET) {
            if (rule.pattern.test(metaText)) {
                return rule.target;
            }
        }
        return null;
    }

    function initAutoSlugify(root) {
        const slugInput = findField(root, 'slug');
        const sourceInput = findField(root, 'title') || findField(root, 'category_name');
        if (!slugInput || !sourceInput || slugInput.dataset.cmsSlugBound === '1') {
            return;
        }

        slugInput.dataset.cmsSlugBound = '1';
        let manuallyEdited = slugInput.value.trim() !== '';

        slugInput.addEventListener('input', function () {
            manuallyEdited = slugInput.value.trim() !== '';
        });

        sourceInput.addEventListener('input', function () {
            if (!manuallyEdited) {
                slugInput.value = slugify(sourceInput.value);
                slugInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    }

    function initSeoSerpPreview(root) {
        const metaTitle = findField(root, 'meta_title');
        const metaDesc = findField(root, 'meta_description');
        if (!metaTitle || !metaDesc || metaTitle.dataset.cmsSerpBound === '1') {
            return;
        }

        metaTitle.dataset.cmsSerpBound = '1';
        const fallbackTitle = findField(root, 'title') || findField(root, 'category_name') || findField(root, 'label');
        const fallbackDesc = findField(root, 'excerpt') || findField(root, 'description');
        const slugField = findField(root, 'slug') || findField(root, 'route_url');

        const titleBadge = attachCharBadge(metaTitle, 60);
        const descBadge = attachCharBadge(metaDesc, 160);
        const serpBox = createSerpPreviewCard(metaDesc);

        const refreshSerp = function () {
            const defaultTitle = t('cms.serp_default_title', 'Page Title');
            const defaultDesc = t('cms.serp_default_desc', 'Meta description...');
            const effTitle = (metaTitle.value || (fallbackTitle ? fallbackTitle.value : '') || defaultTitle).trim();
            const rawDesc = metaDesc.value || (fallbackDesc ? fallbackDesc.value : '') || defaultDesc;
            const effDesc = rawDesc.trim();
            const rawSlug = slugField ? slugField.value.trim() : '';
            const effUrl = rawSlug.startsWith('/') ? rawSlug : `${resolveCmsBase()}/${rawSlug || 'example-url'}`;

            updateCharBadge(titleBadge, metaTitle.value.length, 50, 60);
            updateCharBadge(descBadge, metaDesc.value.length, 120, 160);

            if (serpBox) {
                serpBox.titleEl.textContent = effTitle.slice(0, 65);
                serpBox.urlEl.textContent = effUrl;
                serpBox.descEl.textContent = effDesc.slice(0, 165);
            }
        };

        for (const el of [metaTitle, metaDesc, fallbackTitle, fallbackDesc, slugField]) {
            if (el) {
                el.addEventListener('input', refreshSerp);
            }
        }
        refreshSerp();
    }

    function attachCharBadge(input, maxLen) {
        const badge = document.createElement('span');
        badge.className = 'badge bg-secondary-lt ms-2 tabular-nums';
        badge.textContent = `0 / ${maxLen}`;
        const wrapper = findFieldWrapper(input);
        const label = wrapper ? wrapper.querySelector('label, .form-label') : null;
        if (label) {
            label.appendChild(badge);
        }
        return badge;
    }

    function updateCharBadge(badge, length, optMin, optMax) {
        badge.textContent = `${length} / ${optMax}`;
        let tone = 'bg-secondary-lt';
        if (length >= optMin && length <= optMax) {
            tone = 'bg-success-lt text-success';
        } else if (length > optMax) {
            tone = 'bg-warning-lt text-warning';
        }
        badge.className = `badge ms-2 tabular-nums ${tone}`;
    }

    function createSerpPreviewCard(anchorInput) {
        const wrapper = findFieldWrapper(anchorInput);
        if (!wrapper) {
            return null;
        }

        const card = document.createElement('div');
        card.className = 'card card-sm border-secondary-subtle mt-2 p-3 bg-body-tertiary';
        const header = document.createElement('div');
        header.className = 'text-uppercase extra-small fw-bold text-secondary mb-1';
        header.textContent = t('cms.serp_preview_heading', 'Search Snippet Preview (SERP)');

        const titleEl = document.createElement('div');
        titleEl.className = 'fw-semibold text-primary fs-4 text-truncate';
        const urlEl = document.createElement('div');
        urlEl.className = 'small text-success text-truncate mb-1';
        const descEl = document.createElement('div');
        descEl.className = 'small text-secondary';

        card.append(header, titleEl, urlEl, descEl);
        wrapper.appendChild(card);
        return { titleEl, urlEl, descEl };
    }

    function initMenuTargetOrchestrator(root) {
        const targetTypeField = findField(root, 'target_type');
        const templateField = findField(root, 'template_id');
        const moduleField = findField(root, 'module_name');
        const entityField = findField(root, 'target_entity_id');
        const routeUrlField = findField(root, 'route_url');
        const labelField = findField(root, 'label');

        if (!targetTypeField || targetTypeField.dataset.cmsMenuBound === '1') {
            return;
        }
        targetTypeField.dataset.cmsMenuBound = '1';

        const entityPicker = createEntityQuickPicker(entityField, routeUrlField, labelField);

        const syncVisibility = function () {
            const targetType = targetTypeField.value || 'module_view';
            const isModuleView = targetType === 'module_view';
            const entityCfg = TARGET_TO_MODULE_MAP[targetType] || null;

            const modWrap = findFieldWrapper(moduleField);
            const entWrap = findFieldWrapper(entityField);
            if (modWrap) {
                modWrap.classList.toggle('d-none', !isModuleView);
            }
            if (entWrap) {
                entWrap.classList.toggle('d-none', entityCfg === null);
            }
            if (entityCfg && entityPicker) {
                loadEntityOptionsIntoPicker(entityPicker, entityCfg);
            }
        };

        targetTypeField.addEventListener('change', syncVisibility);
        if (templateField) {
            templateField.addEventListener('change', function () {
                const inferred = inferTargetTypeFromTemplateField(templateField);
                if (inferred && targetTypeField.value !== inferred) {
                    targetTypeField.value = inferred;
                    targetTypeField.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        }
        if (moduleField && routeUrlField) {
            moduleField.addEventListener('change', function () {
                const modName = moduleField.value.trim();
                if (modName !== '' && routeUrlField.value.trim() === '') {
                    routeUrlField.value = '/' + modName.replaceAll('_', '-');
                }
            });
        }

        syncVisibility();
    }

    function insertAfterField(field, node) {
        if (typeof field.after === 'function') {
            field.after(node);
            return;
        }
        const position = 'afterend';
        field.insertAdjacentElement?.(position, node);
    }

    function createEntityQuickPicker(entityField, routeUrlField, labelField) {
        if (!entityField) return null;
        const select = document.createElement('select');
        select.className = 'form-select form-select-sm mt-1';
        select.setAttribute('aria-label', t('cms.select_target_record', 'Select target record'));
        insertAfterField(entityField, select);

        select.addEventListener('change', function () {
            const opt = select.selectedOptions[0];
            if (!opt?.value) return;
            entityField.value = opt.value;
            if (routeUrlField && opt.dataset.url) routeUrlField.value = opt.dataset.url;
            if (labelField && labelField.value.trim() === '' && opt.dataset.label) {
                labelField.value = opt.dataset.label;
            }
        });

        return select;
    }

    async function loadEntityOptionsIntoPicker(select, cfg) {
        if (select.dataset.loadedModule === cfg.module) {
            return;
        }
        select.dataset.loadedModule = cfg.module;
        select.replaceChildren();
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = t('cms.choose_target_record', '— Choose target record —');
        select.appendChild(placeholder);

        try {
            const resp = await globalThis.AmmonlyApiClient.raw(`/api/v1/engine/${cfg.module}?limit=100`, {
                headers: { 'Accept': 'application/json' }
            });
            if (!resp.ok) {
                return;
            }
            const payload = await resp.json();
            let rows = [];
            if (Array.isArray(payload.data)) {
                rows = payload.data;
            } else if (Array.isArray(payload.items)) {
                rows = payload.items;
            }
            for (const row of rows) {
                const id = row.id;
                const label = row[cfg.labelKey] || row.title || row.name || (`#${id}`);
                const slug = row.slug || '';
                const opt = document.createElement('option');
                opt.value = String(id);
                opt.textContent = `${label} (#${id})`;
                opt.dataset.label = String(label);
                if (slug && cfg.pathSuffix) {
                    opt.dataset.url = `${resolveCmsBase()}${cfg.pathSuffix}${slug}`;
                }
                select.appendChild(opt);
            }
        } catch (err) {
            globalThis.console?.warn?.('[cms-form-helper] Entity picker load skipped:', err);
        }
    }

    function initAll(root) {
        const scope = root instanceof Element || root instanceof Document ? root : document;
        initAutoSlugify(scope);
        initSeoSerpPreview(scope);
        initMenuTargetOrchestrator(scope);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initAll(document);
        });
    } else {
        initAll(document);
    }

    document.addEventListener('htmx:afterSwap', function (evt) {
        initAll(evt.target || document);
    });

    globalThis.AmmonlyCmsFormHelper = { slugify, inferTargetTypeFromTemplateField, initAll };
})();
