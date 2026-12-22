/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record.js
 * @description Central Record Form & Detail Orchestrator.
 *              Coordinates submodules (Form, FilterBuilder, Tabs).
 * @module EngineRecord
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function notifyToast(type, message, title) {
        if (typeof globalThis.showToastNotification === 'function') {
            globalThis.showToastNotification(type, message, title);
        }
    }

    function initRecordSubmodules() {
        globalThis.AmmonlyRecordFormTomSelect?.initAll?.();
        globalThis.AmmonlyRecordForm?.initTomSelects?.();
        if (typeof globalThis.initFilterVisualBuilder === 'function') {
            globalThis.initFilterVisualBuilder(document);
        }
        if (globalThis.AmmonlyRecordTabs) {
            globalThis.AmmonlyRecordTabs.initExtensionTabsModeToggle();
            globalThis.AmmonlyRecordTabs.initExtensionTabsNavigation();
            globalThis.AmmonlyRecordTabs.initRecordNavigationShortcuts();
        }
        globalThis.AmmonlyRecordDetailActions?.init?.();

        const form = document.getElementById('record-form');
        if (form && form.dataset.recordFormBound !== '1' && globalThis.AmmonlyRecordForm?.handleFormSubmit) {
            form.dataset.recordFormBound = '1';
            form.addEventListener('submit', globalThis.AmmonlyRecordForm.handleFormSubmit);
            globalThis.AmmonlyRecordForm.initFormValidationListeners?.(form);
        }
    }

    function refreshIframeBodyHeight(previewIframe) {
        if (!previewIframe) {
            return;
        }
        setTimeout(() => {
            const doc = previewIframe.contentDocument || previewIframe.contentWindow?.document;
            if (doc?.body) {
                previewIframe.style.height = `${Math.max(doc.body.scrollHeight, 400) + 16}px`;
            }
        }, 150);
    }

    function initEmailPreviewPane() {
        const btnDesktop = document.getElementById('btn-detail-view-desktop');
        const btnMobile = document.getElementById('btn-detail-view-mobile');
        const previewContainer = document.getElementById('email-preview-container');
        const previewIframe = document.getElementById('email-preview-iframe');

        if (previewIframe) {
            const adjustIframeHeight = () => {
                try {
                    const doc = previewIframe.contentDocument || previewIframe.contentWindow?.document;
                    if (!doc?.body) {
                        return;
                    }
                    doc.body.style.backgroundColor ||= '#ffffff';
                    doc.body.style.color ||= '#1e293b';
                    doc.body.style.fontFamily ||= "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
                    const h = Math.max(doc.body.scrollHeight, doc.documentElement.scrollHeight, 400);
                    previewIframe.style.height = `${h + 16}px`;
                    if (previewContainer) {
                        previewContainer.style.minHeight = `${h + 16}px`;
                    }
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            };
            previewIframe.addEventListener('load', adjustIframeHeight);
            setTimeout(adjustIframeHeight, 200);
            setTimeout(adjustIframeHeight, 800);
        }

        if (btnDesktop && btnMobile && previewContainer) {
            btnDesktop.addEventListener('click', () => {
                btnDesktop.classList.add('active');
                btnMobile.classList.remove('active');
                previewContainer.classList.remove('is-mobile');
                previewContainer.style.maxWidth = '600px';
                previewContainer.style.width = '100%';
                refreshIframeBodyHeight(previewIframe);
            });
            btnMobile.addEventListener('click', () => {
                btnMobile.classList.add('active');
                btnDesktop.classList.remove('active');
                previewContainer.classList.add('is-mobile');
                previewContainer.style.maxWidth = '375px';
                previewContainer.style.width = '375px';
                refreshIframeBodyHeight(previewIframe);
            });
        }
    }

    async function executePendingDelete(pendingDetailDelete, confirmDeleteBtn) {
        const { recordId, moduleName, redirectUrl } = pendingDetailDelete;
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        confirmDeleteBtn.disabled = true;
        try {
            const deleteRaw = `/htmx/engine/${moduleName}/${recordId}`;
            const deleteUrl = globalThis.AmmonlyUtils?.prefixPath?.(deleteRaw) || deleteRaw;
            const res = await globalThis.AmmonlyApiClient.raw(deleteUrl, {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': token },
            });
            if (res.ok) {
                const fallbackUrl = globalThis.AmmonlyUtils?.prefixPath?.(`/${moduleName}`) || `/${moduleName}`;
                globalThis.AmmonlySafeRedirector?.safeRedirect(redirectUrl, fallbackUrl);
                return;
            }
            const json = await res.json();
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                'danger',
                json.error || __t("Failed to delete record")
            );
            confirmDeleteBtn.disabled = false;
        } catch (err) {
            console.error('Delete error:', err);
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                'danger',
                __t("Network error while deleting")
            );
            confirmDeleteBtn.disabled = false;
        }
    }

    function initDeleteRecordModal() {
        let pendingDetailDelete = null;
        document.querySelectorAll('.btn-delete-record').forEach((btn) => {
            if (btn.dataset.deleteModalBound === '1') {
                return;
            }
            btn.dataset.deleteModalBound = '1';
            btn.addEventListener('click', (event) => {
                event.preventDefault();
                const moduleName = btn.dataset.module;
                pendingDetailDelete = {
                    recordId: btn.dataset.recordId,
                    moduleName,
                    redirectUrl: btn.dataset.redirectUrl || `/system/${moduleName}`,
                };
                const modalEl = document.getElementById('confirm-delete-record-modal');
                if (modalEl && globalThis.bootstrap?.Modal) {
                    globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }
            });
        });

        const confirmDeleteBtn = document.getElementById('btn-confirm-delete-record-submit');
        if (confirmDeleteBtn && confirmDeleteBtn.dataset.deleteSubmitBound !== '1') {
            confirmDeleteBtn.dataset.deleteSubmitBound = '1';
            confirmDeleteBtn.addEventListener('click', () => {
                if (pendingDetailDelete) {
                    executePendingDelete(pendingDetailDelete, confirmDeleteBtn);
                }
            });
        }
    }

    /**
     * Initializes the record view controller on page load and re-hydrates after surface swaps.
     *
     * @returns {void}
     */
    function applySummaryFieldValue(fieldKey, rawVal) {
        if (rawVal === undefined || rawVal === null) return;
        const formatted = typeof rawVal === 'number' ? rawVal.toFixed(2) : String(rawVal);
        const input = document.getElementById(`field-${fieldKey}`);
        if (input) input.value = formatted;
        const group = document.getElementById(`field-group-${fieldKey}`);
        group?.querySelectorAll('.engine-field-value-text').forEach((el) => { el.textContent = formatted; });
    }

    function handleInventoryRecordUpdated(event) {
        const detail = event?.detail || {};
        const summary = detail.summary;
        if (!summary || typeof summary !== 'object') return;
        const subtotal = Number(summary.total_after_discount ?? summary.total_net ?? 0);
        const discountTotal = Number(summary.total_discount ?? 0);
        const taxTotal = Number(summary.total_tax ?? 0);
        const grandTotal = Number(summary.total_gross ?? 0);
        applySummaryFieldValue('subtotal', subtotal);
        applySummaryFieldValue('discount_total', discountTotal);
        applySummaryFieldValue('tax_total', taxTotal);
        applySummaryFieldValue('grand_total', grandTotal);
        const paid = Number.parseFloat(document.getElementById('field-paid_amount')?.value || '0') || 0;
        const adv = Number.parseFloat(document.getElementById('field-advance_deducted_gross')?.value || '0') || 0;
        applySummaryFieldValue('remaining_amount', Math.max(0, grandTotal - paid - adv));
        if (detail.currency) applySummaryFieldValue('currency', String(detail.currency));
        if (detail.exchange_rate !== undefined) {
            applySummaryFieldValue('exchange_rate', Number(detail.exchange_rate).toFixed(4));
        }
    }

    function initRecordView() {
        const refreshSurface = () => {
            initRecordSubmodules();
            initEmailPreviewPane();
            initDeleteRecordModal();
        };
        refreshSurface();
        document.addEventListener('amm:surfaceSwapped', refreshSurface);
        document.body?.addEventListener('recordUpdated', handleInventoryRecordUpdated);
        document.addEventListener('click', handleToggleRecordFavoriteClick);
        document.addEventListener('click', handleToggleRecordPinClick);
    }

    /** Updates visual appearance and attributes of favorite toggle buttons for a record. */
    function syncFavoriteButtons(buttons, isFavorite) {
        const title = isFavorite ? __t('Remove from favorites') : __t('Add to favorites');
        const labelText = isFavorite ? __t('In favorites') : __t('Add to favorites');
        const iconClass = isFavorite
            ? 'bi bi-star-fill text-warning'
            : 'bi bi-star text-secondary opacity-50';

        buttons.forEach(btn => {
            btn.dataset.isFavorite = isFavorite ? '1' : '0';
            btn.title = title;
            btn.setAttribute('aria-label', title);
            const icon = btn.querySelector('i');
            if (icon) {
                icon.className = `${iconClass} fs-4`;
            }
            const label = btn.querySelector('.js-favorite-label');
            if (label) {
                label.textContent = labelText;
            }
        });

        document.querySelectorAll('.js-favorite-text').forEach(el => {
            el.textContent = isFavorite ? __t('Yes') : __t('No');
        });
        document.querySelectorAll('#field-is_favorite, input[name="is_favorite"]').forEach(input => {
            input.value = isFavorite ? '1' : '0';
        });
    }

    async function persistRecordFlagToggle(endpoint) {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const res = await globalThis.AmmonlyApiClient.raw(endpoint, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': token },
        });
        if (!res.ok) {
            return { ok: false, data: null };
        }
        return { ok: true, data: await res.json() };
    }

    /** Handles clicking a favorite star button on record views. */
    async function handleToggleRecordFavoriteClick(event) {
        const btn = event.target.closest('.js-record-toggle-favorite');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module;
        const wasFavorite = btn.dataset.isFavorite === '1';
        if (!recordId || recordId === '0') {
            syncFavoriteButtons(document.querySelectorAll('.js-record-toggle-favorite'), !wasFavorite);
            return;
        }
        if (!targetModule) {
            return;
        }

        const allBtns = document.querySelectorAll(`.js-record-toggle-favorite[data-record-id="${recordId}"]`);
        syncFavoriteButtons(allBtns, !wasFavorite);

        try {
            const { ok, data } = await persistRecordFlagToggle(`/api/v1/engine/${targetModule}/${recordId}/favorite`);
            if (!ok) {
                syncFavoriteButtons(allBtns, wasFavorite);
                notifyToast('danger', __t('Failed to update favorites'), __t('Error'));
                return;
            }
            const confirmed = Boolean(data.data?.is_favorite ?? data.is_favorite);
            syncFavoriteButtons(allBtns, confirmed);
            const msg = confirmed ? __t('Added to favorites') : __t('Removed from favorites');
            notifyToast('success', msg, __t('Favorites'));
        } catch (err) {
            console.error('Favorite toggle error:', err);
            syncFavoriteButtons(allBtns, wasFavorite);
            notifyToast('danger', __t('Network error while updating favorites'), __t('Error'));
        }
    }

    /** Updates visual appearance and attributes of pin toggle buttons for a record. */
    function syncPinButtons(buttons, isPinned) {
        const title = isPinned ? __t('Unpin record') : __t('Pin record');
        const labelText = isPinned ? __t('Pinned') : __t('Pin');
        const iconClass = isPinned
            ? 'bi bi-pin-angle-fill text-danger'
            : 'bi bi-pin-angle text-secondary opacity-50';

        buttons.forEach(btn => {
            btn.dataset.isPinned = isPinned ? '1' : '0';
            btn.title = title;
            btn.setAttribute('aria-label', title);
            const icon = btn.querySelector('i');
            if (icon) {
                icon.className = `${iconClass} fs-4`;
            }
            const label = btn.querySelector('.js-pin-label');
            if (label) {
                label.textContent = labelText;
            }
        });

        document.querySelectorAll('.js-pin-text').forEach(el => {
            el.textContent = isPinned ? __t('Yes') : __t('No');
        });
        document.querySelectorAll('#field-is_pinned, input[name="is_pinned"]').forEach(input => {
            input.value = isPinned ? '1' : '0';
        });
    }

    /** Handles clicking a record pin button. */
    async function handleToggleRecordPinClick(event) {
        const btn = event.target.closest('.js-record-toggle-pin');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module;
        const wasPinned = btn.dataset.isPinned === '1';
        if (!recordId || recordId === '0') {
            syncPinButtons(document.querySelectorAll('.js-record-toggle-pin'), !wasPinned);
            return;
        }
        if (!targetModule) {
            return;
        }

        const allBtns = document.querySelectorAll(`.js-record-toggle-pin[data-record-id="${recordId}"]`);
        syncPinButtons(allBtns, !wasPinned);

        try {
            const { ok, data } = await persistRecordFlagToggle(`/api/v1/engine/${targetModule}/${recordId}/pin`);
            if (!ok) {
                syncPinButtons(allBtns, wasPinned);
                notifyToast('danger', __t('Failed to update pinned state'), __t('Error'));
                return;
            }
            const confirmed = Boolean(data.data?.is_pinned ?? data.is_pinned);
            syncPinButtons(allBtns, confirmed);
            notifyToast('success', confirmed ? __t('Pinned record') : __t('Unpinned record'), __t('Pinning'));
        } catch (err) {
            console.error('Pin toggle error:', err);
            syncPinButtons(allBtns, wasPinned);
            notifyToast('danger', __t('Network error while updating pinned state'), __t('Error'));
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initRecordView);
    } else {
        initRecordView();
    }
})();
