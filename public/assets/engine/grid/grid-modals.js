/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-modals.js
 * @description Dynamic modal manager coordinator for create/duplicate records and grid actions.
 * @module EngineGrid/Modals
 */
(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const Validation = () => globalThis.AmmonlyGridModalValidation;
    const FormSync = () => globalThis.AmmonlyGridModalFormSync;
    function hideModal(modalInstance, modalEl) {
        if (modalInstance) { modalInstance.hide(); return; }
        if (modalEl) {
            modalEl.classList.remove('show');
            modalEl.style.display = 'none';
            document.querySelectorAll('.modal-backdrop').forEach(b => b.remove());
            document.body.classList.remove('modal-open');
        }
    }
    function extractModalServerError(json) {
        return json?.invalid_params || json?.errors || json?.data?.invalid_params || json?.data?.errors
            || json?.error || json?.message || __t("An error occurred while saving the record.");
    }
    function canSubmitModalForm(form, alertBox) {
        if (Validation()?.checkModalLinkRequirement && !Validation().checkModalLinkRequirement(form, alertBox)) {
            return false;
        }
        const cv = Validation()?.validateModalClientSide?.(form) ?? { isValid: true, errors: {} };
        if (!cv.isValid) { Validation()?.highlightModalErrors?.(form, cv.errors, alertBox); return false; }
        return true;
    }
    async function handleModalFormSubmit(form, targetModule, modalInstance, onSaveCallback) {
        Validation()?.clearModalErrors?.(form);
        Validation()?.setupModalInputClearHandlers?.(form);
        const alertBox = document.getElementById('modal-form-alert-container');
        if (!canSubmitModalForm(form, alertBox)) return;
        const submitBtns = form.querySelectorAll('button[type="submit"], .btn-modal-submit');
        submitBtns.forEach(btn => { btn.disabled = true; btn.classList.add('disabled'); });
        try {
            const payload = FormSync()?.extractModalFormData ? FormSync().extractModalFormData(form) : {};
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const actionUrl = form.getAttribute('action') || `/htmx/engine/${targetModule}`;
            const res = await globalThis.AmmonlyApiClient.raw(actionUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify(payload),
            });
            if (res.status === 401) {
                const loginTarget = normalizeModalUrl('/login');
                (globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector)
                    ?.safeRedirect(loginTarget, loginTarget);
                return;
            }
            const json = await res.json();
            if (!res.ok || !json.success) {
                Validation()?.highlightModalErrors?.(form, extractModalServerError(json), alertBox);
                return;
            }
            hideModal(modalInstance, document.getElementById('engine-record-modal'));
            if (typeof onSaveCallback === 'function') onSaveCallback(json, payload);
        } catch (err) {
            const msg = err instanceof Error ? err.message : __t("A connection error occurred while saving.");
            Validation()?.highlightModalErrors?.(form, msg, alertBox);
        } finally {
            submitBtns.forEach(btn => { btn.disabled = false; btn.classList.remove('disabled'); });
        }
    }
    function saveLayoutModePref(mode) {
        try { localStorage.setItem('ammonly_form_layout_mode', mode); } catch (err) { globalThis.AmmonlyDebug?.(err); }
    }
    function applyModalLayoutMode(modalEl, targetMode) {
        const dialog = modalEl?.querySelector('.modal-dialog');
        if (!dialog) return;
        if (targetMode === 'side' || targetMode === 'center') {
            dialog.classList.toggle('modal-dialog-side-end', targetMode === 'side');
            dialog.classList.toggle('modal-dialog-centered', targetMode === 'center');
            saveLayoutModePref(targetMode);
        }
        modalEl.querySelectorAll('.engine-layout-mode-group .js-btn-layout-mode').forEach(btn => {
            const isCur = btn.dataset.layoutMode === targetMode;
            btn.classList.toggle('active', isCur);
            btn.disabled = isCur;
        });
    }
    function showModalInstance(modalEl, targetModule, onSaveCallback, preferredMode = null) {
        const bootstrapObj = globalThis.bootstrap;
        const modalInstance = bootstrapObj?.Modal ? bootstrapObj.Modal.getOrCreateInstance(modalEl) : null;
        const forceCenter = modalEl?.dataset?.forceCentered === '1';
        let activeMode = forceCenter ? 'center' : preferredMode;
        if (!activeMode) {
            try { activeMode = localStorage.getItem('ammonly_form_layout_mode'); } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        applyModalLayoutMode(modalEl, (!forceCenter && activeMode === 'side') ? 'side' : 'center');

        if (modalInstance) {
            modalInstance.show();
        } else {
            modalEl.classList.add('show');
            modalEl.style.display = 'block';
            modalEl.removeAttribute('aria-hidden');
            modalEl.setAttribute('aria-modal', 'true');
            if (!document.querySelector('.modal-backdrop')) {
                const backdrop = document.createElement('div');
                backdrop.className = 'modal-backdrop fade show';
                document.body.appendChild(backdrop);
            }
            document.body.classList.add('modal-open');
            modalEl.querySelectorAll('[data-bs-dismiss="modal"]').forEach(btn => {
                btn.addEventListener('click', () => hideModal(null, modalEl));
            });
        }

        const form = document.getElementById('record-modal-form');
        if (form) {
            modalEl.addEventListener('hidden.bs.modal', function () {
                Validation()?.clearModalErrors?.(form);
            }, { once: true });
            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                await handleModalFormSubmit(form, targetModule, modalInstance, onSaveCallback);
            });
        }
    }

    function getOrCreateModalContainer() {
        let container = document.getElementById('engine-modal-container');
        if (!container) { container = document.createElement('div'); container.id = 'engine-modal-container'; }
        if (container.parentElement !== document.body) document.body.appendChild(container);
        return container;
    }
    function disposeExistingModal(container) {
        const prev = container.querySelector?.('#engine-record-modal');
        if (prev && globalThis.bootstrap?.Modal) {
            try { globalThis.bootstrap.Modal.getInstance(prev)?.dispose(); } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        if (!document.querySelector?.('.modal.show')) {
            document.querySelectorAll?.('.modal-backdrop').forEach((b) => b.remove());
            document.body.classList?.remove('modal-open');
        }
    }
    function isAuthRedirect(res, html) {
        if ((res.redirected && res.url.includes('/login')) || res.status === 401) return true;
        return Boolean(html && (html.includes('id="login-form"') || html.includes('action="/login"')));
    }

    function initModalPlugins(modalEl, mode) {
        if (mode === 'duplicate') {
            const subtitle = modalEl.querySelector('#engine-modal-subtitle');
            if (subtitle) subtitle.textContent = __t("Duplicate record");
        }
        globalThis.AmmonlyGridFilters?.initModalTomSelects?.(modalEl);
        if (typeof globalThis.initFilterVisualBuilder === 'function') globalThis.initFilterVisualBuilder(modalEl);
        if (typeof globalThis.initEntityRelationSelects === 'function') globalThis.initEntityRelationSelects(modalEl);
        globalThis.initEntityRelationOmniboxes?.(modalEl);
        globalThis.AmmonlyCounterpartyRoles?.initAll?.(modalEl);
        globalThis.AmmonlyRecordFieldsCustomizer?.init?.(modalEl);
        globalThis.AmmonlyCalendarCreateSplitPreview?.init?.(modalEl);
        globalThis.AmmonlyAvatarPicker?.init?.(modalEl);
        const modalForm = modalEl.querySelector('#record-modal-form') || modalEl.querySelector('form');
        if (modalForm) {
            FormSync()?.initUnifiedFormContainers?.(modalForm);
            globalThis.AmmonlyRecordForm?.initFormValidationListeners?.(modalForm);
            globalThis.AmmonlyAdvancedUiTypees?.updateDurationHours?.(modalForm);
        }
        globalThis.AmmonlyEditorFullscreen?.syncAll?.();
    }

    function detectModalBasePath() {
        if (typeof globalThis.AmmonlyUtils?.resolveBasePath === 'function') {
            return globalThis.AmmonlyUtils.resolveBasePath();
        }
        const ds = typeof document !== 'undefined' ? document.body?.dataset : null;
        if (ds?.basePath !== undefined) {
            const clean = String(ds.basePath || '').trim();
            return /^[a-z]+_$/i.test(clean) ? '' : clean;
        }
        const locMatch = /^\/(panel|crm|helpdesk|shop)(\/|$)/i.exec(String(globalThis.location?.pathname || ''));
        return locMatch ? `/${locMatch[1].toLowerCase()}` : '';
    }

    function isKnownTierSegment(seg) {
        return Boolean(seg) && (Boolean(globalThis.AmmonlyUtils?.isValidTierSlug?.(seg))
            || ['panel', 'crm', 'helpdesk', 'shop'].includes(seg.toLowerCase()));
    }

    function normalizeModalUrl(url) {
        if (typeof url !== 'string' || !url.startsWith('/')) return url;
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(url);
        const base = detectModalBasePath();
        if (!base || url === base || url.startsWith(`${base}/`) || /^\/(htmx|api)(\/|$)/.test(url)) return url;
        const seg = /^\/([a-z0-9_-]+)(\/|$)/.exec(url)?.[1] || '';
        return isKnownTierSegment(seg) ? url : `${base}${url}`;
    }

    function hydrateModalPrefill(modalEl, mode, prefillPayload) {
        const form = modalEl.querySelector('#record-modal-form') || modalEl.querySelector('form');
        if (form && prefillPayload && FormSync()?.applyPayloadToForm) {
            FormSync().applyPayloadToForm(form, prefillPayload);
        }
        initModalPlugins(modalEl, mode);
        if (!form || !prefillPayload) return;
        Object.entries(prefillPayload).forEach(([key, val]) => {
            const sel = form.querySelector(`select[name="${key}"], select[name="${key}[]"]`);
            if (!sel?.tomselect || !val) return;
            try { sel.tomselect.setValue(val, true); } catch (err) { globalThis.AmmonlyDebug?.(err); }
        });
    }

    function notifyModalLoadError(err) {
        console.error('Failed to load modal:', err);
        let msg = __t("Failed to load edit modal.");
        if (err?.serverMessage) msg = err.serverMessage;
        else if (err?.reason === 'record_locked') msg = __t("This record is locked and cannot be edited.");
        else if (err?.message?.includes('403')) msg = __t("You do not have permission to edit this field.");
        if (typeof globalThis.AmmonlyToast?.show === 'function') globalThis.AmmonlyToast.show(msg, 'warning');
        else if (globalThis.AmmonlyUtils?.showToast) globalThis.AmmonlyUtils.showToast('warning', msg);
        else if (typeof globalThis.showToast === 'function') globalThis.showToast('warning', msg);
    }
    async function extractModalErrorDetails(res) {
        const err = new Error(`HTTP ${res.status}`);
        err.reason = res.headers?.get?.('X-Ammonly-Error-Reason') || '';
        try {
            const raw = await res.text();
            if (raw && raw.trim().startsWith('{')) {
                const parsed = JSON.parse(raw);
                err.serverMessage = parsed?.error?.message || parsed?.message || '';
                err.reason = err.reason || parsed?.error?.reason || '';
            }
        } catch (parseErr) { globalThis.AmmonlyDebug?.(parseErr); }
        return err;
    }

    async function openCreateModal(url, targetModule, onSaveCallback, mode, prefillPayload = null, layoutMode = null) {
        const modalContainer = getOrCreateModalContainer();
        const resolvedUrl = normalizeModalUrl(url);
        try {
            const res = await globalThis.AmmonlyApiClient.raw(resolvedUrl, {
                credentials: 'same-origin',
                headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
            });
            const redirector = globalThis.AmmonlySafeRedirector || globalThis.top?.AmmonlySafeRedirector;
            const loginTarget = normalizeModalUrl('/login');
            if (isAuthRedirect(res, '')) { redirector?.safeRedirect(loginTarget, loginTarget); return false; }
            if (!res.ok) throw await extractModalErrorDetails(res);
            const html = await res.text();
            if (isAuthRedirect(res, html)) { redirector?.safeRedirect(loginTarget, loginTarget); return false; }
            if (!/id=["']engine-record-modal["']/.test(html) || /<!DOCTYPE\s+html|<html[\s>]/i.test(html)) {
                clearDomNode(modalContainer);
                throw new Error('Invalid modal fragment response.');
            }
            disposeExistingModal(modalContainer);
            if (typeof globalThis.AmmonlyDom?.swapServerFragment === 'function') {
                globalThis.AmmonlyDom.swapServerFragment(modalContainer, html);
            } else { modalContainer.innerHTML = html; }
            const modalEl = document.getElementById('engine-record-modal');
            if (!modalEl || !modalEl.querySelector('.modal-content')) {
                clearDomNode(modalContainer);
                throw new Error('Modal dialog content missing after render.');
            }
            hydrateModalPrefill(modalEl, mode, prefillPayload);
            showModalInstance(modalEl, targetModule, onSaveCallback, layoutMode);
            return true;
        } catch (err) {
            notifyModalLoadError(err);
            return false;
        }
    }

    function resolveTargetUrl(btn, form, moduleName) {
        let targetUrl = btn.getAttribute('href') || btn.dataset.routeUrl || '';
        if (!targetUrl || targetUrl === '#') {
            targetUrl = form?.dataset.routeUrl || (moduleName ? '/' + moduleName : '');
        }
        if (targetUrl && !targetUrl.endsWith('/create')) {
            targetUrl = targetUrl.replace(/\/$/, '') + '/create';
        }
        return targetUrl;
    }

    function handleDockToSidebar(btn, modalEl, form, moduleName, payload) {
        const sidePanel = globalThis.AmmonlyCalendarSidePanel || globalThis.AmmonlyCalendarManager;
        const hasSidePanel = Boolean(document.getElementById('calendar-side-col-' + moduleName));
        if (hasSidePanel && sidePanel?.openCalendarSidePanel) {
            const modalInstance = modalEl && globalThis.bootstrap?.Modal
                ? globalThis.bootstrap.Modal.getInstance(modalEl)
                : null;
            hideModal(modalInstance, modalEl);
            sidePanel.openCalendarSidePanel(moduleName, null, null, null, false, null, null, null, payload);
            return;
        }

        if (typeof globalThis.AmmonlyEditorFullscreen?.syncAll === 'function') {
            globalThis.AmmonlyEditorFullscreen.syncAll();
        }
        FormSync()?.storeModalPrefill?.(moduleName, payload);
        const modalInstance = modalEl && globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getInstance(modalEl) : null;
        hideModal(modalInstance, modalEl);
        const targetUrl = resolveTargetUrl(btn, form, moduleName);
        if (targetUrl) {
            const fallback = moduleName ? `/${moduleName}` : '/';
            globalThis.AmmonlySafeRedirector?.safeRedirect(targetUrl, fallback);
        }
    }

    function handleLayoutModeClick(modeBtn, e) {
        const modalEl = modeBtn.closest('.modal');
        if (!modalEl) return;
        e.preventDefault();
        const targetMode = modeBtn.dataset.layoutMode;
        const form = modalEl.querySelector('form');
        const moduleName = modeBtn.dataset.module || form?.dataset.module || 'calendar';
        if (targetMode === 'docked') {
            const payload = form && FormSync()?.extractModalFormData ? FormSync().extractModalFormData(form) : {};
            handleDockToSidebar(modeBtn, modalEl, form, moduleName, payload);
        } else if (targetMode === 'center' || targetMode === 'side') {
            applyModalLayoutMode(modalEl, targetMode);
        }
    }

    document.addEventListener('click', function (e) {
        const modeBtn = e.target.closest('.js-btn-layout-mode');
        if (modeBtn && !modeBtn.disabled) {
            handleLayoutModeClick(modeBtn, e);
            return;
        }
        const btn = e.target.closest('.btn-dock-to-sidebar');
        if (!btn) return;
        e.preventDefault();
        const modalEl = btn.closest('.modal') || document.getElementById('engine-record-modal');
        const form = modalEl?.querySelector('form');
        const moduleName = btn.dataset.module || form?.dataset.module || 'calendar';
        const payload = form && FormSync()?.extractModalFormData ? FormSync().extractModalFormData(form) : {};
        handleDockToSidebar(btn, modalEl, form, moduleName, payload);
    });

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-modal-expand-full, .btn-modal-goto-full');
        if (!btn) return;
        e.preventDefault();
        const modalEl = btn.closest('.modal') || document.getElementById('engine-record-modal');
        const form = modalEl?.querySelector('form');
        const moduleName = btn.dataset.module || form?.dataset.module || '';
        globalThis.AmmonlyEditorFullscreen?.syncAll?.();
        const payload = form && FormSync()?.extractModalFormData ? FormSync().extractModalFormData(form) : {};
        FormSync()?.storeModalPrefill?.(moduleName, payload);
        const modalInstance = modalEl && globalThis.bootstrap?.Modal
            ? globalThis.bootstrap.Modal.getInstance(modalEl) : null;
        hideModal(modalInstance, modalEl);
        const targetUrl = resolveTargetUrl(btn, form, moduleName);
        if (targetUrl) {
            globalThis.AmmonlySafeRedirector?.safeRedirect(targetUrl, moduleName ? `/${moduleName}/create` : '/');
        }
    });

    const removeTsDropdowns = () => document.querySelectorAll('.ts-dropdown').forEach(d => d.remove());
    document.addEventListener('hidden.bs.modal', removeTsDropdowns);
    document.addEventListener('hidden.bs.offcanvas', removeTsDropdowns);

    globalThis.AmmonlyGridModals = {
        initUnifiedFormContainers: (...args) => FormSync()?.initUnifiedFormContainers?.(...args),
        extractModalFormData: (...args) => FormSync()?.extractModalFormData?.(...args),
        applyPayloadToForm: (...args) => FormSync()?.applyPayloadToForm?.(...args),
        clearModalErrors: (...args) => Validation()?.clearModalErrors?.(...args),
        hideModal,
        renderModalSubmitError: (...args) => Validation()?.renderModalSubmitError?.(...args),
        checkModalLinkRequirement: (...args) => Validation()?.checkModalLinkRequirement?.(...args),
        handleModalFormSubmit,
        openCreateModal,
        applyModalLayoutMode,
    };
})();
