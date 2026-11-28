/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-core-row-actions.js
 * @description Row record actions: favorites, pin, create, edit, duplicate, status change, delete.
 * @module EngineGrid/RowActions
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let pendingDeleteContext = null;

    function notifyToast(type, message) {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
        } else if (typeof globalThis.showToast === 'function') {
            globalThis.showToast(type, message);
        } else if (typeof globalThis.AmmToast?.[type] === 'function') {
            globalThis.AmmToast[type](message);
        }
    }

    function resolveActiveTier(state) {
        if (state?.level) {
            return String(state.level);
        }
        const search = String(globalThis.location?.search || '');
        if (!search) {
            return '';
        }
        const m = /[?&](?:tier|level)=([^&#]+)/.exec(search);
        return m ? decodeURIComponent(m[1]) : '';
    }

    function updateFavoriteButtonState(btn, isFavorite) {
        btn.dataset.isFavorite = isFavorite ? '1' : '0';
        btn.title = isFavorite ? __t('Remove from favorites') : __t('Add to favorites');
        btn.setAttribute('aria-label', btn.title);
        const icon = btn.querySelector('i');
        if (icon) {
            icon.className = isFavorite
                ? 'bi bi-star-fill text-warning fs-5'
                : 'bi bi-star text-secondary opacity-50 fs-5';
        }
    }

    function updatePinButtonState(btn, isPinned) {
        btn.dataset.isPinned = isPinned ? '1' : '0';
        btn.title = isPinned ? __t('Unpin record') : __t('Pin record');
        btn.setAttribute('aria-label', btn.title);
        const icon = btn.querySelector('i');
        if (icon) {
            icon.className = isPinned
                ? 'bi bi-pin-angle-fill text-danger fs-5'
                : 'bi bi-pin-angle text-secondary opacity-50 fs-5';
        }
    }

    async function handleToggleFavoriteClick(event, moduleName) {
        const btn = event.target.closest('.js-grid-toggle-favorite');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module || moduleName;
        if (!recordId || !targetModule) {
            return;
        }

        const wasFavorite = btn.dataset.isFavorite === '1';
        updateFavoriteButtonState(btn, !wasFavorite);

        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch(`/api/v1/engine/${targetModule}/${recordId}/favorite`, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': token,
                },
            });

            if (res.ok) {
                const json = await res.json();
                updateFavoriteButtonState(btn, Boolean(json.is_favorite));
            } else {
                updateFavoriteButtonState(btn, wasFavorite);
            }
        } catch {
            updateFavoriteButtonState(btn, wasFavorite);
        }
    }

    async function handleTogglePinClick(event, moduleName) {
        const btn = event.target.closest('.js-grid-toggle-pin');
        if (!btn) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module || moduleName;
        if (!recordId || !targetModule) {
            return;
        }

        const wasPinned = btn.dataset.isPinned === '1';
        updatePinButtonState(btn, !wasPinned);

        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch(`/api/v1/engine/${targetModule}/${recordId}/pin`, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': token,
                },
            });

            if (res.ok) {
                const json = await res.json();
                updatePinButtonState(btn, Boolean(json.is_pinned));
            } else {
                updatePinButtonState(btn, wasPinned);
            }
        } catch {
            updatePinButtonState(btn, wasPinned);
        }
    }

    function tryOpenCalendarDrawerAction(mod, recordId, mode, fetchDate) {
        const sideCol = document.getElementById(`calendar-side-col-${mod}`)
            || document.getElementById(`calendar-record-drawer-offcanvas-${mod}`);
        const calContainer = document.getElementById(`view-calendar-container-${mod}`);
        const isCalendarView = Boolean(calContainer && !calContainer.classList.contains('d-none') && sideCol);
        if (!isCalendarView || !globalThis.AmmonlyCalendarManager?.openRecordDrawer) {
            return false;
        }
        globalThis.AmmonlyCalendarManager.openRecordDrawer(mod, recordId, mode, null, () => {
            if (typeof globalThis.AmmonlyCalendarManager.refetchEvents === 'function') {
                globalThis.AmmonlyCalendarManager.refetchEvents(mod);
            } else {
                fetchDate();
            }
        });
        return true;
    }

    function handleAddRecordClick(event, state, fetchDate) {
        const btn = event.target.closest('.btn-add-record-modal');
        if (!btn) {
            return;
        }
        const mod = btn.dataset.module || state.module;
        const route = btn.dataset.route || state.routeBase || `/system/${mod}`;
        if (tryOpenCalendarDrawerAction(mod, null, 'create', fetchDate)) {
            event.preventDefault();
            return;
        }
        const tierParam = resolveActiveTier(state);
        const tierQueryAmp = tierParam ? `&tier=${encodeURIComponent(tierParam)}` : '';
        const tierQuery = tierParam ? `?tier=${encodeURIComponent(tierParam)}` : '';
        if (btn.dataset.presentation === 'modal' && globalThis.AmmonlyGridModals?.openCreateModal) {
            event.preventDefault();
            globalThis.AmmonlyGridModals.openCreateModal(
                `${route}/create?modal=1${tierQueryAmp}`,
                mod,
                () => { fetchDate(); },
                'create',
                null,
                'center'
            );
            return;
        }
        if (btn.tagName !== 'A') {
            event.preventDefault();
            globalThis.AmmonlySafeRedirector?.safeRedirect(`${route}/create${tierQuery}`, route);
        }
    }

    function handleDuplicateRecordClick(event, state, fetchDate) {
        const btn = event.target.closest('.btn-duplicate-record');
        if (!btn) {
            return;
        }
        const recordId = btn.dataset.recordId;
        const mod = btn.dataset.module || state.module;
        const route = btn.dataset.route || state.routeBase || `/system/${mod}`;
        event.preventDefault();
        if (tryOpenCalendarDrawerAction(mod, recordId, 'duplicate', fetchDate)) {
            return;
        }
        const tierParam = resolveActiveTier(state);
        const tierQueryAmp = tierParam ? `&tier=${encodeURIComponent(tierParam)}` : '';
        if (btn.dataset.presentation === 'modal' && globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                `${route}/create?modal=1&duplicate_from=${recordId}${tierQueryAmp}`,
                mod,
                () => { fetchDate(); },
                'duplicate'
            );
            return;
        }
        globalThis.AmmonlySafeRedirector?.safeRedirect(
            `${route}/create?duplicate_from=${recordId}${tierQueryAmp}`,
            route
        );
    }

    function handleEditRecordClick(event, state, fetchDate) {
        const btn = event.target.closest('.btn-edit-record');
        if (!btn) {
            return;
        }
        const mod = btn.dataset.module || state.module;
        if (tryOpenCalendarDrawerAction(mod, btn.dataset.recordId, 'edit', fetchDate)) {
            event.preventDefault();
        }
    }

    function handleDeleteRecordClick(event, moduleName) {
        const btn = event.target.closest('.btn-delete-record');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module || moduleName;
        const recordTitle = btn.dataset.recordTitle || `#${recordId}`;
        const isPermanent = btn.dataset.isPermanent === '1';

        pendingDeleteContext = { recordId, module: targetModule, isPermanent };

        const modalEl = document.getElementById('confirm-delete-record-modal');
        if (!modalEl) {
            return;
        }

        const promptText = modalEl.querySelector('#confirm-delete-record-modal-text');
        if (promptText) {
            promptText.textContent = isPermanent
                ? __t("Are you sure you want to permanently delete this record? This operation cannot be undone.")
                : __t("Are you sure you want to move this record to the trash?");
        }

        const summaryEl = modalEl.querySelector('#confirm-delete-record-summary');
        if (summaryEl) {
            summaryEl.classList.remove('d-none');
            summaryEl.textContent = `Record: ${recordTitle} (ID: #${recordId})`;
        }

        if (globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    async function handleConfirmDeleteSubmit(event, fetchDate) {
        const btn = event.target.closest('#btn-confirm-delete-record-submit');
        if (!btn || !pendingDeleteContext) {
            return;
        }
        event.preventDefault();
        const { recordId, module: targetModule } = pendingDeleteContext;
        const modalEl = document.getElementById('confirm-delete-record-modal');

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Deletion...';

        try {
            const tierParam = resolveActiveTier(null);
            const tierQs = tierParam ? `?tier=${encodeURIComponent(tierParam)}` : '';
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch(`/htmx/engine/${targetModule}/${recordId}${tierQs}`, {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': token },
            });

            if (modalEl && globalThis.bootstrap?.Modal) {
                globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
            }

            if (res.ok) {
                pendingDeleteContext = null;
                fetchDate();
            } else {
                const json = await res.json();
                notifyToast('danger', json.error || __t("Failed to delete record"));
            }
        } catch {
            notifyToast('danger', __t("Network error while deleting"));
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-trash-fill me-1"></i> Delete record';
        }
    }

    async function handleStatusChangeClick(event, moduleName, fetchDate) {
        const btn = event.target.closest('.btn-status-record');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module || moduleName;
        const targetStatus = btn.dataset.targetStatus || '1';

        try {
            const tierParam = resolveActiveTier(null);
            const tierQs = tierParam ? `?tier=${encodeURIComponent(tierParam)}` : '';
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch(`/htmx/engine/${targetModule}/${recordId}/status/${targetStatus}${tierQs}`, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': token },
            });

            if (res.ok) {
                fetchDate();
            } else {
                const json = await res.json();
                notifyToast('danger', json.error || __t("Failed to change status"));
            }
        } catch {
            notifyToast('danger', __t("Network error while changing status"));
        }
    }

    async function handleSetDefaultRecordClick(event, state, moduleName, fetchDate) {
        const btn = event.target.closest('.btn-set-default-record');
        if (!btn) {
            return;
        }
        event.preventDefault();
        const recordId = btn.dataset.recordId;
        const targetModule = btn.dataset.module || moduleName;
        if (!recordId || !targetModule) {
            return;
        }

        try {
            const tierParam = resolveActiveTier(state);
            const tierQs = tierParam ? `?tier=${encodeURIComponent(tierParam)}` : '';
            const rawUrl = `/htmx/engine/${encodeURIComponent(targetModule)}/${encodeURIComponent(recordId)}${tierQs}`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch(url, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ is_default: 1 }),
            });
            const json = await res.json();
            if (res.ok && json.success !== false) {
                notifyToast('success', __t('Default record updated'));
                fetchDate();
            } else {
                notifyToast('danger', json?.error || json?.message || __t('Failed to set default record'));
            }
        } catch {
            notifyToast('danger', __t('Network error while updating default record'));
        }
    }

    globalThis.AmmonlyGridRowActions = {
        updateFavoriteButtonState,
        updatePinButtonState,
        handleToggleFavoriteClick,
        handleTogglePinClick,
        handleAddRecordClick,
        handleDuplicateRecordClick,
        handleEditRecordClick,
        handleDeleteRecordClick,
        handleConfirmDeleteSubmit,
        handleStatusChangeClick,
        handleSetDefaultRecordClick,
    };
})();
