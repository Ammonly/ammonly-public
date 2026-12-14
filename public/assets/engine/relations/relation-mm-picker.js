/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file relation-mm-picker.js
 * @description Modal picker dialog for selecting and linking M:M related records.
 * @module EngineRelations/RelationMmPicker
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const notifyToast = (type, msg) => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);
    let filterDebounceTimer = null;

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    async function handleOpenPickerClick(event) {
        const btn = event.target.closest('.btn-open-mm-picker');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const sourceModule = btn.dataset.sourceModule || '';
        const sourceId = btn.dataset.sourceId || '';
        const targetModule = btn.dataset.targetModule || '';

        if (!sourceModule || !sourceId || !targetModule) {
            return;
        }

        const modalEl = document.getElementById('modal-relation-mm-picker');
        const contentEl = document.getElementById('modal-relation-mm-picker-content');
        if (!modalEl || !contentEl) {
            return;
        }

        contentEl.innerHTML = `
            <div class="p-5 text-center text-secondary">
                <div class="spinner-border spinner-border-sm text-primary mb-2" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <div class="small">Loading available records...</div>
            </div>
        `;

        const modal = globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl);
        modal?.show();

        try {
            const url = `/htmx/engine/${sourceModule}/${sourceId}/relations/${targetModule}/picker`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (res.ok) {
                contentEl.innerHTML = await res.text();
            } else {
                contentEl.innerHTML = `
                    <div class="modal-body p-4 text-center text-danger">
                        ${__t("Error while loading record list (")}${Number(res.status)}).
                    </div>
                `;
            }
        } catch (err) {
            console.error("Failed to load relation records:", err);
            contentEl.innerHTML = `
                <div class="modal-body p-4 text-center text-danger">
                    ${__t("Server connection error.")}
                </div>
            `;
        }
    }

    /**
     * Refreshes the DateGrid inside the picker modal with updated filters, sorting or page.
     *
     * @param {number} [targetPage=1] Requested page number.
     * @param {string} [sortField=''] Requested sort column.
     * @param {string} [sortOrder=''] Requested sort order ('ASC' | 'DESC').
     * @returns {Promise<void>}
     */
    async function reloadPickerGrid(targetPage, sortField, sortOrder) {
        const headerEl = document.getElementById('relation-mm-picker-header');
        if (!headerEl) {
            return;
        }

        const sourceModule = headerEl.dataset.sourceModule || '';
        const sourceId = headerEl.dataset.sourceId || '';
        const targetModule = headerEl.dataset.targetModule || '';

        const page = targetPage || Number.parseInt(headerEl.dataset.page || '1', 10);
        const perPage = Number.parseInt(headerEl.dataset.perPage || '10', 10);
        const activeSort = sortField !== undefined ? sortField : (headerEl.dataset.sortField || 'id');
        const activeOrder = sortOrder !== undefined ? sortOrder : (headerEl.dataset.sortOrder || 'DESC');

        const overlay = document.getElementById('relation-mm-picker-loading-overlay');
        overlay?.classList.remove('d-none');
        overlay?.classList.add('d-flex');

        const params = new URLSearchParams();
        params.set('page', String(page));
        params.set('limit', String(perPage));
        params.set('sort', activeSort);
        params.set('order', activeOrder);

        const filterInputs = document.querySelectorAll('.input-mm-col-filter');
        filterInputs.forEach((input) => {
            const key = input.dataset.field || '';
            const val = input.value.trim();
            if (key && val) {
                params.set(`filters[${key}]`, val);
            }
        });

        try {
            const qs = params.toString();
            const url = `/htmx/engine/${sourceModule}/${sourceId}/relations/${targetModule}/picker?${qs}`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (res.ok) {
                const contentEl = document.getElementById('modal-relation-mm-picker-content');
                if (contentEl) {
                    contentEl.innerHTML = await res.text();
                }
            }
        } catch (err) {
            console.error('[RelationMM] Failed to reload picker grid:', err);
        } finally {
            overlay?.classList.remove('d-flex');
            overlay?.classList.add('d-none');
        }
    }

    /**
     * Handles column filter input with debounce.
     *
     * @param {Event} event Input event.
     * @returns {void}
     */
    function handleColFilterInput(event) {
        const input = event.target.closest('.input-mm-col-filter');
        if (!input) {
            return;
        }

        if (filterDebounceTimer) {
            clearTimeout(filterDebounceTimer);
        }

        filterDebounceTimer = setTimeout(() => {
            reloadPickerGrid(1);
        }, 350);
    }

    /**
     * Handles clearing all column filters in the modal.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleClearFiltersClick(event) {
        const btn = event.target.closest('.btn-clear-mm-filters');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const filterInputs = document.querySelectorAll('.input-mm-col-filter');
        filterInputs.forEach((input) => {
            input.value = '';
        });

        reloadPickerGrid(1);
    }

    /**
     * Handles column header sorting clicks in the modal.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleSortHeaderClick(event) {
        const th = event.target.closest('.th-mm-sort');
        if (!th) {
            return;
        }
        event.preventDefault();

        const fieldKey = th.dataset.field || 'id';
        const headerEl = document.getElementById('relation-mm-picker-header');
        const currentSort = headerEl?.dataset.sortField || 'id';
        const currentOrder = headerEl?.dataset.sortOrder || 'DESC';

        let newOrder = 'ASC';
        if (currentSort === fieldKey) {
            newOrder = currentOrder === 'ASC' ? 'DESC' : 'ASC';
        }

        reloadPickerGrid(1, fieldKey, newOrder);
    }

    /**
     * Handles pagination button clicks in the modal.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handlePaginationClick(event) {
        const btn = event.target.closest('.btn-mm-page');
        if (!btn || btn.disabled) {
            return;
        }
        event.preventDefault();

        const page = Number.parseInt(btn.dataset.page || '1', 10);
        if (page >= 1) {
            reloadPickerGrid(page);
        }
    }

    /**
     * Handles picking / linking a candidate record from the modal DateGrid.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */
    async function handlePickItemClick(event) {
        const btn = event.target.closest('.btn-pick-mm-item');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const sourceModule = btn.dataset.sourceModule || '';
        const sourceId = btn.dataset.sourceId || '';
        const targetModule = btn.dataset.targetModule || '';
        const targetId = btn.dataset.targetId || '';

        if (!sourceModule || !sourceId || !targetModule || !targetId) {
            return;
        }

        btn.disabled = true;
        const originalContent = btn.innerHTML;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status"></span>';

        try {
            const url = `/htmx/engine/${sourceModule}/${sourceId}/relations/${targetModule}/link`;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ target_id: targetId })
            });

            if (res.ok) {
                const updatedHtml = await res.text();
                const container = document.getElementById(`relation-mm-content-${targetModule}`);
                if (container) {
                    container.innerHTML = updatedHtml;
                }

                const modalEl = document.getElementById('modal-relation-mm-picker');
                if (modalEl) {
                    const modal = globalThis.bootstrap?.Modal?.getInstance(modalEl);
                    modal?.hide();
                }
            } else {
                btn.disabled = false;
                btn.innerHTML = originalContent;
                notifyToast('danger', __t('An error occurred while linking record.'));
            }
        } catch (err) {
            console.error("Failed to link relation record:", err);
            btn.disabled = false;
            btn.innerHTML = originalContent;
            notifyToast('danger', __t("Server connection error."));
        }
    }

    /**
     * Handles unlinking a relation item from the detail view tab.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */

    globalThis.AmmonlyRelationMmPicker = {
        handleOpenPickerClick,
        reloadPickerGrid,
        handleColFilterInput,
        handleClearFiltersClick,
        handleSortHeaderClick,
        handlePaginationClick,
        handlePickItemClick,
    };
})();
