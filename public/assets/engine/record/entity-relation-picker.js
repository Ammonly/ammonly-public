/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file entity-relation-picker.js
 * @description Central controller for 1:M Entity Relation Pickers, TomSelect integration, and Quick Create.
 * @module Record/EntityRelationPicker
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const cssEscape = (v) => (globalThis.CSS?.escape
        ? globalThis.CSS.escape(String(v ?? ''))
        : String(v ?? '').replaceAll(/["\\]/g, '\\$&'));
    function formatAutocompleteOptions(items) {
        if (!Array.isArray(items)) return [];
        return items.map(item => ({
            value: item.id,
            text: item.label,
            sublabel: item.sublabel || ''
        }));
    }

    function hasSelectedEntity(ts) {
        if (!ts || !Array.isArray(ts.items) || ts.items.length === 0) return false;
        return ts.items.some(function (item) {
            return item !== null && item !== undefined && String(item).trim() !== '';
        });
    }

    function resolveGroupHiddenInput(group, safeFieldKey) {
        if (!group) return null;
        const byName = safeFieldKey ? group.querySelector(`input[name="${safeFieldKey}"]`) : null;
        return byName || group.querySelector('input:not(.engine-polymorphic-module-select)[type="hidden"]');
    }

    function initEntityRelationSelect(selectEl) {
        if (
            selectEl?.nodeType !== 1
            || selectEl?.tagName !== 'SELECT'
            || selectEl.tomselect
            || selectEl.classList.contains('tomselected')
            || selectEl.classList.contains('ts-wrapper')
            || !globalThis.TomSelect
        ) {
            return;
        }

        try {
            const group = selectEl.closest('.engine-form-field-group')
                || selectEl.closest('.entity-relation-group')
                || selectEl.closest('.engine-polymorphic-group')
                || selectEl.parentElement;
            const fieldKey = selectEl.dataset.fieldKey || '';
            const hiddenInput = resolveGroupHiddenInput(group, cssEscape(fieldKey));
            const autocompleteUrl = selectEl.dataset.autocompleteUrl || '';
            const placeholder = selectEl.dataset.placeholder || __t("Search phrase...");

            const ts = new globalThis.TomSelect(selectEl, {
                dropdownParent: 'body',
                valueField: 'value',
                labelField: 'text',
                searchField: ['text', 'sublabel'],
                placeholder: placeholder,
                allowEmptyOption: false,
                maxItems: 1,
                preload: false,
                openOnFocus: false,
                loadThrottle: 200,
                hidePlaceholder: false,
                score: function () {
                    return function () { return 1; };
                },
                onFocus: function () {
                    if (hasSelectedEntity(ts)) {
                        ts.control_input?.blur();
                        ts.blur();
                        ts.close();
                    } else {
                        ts.setTextboxValue('');
                        ts.clearOptions();
                        ts.refreshOptions(false);
                    }
                },
                load: function (query, callback) {
                    if (hasSelectedEntity(ts)) {
                        return callback();
                    }
                    const rawUrl = selectEl.dataset.autocompleteUrl || autocompleteUrl;
                    if (!rawUrl || query.length < 2) {
                        return callback();
                    }
                    const urlToUse = globalThis.AmmonlyUtils?.prefixPath
                        ? globalThis.AmmonlyUtils.prefixPath(rawUrl)
                        : rawUrl;
                    const separator = urlToUse.includes('?') ? '&' : '?';
                    const fetchUrl = `${urlToUse}${separator}q=${encodeURIComponent(query)}&limit=20`;

                    globalThis.AmmonlyApiClient.raw(fetchUrl, {
                        headers: { 'Accept': 'application/json' }
                    })
                        .then(res => res.json())
                        .then(result => {
                            if (result.success && Array.isArray(result.data?.items)) {
                                callback(formatAutocompleteOptions(result.data.items));
                            } else {
                                callback();
                            }
                        })
                        .catch(() => callback());
                },
                render: {
                    option: function (data, escape) {
                        const sublabelHtml = data.sublabel
                            ? `<span class="text-secondary small ms-1">${escape(data.sublabel)}</span>`
                            : '';
                        return `<div class="py-1 px-2 d-flex align-items-center justify-content-between">`
                            + `<span class="fw-medium">${escape(data.text)}</span>${sublabelHtml}</div>`;
                    },
                    item: function (data, escape) {
                        const tip = data.sublabel ? `${data.text} — ${data.sublabel}` : data.text;
                        return `<div class="d-inline-flex align-items-center" title="${escape(tip)}">`
                            + `${escape(data.text)}</div>`;
                    },
                    no_results: function (_data, escape) {
                        const esc = escape || globalThis.AmmonlyUtils?.escapeHtml || String;
                        const hasQuickCreate = Boolean(group?.querySelector('.btn-entity-relation-create'));
                        const qcBtn = hasQuickCreate
                            ? `<button type="button" class="btn btn-xs btn-outline-primary ms-2 `
                              + `js-entity-inline-quick-create">+ ${esc(__t("Quick create"))}</button>`
                            : '';
                        return '<div class="no-results p-2 text-secondary small d-flex align-items-center '
                            + 'justify-content-between"><span class="fst-italic">' + esc(__t("No results"))
                            + '</span>' + qcBtn + '</div>';
                    }
                }
            });

            ts.dropdown?.addEventListener?.('mousedown', function (ev) {
                if (ev.target?.closest?.('.js-entity-inline-quick-create')) {
                    ev.preventDefault();
                    const createBtn = group?.querySelector('.btn-entity-relation-create');
                    if (createBtn) handleQuickCreateClick(createBtn);
                }
            });

            selectEl._tomSelectInstance = ts;

            ts.on('change', function (val) {
                if (hiddenInput) {
                    const isPoly = Boolean(group?.classList.contains('engine-polymorphic-group'));
                    const polySelect = isPoly ? group.querySelector('.engine-polymorphic-module-select') : null;
                    const polyMod = polySelect?.value || selectEl.dataset.targetModule || '';
                    hiddenInput.value = (isPoly && polyMod && val) ? `${polyMod}:${val}` : (val || '');
                    hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));

                    if (isPoly && val && globalThis.AmmonlyRelationPolymorphic) {
                        globalThis.AmmonlyRelationPolymorphic.cascadePolymorphicClientFill(group, polyMod, val);
                    }
                }
            });
        } catch (err) {
            console.error('Failed initializing TomSelect for entity relation:', err);
        }
    }

    function initAllEntityRelationSelects(root = document) {
        if (!root || typeof root.querySelectorAll !== 'function') return;
        const selects = root.querySelectorAll('.engine-entity-relation-select');
        selects.forEach(sel => initEntityRelationSelect(sel));
        if (globalThis.AmmonlyRelationPolymorphic) {
            globalThis.AmmonlyRelationPolymorphic.initPolymorphicGroups(root);
        }
    }

    function handleClearClick(event) {
        const btn = event.target.closest('.btn-entity-relation-clear');
        if (!btn) return;
        event.preventDefault();

        const fieldKey = btn.dataset.fieldKey || '';
        const group = btn.closest('.engine-form-field-group')
            || (fieldKey ? document.getElementById('field-group-' + fieldKey) : null)
            || btn.closest('.entity-relation-group')
            || btn.parentElement;
        if (!group) return;

        const selectEl = group.querySelector('.engine-entity-relation-select');
        const resolvedFieldKey = fieldKey || selectEl?.dataset.fieldKey || '';
        const safeResolvedKey = cssEscape(resolvedFieldKey);
        const hiddenInput = (safeResolvedKey ? group.querySelector(`input[name="${safeResolvedKey}"]`) : null)
            || group.querySelector('input:not(.engine-polymorphic-module-select)[type="hidden"]');

        const ts = selectEl?.tomselect || selectEl?._tomSelectInstance;
        if (ts) {
            ts.clear();
            ts.clearOptions();
            ts.setTextboxValue('');
            ts.blur();
        } else if (selectEl) {
            selectEl.value = '';
            selectEl.dispatchEvent(new Event('change', { bubbles: true }));
        }

        if (hiddenInput) {
            hiddenInput.value = '';
            hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function handleQuickCreateClick(btn) {
        const targetModule = (btn.dataset.targetModule || '').trim();
        if (!targetModule || !/^[a-zA-Z0-9_-]+$/.test(targetModule)) return;

        const returnFieldKey = btn.dataset.fieldKey || '';
        const sourceModule = btn.dataset.sourceModule || '';
        const rawPopupUrl = `/${encodeURIComponent(targetModule)}/create?popup=1`
            + `&return_field=${encodeURIComponent(returnFieldKey)}`
            + `&source_module=${encodeURIComponent(sourceModule)}`;
        const prefixedUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawPopupUrl) || rawPopupUrl;
        let popupUrl = '';
        if (globalThis.AmmonlySafeRedirector?.sanitizeUrl) {
            popupUrl = globalThis.AmmonlySafeRedirector.sanitizeUrl(prefixedUrl, '');
        } else if (prefixedUrl.startsWith('/') && !prefixedUrl.startsWith('//')) {
            popupUrl = prefixedUrl;
        }
        if (!popupUrl) return;

        const width = 900;
        const height = 650;
        const left = Math.max(0, Math.round((globalThis.screen.width - width) / 2));
        const top = Math.max(0, Math.round((globalThis.screen.height - height) / 2));

        globalThis.open(
            popupUrl,
            `create_${targetModule}_popup`,
            `width=${width},height=${height},left=${left},top=${top},resizable=yes,scrollbars=yes,status=no`
        );
    }

    function resolveCreatedTargetGroup(returnField, safeMod) {
        if (returnField) {
            return document.getElementById('field-group-' + returnField);
        }
        if (!safeMod) {
            return null;
        }
        return document.querySelector(`[data-target-module="${safeMod}"]`)?.closest(
            '.engine-form-field-group, .entity-relation-group, .engine-polymorphic-group'
        ) || null;
    }

    function handleRecordCreatedMessage(event) {
        if (event.origin !== globalThis.location.origin || event.data?.type !== 'ammonly:record_created') {
            return;
        }
        const { moduleName, recordId, recordLabel, returnField } = event.data;
        if (!recordId) return;

        const safeMod = cssEscape(moduleName || '');
        const safeField = cssEscape(returnField || '');
        const group = resolveCreatedTargetGroup(returnField, safeMod);
        if (!group) return;

        if (group.classList.contains('engine-polymorphic-group')) {
            globalThis.AmmonlyRelationPolymorphic?.setPolymorphicGroupValue(
                group, moduleName, recordId, recordLabel
            );
            return;
        }
        const selectEl = group.querySelector('.engine-entity-relation-select');
        const hiddenInput = safeField ? group.querySelector(`input[name="${safeField}"]`) : null;
        globalThis.AmmonlyRelationModal?.applyRelationSelection(
            { selectEl, hiddenInput, group, targetModule: moduleName },
            { id: recordId, label: recordLabel }
        );
    }

    function setupEventListeners() {
        document.addEventListener('click', function (e) {
            const pickerBtn = e.target.closest('.btn-entity-relation-picker');
            if (pickerBtn) {
                e.preventDefault();
                globalThis.AmmonlyRelationModal?.openEntityPickerModal(pickerBtn);
                return;
            }

            if (e.target.closest('.btn-entity-relation-clear')) {
                handleClearClick(e);
                return;
            }

            const polyItem = e.target.closest('.engine-polymorphic-module-item');
            if (polyItem) {
                e.preventDefault();
                globalThis.AmmonlyRelationPolymorphic?.handlePolymorphicModuleSelect(polyItem);
                return;
            }

            const createBtn = e.target.closest('.btn-entity-relation-create');
            if (createBtn) {
                e.preventDefault();
                handleQuickCreateClick(createBtn);
            }
        });

        document.addEventListener('input', function (e) {
            if (e.target.classList.contains('engine-polymorphic-module-search')) {
                globalThis.AmmonlyRelationPolymorphic?.handlePolymorphicModuleSearch(e.target);
            }
        });

        globalThis.addEventListener('message', handleRecordCreatedMessage);
    }

    function init() {
        initAllEntityRelationSelects(document);
        setupEventListeners();

        document.addEventListener('htmx:afterSwap', function (e) {
            initAllEntityRelationSelects(e.detail?.target || document);
        });

        document.addEventListener('shown.bs.modal', function (e) {
            initAllEntityRelationSelects(e.target);
        });

        document.addEventListener('shown.bs.offcanvas', function (e) {
            initAllEntityRelationSelects(e.target);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    globalThis.AmmonlyEntityPicker = {
        initAllEntityRelationSelects,
        initEntityRelationSelect,
        formatAutocompleteOptions
    };
})();
