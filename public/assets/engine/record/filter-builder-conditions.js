/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file filter-builder-conditions.js
 * @description Filter Visual Builder - Condition rows, operators, and widgets.
 * @module EngineRecord/FilterBuilderConditions
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const OPERATORS = [
        { value: 'equals', label: 'Equal (=)' },
        { value: 'not_equals', label: 'Not equal (!=)' },
        { value: 'contains', label: 'Contains' },
        { value: 'starts_with', label: 'Starts with' },
        { value: 'ends_with', label: 'Ends with' },
        { value: 'greater_than', label: 'Greater than (>)' },
        { value: 'less_than', label: 'Less than (<)' },
        { value: 'greater_or_equal', label: 'Greater or equal (>=)' },
        { value: 'less_or_equal', label: 'Less or equal (<=)' },
        { value: 'is_null', label: 'Is empty (NULL)' },
        { value: 'is_not_null', label: 'Is not empty (NOT NULL)' },
        { value: 'in', label: 'In set (IN)' }
    ];

    const NUMERIC_OPS = new Set([
        'equals', 'not_equals', 'greater_than', 'less_than',
        'greater_or_equal', 'less_or_equal', 'is_null', 'is_not_null', 'in'
    ]);
    const DATE_OPS = new Set([
        'equals', 'not_equals', 'greater_than', 'less_than',
        'greater_or_equal', 'less_or_equal', 'is_null', 'is_not_null'
    ]);
    const BOOLEAN_OPS = new Set(['equals', 'not_equals', 'is_null', 'is_not_null']);
    const PICKLIST_OPS = new Set(['equals', 'not_equals', 'in', 'is_null', 'is_not_null']);

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function getOperatorsForUiTypee(uitypeName) {
        const type = (uitypeName || '').toLowerCase();
        const isNumeric = type.includes('number') || type.includes('currency')
            || type.includes('integer') || type.includes('percent');
        if (isNumeric) {
            return OPERATORS.filter(op => NUMERIC_OPS.has(op.value));
        }
        if (type.includes('date') || type.includes('time')) {
            return OPERATORS.filter(op => DATE_OPS.has(op.value));
        }
        if (type.includes('boolean') || type.includes('checkbox') || type.includes('switch')) {
            return OPERATORS.filter(op => BOOLEAN_OPS.has(op.value));
        }
        if (type.includes('picklist') || type.includes('select') || type.includes('enum')) {
            return OPERATORS.filter(op => PICKLIST_OPS.has(op.value));
        }
        return OPERATORS;
    }

    function createSelectConditionWidget(options, val) {
        const valSelect = document.createElement('select');
        valSelect.className = 'form-select form-select-sm filter-cond-val';
        options.forEach(opt => {
            const optionEl = document.createElement('option');
            optionEl.value = opt.value;
            optionEl.textContent = opt.label;
            if (String(opt.value) === String(val)) {
                optionEl.selected = true;
            }
            valSelect.appendChild(optionEl);
        });
        return valSelect;
    }

    function createInputConditionWidget(fieldDef, op, val) {
        const valInput = document.createElement('input');
        const type = (fieldDef?.uitype_name || '').toLowerCase();

        if (type.includes('integer') || type.includes('number') || type.includes('currency')) {
            valInput.type = 'number';
            valInput.step = type.includes('currency') || type.includes('percent') ? '0.01' : '1';
        } else if (type.includes('date') && !type.includes('time')) {
            valInput.type = 'date';
        } else if (type.includes('datetime')) {
            valInput.type = 'datetime-local';
        } else {
            valInput.type = 'text';
        }

        valInput.className = 'form-control form-control-sm filter-cond-val';
        valInput.value = val !== undefined && val !== null ? String(val) : '';
        valInput.placeholder = op === 'in' ? 'value1, value2' : __t("Filter value...");
        return valInput;
    }

    function renderConditionValueWidget(fieldDef, op, val) {
        const type = (fieldDef?.uitype_name || '').toLowerCase();
        if (op === 'is_null' || op === 'is_not_null') {
            const nullSpan = document.createElement('span');
            nullSpan.className = 'form-control form-control-sm text-secondary bg-body-tertiary fst-italic';
            nullSpan.textContent = __t('no parameter');
            return nullSpan;
        }

        if (type.includes('boolean') || type.includes('checkbox') || type.includes('switch')) {
            return createSelectConditionWidget([
                { value: '1', label: __t('Yes (1)') },
                { value: '0', label: __t('No (0)') }
            ], val);
        }

        if (Array.isArray(fieldDef?.options) && fieldDef.options.length > 0) {
            return createSelectConditionWidget(fieldDef.options, val);
        }

        return createInputConditionWidget(fieldDef, op, val);
    }

    function createFieldSelect(schemaFields, currentKey) {
        const fieldSelect = document.createElement('select');
        fieldSelect.className = 'form-select form-select-sm filter-cond-field';
        schemaFields.forEach(f => {
            const opt = document.createElement('option');
            opt.value = f.field_key;
            opt.textContent = `${f.label} (${f.field_key})`;
            if (f.field_key === currentKey) {
                opt.selected = true;
            }
            fieldSelect.appendChild(opt);
        });
        return fieldSelect;
    }

    function createConditionRemoveButton(row, onSync) {
        const btnRemove = document.createElement('button');
        btnRemove.type = 'button';
        btnRemove.className = 'btn btn-ghost-danger btn-sm p-1';
        btnRemove.title = __t("Delete condition");
        btnRemove.innerHTML = '<i class="bi bi-trash fs-5"></i>';
        btnRemove.addEventListener('click', () => {
            row.remove();
            if (typeof onSync === 'function') {
                onSync();
            }
        });
        return btnRemove;
    }

    function buildConditionRowElement(fieldDef, initialOp, initialVal, schemaFields, onSync) {
        const row = document.createElement('div');
        row.className = 'd-flex align-items-center gap-2 mb-2 p-2 border rounded-2 bg-body-tertiary condition-row';

        const colField = document.createElement('div');
        colField.className = 'flex-grow-1';
        const fieldSelect = createFieldSelect(schemaFields, fieldDef?.field_key);
        colField.appendChild(fieldSelect);

        const colOp = document.createElement('div');
        colOp.style.minWidth = '160px';
        const opSelect = document.createElement('select');
        opSelect.className = 'form-select form-select-sm filter-cond-op';

        const ops = getOperatorsForUiTypee(fieldDef?.uitype_name);
        ops.forEach(op => {
            const opt = document.createElement('option');
            opt.value = op.value;
            opt.textContent = __t(op.label);
            if (op.value === initialOp) {
                opt.selected = true;
            }
            opSelect.appendChild(opt);
        });
        colOp.appendChild(opSelect);

        const colVal = document.createElement('div');
        colVal.className = 'flex-grow-1';
        let valWidget = renderConditionValueWidget(fieldDef, opSelect.value, initialVal);
        colVal.appendChild(valWidget);

        fieldSelect.addEventListener('change', () => {
            const newKey = fieldSelect.value;
            const newDef = schemaFields.find(f => f.field_key === newKey) || null;
            const newOps = getOperatorsForUiTypee(newDef?.uitype_name);
            clearDomNode(opSelect);
            newOps.forEach(op => {
                const opt = document.createElement('option');
                opt.value = op.value;
                opt.textContent = __t(op.label);
                opSelect.appendChild(opt);
            });
            clearDomNode(colVal);
            valWidget = renderConditionValueWidget(newDef, opSelect.value, '');
            colVal.appendChild(valWidget);
            valWidget.addEventListener('input', onSync);
            valWidget.addEventListener('change', onSync);
            onSync();
        });

        opSelect.addEventListener('change', () => {
            const currentDef = schemaFields.find(f => f.field_key === fieldSelect.value) || null;
            clearDomNode(colVal);
            valWidget = renderConditionValueWidget(currentDef, opSelect.value, '');
            colVal.appendChild(valWidget);
            valWidget.addEventListener('input', onSync);
            valWidget.addEventListener('change', onSync);
            onSync();
        });

        valWidget.addEventListener('input', onSync);
        valWidget.addEventListener('change', onSync);

        const colActions = document.createElement('div');
        colActions.appendChild(createConditionRemoveButton(row, onSync));

        row.appendChild(colField);
        row.appendChild(colOp);
        row.appendChild(colVal);
        row.appendChild(colActions);

        return row;
    }

    function syncConditionsInput(container, hiddenInput) {
        if (!container || !hiddenInput) return;
        const rows = container.querySelectorAll('.condition-row');
        const conditions = [];

        rows.forEach(row => {
            const field = row.querySelector('.filter-cond-field')?.value;
            const op = row.querySelector('.filter-cond-op')?.value;
            const valEl = row.querySelector('.filter-cond-val');
            let val = valEl ? valEl.value : '';

            if (op === 'is_null' || op === 'is_not_null') {
                val = null;
            }

            if (field && op) {
                conditions.push({ field, operator: op, value: val });
            }
        });

        hiddenInput.value = JSON.stringify(conditions);
    }

    function addConditionRow(container, schemaFields, hiddenInput, defaultFieldKey, defaultOp, defaultVal) {
        if (!container || schemaFields.length === 0) return;
        const key = defaultFieldKey || schemaFields[0].field_key;
        const fieldDef = schemaFields.find(f => f.field_key === key) || schemaFields[0];
        const onSync = () => syncConditionsInput(container, hiddenInput);
        const row = buildConditionRowElement(fieldDef, defaultOp || 'equals', defaultVal, schemaFields, onSync);
        container.appendChild(row);
        onSync();
    }

    function populateLoadedConditions(container, conditions, schemaFields, hiddenInput) {
        if (!container) return;
        clearDomNode(container);
        if (Array.isArray(conditions) && conditions.length > 0) {
            conditions.forEach(cond => {
                addConditionRow(container, schemaFields, hiddenInput, cond.field, cond.operator, cond.value);
            });
        }
    }

    globalThis.AmmonlyFilterBuilderConditions = {
        OPERATORS,
        getOperatorsForUiTypee,
        buildConditionRowElement,
        syncConditionsInput,
        addConditionRow,
        populateLoadedConditions,
        escapeHtml,
    };
})();
