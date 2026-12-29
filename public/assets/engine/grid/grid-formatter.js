/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-formatter.js
 * @description Metadata-driven row rendering, action cells, and contextual record URL building for DataGrid.
 * @module EngineGrid/Formatter
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const TITLE_FIELD_KEYS = new Set([
        'name', 'label', 'username', 'title', 'message_key', 'subject', 'number',
        'first_name', 'last_name', 'full_name', 'company_name',
        'contract_name', 'contract_no', 'ticket_no', 'contract_number', 'ticket_number',
        'invoice_number', 'order_number', 'single_order_number', 'quote_number', 'document_number',
        'project_name', 'product_name', 'service_name', 'digital_name', 'sold_item_name',
        'stage_name', 'task_name', 'identifier', 'login_identifier', 'request_id',
        'job_type', 'hostname', 'email_address', 'mailbox_name', 'work_time_type'
    ]);

    const NON_LINK_IMAGE_KEYS = new Set([
        'logo', 'logo_url', 'brand_logo', 'company_logo', 'avatar', 'avatar_url'
    ]);

    const NON_TITLE_SUFFIX_KEYS = new Set([
        'address_postal_code', 'postal_code', 'zip_code', 'address_building_number', 'building_number',
        'address_apartment_number', 'apartment_number', 'phone_number', 'mobile_number', 'fax_number',
        'country_code', 'currency_code', 'language_code', 'tax_code', 'gtu_code', 'cn_code'
    ]);

    const NON_FALLBACK_TITLE_UITYPES = new Set([
        'relation_1m', 'entity_reference', 'module_reference', 'relation_polymorphic',
        '1M_picklist', 'relation_1m_picklist', 'user_reference', 'owner',
        'checkbox', 'boolean', 'switch', 'toggle', 'picklist', 'single_select',
        'multi_select', 'special_access', 'tags', 'favorite', 'pin', 'pinned',
        'avatar_picker', 'logo_thumbnail', '5001', '5002', '5003', '6001', '6002', '6010', '6012', '6013', '6015'
    ]);

    function normalizeUiTypeName(uitype) {
        if (uitype && typeof uitype === 'object') {
            return String(uitype.uitype || uitype.name || '');
        }
        return String(uitype ?? '');
    }

    function isTitleField(key, uitype) {
        const uiName = normalizeUiTypeName(uitype);
        if (key === 'is_favorite' || key === 'is_pinned' || NON_LINK_IMAGE_KEYS.has(key)
            || NON_TITLE_SUFFIX_KEYS.has(key)
            || uiName === '5002' || uiName === '5003' || uiName === '6012'
            || uiName === 'favorite' || uiName === 'pin' || uiName === 'pinned'
            || uiName === 'avatar_picker' || uiName === 'logo_thumbnail') {
            return false;
        }
        if (uiName === '1005' || uiName === 'autonumber') {
            return true;
        }
        if (TITLE_FIELD_KEYS.has(key)) {
            return true;
        }
        if (typeof key === 'string') {
            if (key.endsWith('_name') || key.endsWith('_no') || key.endsWith('_title')
                || key.endsWith('_number') || key.endsWith('_code')) {
                return true;
            }
        }
        return false;
    }

    function findExplicitTitleKey(columnKeys, columnUiTypees, state) {
        if (state?.titleFieldKey && columnKeys.includes(state.titleFieldKey)) {
            return state.titleFieldKey;
        }
        const titleMap = state?.columnIsTitle || {};
        for (const col of columnKeys) {
            if (col && typeof col === 'object' && col.isTitle && col.key) {
                return col.key;
            }
            if (typeof col === 'string' && (titleMap[col] || columnUiTypees?.[col]?.isTitle)) {
                return col;
            }
        }
        return null;
    }

    function resolveTitleKey(columnKeys, columnUiTypees = {}, state = null) {
        const explicit = findExplicitTitleKey(columnKeys, columnUiTypees, state);
        if (explicit) {
            return explicit;
        }
        const keys = columnKeys.map((c) => (typeof c === 'object' && c ? c.key : c));
        const preferred = ['name', 'label', 'title', 'username', 'subject', 'number']
            .find((p) => keys.includes(p) && isTitleField(p, columnUiTypees[p]));
        if (preferred) {
            return preferred;
        }
        const matched = keys.find((key) => isTitleField(key, columnUiTypees[key]));
        if (matched) {
            return matched;
        }
        const technicalKeys = new Set([
            'id', 'created_at', 'updated_at', 'created_by', 'owner', 'co_owners', 'shared_with',
            'special_access', 'record_status', 'is_active', 'is_default', 'is_system', 'sort_order',
            'is_favorite', 'is_pinned', 'logo', 'logo_url', 'brand_logo', 'company_logo',
            'avatar', 'avatar_url'
        ]);
        const scalarCandidate = keys.find((key) => {
            if (technicalKeys.has(key)) return false;
            const uiName = normalizeUiTypeName(columnUiTypees[key]);
            if (NON_FALLBACK_TITLE_UITYPES.has(uiName)) return false;
            if (state?.columnRelModules?.[key]) return false;
            return true;
        });
        return scalarCandidate || null;
    }

    const escapeHtml = (val) => globalThis.AmmonlyUtils.escapeHtml(val);

    function formatValue(val) {
        if (globalThis.AmmonlyGridCellRenderers?.formatValue) {
            return globalThis.AmmonlyGridCellRenderers.formatValue(val);
        }
        return val !== null && val !== undefined ? String(val) : '';
    }

    function renderError(tableBody, message) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.setAttribute('colspan', '25');
        td.className = 'text-center py-5';
        const div = document.createElement('div');
        div.className = 'text-danger';
        const icon = document.createElement('i');
        icon.className = 'bi bi-exclamation-triangle fs-3 d-block mb-2';
        icon.setAttribute('aria-hidden', 'true');
        div.appendChild(icon);
        div.appendChild(document.createTextNode(`Error: ${message}`));
        td.appendChild(div);
        tr.appendChild(td);
        tableBody.replaceChildren(tr);
        tableBody.setAttribute('aria-busy', 'false');
    }

    function setParamIfPresent(params, key, value) {
        if (value !== '' && value !== null && value !== undefined && value !== false) {
            params.set(key, String(value));
        }
    }

    function buildRecordUrl(routeBase, recordId, state, action = '') {
        const cleanId = String(recordId ?? '').replace(/\s+/g, '');
        const url = `${routeBase}/${cleanId}${action}`;
        if (!state) {
            return url;
        }

        const params = new URLSearchParams();
        const urlParams = new URLSearchParams(globalThis.location.search);
        setParamIfPresent(params, 'tier', state.level || urlParams.get('tier') || urlParams.get('level'));
        setParamIfPresent(params, 'filter', state.filterId || urlParams.get('filter') || urlParams.get('filter_id'));
        setParamIfPresent(params, 'page', state.page);
        setParamIfPresent(params, 'limit', state.limit);
        setParamIfPresent(params, 'sort', state.sortBy || state.sort);
        setParamIfPresent(params, 'dir', state.sortOrder || state.order || state.dir);

        for (const [k, v] of Object.entries(state.filters || {})) {
            setParamIfPresent(params, `filter[${k}]`, v);
        }

        const qs = params.toString();
        return qs ? `${url}?${qs}` : url;
    }

    function resolveRecordDisplayTitle(record, recordId) {
        for (const k of TITLE_FIELD_KEYS) {
            const val = record[`${k}_display`] ?? record[`${k}_label`] ?? record[k];
            if (val) return String(val);
        }
        return `#${recordId}`;
    }

    function createActionCell(record, routeBase, isWritable, moduleName, state) {
        const td = document.createElement('td');
        td.className = 'text-center position-relative py-2 px-1 engine-action-col';

        const recordId = String(record.id ?? '').replace(/\s+/g, '');
        if (!recordId) return td;

        const safeTitle = escapeHtml(resolveRecordDisplayTitle(record, recordId));
        const menuBuilder = globalThis.AmmonlyGridRowActionsMenu;
        const actionsHtml = menuBuilder?.buildActionsContainerHtml
            ? menuBuilder.buildActionsContainerHtml({
                record, recordId, safeTitle, routeBase, isWritable, moduleName, state, buildRecordUrl,
            })
            : '<button type="button" class="btn btn-icon btn-ghost-secondary btn-sm p-1 rounded" ' +
              'data-bs-toggle="dropdown" data-bs-boundary="viewport" ' +
              'data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" title="Actions" ' +
              `aria-label="Actions for record #${escapeHtml(recordId)}">` +
              '<i class="bi bi-three-dots-vertical fs-5"></i></button>' +
              '<ul class="dropdown-menu dropdown-menu-start shadow-sm border-secondary-subtle p-1"><li>' +
              '<a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded" ' +
              `href="${escapeHtml(buildRecordUrl(routeBase, recordId, state))}">` +
              '<i class="bi bi-eye text-primary"></i><span>Detail</span></a></li></ul>';

        const container = Object.assign(document.createElement('div'), {
            className: 'engine-row-actions dropdown d-inline-flex align-items-center gap-0',
        });
        globalThis.AmmonlyDom.setSanitizedHtml(container, actionsHtml);
        td.appendChild(container);
        return td;
    }

    function resolveCellUiType(key, rawUiType) {
        const uitype = normalizeUiTypeName(rawUiType) || 'default';
        return NON_LINK_IMAGE_KEYS.has(key) ? 'avatar_picker' : uitype;
    }

    function resolveCellRenderer(renderers, uitype, defaultRenderer) {
        if (renderers[uitype]) return renderers[uitype];
        const slug = globalThis.AmmonlyUiTypes?.resolveSlug?.(uitype) || '';
        if (slug && renderers[slug]) return renderers[slug];
        if (globalThis.AmmonlyUiTypes?.isTags?.(uitype) || uitype === 'tags') {
            return globalThis.AmmonlyTagsInput?.renderTagsGridCell || defaultRenderer;
        }
        return defaultRenderer;
    }

    function containsExistingAnchor(node) {
        if (!node || typeof node !== 'object') return false;
        if (String(node.tagName || node.nodeName || '').toUpperCase() === 'A') return true;
        if (typeof node.querySelector === 'function' && node.querySelector('a')) return true;
        const rawHtml = node.innerHTML;
        return typeof rawHtml === 'string' && /<a[\s>]/i.test(rawHtml);
    }

    function wrapWithRecordLink(childNode, labelText, ctx) {
        const link = Object.assign(document.createElement('a'), {
            href: buildRecordUrl(ctx.routeBase, ctx.record.id, ctx.state),
            className: 'engine-record-link fw-medium text-decoration-none text-truncate d-inline-block',
            title: labelText,
        });
        link.style.maxWidth = '300px';
        link.style.verticalAlign = 'middle';
        link.appendChild(childNode);
        if (ctx.rowLinkState) {
            ctx.rowLinkState.linked = true;
        }
        return link;
    }

    function createDataCell(ctx) {
        const td = document.createElement('td');
        td.dataset.fieldKey = String(ctx.key || '');
        if (ctx.columnLabels?.[ctx.key]) {
            td.dataset.label = ctx.columnLabels[ctx.key];
        }
        const uitype = resolveCellUiType(ctx.key, ctx.columnUiTypees[ctx.key]);
        const rawVal = ctx.record[ctx.key];
        const dispVal = ctx.record[`${ctx.key}_display`] ?? ctx.record[`${ctx.key}_label`] ?? rawVal;
        const renderer = resolveCellRenderer(ctx.renderers, uitype, ctx.defaultRenderer);
        const relModule = ctx.columnRelModules[ctx.key] || '';
        const canViewRel = ctx.columnCanViewRel?.[ctx.key];
        const renderedContent = typeof renderer === 'function'
            ? renderer.call(ctx.renderers, rawVal, ctx.key, ctx.record, relModule, ctx.moduleName, canViewRel)
            : ctx.defaultRenderer(dispVal);

        const explicitTitle = Boolean(ctx.state?.columnIsTitle?.[ctx.key] || ctx.columnUiTypees?.[ctx.key]?.isTitle);
        const isTitleCandidate = ctx.key === ctx.titleKey || explicitTitle || isTitleField(ctx.key, uitype);
        const hasNonEmptyVal = dispVal !== null && dispVal !== undefined && String(dispVal).trim() !== '';
        const alreadyHasAnchor = containsExistingAnchor(renderedContent);
        if (alreadyHasAnchor && ctx.rowLinkState && isTitleCandidate) {
            ctx.rowLinkState.linked = true;
        }

        let contentElement = renderedContent;
        if (isTitleCandidate && ctx.record.id && !alreadyHasAnchor && hasNonEmptyVal) {
            contentElement = wrapWithRecordLink(renderedContent, formatValue(dispVal), ctx);
        } else if (
            ctx.key === ctx.titleKey
            && ctx.record.id
            && !alreadyHasAnchor
            && !hasNonEmptyVal
            && !ctx.rowLinkState?.linked
            && !ctx.rowLinkState?.hasNonEmptySecondaryTitle
        ) {
            const fallbackLabel = `#${String(ctx.record.id).replace(/\s+/g, '')}`;
            contentElement = wrapWithRecordLink(document.createTextNode(fallbackLabel), fallbackLabel, ctx);
        }

        if (globalThis.AmmonlyGridQuickEdit?.enhanceCell) {
            return globalThis.AmmonlyGridQuickEdit.enhanceCell(td, ctx, contentElement);
        }
        td.appendChild(contentElement);
        return td;
    }

    function createSelectionCell(record, moduleName) {
        const tdSelect = document.createElement('td');
        tdSelect.className = 'text-center py-2 px-1 engine-selection-col';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input engine-select-checkbox engine-select-row-checkbox';
        checkbox.dataset.recordId = String(record.id || '').replace(/\s+/g, '');
        checkbox.dataset.module = String(moduleName || '');
        checkbox.setAttribute('aria-label', `Select record #${record.id || ''}`);
        const rawStatus = record.special_access ?? record.record_status;
        const rowStatus = (rawStatus !== undefined && rawStatus !== null) ? Number.parseInt(rawStatus, 10) : 1;
        if (rowStatus === 0 || Boolean(record.is_system)) {
            checkbox.disabled = true;
            checkbox.title = __t('System record (protected against modification and deletion)');
        }
        tdSelect.appendChild(checkbox);
        return tdSelect;
    }

    function hasPopulatedSecondaryTitle(record, columnKeys, columnUiTypees, titleKey) {
        return columnKeys.some((k) => k !== titleKey && isTitleField(k, columnUiTypees?.[k])
            && String(record[k] ?? '').trim() !== '');
    }

    function createRowElement(
        record, columnKeys, columnUiTypees, stateArg,
        columnRelModules = {}, columnLabels = {}, columnReadonly = {}, columnCanViewRel = {}
    ) {
        const state = (stateArg && typeof stateArg === 'object') ? stateArg : {};
        const routeBase = state.routeBase || (typeof stateArg === 'string' ? stateArg : '');
        const moduleName = state.module || '';
        const tr = document.createElement('tr');
        tr.appendChild(createActionCell(record, routeBase, Boolean(state.isWritable), moduleName, state));

        const renderers = globalThis.AmmonlyGridCellRenderers?.UiTypeeCellRenderers || {};
        const defaultRenderer = renderers.default || ((val) => document.createTextNode(formatValue(val)));
        const titleKey = resolveTitleKey(columnKeys, columnUiTypees, { ...state, columnRelModules });
        const rowLinkState = {
            linked: false,
            hasNonEmptySecondaryTitle: hasPopulatedSecondaryTitle(record, columnKeys, columnUiTypees, titleKey),
        };

        for (const key of columnKeys) {
            tr.appendChild(createDataCell({
                key, record, columnUiTypees, columnLabels, columnRelModules,
                columnReadonly, columnCanViewRel, renderers, defaultRenderer,
                titleKey, routeBase, state, moduleName, rowLinkState
            }));
        }
        tr.appendChild(createSelectionCell(record, moduleName));
        return tr;
    }

    globalThis.AmmonlyGridFormatter = {
        escapeHtml,
        formatValue,
        renderError,
        buildRecordUrl,
        createActionCell,
        createDataCell,
        createRowElement,
        TITLE_FIELD_KEYS,
        isTitleField,
        resolveTitleKey,
    };
})();
