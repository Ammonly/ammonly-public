/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-data-exchange.js
 * @description Frontend controller for DataGrid Import and Export modal dialogs and interactions.
 * @module EngineGrid/DataExchange
 */

(function () {
    /**
     * Shows a toast notification using Ammonly global toast service if available.
     *
     * @param {'success'|'danger'|'info'|'warning'} type Notification type.
     * @param {string} message Text message.
     * @param {string} [title] Header title.
     */
    const showToast = (type, msg = "", title = "") =>
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast
            || globalThis.showToastNotification)?.(type, msg, title);

    /**
     * Resolves the modal container element in DOM.
     *
     * @returns {HTMLElement} Container element.
     */
    function getModalContainer() {
        let container = document.getElementById('modal-data-exchange-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'modal-data-exchange-container';
            document.body.appendChild(container);
        }
        return container;
    }

    /**
     * Fetches HTML content via fetch and displays it inside a Bootstrap modal.
     *
     * @param {string} url Endpoint URL to fetch modal HTML.
     * @returns {Promise<void>}
     */
    async function openModalFromUrl(url) {
        try {
            const response = await globalThis.AmmonlyApiClient.raw(url, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'HX-Request': 'true',
                },
            });

            if (!response.ok) {
                showToast('danger', 'Failed to load modal dialog.', 'Error');
                return;
            }

            const html = await response.text();
            const container = getModalContainer();
            container.innerHTML = html;

            const modalEl = container.querySelector('.modal');
            if (modalEl && typeof globalThis.bootstrap?.Modal === 'function') {
                const bsModal = new globalThis.bootstrap.Modal(modalEl);
                bsModal.show();

                if (typeof globalThis.htmx?.process === 'function') {
                    globalThis.htmx.process(modalEl);
                }
            }
        } catch (error) {
            showToast('danger', error instanceof Error ? error.message : 'Unknown error', 'Error');
        }
    }

    /**
     * Handles toolbar Export button click (exports selected records if any, or entire filter).
     *
     * @param {HTMLElement} btn Trigger button element.
     */
    async function handleGridExport(btn) {
        const moduleName = btn.dataset.module;
        if (!moduleName) {
            return;
        }

        const explicitRecordId = (btn.dataset.recordId || '').trim();
        if (explicitRecordId !== '') {
            const idsParam = encodeURIComponent(explicitRecordId);
            openModalFromUrl(
                `/htmx/engine/${encodeURIComponent(moduleName)}/export-modal?scope=selected&ids=${idsParam}`
            );
            return;
        }

        const selectedIds = (await globalThis.AmmonlyGridSelection?.getSelectedIds(moduleName)) || [];
        if (selectedIds.length > 0) {
            const idsParam = encodeURIComponent(selectedIds.join(','));
            const exportUrl = `/htmx/engine/${encodeURIComponent(moduleName)}/export-modal`
                + `?scope=selected&ids=${idsParam}`;
            openModalFromUrl(exportUrl);
            return;
        }

        openModalFromUrl(`/htmx/engine/${encodeURIComponent(moduleName)}/export-modal?scope=all`);
    }

    /**
     * Handles mass selection Export button click (delegates to unified handleGridExport).
     *
     * @param {HTMLElement} btn Trigger button element.
     */
    function handleBulkExport(btn) {
        return handleGridExport(btn);
    }

    /**
     * Handles toolbar Import button click.
     *
     * @param {HTMLElement} btn Trigger button element.
     */
    function handleGridImport(btn) {
        const moduleName = btn.dataset.module;
        if (!moduleName) {
            return;
        }
        openModalFromUrl(`/htmx/engine/${encodeURIComponent(moduleName)}/import-modal`);
    }

    /**
     * Handles format radio changes in export modal.
     *
     * @param {HTMLInputElement} radio Format radio input element.
     */
    function handleFormatChange(radio) {
        const modal = radio.closest('.data-exchange-export-modal');
        if (!modal) {
            return;
        }
        const csvOptions = modal.querySelector('.csv-options-container');
        if (csvOptions) {
            csvOptions.classList.toggle('d-none', radio.value !== 'csv');
        }
        if (modal.dataset.packageExport === '1') {
            const isPkgFormat = radio.value === 'json' || radio.value === 'xml';
            modal.querySelector('.package-options-hint')?.classList.toggle('d-none', !isPkgFormat);
            modal.querySelector('.tabular-columns-container')?.classList.toggle('d-none', isPkgFormat);
        }
    }

    /**
     * Handles select all / deselect all fields in export modal.
     *
     * @param {HTMLElement} target Clicked link element.
     * @param {boolean} selectAll Whether to select or deselect.
     */
    function handleToggleAllFields(target, selectAll) {
        const modal = target.closest('.data-exchange-export-modal');
        if (!modal) {
            return;
        }
        modal.querySelectorAll('.export-field-checkbox').forEach((cb) => {
            cb.checked = selectAll;
        });
    }

    /**
     * Displays selected file name and formatted size in import step 1.
     *
     * @param {HTMLInputElement} fileInput Input file element.
     */
    function handleFileInputChange(fileInput) {
        const modal = fileInput.closest('.data-exchange-import-modal');
        if (!modal || !fileInput.files || fileInput.files.length === 0) {
            return;
        }
        const file = fileInput.files[0];
        const displayEl = modal.querySelector('[id^="selected-file-display-"]');
        if (displayEl) {
            const sizeKb = (file.size / 1024).toFixed(1);
            displayEl.textContent = `${file.name} (${sizeKb} KB)`;
        }
    }

    /**
     * Handles finish & reload button click in import summary.
     *
     * @param {HTMLElement} btn Trigger button.
     */
    function handleFinishReload(btn) {
        const moduleName = btn.dataset.module;
        if (moduleName && globalThis.AmmonlyGridCore?.reloadGrid) {
            globalThis.AmmonlyGridCore.reloadGrid(moduleName);
        } else {
            globalThis.location.reload();
        }
    }

    /**
     * Initializes global event delegation listeners.
     */
    function initListeners() {
        document.addEventListener('click', (e) => {
            const target = e.target instanceof HTMLElement ? e.target : null;
            if (!target) {
                return;
            }

            const exportBtn = target.closest('.btn-trigger-grid-export');
            if (exportBtn) {
                e.preventDefault();
                handleGridExport(exportBtn);
                return;
            }

            const bulkExportBtn = target.closest('.btn-trigger-bulk-export');
            if (bulkExportBtn) {
                e.preventDefault();
                handleBulkExport(bulkExportBtn);
                return;
            }

            const importBtn = target.closest('.btn-trigger-grid-import');
            if (importBtn) {
                e.preventDefault();
                handleGridImport(importBtn);
                return;
            }

            if (target.closest('.btn-sel-all')) {
                e.preventDefault();
                handleToggleAllFields(target, true);
                return;
            }

            if (target.closest('.btn-desel-all')) {
                e.preventDefault();
                handleToggleAllFields(target, false);
                return;
            }

            const reloadBtn = target.closest('.btn-import-finish-reload');
            if (reloadBtn) {
                handleFinishReload(reloadBtn);
            }
        });

        document.addEventListener('change', (e) => {
            const target = e.target instanceof HTMLElement ? e.target : null;
            if (!target) {
                return;
            }

            if (target.matches('input[type="radio"][name="format"]')) {
                handleFormatChange(target);
                return;
            }

            if (target.matches('input[type="file"][name="import_file"]')) {
                handleFileInputChange(target);
            }
        });
    }

    initListeners();

    globalThis.AmmonlyDataExchange = {
        openModalFromUrl,
        handleGridExport,
        handleBulkExport,
        handleGridImport,
    };
})();
