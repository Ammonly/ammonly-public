/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file entity-relation-modal.js
 * @description Modal dialog controller for searching and picking entity relations in forms.
 * @module Record/RelationModal
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let activePickerContext = null;
    let activeSearchAbortController = null;

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function syncSelectElementSelection(selectEl, item) {
        const ts = selectEl?.tomselect || selectEl?._tomSelectInstance;
        if (ts) {
            ts.addOption({ value: item.id, text: item.label, sublabel: item.sublabel || '' });
            ts.setValue(item.id);
            ts.setTextboxValue('');
            ts.blur();
            ts.close();
            return;
        }
        if (!selectEl) return;
        let opt = selectEl.querySelector(`option[value="${item.id}"]`);
        if (!opt) {
            opt = document.createElement('option');
            opt.value = item.id;
            opt.textContent = item.label;
            selectEl.appendChild(opt);
        }
        selectEl.value = item.id;
        selectEl.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function applyRelationSelection(ctx, item) {
        if (!ctx || !item?.id) return;
        if (typeof ctx.onSelect === 'function') {
            ctx.onSelect(item);
            return;
        }
        const { selectEl, hiddenInput, group, targetModule } = ctx;
        syncSelectElementSelection(selectEl, item);

        if (!hiddenInput) return;
        const isPoly = Boolean(group?.classList.contains('engine-polymorphic-group'));
        const polySelect = isPoly ? group.querySelector('.engine-polymorphic-module-select') : null;
        const polyMod = polySelect?.value || targetModule || '';
        hiddenInput.value = (isPoly && polyMod) ? `${polyMod}:${item.id}` : item.id;
        hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));

        if (isPoly && globalThis.AmmonlyRelationPolymorphic) {
            globalThis.AmmonlyRelationPolymorphic.cascadePolymorphicClientFill(group, polyMod, item.id);
        }
    }

    function selectItemAndClose(item) {
        if (!activePickerContext) return;
        applyRelationSelection(activePickerContext, item);

        const modalEl = document.getElementById('modal-entity-relation-picker');
        if (modalEl && globalThis.bootstrap?.Modal) {
            const modal = globalThis.bootstrap.Modal.getInstance(modalEl);
            if (modal) modal.hide();
        }
    }

    function createModalTableRow(item) {
        const tr = document.createElement('tr');
        tr.className = 'cursor-pointer';
        tr.dataset.id = item.id;
        tr.dataset.label = item.label;
        tr.dataset.sublabel = item.sublabel || '';

        const sublabelHtml = item.sublabel
            ? `<span class="text-secondary small">${escapeHtml(item.sublabel)}</span>`
            : '<span class="text-muted small">—</span>';

        tr.innerHTML = `
            <td class="text-muted font-monospace small align-middle">#${escapeHtml(item.id)}</td>
            <td class="fw-semibold text-body align-middle">${escapeHtml(item.label)}</td>
            <td class="align-middle">${sublabelHtml}</td>
            <td class="text-center align-middle engine-action-col">
                <button type="button"
                        class="btn btn-icon btn-sm btn-ghost-primary btn-pick-item"
                        title="Select"
                        aria-label="Select">
                    <i class="bi bi-search fs-5 text-primary" aria-hidden="true"></i>
                </button>
            </td>
        `;

        tr.addEventListener('click', function () {
            selectItemAndClose(item);
        });

        return tr;
    }

    function loadModalRecords(query) {
        if (!activePickerContext) return;

        if (activeSearchAbortController) {
            activeSearchAbortController.abort();
        }
        activeSearchAbortController = new AbortController();

        const loader = document.getElementById('modal-entity-relation-loader');
        const table = document.getElementById('modal-entity-relation-table');
        const tbody = document.getElementById('modal-entity-relation-tbody');
        const emptyState = document.getElementById('modal-entity-relation-empty');

        if (loader) loader.classList.remove('d-none');
        if (table) table.classList.add('d-none');
        if (emptyState) emptyState.classList.add('d-none');

        const rawPath = `/api/v1/engine/${encodeURIComponent(activePickerContext.sourceModule)}/relation-options`;
        const prefixedPath = globalThis.AmmonlyUtils?.prefixPath?.(rawPath) || rawPath;
        const url = new URL(prefixedPath, globalThis.location.origin);
        url.searchParams.set('field_key', activePickerContext.fieldKey);
        if (activePickerContext.targetModule) {
            url.searchParams.set('target_module', activePickerContext.targetModule);
        }
        if (activePickerContext.recordId) {
            url.searchParams.set('record_id', activePickerContext.recordId);
        }
        if (query) {
            url.searchParams.set('q', query);
        }
        url.searchParams.set('limit', '50');

        globalThis.AmmonlyApiClient.raw(url.toString(), {
            signal: activeSearchAbortController.signal,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
            .then(res => res.json())
            .then(result => {
                if (loader) loader.classList.add('d-none');
                if (!result.success || !Array.isArray(result.data?.items) || result.data.items.length === 0) {
                    if (emptyState) emptyState.classList.remove('d-none');
                    return;
                }

                if (tbody) {
                    clearDomNode(tbody);
                    result.data.items.forEach(item => {
                        tbody.appendChild(createModalTableRow(item));
                    });
                }

                if (table) table.classList.remove('d-none');
            })
            .catch(err => {
                if (err.name === 'AbortError') return;
                if (loader) loader.classList.add('d-none');
                if (emptyState) emptyState.classList.remove('d-none');
            });
    }

    function resolvePickerGroup(btn, fieldKey) {
        return btn.closest('.engine-form-field-group')
            || (fieldKey ? document.getElementById('field-group-' + fieldKey) : null)
            || btn.closest('.entity-relation-group')
            || btn.parentElement;
    }

    function buildPickerContext(btn, group, fieldKey) {
        const selectEl = group.querySelector('.engine-entity-relation-select');
        const resolvedFieldKey = fieldKey || selectEl?.dataset.fieldKey || '';
        const hiddenInput = group.querySelector(`input[name="${resolvedFieldKey}"]`)
            || group.querySelector('input:not(.engine-polymorphic-module-select)[type="hidden"]');
        const sourceModule = btn.dataset.sourceModule || selectEl?.dataset.sourceModule || '';
        const targetModule = btn.dataset.targetModule || selectEl?.dataset.targetModule || sourceModule;
        const recordId = btn.dataset.recordId || selectEl?.dataset.recordId || '';
        const modalTitle = btn.dataset.modalTitle || selectEl?.dataset.modalTitle || __t("Select record");
        return {
            context: { group, selectEl, hiddenInput, fieldKey: resolvedFieldKey, sourceModule, targetModule, recordId },
            modalTitle,
            targetModule,
        };
    }

    function resolvePickerInvocation(btnOrOpts) {
        if (btnOrOpts instanceof HTMLElement || btnOrOpts.dataset) {
            const fieldKey = btnOrOpts.dataset?.fieldKey || '';
            const group = resolvePickerGroup(btnOrOpts, fieldKey);
            return group ? buildPickerContext(btnOrOpts, group, fieldKey) : null;
        }
        const targetModule = btnOrOpts.targetModule || btnOrOpts.sourceModule || '';
        return {
            modalTitle: btnOrOpts.modalTitle || __t("Select record"),
            targetModule,
            context: {
                group: null,
                selectEl: null,
                hiddenInput: null,
                fieldKey: btnOrOpts.fieldKey || '',
                sourceModule: btnOrOpts.sourceModule || targetModule,
                targetModule,
                recordId: btnOrOpts.recordId || '',
                onSelect: btnOrOpts.onSelect || null,
            },
        };
    }

    function openEntityPickerModal(btnOrOpts) {
        const modalEl = document.getElementById('modal-entity-relation-picker');
        if (!btnOrOpts || !modalEl || !globalThis.bootstrap?.Modal) return;

        const resolved = resolvePickerInvocation(btnOrOpts);
        if (!resolved) return;

        activePickerContext = resolved.context;

        const titleEl = document.getElementById('modal-entity-relation-picker-title');
        const subtitleEl = document.getElementById('modal-entity-relation-picker-subtitle');
        const searchInput = document.getElementById('modal-entity-relation-search-input');

        if (titleEl) titleEl.textContent = resolved.modalTitle;
        if (subtitleEl) subtitleEl.textContent = `${__t("Module:")} ${resolved.targetModule}`;
        if (searchInput) searchInput.value = '';

        globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        loadModalRecords('');
    }

    function initModalSearchListener() {
        let debounceTimer = null;
        document.addEventListener('input', function (e) {
            if (e.target && e.target.id === 'modal-entity-relation-search-input') {
                const query = e.target.value.trim();
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => {
                    loadModalRecords(query);
                }, 250);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initModalSearchListener);
    } else {
        initModalSearchListener();
    }

    globalThis.AmmonlyRelationModal = {
        openEntityPickerModal,
        loadModalRecords,
        selectItemAndClose,
        applyRelationSelection
    };
})();
