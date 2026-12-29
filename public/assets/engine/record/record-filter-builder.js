/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Engine - Filter Visual Builder (Columns Selector + Visual Query Conditions)
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function parseJsonArray(val) {
        if (!val) {
            return [];
        }
        try {
            const parsed = typeof val === 'string' ? JSON.parse(val) : val;
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }

    function cleanModuleId(val) {
        if (!val) {
            return null;
        }
        if (Array.isArray(val)) {
            return val.length > 0 ? cleanModuleId(val[0]) : null;
        }
        let str = String(val).trim();
        if (str.startsWith('[') && str.endsWith(']')) {
            try {
                const arr = JSON.parse(str);
                return cleanModuleId(arr);
            } catch {
                str = str.replace(/^\["?'?/, '').replace(/"?'?\]$/, '');
            }
        }
        if (str.includes(',')) {
            str = str.split(',')[0].trim();
        }
        return str || null;
    }

    function firstOptionModuleId(options) {
        if (!options) return null;
        for (const opt of options) {
            if (opt.value) {
                return cleanModuleId(opt.value);
            }
        }
        return null;
    }

    function extractModuleId(el) {
        if (!el) {
            return null;
        }
        if (el.tomselect) {
            const cleanedTs = cleanModuleId(el.tomselect.getValue());
            if (cleanedTs) {
                return cleanedTs;
            }
        }
        const fromSelected = firstOptionModuleId(el.selectedOptions)
            || firstOptionModuleId(el.querySelectorAll?.('option[selected]'));
        if (fromSelected) {
            return fromSelected;
        }
        const val = el.value || el.getAttribute('value') || el.dataset?.moduleId || el.dataset?.targetModuleId;
        return cleanModuleId(val);
    }

    function findModuleSelectElement(root) {
        const selectors = [
            '#field-target_module_ids', '#field-target_module_id', '#field-module_id',
            '#filter-module-select', '[name="target_module_ids[]"]', '[name="target_module_id"]',
            '[name="module_id"]', '#select-target_module_id'
        ];
        for (const sel of selectors) {
            const el = root.querySelector(sel) || document.querySelector(sel);
            if (el) {
                return el;
            }
        }
        return null;
    }

    function resolveDefaultKeys(fields) {
        const defaultKeys = fields
            .filter(f => !f.is_system && (f.is_filterable || f.is_sortable))
            .slice(0, 5)
            .map(f => f.field_key);
        return defaultKeys.length > 0 ? defaultKeys : fields.slice(0, 5).map(f => f.field_key);
    }

    function applyLoadedSchema(fields, helpers) {
        if (helpers.sortFieldSelect && globalThis.AmmonlyFilterBuilderColumns) {
            const initialSort = helpers.sortFieldSelect.dataset.initialVal
                || helpers.sortFieldSelect.value || 'id';
            globalThis.AmmonlyFilterBuilderColumns.updateSortOptions(
                helpers.sortFieldSelect,
                fields,
                initialSort
            );
        }

        if (helpers.conditionsContainer && globalThis.AmmonlyFilterBuilderConditions) {
            globalThis.AmmonlyFilterBuilderConditions.populateLoadedConditions(
                helpers.conditionsContainer,
                helpers.loadedConditions,
                fields,
                helpers.hiddenConditionsInput
            );
        }
    }

    function resolveFilterDomElements(root) {
        return {
            availableColsList: root.querySelector('#filter-available-fields, #filter-available-columns'),
            selectedColsList: root.querySelector('#filter-selected-fields, #filter-selected-columns'),
            conditionsContainer: root.querySelector('#filter-conditions-container'),
            btnAddCondition: root.querySelector('#btn-add-condition-row, #btn-add-filter-condition'),
            hiddenFieldsInput: root.querySelector('#field-visible_fields, #field-fields'),
            hiddenConditionsInput: root.querySelector('#field-conditions'),
            sortFieldSelect: root.querySelector('#field-default_sort, #field-sort_field'),
            moduleSelect: findModuleSelectElement(root),
            tomSelectField: root.querySelector('.fields-selector-tomselect'),
        };
    }

    function hasBuilderElements(dom) {
        return Boolean(
            dom.availableColsList ||
            dom.selectedColsList ||
            dom.tomSelectField ||
            dom.conditionsContainer ||
            dom.sortFieldSelect
        );
    }

    function bindModuleEvents(moduleSelect, onChange) {
        if (!moduleSelect) {
            return;
        }
        moduleSelect.addEventListener('change', onChange);
        if (moduleSelect.tomselect) {
            moduleSelect.tomselect.on('change', onChange);
        }
    }

    function resolveTargetModule(root) {
        const formEl = root.closest ? root.closest('form') : null;
        return root.dataset?.targetModuleIds
            || root.dataset?.moduleId
            || root.dataset?.moduleName
            || formEl?.dataset?.targetModuleIds
            || formEl?.dataset?.moduleId
            || formEl?.dataset?.moduleName
            || '';
    }

    function resolveRootElement(containerOrDoc) {
        const target = typeof containerOrDoc === 'string'
            ? document.getElementById(containerOrDoc)
            : containerOrDoc;
        return target || document;
    }

    function initFilterVisualBuilder(containerOrDoc) {
        const root = resolveRootElement(containerOrDoc);
        const dom = resolveFilterDomElements(root);
        if (!hasBuilderElements(dom)) {
            return;
        }

        const {
            availableColsList, selectedColsList, conditionsContainer,
            btnAddCondition, hiddenFieldsInput, hiddenConditionsInput,
            sortFieldSelect, moduleSelect, tomSelectField
        } = dom;

        let schemaFields = [];
        let selectedKeys = parseJsonArray(
            hiddenFieldsInput?.value || tomSelectField?.dataset?.initialVal
        );
        const loadedConditions = parseJsonArray(hiddenConditionsInput?.value);

        function renderCols() {
            if (tomSelectField && globalThis.AmmonlyFilterBuilderColumns?.initFieldsTomSelect) {
                globalThis.AmmonlyFilterBuilderColumns.initFieldsTomSelect(
                    tomSelectField,
                    schemaFields,
                    selectedKeys,
                    (newKeys) => {
                        selectedKeys = newKeys;
                        globalThis.AmmonlyFilterBuilderColumns.syncVisibleFieldsInput(hiddenFieldsInput, selectedKeys);
                    }
                );
            }

            if (availableColsList && selectedColsList && globalThis.AmmonlyFilterBuilderColumns) {
                globalThis.AmmonlyFilterBuilderColumns.renderColumnsSelector(
                    availableColsList,
                    selectedColsList,
                    selectedKeys,
                    schemaFields,
                    (key) => {
                        selectedKeys.push(key);
                        renderCols();
                    },
                    (idx, delta) => {
                        const target = idx + delta;
                        if (target >= 0 && target < selectedKeys.length) {
                            const tmp = selectedKeys[idx];
                            selectedKeys[idx] = selectedKeys[target];
                            selectedKeys[target] = tmp;
                            renderCols();
                        }
                    },
                    (idx) => {
                        selectedKeys.splice(idx, 1);
                        renderCols();
                    }
                );
            }

            globalThis.AmmonlyFilterBuilderColumns?.syncVisibleFieldsInput(hiddenFieldsInput, selectedKeys);
        }

        async function loadSchema(rawModuleId) {
            const moduleId = cleanModuleId(rawModuleId);
            if (!moduleId) {
                schemaFields = [];
                renderEmptyModuleState(availableColsList, selectedColsList, conditionsContainer);
                return;
            }

            if (availableColsList) {
                globalThis.AmmonlyDom.emptyState(availableColsList, {
                    spinner: true,
                    message: 'Loading fields...',
                    className: 'text-secondary small fst-italic p-2',
                });
            }

            try {
                const resp = await globalThis.AmmonlyApiClient.raw(
                    `/api/v1/engine/${encodeURIComponent(moduleId)}/fields`, {
                    headers: { 'Accept': 'application/json' }
                });
                const json = await resp.json();
                if (json.success && Array.isArray(json.data)) {
                    schemaFields = json.data;
                    if (selectedKeys.length === 0 && availableColsList) {
                        selectedKeys = resolveDefaultKeys(schemaFields);
                    }
                    renderCols();
                    applyLoadedSchema(schemaFields, {
                        sortFieldSelect,
                        conditionsContainer,
                        loadedConditions,
                        hiddenConditionsInput,
                    });
                } else if (availableColsList) {
                    globalThis.AmmonlyDom.emptyState(availableColsList, {
                        message: __t("Failed to fetch module fields."),
                        className: 'text-secondary small p-2 fst-italic',
                    });
                }
            } catch (err) {
                console.error('Failed to load schema fields for filter builder:', err);
                if (availableColsList) {
                    globalThis.AmmonlyDom.emptyState(availableColsList, {
                        message: __t("Error while fetching module fields."),
                        className: 'text-danger small p-2 fst-italic',
                    });
                }
            }
        }

        btnAddCondition?.addEventListener('click', () => {
            if (globalThis.AmmonlyFilterBuilderConditions && conditionsContainer) {
                globalThis.AmmonlyFilterBuilderConditions.addConditionRow(
                    conditionsContainer,
                    schemaFields,
                    hiddenConditionsInput
                );
            }
        });

        bindModuleEvents(moduleSelect, () => loadSchema(extractModuleId(moduleSelect)));
        const initialTarget = moduleSelect ? extractModuleId(moduleSelect) : resolveTargetModule(root);
        if (initialTarget) {
            loadSchema(initialTarget);
        } else {
            renderEmptyModuleState(availableColsList, selectedColsList, conditionsContainer);
        }
    }

    function renderEmptyModuleState(availContainer, selContainer, condContainer) {
        const dom = globalThis.AmmonlyDom;
        if (availContainer) {
            dom.emptyState(availContainer, {
                message: __t("Select a target module to load available fields."),
                className: 'text-secondary small p-3 fst-italic',
            });
        }
        if (selContainer?.children.length === 0) {
            dom.emptyState(selContainer, {
                message: 'None selected columns.',
                className: 'text-secondary small p-3 text-center',
            });
        }
        if (condContainer?.children.length === 0) {
            dom.emptyState(condContainer, {
                message: 'Select a module to define conditions.',
                className: 'text-secondary small p-3 fst-italic',
            });
        }
    }

    globalThis.initFilterVisualBuilder = initFilterVisualBuilder;
})();
