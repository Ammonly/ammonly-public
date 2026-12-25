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
    const resolveModalApi = () =>
        globalThis.bootstrap?.Modal || globalThis.tabler?.bootstrap?.Modal || globalThis.tabler?.Modal || null;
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
        const ModalApi = resolveModalApi();
        if (modalEl && ModalApi) {
            const modal = ModalApi.getInstance(modalEl);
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

    function createEl(tag, className = '', id = '') {
        const el = document.createElement(tag);
        if (className) el.className = className;
        if (id) el.id = id;
        return el;
    }

    function ensureModalElement() {
        const existing = document.getElementById('modal-entity-relation-picker');
        if (existing || !document.body || typeof document.createElement !== 'function') {
            existing?.classList?.add('engine-entity-relation-picker-modal');
            return existing;
        }
        const wrapper = createEl('div', 'modal fade engine-entity-relation-picker-modal',
            'modal-entity-relation-picker');
        wrapper.tabIndex = -1;
        wrapper.setAttribute?.('aria-hidden', 'true');
        const dialog = createEl('div', 'modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable');
        const content = createEl('div', 'modal-content border-0 shadow-lg');
        const header = createEl('div', 'modal-header border-bottom bg-body-tertiary py-3 px-4');
        const titleWrap = createEl('div');
        titleWrap.appendChild(createEl('h5', 'modal-title fw-semibold m-0', 'modal-entity-relation-picker-title'));
        titleWrap.appendChild(createEl('small', 'text-secondary', 'modal-entity-relation-picker-subtitle'));
        const closeBtn = createEl('button', 'btn-close');
        closeBtn.type = 'button';
        closeBtn.setAttribute?.('data-bs-dismiss', 'modal');
        header.appendChild(titleWrap);
        header.appendChild(closeBtn);
        const body = createEl('div', 'modal-body p-0');
        const searchWrap = createEl('div', 'p-3 border-bottom bg-body-tertiary');
        const searchInp = createEl('input', 'form-control py-2', 'modal-entity-relation-search-input');
        searchInp.type = 'text';
        searchInp.autocomplete = 'off';
        searchWrap.appendChild(searchInp);
        const tableWrap = createEl('div', 'table-responsive m-0 engine-max-h-420 engine-min-h-220');
        tableWrap.appendChild(
            createEl('div', 'd-flex justify-content-center align-items-center py-5', 'modal-entity-relation-loader')
        );
        const table = createEl('table', 'table table-hover table-vcenter card-table m-0 d-none',
            'modal-entity-relation-table');
        table.appendChild(createEl('tbody', '', 'modal-entity-relation-tbody'));
        const empty = createEl('div', 'p-5 text-center text-secondary d-none', 'modal-entity-relation-empty');
        empty.textContent = __t('No matching records found.');
        tableWrap.appendChild(table);
        tableWrap.appendChild(empty);
        body.appendChild(searchWrap);
        body.appendChild(tableWrap);
        content.appendChild(header);
        content.appendChild(body);
        dialog.appendChild(content);
        wrapper.appendChild(dialog);
        document.body.appendChild(wrapper);
        return wrapper;
    }

    function findOpenParentModals(modalEl) {
        if (typeof document.querySelectorAll !== 'function') return [];
        const candidates = Array.from(document.querySelectorAll('.modal.show, #engine-record-modal') || []);
        return candidates.filter((m) => m !== modalEl && (
            m.classList?.contains('show') || m.dataset?.aiOpening === '1'
            || resolveModalApi()?.getInstance?.(m)?._isShown
        ));
    }

    function bindStackedPickerLifecycle(modalEl) {
        if (!modalEl || modalEl.dataset?.stackedPickerBound === '1') return;
        if (modalEl.dataset) modalEl.dataset.stackedPickerBound = '1';
        let parentModals = [];
        modalEl.addEventListener?.('show.bs.modal', () => {
            parentModals = findOpenParentModals(modalEl);
            if (parentModals.length === 0) return;
            const ModalApi = resolveModalApi();
            parentModals.forEach((p) => ModalApi?.getInstance?.(p)?._focustrap?.deactivate?.());
        });
        modalEl.addEventListener?.('shown.bs.modal', () => {
            if (parentModals.length > 0) {
                const backdrops = document.querySelectorAll?.('.modal-backdrop') || [];
                backdrops[backdrops.length - 1]?.classList?.add('engine-r360-stacked-backdrop');
            }
            document.getElementById('modal-entity-relation-search-input')?.focus?.();
        });
        modalEl.addEventListener?.('hidden.bs.modal', () => {
            const stillOpen = findOpenParentModals(modalEl);
            if (stillOpen.length > 0) {
                document.body?.classList?.add('modal-open');
                if (!document.body?.classList?.contains('ai-workspace-split')) {
                    resolveModalApi()?.getInstance?.(stillOpen.at(-1))?._focustrap?.activate?.();
                }
            }
            parentModals = [];
        });
    }

    function openEntityPickerModal(btnOrOpts) {
        const modalEl = ensureModalElement();
        const ModalApi = resolveModalApi();
        if (!btnOrOpts || !modalEl || !ModalApi) return;

        const resolved = resolvePickerInvocation(btnOrOpts);
        if (!resolved) return;

        activePickerContext = resolved.context;

        const titleEl = document.getElementById('modal-entity-relation-picker-title');
        const subtitleEl = document.getElementById('modal-entity-relation-picker-subtitle');
        const searchInput = document.getElementById('modal-entity-relation-search-input');
        const clearBtn = document.getElementById('modal-entity-relation-search-clear');

        if (titleEl) titleEl.textContent = resolved.modalTitle;
        if (subtitleEl) subtitleEl.textContent = `${__t("Module:")} ${resolved.targetModule}`;
        if (searchInput) searchInput.value = '';
        if (clearBtn) clearBtn.classList?.add('d-none');

        bindStackedPickerLifecycle(modalEl);
        const shouldMoveToEnd = document.body && (
            modalEl.parentElement !== document.body
            || (findOpenParentModals(modalEl).length > 0 && document.body.lastElementChild !== modalEl)
        );
        if (shouldMoveToEnd) document.body.appendChild(modalEl);
        const modalOpts = ModalApi.DefaultType?.stacked ? { stacked: true } : undefined;
        ModalApi.getOrCreateInstance(modalEl, modalOpts).show();
        loadModalRecords('');
    }

    function initModalSearchListener() {
        let debounceTimer = null;
        document.addEventListener('input', function (e) {
            if (e.target && e.target.id === 'modal-entity-relation-search-input') {
                const query = e.target.value.trim();
                document.getElementById('modal-entity-relation-search-clear')?.classList?.toggle('d-none', !query);
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => {
                    loadModalRecords(query);
                }, 250);
            }
        });
        document.addEventListener('click', function (e) {
            const clearBtn = e.target?.closest?.('#modal-entity-relation-search-clear');
            if (!clearBtn) return;
            const searchInput = document.getElementById('modal-entity-relation-search-input');
            if (searchInput) searchInput.value = '';
            clearBtn.classList?.add('d-none');
            clearTimeout(debounceTimer);
            loadModalRecords('');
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
