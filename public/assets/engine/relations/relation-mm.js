/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file relation-mm.js
 * @description Manages M:M Many-to-Many entity relations in record detail view tabs
 *              and provides a full DateGrid picker dialog for selecting and linking records.
 * @module EngineRelations/RelationMm
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    /**
     * Retrieves CSRF token from DOM meta tag or global header.
     *
     * @returns {string} CSRF token.
     */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Automatically links a newly created record with the parent source record
     * and refreshes the relation tab content container.
     *
     * @param {string} sourceModule Source module machine name.
     * @param {string|number} sourceId Source record ID.
     * @param {string} targetModule Target module machine name.
     * @param {string|number} newRecordId Newly created target record ID.
     * @returns {Promise<void>}
     */
    function prefixHtmxUrl(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    async function linkNewRecordToSource(sourceModule, sourceId, targetModule, newRecordId) {
        try {
            const url = prefixHtmxUrl(
                `/htmx/engine/${encodeURIComponent(sourceModule)}/${encodeURIComponent(sourceId)}`
                + `/relations/${encodeURIComponent(targetModule)}/link`
            );
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ target_id: newRecordId })
            });
            if (res.ok) {
                const updatedHtml = await res.text();
                const container = document.getElementById(`relation-mm-content-${targetModule}`);
                if (container) {
                    container.innerHTML = updatedHtml;
                    globalThis.htmx?.process?.(container);
                }
            } else {
                await loadRelationTabContent(targetModule);
            }
        } catch (err) {
            console.error('[RelationMM] Failed to auto-link newly created record:', err);
            await loadRelationTabContent(targetModule);
        }
    }

    /**
     * Handles opening the modal form to create a new related record.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleAddRelatedRecordClick(event) {
        const btn = event.target.closest('.btn-add-related-record');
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

        const rawCreateUrl = `/${targetModule}/create?modal=1` +
            `&source_module=${encodeURIComponent(sourceModule)}` +
            `&source_id=${encodeURIComponent(sourceId)}`;
        const createUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawCreateUrl) || rawCreateUrl;

        if (globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                createUrl,
                targetModule,
                async function (saveResult) {
                    const newRecordId = saveResult?.data?.id
                        || saveResult?.id
                        || null;
                    if (newRecordId) {
                        await linkNewRecordToSource(
                            sourceModule,
                            sourceId,
                            targetModule,
                            newRecordId
                        );
                    } else {
                        await loadRelationTabContent(targetModule);
                    }
                }
            );
        } else {
            globalThis.AmmonlySafeRedirector.safeRedirect(createUrl, "/");
        }
    }

    /**
     * Handles opening the M:M record picker modal.
     *
     * @param {Event} event Click event.
     * @returns {Promise<void>}
     */
    function handleOpenPickerClick(event) {
        return globalThis.AmmonlyRelationMmPicker?.handleOpenPickerClick(event);
    }

    function handleColFilterInput(event) {
        globalThis.AmmonlyRelationMmPicker?.handleColFilterInput(event);
    }

    function handleClearFiltersClick(event) {
        globalThis.AmmonlyRelationMmPicker?.handleClearFiltersClick(event);
    }

    function handleSortHeaderClick(event) {
        globalThis.AmmonlyRelationMmPicker?.handleSortHeaderClick(event);
    }

    function handlePaginationClick(event) {
        globalThis.AmmonlyRelationMmPicker?.handlePaginationClick(event);
    }

    function handlePickItemClick(event) {
        return globalThis.AmmonlyRelationMmPicker?.handlePickItemClick(event);
    }
    function restoreUnlinkBtnState(btn, spinner, svgIcon) {
        btn.disabled = false;
        spinner.remove();
        svgIcon?.classList.remove('d-none');
    }

    async function handleUnlinkItemClick(event) {
        const btn = event.target.closest('.btn-unlink-mm');
        if (!btn) {
            return;
        }
        event.preventDefault();

        const { sourceModule = '', sourceId = '', targetModule = '', targetId = '' } = btn.dataset;
        if (!sourceModule || !sourceId || !targetModule || !targetId) {
            return;
        }
        if (!(await askConfirm(__t('Are you sure you want to unlink this relation?')))) {
            return;
        }

        btn.disabled = true;
        const svgIcon = btn.querySelector('svg, i');
        svgIcon?.classList.add('d-none');
        const spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm text-danger';
        spinner.setAttribute('role', 'status');
        btn.appendChild(spinner);

        try {
            const url = prefixHtmxUrl(
                `/htmx/engine/${encodeURIComponent(sourceModule)}/${encodeURIComponent(sourceId)}`
                + `/relations/${encodeURIComponent(targetModule)}/unlink/${encodeURIComponent(targetId)}`
            );
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: 'DELETE',
                headers: { 'X-CSRF-Token': getCsrfToken(), 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!res.ok) {
                (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                    'danger',
                    __t("Error while unlinking relation.")
                );
                restoreUnlinkBtnState(btn, spinner, svgIcon);
                return;
            }
            const updatedHtml = await res.text();
            const container = document.getElementById(`relation-mm-content-${targetModule}`);
            if (container) {
                container.innerHTML = updatedHtml;
                globalThis.htmx?.process?.(container);
            }
        } catch (err) {
            console.error("Failed to unlink relation record:", err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.('danger', __t("Server connection error."));
            restoreUnlinkBtnState(btn, spinner, svgIcon);
        }
    }

    /**
     * Loads relation tab content from backend API.
     *
     * @param {string} targetModule Target module machine name.
     * @returns {Promise<void>}
     */
    async function loadRelationTabContent(targetModule) {
        const card = document.getElementById(`relation-mm-card-${targetModule}`);
        if (!card) {
            return;
        }
        const sourceModule = card.dataset.sourceModule || '';
        const sourceId = card.dataset.sourceId || '';
        const container = document.getElementById(`relation-mm-content-${targetModule}`);
        if (!container || !sourceModule || !sourceId) {
            return;
        }

        try {
            const url = prefixHtmxUrl(
                `/htmx/engine/${encodeURIComponent(sourceModule)}/${encodeURIComponent(sourceId)}`
                + `/relations/${encodeURIComponent(targetModule)}`
            );
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (res.ok) {
                container.innerHTML = await res.text();
                globalThis.htmx?.process?.(container);
            }
        } catch (err) {
            console.error(`[RelationMM] Failed to load relation tab for ${targetModule}:`, err);
        }
    }

    /**
     * Handles refreshing the M:M relation tab content.
     *
     * @param {Event} event Click event.
     * @returns {void}
     */
    function handleRefreshTabClick(event) {
        const btn = event.target.closest('.btn-refresh-mm-tab');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const targetModule = btn.dataset.targetModule || '';
        if (targetModule) {
            loadRelationTabContent(targetModule);
        }
    }

    /**
     * Initializes global event listeners for M:M relation components.
     *
     * @returns {void}
     */
    function init() {
        document.addEventListener('click', (event) => {
            handleAddRelatedRecordClick(event);
            handleOpenPickerClick(event);
            handleClearFiltersClick(event);
            handleSortHeaderClick(event);
            handlePaginationClick(event);
            handlePickItemClick(event);
            handleUnlinkItemClick(event);
            handleRefreshTabClick(event);
        });

        document.addEventListener('input', (event) => {
            handleColFilterInput(event);
        });

        document.addEventListener('extension-tab:shown', (event) => {
            const targetId = event.detail?.targetId || '';
            const match = targetId.match(/^relation_mm_([a-z0-9_]+)$/);
            if (match) {
                loadRelationTabContent(match[1]);
            }
        });

        document.querySelectorAll('.relation-mm-content-container').forEach((container) => {
            const card = container.closest('section');
            const targetModule = card?.dataset?.targetModule;
            if (targetModule) {
                loadRelationTabContent(targetModule);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
